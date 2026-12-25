<?php

namespace App\Controller;

use App\Entity\Budget;
use App\Entity\BudgetCategory;
use App\Entity\BudgetLine;
use App\Form\BudgetType;
use App\Http\QueryId;
use App\Repository\AccountEntryRepository;
use App\Repository\BudgetCategoryGroupRepository;
use App\Repository\BudgetCategoryRepository;
use App\Repository\BudgetRepository;
use App\Repository\PartnerBasketShareRepository;
use App\Service\Accounting\Amount;
use App\Service\Accounting\BudgetComparison;
use App\Service\Accounting\BudgetTracker;
use App\Service\Accounting\LoanFlow;
use App\Service\Accounting\MonthNames;
use App\Service\Accounting\Scenario\ScenarioLeverReader;
use App\Service\Accounting\Scenario\ScenarioSimulator;
use App\Service\Partner\Fee\MonthlyFeeCalculator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Los presupuestos: lo que se espera ingresar y gastar cada mes.
 *
 * Un año puede tener varios —el que aprobó la asamblea y las revisiones de mitad de
 * año— y todos se conservan: el compromiso con la asamblea es el que hay que rendir
 * después, aunque la realidad haya obligado a rehacer las cuentas en julio.
 *
 * Las cifras se teclean en una rejilla de partida por mes, sin formulario de Symfony:
 * son casi quinientas casillas homogéneas y un formulario por casilla sólo añadiría
 * peso. La validación que importa —el signo— la pone el grupo de cada partida.
 */
#[Route('/gestion/accounting/budgets')]
#[IsGranted('FEATURE_CONTABILIDAD')]
#[IsGranted('ROLE_GESTION_CONTABILIDAD')]
class BudgetController extends AbstractController
{
    /**
     * Todos los presupuestos, del más reciente al más viejo, con lo que suman y cuál
     * manda en su año (el marcado en vigor o, si no hay, el aprobado), y
     * cuánto tendría que costar la cesta para que cuadre el presupuesto en vigor del
     * año: es una cuenta de hacer el presupuesto, por eso vive aquí.
     */
    #[Route('/', name: 'accounting_budgets', methods: ['GET'])]
    public function index(BudgetRepository $budgets, BudgetTracker $tracker, PartnerBasketShareRepository $shares, MonthlyFeeCalculator $fees): Response
    {
        $totals = $budgets->totals();

        $rows = [];
        foreach ($budgets->findBy([], ['year' => 'DESC', 'id' => 'DESC']) as $budget) {
            $total = $totals[(int) $budget->getId()] ?? ['income' => 0.0, 'expense' => 0.0, 'lines' => 0];
            $rows[] = [
                'budget' => $budget,
                'income' => $total['income'],
                'expense' => $total['expense'],
                'result' => $total['income'] + $total['expense'],
                'lines' => $total['lines'],
            ];
        }

        // El que manda en cada año, tenga la marca «en vigor» o lo sea por ser el aprobado.
        $references = [];
        foreach (array_unique(array_map(static fn (array $row): int => $row['budget']->getYear(), $rows)) as $budgetYear) {
            $references[$budgetYear] = $budgets->findReferenceForYear($budgetYear)?->getId();
        }

        $year = (int) date('Y');
        $baskets = $shares->countActiveBasketEquivalents();

        return $this->render('accounting/budgets.html.twig', [
            'rows' => $rows,
            'references' => $references,
            'year' => $year,
            'basketCost' => $tracker->basketCost($year, $budgets->findReferenceForYear($year), $baskets, 100.0),
            'baskets' => $baskets,
            'committedMonthlyFees' => (float) $fees->basketTotalsFor(new \DateTimeImmutable('today'))->getTotal(),
        ]);
    }

    /**
     * Comparar lo que se elija: lo real de uno o varios años y los presupuestos que se
     * quieran. Es un GET: la comparación es su enlace. Al entrar desde el menú, sin nada
     * elegido, salen lo real del último año con algún mes completo, el presupuesto de
     * referencia de este año y los del siguiente.
     */
    #[Route('/compare', name: 'accounting_budget_compare', methods: ['GET'])]
    public function compare(
        Request $request,
        BudgetRepository $budgets,
        AccountEntryRepository $entries,
        BudgetComparison $comparison,
    ): Response {
        $all = $budgets->findBy([], ['year' => 'ASC', 'id' => 'ASC']);
        $realYears = $comparison->realYears($entries->findYears(), $entries->bankBookUpTo());
        $complete = array_filter($realYears);

        $currentYear = (int) date('Y');
        if ($request->query->has('chosen')) {
            $wanted = static fn (string $key): array => array_map('intval', array_filter($request->query->all($key), 'is_scalar'));
            $selectedReal = array_intersect_key($complete, array_flip($wanted('real')));
            $wantedBudgets = $wanted('budgets');
            $isSelected = static fn (Budget $budget): bool => \in_array($budget->getId(), $wantedBudgets, true);
        } else {
            $reference = $budgets->findReferenceForYear($currentYear);
            $selectedReal = \array_slice($complete, 0, 1, true);
            $isSelected = static fn (Budget $budget): bool => $budget === $reference || $budget->getYear() === $currentYear + 1;
        }
        $selected = array_values(array_filter($all, $isSelected));

        $budgetsByYear = [];
        foreach ($all as $budget) {
            $budgetsByYear[$budget->getYear()][] = $budget;
        }
        $years = array_unique([...array_keys($realYears), ...array_keys($budgetsByYear)]);
        sort($years);

        return $this->render('accounting/budget_compare.html.twig', [
            // A la vista, desde el año pasado; los de antes, plegados: cada año añade casillas.
            'recentYears' => array_filter($years, static fn (int $year): bool => $year >= $currentYear - 1),
            'olderYears' => array_filter($years, static fn (int $year): bool => $year < $currentYear - 1),
            'realYears' => $realYears,
            'budgetsByYear' => $budgetsByYear,
            'selectedReal' => array_keys($selectedReal),
            'selectedBudgets' => array_map(static fn (Budget $budget): ?int => $budget->getId(), $selected),
            'comparison' => $comparison->compare($selectedReal, $selected),
            'months' => MonthNames::LONG,
        ]);
    }

    /**
     * De dónde sale una cifra de «Comparar»: las partidas del presupuesto que la suman,
     * mes a mes. Se pide por partida, por grupo o por préstamos, como en Movimientos.
     *
     * Las notas pueden detallar el sueldo de cada persona: sólo las ve quien puede ver
     * los sueldos.
     */
    #[Route('/{id}/breakdown', name: 'accounting_budget_breakdown', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function breakdown(
        Request $request,
        Budget $budget,
        BudgetComparison $comparison,
        BudgetCategoryRepository $categories,
        BudgetCategoryGroupRepository $groups,
    ): Response {
        $categoryId = QueryId::from($request->query, 'category');
        $groupId = QueryId::from($request->query, 'group');
        $loans = LoanFlow::tryFrom($request->query->getString('loans'));

        $name = match (true) {
            $loans !== null => $loans->label(),
            $categoryId !== null => $categories->find($categoryId)?->getName(),
            $groupId !== null => $groups->find($groupId)?->getName(),
            default => null,
        };
        if ($name === null) {
            throw $this->createNotFoundException('No se sabe qué cifra del presupuesto detallar.');
        }

        return $this->render('accounting/budget_breakdown.html.twig', [
            'budget' => $budget,
            'name' => $name,
            'rows' => $comparison->breakdown($budget, $categoryId, $groupId, $loans),
            'notes' => $this->isGranted(AccountingWorkerController::SALARIES_ROLE) ? $budget->getNotes() : null,
            'months' => MonthNames::SHORT,
        ]);
    }

    /**
     * Crear un presupuesto vacío. Las cifras se meten después, en la rejilla.
     */
    #[Route('/new', name: 'accounting_budget_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $em): Response
    {
        $budget = new Budget();
        $budget->setYear((int) date('Y') + 1);
        $budget->setName('Propuesta');

        $form = $this->createForm(BudgetType::class, $budget);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->persist($budget);
            $em->flush();
            $this->addFlash('success', 'Presupuesto creado. Ahora mete las cifras.');

            return $this->redirectToRoute('accounting_budget_lines', ['id' => $budget->getId()]);
        }

        return $this->render('accounting/budget_form.html.twig', [
            'form' => $form->createView(),
            'budget' => null,
            'heading' => 'Nuevo presupuesto',
        ]);
    }

    /**
     * Cambiar los datos de cabecera: nombre, año, tesorería de partida, si está
     * aprobado y por qué se hizo así.
     */
    #[Route('/{id}/edit', name: 'accounting_budget_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(Request $request, Budget $budget, EntityManagerInterface $em): Response
    {
        $form = $this->createForm(BudgetType::class, $budget);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->flush();
            $this->addFlash('success', 'Presupuesto actualizado.');

            return $this->redirectToRoute('accounting_budgets');
        }

        return $this->render('accounting/budget_form.html.twig', [
            'form' => $form->createView(),
            'budget' => $budget,
            'heading' => $budget->getYear().' · '.$budget->getName(),
        ]);
    }

    /**
     * La rejilla: cada partida y sus doce meses.
     *
     * Se teclea en POSITIVO. El signo lo pone el grupo —lo de gastos e inversión sale,
     * lo de ingresos entra— y así comparar contra el libro es restar. La excepción es
     * FINANCIACIÓN, donde un préstamo entra y sus cuotas salen: ahí el signo se escribe.
     *
     * Como referencia para no presupuestar a ciegas, cada fila lleva al lado lo que esa
     * partida movió de verdad el año anterior.
     *
     * La tesorería a fin de mes arranca del saldo real de las cuentas el 1 de enero,
     * como en «Cómo vamos»; la que teclea el presupuesto sólo vale para un año que aún
     * no ha empezado.
     */
    #[Route('/{id}/lines', name: 'accounting_budget_lines', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function lines(
        Budget $budget,
        BudgetCategoryRepository $categories,
        AccountEntryRepository $entries,
        BudgetTracker $tracker,
    ): Response {
        $grid = [];
        foreach ($budget->getLines() as $line) {
            $grid[(int) $line->getCategory()?->getId()][$line->getMonth()] = (float) $line->getAmount();
        }

        $lastYearReal = $entries->totalsByCategoryAndMonth((int) $budget->getYear() - 1);
        $lastYearTotals = [];
        foreach ($lastYearReal as $categoryId => $months) {
            $lastYearTotals[$categoryId] = array_sum(array_map('floatval', $months));
        }

        return $this->render('accounting/budget_lines.html.twig', [
            'budget' => $budget,
            'groups' => $this->gridGroups($budget, $categories),
            'grid' => $grid,
            'lastYearTotals' => $lastYearTotals,
            'opening' => $tracker->openingCash((int) $budget->getYear(), $budget),
            'months' => MonthNames::SHORT,
        ]);
    }

    /**
     * Guardar la rejilla entera. Una casilla vacía o a cero no genera línea: el
     * presupuesto guarda lo que se prevé, no cuatrocientos ceros.
     */
    #[Route('/{id}/lines', name: 'accounting_budget_lines_save', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function saveLines(
        Request $request,
        Budget $budget,
        EntityManagerInterface $em,
        BudgetCategoryRepository $categories,
    ): Response {
        if (!$this->isCsrfTokenValid('accounting_budget_lines_'.$budget->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('warning', 'Token de seguridad inválido.');

            return $this->redirectToRoute('accounting_budget_lines', ['id' => $budget->getId()]);
        }

        $existing = [];
        foreach ($budget->getLines() as $line) {
            $existing[(int) $line->getCategory()?->getId()][$line->getMonth()] = $line;
        }

        $posted = $request->request->all('line');
        // Un envío sin casillas no es «bórralo todo», es un envío roto. Sin esta
        // guarda, cualquier POST incompleto se llevaría por delante el presupuesto
        // entero sin que nadie lo hubiera pedido.
        if ($posted === []) {
            $this->addFlash('warning', 'No ha llegado ninguna cifra, así que no se ha tocado nada.');

            return $this->redirectToRoute('accounting_budget_lines', ['id' => $budget->getId()]);
        }

        $changed = 0;
        $expected = 0;
        $received = 0;

        foreach ($this->gridGroups($budget, $categories) as $group) {
            $sign = $group['group']->expectedSign();
            foreach ($group['categories'] as $category) {
                $categoryId = (int) $category->getId();
                for ($month = 1; $month <= 12; ++$month) {
                    ++$expected;
                    $raw = $posted[$categoryId][$month] ?? null;
                    if ($raw !== null) {
                        ++$received;
                    }
                    // Casilla que no viene en el envío: se deja como está. Vacía sí
                    // significa cero —alguien la ha borrado a propósito—, pero ausente
                    // sólo significa que no se envió.
                    if ($raw === null) {
                        continue;
                    }

                    $amount = (float) (Amount::parse($raw) ?? 0.0);
                    if ($sign !== 0) {
                        $amount = $sign * abs($amount);
                    }
                    $line = $existing[$categoryId][$month] ?? null;

                    if (abs($amount) < 0.005) {
                        if ($line !== null) {
                            $budget->removeLine($line);
                            $em->remove($line);
                            ++$changed;
                        }
                        continue;
                    }

                    $money = number_format($amount, 2, '.', '');
                    if ($line === null) {
                        $line = new BudgetLine($budget, $category, $month, $money);
                        $budget->addLine($line);
                        $em->persist($line);
                        ++$changed;
                    } elseif ($line->getAmount() !== $money) {
                        $line->setAmount($money);
                        ++$changed;
                    }
                }
            }
        }

        $em->flush();
        $this->addFlash('success', $changed === 0 ? 'No había nada que cambiar.' : sprintf('Presupuesto guardado (%d casillas tocadas).', $changed));

        // La rejilla envía una variable por casilla, y PHP descarta las que pasen de
        // `max_input_vars` sin decir nada: el envío llegaría recortado y sólo se
        // guardaría media pantalla. Las que faltan quedan como estaban (arriba), pero
        // hay que enterarse.
        if ($received < $expected) {
            $this->addFlash('warning', sprintf(
                'Ojo: sólo llegaron %d de las %d casillas. El servidor ha recortado el envío (max_input_vars); lo que no llegó se ha quedado como estaba.',
                $received,
                $expected
            ));
        }

        return $this->redirectToRoute('accounting_budget_lines', ['id' => $budget->getId()]);
    }

    /**
     * ¿Y si…? La calculadora de escenarios: cómo acabaría el año partiendo de este
     * presupuesto si cambian las cestas, los sueldos o llega un gasto puntual.
     *
     * Es un GET a propósito: no guarda nada, el escenario es su enlace. Los sueldos
     * sólo entran para quien puede ver la pantalla de trabajadores
     * ({@see AccountingWorkerController::SALARIES_ROLE}); el resto ve el resultado sin
     * la palanca.
     */
    #[Route('/{id}/scenario', name: 'accounting_budget_scenario', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function scenario(
        Request $request,
        Budget $budget,
        ScenarioLeverReader $reader,
        ScenarioSimulator $simulator,
    ): Response {
        $canSeeSalaries = $this->isGranted(AccountingWorkerController::SALARIES_ROLE);
        $form = $reader->read($request->query->all(), (int) $budget->getYear(), $canSeeSalaries);

        return $this->render('accounting/budget_scenario.html.twig', $form + [
            'budget' => $budget,
            'result' => $simulator->simulate($budget, $form['levers']),
            'canSeeSalaries' => $canSeeSalaries,
            'query' => $request->query->all(),
            'months' => MonthNames::SHORT,
            'oneOffRows' => ScenarioLeverReader::ONE_OFF_ROWS,
            'extraRows' => ScenarioLeverReader::EXTRA_ROWS,
        ]);
    }

    /**
     * Copiar un presupuesto entero, cifras incluidas. Es como se empieza el del año
     * siguiente y como se arranca una revisión sin perder el aprobado.
     */
    #[Route('/{id}/duplicate', name: 'accounting_budget_duplicate', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function duplicate(Request $request, Budget $budget, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('accounting_budget_duplicate_'.$budget->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('warning', 'Token de seguridad inválido.');

            return $this->redirectToRoute('accounting_budgets');
        }

        $year = (int) $request->request->get('year', (string) $budget->getYear());

        $copy = (new Budget())
            ->setYear($year)
            ->setName($this->freeName($budget, $year, $em))
            ->setOpeningCash($budget->getOpeningCash())
            ->setNotes($budget->getNotes());
        // La copia NUNCA nace aprobada: aprobar es un acto de la asamblea, no un efecto
        // colateral de copiar.
        $copy->setApproved(false);

        foreach ($budget->getLines() as $line) {
            $copy->addLine(new BudgetLine($copy, $line->getCategory(), $line->getMonth(), $line->getAmount()));
        }

        $em->persist($copy);
        $em->flush();
        $this->addFlash('success', sprintf('Copiado en «%s» de %d.', $copy->getName(), $copy->getYear()));

        return $this->redirectToRoute('accounting_budget_lines', ['id' => $copy->getId()]);
    }

    /**
     * Ponerlo en vigor, o sacarlo si ya lo está. En vigor es contra el que se mide el
     * día a día del año; sin ninguno, se mide contra el aprobado. La asamblea sigue
     * comparando con lo que aprobó.
     */
    #[Route('/{id}/in-force', name: 'accounting_budget_in_force', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function inForce(Request $request, Budget $budget, BudgetRepository $budgets, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('accounting_budget_in_force_'.$budget->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('warning', 'Token de seguridad inválido.');

            return $this->redirectToRoute('accounting_budgets');
        }

        if ($budget->isInForce()) {
            $budget->clearInForce();
            $em->flush();
            $this->addFlash('success', sprintf('«%s» ya no está en vigor: %d se mide contra el aprobado.', $budget->getName(), $budget->getYear()));
        } else {
            $budgets->putInForce($budget);
            $this->addFlash('success', sprintf('«%s» está en vigor: %d se mide contra él.', $budget->getName(), $budget->getYear()));
        }

        return $this->redirectToRoute('accounting_budgets');
    }

    /**
     * Borrar un presupuesto con sus cifras. Sólo tiene sentido con los escenarios de
     * trabajo; el aprobado es el compromiso con la asamblea y no se borra, y el que
     * está en vigor es contra el que se mide el año.
     */
    #[Route('/{id}/delete', name: 'accounting_budget_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(Request $request, Budget $budget, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('accounting_budget_delete_'.$budget->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('warning', 'Token de seguridad inválido.');

            return $this->redirectToRoute('accounting_budgets');
        }

        if ($budget->isApproved()) {
            $this->addFlash('warning', 'Un presupuesto aprobado no se borra. Desmárcalo primero si de verdad quieres quitarlo.');

            return $this->redirectToRoute('accounting_budgets');
        }

        // Borrarlo cambiaría en silencio contra qué se mide el año entero.
        if ($budget->isInForce()) {
            $this->addFlash('warning', 'Este presupuesto está en vigor. Sácalo de vigor primero si de verdad quieres quitarlo.');

            return $this->redirectToRoute('accounting_budgets');
        }

        $em->remove($budget);
        $em->flush();
        $this->addFlash('success', 'Presupuesto borrado.');

        return $this->redirectToRoute('accounting_budgets');
    }

    /**
     * Las filas de la rejilla: las partidas en uso, más las retiradas que este
     * presupuesto ya usa. Si una retirada no se pintara, guardar borraría su cifra sin
     * que nadie lo hubiera pedido.
     *
     * @return array<int, array{group: \App\Entity\BudgetCategoryGroup, categories: BudgetCategory[]}>
     */
    private function gridGroups(Budget $budget, BudgetCategoryRepository $categories): array
    {
        $wanted = [];
        foreach ($categories->findActive() as $category) {
            $wanted[(int) $category->getId()] = $category;
        }
        foreach ($budget->getLines() as $line) {
            $category = $line->getCategory();
            if ($category !== null) {
                $wanted[(int) $category->getId()] = $category;
            }
        }

        $groups = [];
        foreach ($wanted as $category) {
            $group = $category->getGroup();
            // Los traspasos no se presupuestan: mover dinero de una cuenta a otra no
            // cambia lo que la asociación ingresa ni gasta.
            if ($group === null || $group->isTransfer()) {
                continue;
            }
            $key = (int) $group->getId();
            $groups[$key]['group'] ??= $group;
            $groups[$key]['categories'][] = $category;
        }

        uasort($groups, static fn (array $a, array $b) => $a['group']->getSortOrder() <=> $b['group']->getSortOrder());
        foreach ($groups as $key => $group) {
            usort($groups[$key]['categories'], static fn (BudgetCategory $a, BudgetCategory $b) => [$a->getSortOrder(), $a->getName()] <=> [$b->getSortOrder(), $b->getName()]);
        }

        return $groups;
    }

    /**
     * Un nombre libre para la copia, porque año y nombre no se pueden repetir.
     */
    private function freeName(Budget $source, int $year, EntityManagerInterface $em): string
    {
        $repository = $em->getRepository(Budget::class);
        $base = $source->getName().' (copia)';
        $name = $base;
        $attempt = 2;
        while ($repository->findOneBy(['year' => $year, 'name' => $name]) !== null) {
            $name = $base.' '.$attempt;
            ++$attempt;
        }

        return $name;
    }
}
