<?php

namespace App\Service\Accounting;

use App\Entity\Budget;
use App\Entity\BudgetCategoryGroup;
use App\Repository\AccountEntryRepository;
use App\Repository\BudgetCategoryGroupRepository;
use App\Repository\BudgetLineRepository;

/**
 * Compara lo presupuestado con lo que de verdad ha pasado, y proyecta cómo acabará
 * el año. Es la pantalla que la asociación no tiene: hoy el seguimiento se teclea a
 * mano en una pestaña del Excel, y en 2026 el desfase se descubrió en julio con el
 * año medio gastado.
 *
 * La comparación se hace por GRUPO, con el detalle por partida debajo. El motivo es
 * que la granularidad cambia con los años —un año los sueldos son una línea y al
 * siguiente se abren en nómina, seguridad social e IRPF— y comparar partida contra
 * partida rompería la serie en cuanto alguien añade una. El grupo cuadra siempre.
 */
class BudgetTracker
{
    /** Grupos cuyo dinero, si sale, lo tienen que pagar las cestas. */
    private const OUTFLOW_KINDS = [
        BudgetCategoryGroup::KIND_EXPENSE,
        BudgetCategoryGroup::KIND_INVESTMENT,
        BudgetCategoryGroup::KIND_FINANCING,
    ];

    public function __construct(
        private readonly AccountEntryRepository $entries,
        private readonly BudgetLineRepository $lines,
        private readonly BudgetCategoryGroupRepository $groups,
    ) {
    }

    /**
     * La rejilla completa de un año: por cada grupo, lo previsto y lo real mes a mes,
     * con sus partidas dentro.
     *
     * Cada grupo y cada partida devuelven:
     *  - `budget[1..12]` y `actual[1..12]`: importes con signo (negativo lo que sale)
     *  - `budgetTotal`, `actualTotal`: sumas del año
     *  - `budgetToDate`: lo previsto hasta el mes de corte, que es contra lo que tiene
     *    sentido medir a mitad de año (comparar seis meses de gasto real contra el
     *    presupuesto de doce siempre da la falsa impresión de que sobra dinero)
     *  - `deviation`: real menos previsto hasta la fecha
     *  - `forecast`: cómo acabaría el año, lo real hasta el mes de corte y lo previsto
     *    después
     *  - `id`: el de la partida, o el del grupo en la fila del grupo
     *
     * `totals` es lo mismo por tipo (ingresos, gastos…) y `result` la suma de todos los
     * tipos: lo que la asociación ganó o perdió cada mes, sin contar traspasos.
     * `balance` son las cuentas gordas del año ({@see balance}).
     *
     * @return array{
     *     year: int,
     *     throughMonth: int,
     *     groups: array<int, array<string, mixed>>,
     *     totals: array<int, array<string, mixed>>,
     *     result: array<string, mixed>,
     *     balance: array{income: array<string, mixed>, expense: array<string, mixed>, difference: array<string, mixed>, loansIn: array<string, mixed>, loansOut: array<string, mixed>}
     * }
     */
    public function track(int $year, ?Budget $budget, ?int $throughMonth = null): array
    {
        $throughMonth = $throughMonth ?? $this->lastMonthWithData($year);
        $actualByCategory = $this->entries->totalsByCategoryAndMonth($year);
        $budgetByCategory = $budget !== null ? $this->lines->totalsByCategoryAndMonth($budget) : [];

        $groups = [];
        $totals = [];
        $resultBudget = $this->emptyMonths();
        $resultActual = $this->emptyMonths();

        foreach ($this->groups->findAllWithCategories() as $group) {
            if ($group->isTransfer()) {
                continue; // Mover dinero entre cuentas propias no es actividad.
            }

            $categories = [];
            $groupBudget = $this->emptyMonths();
            $groupActual = $this->emptyMonths();

            foreach ($group->getCategories() as $category) {
                $id = (int) $category->getId();
                $budgetMonths = $this->fill($budgetByCategory[$id] ?? []);
                $actualMonths = $this->fill($actualByCategory[$id] ?? []);

                // Una partida sin nada previsto y sin nada movido no aporta una fila.
                if (!$this->hasAnything($budgetMonths) && !$this->hasAnything($actualMonths)) {
                    continue;
                }

                for ($m = 1; $m <= 12; ++$m) {
                    $groupBudget[$m] += $budgetMonths[$m];
                    $groupActual[$m] += $actualMonths[$m];
                }

                $categories[] = $this->row($category->getName(), $budgetMonths, $actualMonths, $throughMonth)
                    + ['id' => $id];
            }

            if ($categories === []) {
                continue;
            }

            $row = $this->row($group->getName(), $groupBudget, $groupActual, $throughMonth);
            $row['id'] = (int) $group->getId();
            $row['kind'] = $group->getKind();
            $row['kindLabel'] = $group->getKindLabel();
            $row['categories'] = $categories;
            $groups[] = $row;

            $kind = $group->getKind();
            $totals[$kind] ??= ['kind' => $kind, 'label' => $group->getKindLabel(), 'budget' => $this->emptyMonths(), 'actual' => $this->emptyMonths()];
            for ($m = 1; $m <= 12; ++$m) {
                $totals[$kind]['budget'][$m] += $groupBudget[$m];
                $totals[$kind]['actual'][$m] += $groupActual[$m];
                $resultBudget[$m] += $groupBudget[$m];
                $resultActual[$m] += $groupActual[$m];
            }
        }

        foreach ($totals as $kind => $data) {
            $totals[$kind] = $this->row($data['label'], $data['budget'], $data['actual'], $throughMonth)
                + ['kind' => $kind];
        }
        ksort($totals);

        return [
            'year' => $year,
            'throughMonth' => $throughMonth,
            'groups' => $groups,
            'totals' => $totals,
            'result' => $this->row('Resultado', $resultBudget, $resultActual, $throughMonth),
            'balance' => $this->balance($groups, $throughMonth),
        ];
    }

    /**
     * Cuánto entra, cuánto sale y qué queda, contando TODO el dinero que se mueve: en los
     * gastos van también la inversión y las cuotas de préstamo, y en los ingresos los
     * préstamos recibidos. Así la diferencia es el resultado del año y no hay que sumarle
     * nada aparte.
     *
     * En financiación manda el signo de cada partida y mes: lo que entra es un préstamo
     * recibido (`loansIn`) y lo que sale, una devolución (`loansOut`). En el resto manda
     * el tipo del grupo: la devolución de una compra es menos gasto, no un ingreso.
     *
     * @param array<int, array<string, mixed>> $groups las filas por grupo de {@see track}
     *
     * @return array{income: array<string, mixed>, expense: array<string, mixed>, difference: array<string, mixed>, loansIn: array<string, mixed>, loansOut: array<string, mixed>}
     */
    private function balance(array $groups, int $throughMonth): array
    {
        $empty = ['budget' => $this->emptyMonths(), 'actual' => $this->emptyMonths()];
        $sums = ['income' => $empty, 'expense' => $empty, 'difference' => $empty, 'loansIn' => $empty, 'loansOut' => $empty];

        foreach ($groups as $group) {
            $isLoan = $group['kind'] === BudgetCategoryGroup::KIND_FINANCING;
            foreach ($group['categories'] as $category) {
                foreach (['budget', 'actual'] as $column) {
                    foreach ($category[$column] as $month => $amount) {
                        $comesIn = $isLoan ? $amount > 0 : $group['kind'] === BudgetCategoryGroup::KIND_INCOME;
                        $sums[$comesIn ? 'income' : 'expense'][$column][$month] += $amount;
                        $sums['difference'][$column][$month] += $amount;
                        if ($isLoan) {
                            $sums[$comesIn ? 'loansIn' : 'loansOut'][$column][$month] += $amount;
                        }
                    }
                }
            }
        }

        $names = [
            'income' => 'Ingresos',
            'expense' => 'Gastos',
            'difference' => 'Diferencia',
            'loansIn' => 'Préstamos recibidos',
            'loansOut' => 'Cuotas de préstamo',
        ];

        $rows = [];
        foreach ($sums as $key => $sum) {
            $rows[$key] = $this->row($names[$key], $sum['budget'], $sum['actual'], $throughMonth);
        }

        return $rows;
    }

    /**
     * Cómo va la caja mes a mes: lo que había al cerrar cada mes, y la proyección a
     * fin de año.
     *
     * Para los meses ya anotados, el acumulado es el saldo REAL de las cuentas, no una
     * suma de partidas: así cuenta todo lo que movió el banco (también lo que aún no
     * tiene partida) y arranca del dinero que de verdad había el 1 de enero. Partir del
     * saldo que apunta el presupuesto fallaba en cuanto éste se calculaba con otro
     * criterio: en 2026 deja fuera una subvención cobrada en diciembre, y la portada
     * daba el año por cerrado con un agujero de veinte mil euros que no existe.
     *
     * Para los meses que faltan, lo presupuestado. Es exactamente lo que se hace a mano
     * al rehacer el presupuesto a mitad de año, y no pretende adivinar nada más.
     *
     * Si en el año no había ninguna cuenta abierta (un año anterior a llevar las
     * cuentas en la aplicación), no hay saldo real: se parte del del presupuesto. Lo
     * mismo en un año que aún no ha empezado: el saldo de las cuentas el 1 de enero
     * sería el de HOY, sin los meses que faltan, y el presupuesto del año que viene
     * arranca de la tesorería que se espera tener, que es la que se teclea en él.
     *
     * @return array{
     *     months: array<int, array{month: int, net: float, cumulative: float, projected: bool}>,
     *     opening: float,
     *     fromAccounts: bool,
     *     endOfYear: float,
     *     lowest: array{month: int, cumulative: float}
     * }
     */
    public function cashFlow(int $year, ?Budget $budget, ?int $throughMonth = null): array
    {
        $throughMonth = $throughMonth ?? $this->lastMonthWithData($year);
        $tracked = $this->track($year, $budget, $throughMonth);

        $actual = $this->emptyMonths();
        $planned = $this->emptyMonths();
        foreach ($tracked['totals'] as $total) {
            for ($m = 1; $m <= 12; ++$m) {
                $actual[$m] += $total['actual'][$m];
                $planned[$m] += $total['budget'][$m];
            }
        }

        $real = $this->realCash($year);
        $opening = $this->openingFrom($real, $budget);
        $cumulative = $opening;
        $months = [];
        $lowest = ['month' => 1, 'cumulative' => \PHP_FLOAT_MAX];

        for ($m = 1; $m <= 12; ++$m) {
            $projected = $m > $throughMonth;
            $previous = $cumulative;
            $cumulative = match (true) {
                $projected => $cumulative + $planned[$m],
                $real !== null => $real[$m],
                default => $cumulative + $actual[$m],
            };
            $months[$m] = [
                'month' => $m,
                'net' => round($cumulative - $previous, 2),
                'cumulative' => round($cumulative, 2),
                'projected' => $projected,
            ];
            if ($cumulative < $lowest['cumulative']) {
                $lowest = ['month' => $m, 'cumulative' => round($cumulative, 2)];
            }
        }

        return [
            'months' => $months,
            'opening' => round($opening, 2),
            'fromAccounts' => $real !== null,
            'endOfYear' => round($cumulative, 2),
            'lowest' => $lowest,
        ];
    }

    /**
     * El dinero con que arranca el año, con la misma regla que {@see cashFlow}: el
     * saldo real de las cuentas el 1 de enero siempre que lo haya, y la tesorería que
     * teclea el presupuesto sólo cuando no (un año que aún no ha empezado, o uno
     * anterior a llevar las cuentas en la aplicación). La fuente de verdad es el
     * banco: una cifra tecleada que no cuadra con él no debe mover ninguna pantalla.
     *
     * @return array{amount: float, fromAccounts: bool}
     */
    public function openingCash(int $year, ?Budget $budget): array
    {
        $real = $this->realCash($year);

        return ['amount' => round($this->openingFrom($real, $budget), 2), 'fromAccounts' => $real !== null];
    }

    /**
     * El saldo real de las cuentas al empezar y al cerrar cada mes, o null si no hay
     * saldo real que valga: en un año futuro el «1 de enero» de las cuentas sería hoy.
     *
     * @return ?array<int, float>
     */
    private function realCash(int $year): ?array
    {
        return $year > (int) date('Y') ? null : $this->entries->cashByMonthEnd($year);
    }

    /** @param ?array<int, float> $real {@see realCash} */
    private function openingFrom(?array $real, ?Budget $budget): float
    {
        return $real !== null ? $real[0] : (float) ($budget?->getOpeningCash() ?? 0);
    }

    /**
     * Lo que tendría que costar la cesta para que el año cuadre, y cuántas cestas
     * harían falta al precio actual.
     *
     * Es el cálculo que da sentido a una CSA: el coste del proyecto se reparte entre
     * las cestas comprometidas. Se descuentan los gastos de huevos porque los huevos
     * se cobran aparte, igual que se hace hoy a mano al final del presupuesto.
     *
     * Cuenta todo el dinero que SALE: gastos, inversión y las cuotas de préstamo. Las
     * cuotas no son gasto contable, pero hay que pagarlas igual y la hoja de la
     * asamblea las reparte entre las cestas. Financiación lleva signo a mano (entra el
     * préstamo, salen las cuotas), así que de ese grupo sólo cuenta su neto si sale.
     *
     * @return array{
     *     expenses: float,
     *     eggExpenses: float,
     *     toCover: float,
     *     basketsNeeded: ?float,
     *     pricePerBasketNeeded: ?float
     * }
     */
    public function basketCost(int $year, ?Budget $budget, float $currentBaskets, float $currentPrice): array
    {
        $tracked = $this->track($year, $budget, 12);

        $expenses = 0.0;
        $eggExpenses = 0.0;
        foreach ($tracked['groups'] as $group) {
            if (!\in_array($group['kind'], self::OUTFLOW_KINDS, true)) {
                continue;
            }
            $amount = max(0.0, -$group['budgetTotal']);
            $expenses += $amount;
            if (mb_strtoupper($group['name']) === 'HUEVOS') {
                $eggExpenses += $amount;
            }
        }

        $toCover = $expenses - $eggExpenses;

        return [
            'expenses' => round($expenses, 2),
            'eggExpenses' => round($eggExpenses, 2),
            'toCover' => round($toCover, 2),
            'basketsNeeded' => $currentPrice > 0 ? round($toCover / ($currentPrice * 12), 2) : null,
            'pricePerBasketNeeded' => $currentBaskets > 0 ? round($toCover / ($currentBaskets * 12), 2) : null,
        ];
    }

    /**
     * Última mensualidad con apuntes. Es el corte natural del «hasta la fecha»: no
     * tiene sentido contar como ejecutado un mes del que aún no se ha anotado nada.
     * Sin apuntes, el mes en curso; o ninguno, si el año aún no ha empezado.
     *
     * Es del libro entero, no de una partida: un mes anotado en el que una partida no
     * se movió es un cero de verdad, no un hueco.
     */
    public function lastMonthWithData(int $year): int
    {
        $last = 0;
        foreach ($this->entries->totalsByCategoryAndMonth($year) as $months) {
            foreach (array_keys($months) as $month) {
                $last = max($last, (int) $month);
            }
        }

        if ($last > 0) {
            return $last;
        }

        // Un año futuro todavía no tiene nada ejecutado: todo él es previsión.
        return $year > (int) date('Y') ? 0 : (int) date('n');
    }

    /**
     * Último mes COMPLETO del libro de los bancos: el corte con el que comparar contra
     * el presupuesto sin engañarse.
     *
     * Cortar en el último mes con apuntes ({@see lastMonthWithData}) cuenta un mes a
     * medio anotar como si estuviera entero: las cuotas se cobran a primeros y las
     * nóminas salen a final de mes, así que un mes a medias sale mucho mejor de lo que
     * es. Si el libro de los bancos llega a mitad de mes, el mes bueno es el anterior;
     * si llega a su último día, ese mismo.
     *
     * Sin apuntes de banco (sólo cajas) no hay con qué medir: vale el último mes con
     * apuntes.
     *
     * @param ?\DateTimeImmutable $bankBookUpTo {@see AccountEntryRepository::bankBookUpTo}
     */
    public function lastCompleteMonth(int $year, ?\DateTimeImmutable $bankBookUpTo): int
    {
        if ($bankBookUpTo === null) {
            return $this->lastMonthWithData($year);
        }

        $bookYear = (int) $bankBookUpTo->format('Y');
        if ($bookYear !== $year) {
            return $bookYear > $year ? 12 : 0;
        }

        $month = (int) $bankBookUpTo->format('n');
        $isMonthEnd = $bankBookUpTo->format('j') === $bankBookUpTo->format('t');

        return $isMonthEnd ? $month : $month - 1;
    }

    /**
     * Una fila de la rejilla, con sus sumas del año y hasta el mes de corte.
     *
     * @param array<int, float> $budget
     * @param array<int, float> $actual
     *
     * @return array<string, mixed>
     */
    private function row(string $name, array $budget, array $actual, int $throughMonth): array
    {
        $budgetTotal = array_sum($budget);
        $actualTotal = array_sum($actual);
        $budgetToDate = 0.0;
        $actualToDate = 0.0;
        for ($m = 1; $m <= $throughMonth; ++$m) {
            $budgetToDate += $budget[$m];
            $actualToDate += $actual[$m];
        }

        return [
            'name' => $name,
            'budget' => array_map(static fn (float $v): float => round($v, 2), $budget),
            'actual' => array_map(static fn (float $v): float => round($v, 2), $actual),
            'budgetTotal' => round($budgetTotal, 2),
            'actualTotal' => round($actualTotal, 2),
            'budgetToDate' => round($budgetToDate, 2),
            'actualToDate' => round($actualToDate, 2),
            'deviation' => round($actualToDate - $budgetToDate, 2),
            'forecast' => round($actualToDate + $budgetTotal - $budgetToDate, 2),
        ];
    }

    /** @return array<int, float> */
    private function emptyMonths(): array
    {
        return array_fill(1, 12, 0.0);
    }

    /**
     * Pasa un mapa disperso de mes => importe a los doce meses completos.
     *
     * @param array<int, string> $sparse
     *
     * @return array<int, float>
     */
    private function fill(array $sparse): array
    {
        $months = $this->emptyMonths();
        foreach ($sparse as $month => $amount) {
            $months[(int) $month] = (float) $amount;
        }

        return $months;
    }

    /** @param array<int, float> $months */
    private function hasAnything(array $months): bool
    {
        foreach ($months as $amount) {
            if (abs($amount) > 0.005) {
                return true;
            }
        }

        return false;
    }
}
