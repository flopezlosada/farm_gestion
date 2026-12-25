<?php

namespace App\Tests\Controller;

use App\Entity\AccountEntry;
use App\Entity\Budget;
use App\Entity\BudgetCategory;
use App\Entity\BudgetCategoryGroup;
use App\Entity\BudgetLine;
use App\Entity\FinancialAccount;
use App\Entity\Setting;
use App\Service\AppSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Las cifras de «Comparar» llevan a lo que las suma: las partidas mes a mes si son de un
 * presupuesto, y los movimientos si son reales.
 *
 * Autocontenido: año 2095 para el presupuesto y 2001 para los apuntes.
 */
class BudgetDrilldownControllerTest extends AbstractAuthenticatedTest
{
    private KernelBrowser $browser;
    private EntityManagerInterface $em;
    private Budget $budget;
    private BudgetCategoryGroup $wages;
    private BudgetCategoryGroup $financing;

    /** @var object[] lo creado por el test, en el orden en que se puede borrar */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->browser = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_CONTABILIDAD, true);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $suffix = bin2hex(random_bytes(3));
        $this->wages = (new BudgetCategoryGroup())->setName('SUELDOS '.$suffix)->setKind(BudgetCategoryGroup::KIND_EXPENSE);
        $payroll = (new BudgetCategory())->setName('Nóminas '.$suffix)->setGroup($this->wages);
        // Retirada: sus años siguen contando y sus movimientos se tienen que poder ver.
        $tax = (new BudgetCategory())->setName('IRPF '.$suffix)->setGroup($this->wages)->setActive(false);
        $this->financing = (new BudgetCategoryGroup())->setName('FINANCIACIÓN '.$suffix)->setKind(BudgetCategoryGroup::KIND_FINANCING);
        $loan = (new BudgetCategory())->setName('Préstamo '.$suffix)->setGroup($this->financing);

        $this->budget = (new Budget())->setYear(2095)->setName('Previsión '.$suffix)->setNotes('Se cuenta con una baja en marzo.');
        $this->budget->addLine(new BudgetLine($this->budget, $payroll, 1, '-1500.50'));
        $this->budget->addLine(new BudgetLine($this->budget, $tax, 4, '-300.25'));

        $account = (new FinancialAccount())->setName('Banco '.$suffix)->setOpeningDate(new \DateTimeImmutable('2001-01-01'));
        $entries = [
            $this->entry($account, $payroll, '2001-01-31', '-1200.00'),
            $this->entry($account, $tax, '2001-02-28', '-100.10'),
            $this->entry($account, $payroll, '2001-03-31', '-999.00'),
            $this->entry($account, $loan, '2001-01-15', '3500.00'),
            $this->entry($account, $loan, '2001-02-15', '-50.00'),
        ];
        foreach ([$this->wages, $this->financing, $payroll, $tax, $loan, $this->budget, $account, ...$entries] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->created = [...$entries, $account, $this->budget, $payroll, $tax, $loan, $this->wages, $this->financing];
        $this->em->clear();
    }

    protected function tearDown(): void
    {
        $this->em->clear();
        // De uno en uno: una partida no se borra mientras haya apuntes o líneas que la usen.
        foreach ($this->created as $entity) {
            $found = $this->em->find($entity::class, $entity->getId());
            if ($found !== null) {
                $this->em->remove($found);
                $this->em->flush();
            }
        }
        foreach ($this->em->getRepository(Setting::class)->findBy(['name' => AppSettings::FEATURE_CONTABILIDAD]) as $setting) {
            $this->em->remove($setting);
        }
        $this->em->flush();

        parent::tearDown();
    }

    /** Pulsar los sueldos de un presupuesto enseña sus partidas, su total y las notas. */
    public function testLaCifraDeUnPresupuestoLlevaASusPartidas(): void
    {
        $crawler = $this->browser->request('GET', sprintf('/gestion/accounting/budgets/compare?chosen=1&budgets[]=%d', $this->budget->getId()));
        $this->assertResponseIsSuccessful();
        $links = $crawler->filter('.cmp-table a.cmp-drill');
        $this->assertCount(1, $links, 'Sólo se pulsa lo que tiene cifra, y el resumen no.');

        $crawler = $this->browser->click($links->link());
        $this->assertResponseIsSuccessful();
        $this->assertCount(2, $crawler->filter('.brk-table tbody tr'));
        $this->assertStringContainsString('-1.800,75 €', $crawler->filter('.brk-table tfoot')->text());
        $this->assertStringContainsString('Se cuenta con una baja en marzo.', $crawler->filter('.brk-notes')->text());
    }

    /** Sin decir qué cifra, o con una partida que no existe, no hay detalle que enseñar. */
    public function testUnDetalleSinCifraEsUn404(): void
    {
        foreach (['', '?group=999999999', '?loans=nada'] as $query) {
            $this->browser->request('GET', sprintf('/gestion/accounting/budgets/%d/breakdown%s', $this->budget->getId(), $query));
            $this->assertResponseStatusCodeSame(404, $query);
        }
    }

    /**
     * Movimientos por grupo: todas sus partidas, también la retirada, sólo entre esas
     * fechas y con lo que suman. El grupo se queda elegido al volver a filtrar.
     */
    public function testMovimientosPorGrupoDiceLoQueSuman(): void
    {
        $crawler = $this->ledger(['group' => $this->wages->getId(), 'from' => '2001-01-01', 'to' => '2001-02-28']);

        $this->assertCount(2, $crawler->filter('.prl-table tbody tr'));
        $this->assertSame('-1.300,10 €', $crawler->filter('[data-ledger-total]')->text());
        $this->assertSame((string) $this->wages->getId(), $crawler->filter('select[name="group"] option[selected]')->attr('value'));
    }

    /** Lo recibido de un préstamo y lo devuelto están en la misma partida: los separa el signo. */
    public function testMovimientosDePrestamosSeparaLoRecibidoDeLoDevuelto(): void
    {
        $dates = ['from' => '2001-01-01', 'to' => '2001-12-31'];
        $this->assertSame('3.500,00 €', $this->ledger(['loans' => 'in'] + $dates)->filter('[data-ledger-total]')->text());

        $crawler = $this->ledger(['loans' => 'out'] + $dates);
        $this->assertSame('-50,00 €', $crawler->filter('[data-ledger-total]')->text());
        $this->assertCount(1, $crawler->filter('input[name="loans"][value="out"][checked]'));
    }

    /** Sin filtros no se suma el libro entero: mezclaría años y no significa nada. */
    public function testMovimientosSinFiltrosNoSuman(): void
    {
        $this->assertCount(0, $this->ledger([])->filter('[data-ledger-total]'));
    }

    /** @param array<string, int|string|null> $query */
    private function ledger(array $query): Crawler
    {
        $crawler = $this->browser->request('GET', '/gestion/accounting/ledger', $query);
        $this->assertResponseIsSuccessful();

        return $crawler;
    }

    private function entry(FinancialAccount $account, BudgetCategory $category, string $date, string $amount): AccountEntry
    {
        return (new AccountEntry())
            ->setAccount($account)
            ->setCategory($category)
            ->setDate(new \DateTimeImmutable($date))
            ->setConcept('Apunte de prueba')
            ->setAmount($amount);
    }
}
