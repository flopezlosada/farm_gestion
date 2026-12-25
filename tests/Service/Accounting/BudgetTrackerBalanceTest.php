<?php

namespace App\Tests\Service\Accounting;

use App\Entity\Budget;
use App\Entity\BudgetCategory;
use App\Entity\BudgetCategoryGroup;
use App\Repository\AccountEntryRepository;
use App\Repository\BudgetCategoryGroupRepository;
use App\Repository\BudgetLineRepository;
use App\Service\Accounting\BudgetTracker;
use PHPUnit\Framework\TestCase;

/**
 * Las cuentas gordas del año: ingresos, gastos y lo que queda, con los préstamos dentro.
 */
class BudgetTrackerBalanceTest extends TestCase
{
    private const FEES = 1;
    private const WAGES = 2;
    private const TRACTOR = 3;
    private const LOAN = 4;
    private const TRANSFER = 5;

    /**
     * A 31 de diciembre cuenta lo real hasta el mes de corte y lo presupuestado
     * después. El mes a medias (cuotas cobradas, nóminas sin pagar) no entra como real.
     */
    public function testForecastIsActualUntilTheCutAndBudgetAfter(): void
    {
        $balance = $this->balance(
            actual: [
                self::FEES => [10 => '7000.00', 11 => '7100.50', 12 => '7399.80'],
                self::WAGES => [10 => '-5000.00', 11 => '-5200.25'],
            ],
            budget: [
                self::FEES => array_fill(1, 12, '6000.00'),
                self::WAGES => array_fill(1, 12, '-5500.00'),
            ],
            throughMonth: 11,
        );

        $this->assertSame(14100.5, $balance['income']['actualToDate']);
        $this->assertSame(20100.5, $balance['income']['forecast']);
        $this->assertSame(72000.0, $balance['income']['budgetTotal']);
        $this->assertSame(-15700.25, $balance['expense']['forecast']);
        $this->assertSame(4400.25, $balance['difference']['forecast']);
        $this->assertSame(3900.25, $balance['difference']['actualToDate']);
        $this->assertSame(0.0, $balance['loansIn']['forecast']);
    }

    /**
     * El préstamo recibido es ingreso; su cuota y la inversión, gasto; el traspaso no es
     * nada. La diferencia es el mismo resultado que da la tabla por partidas.
     */
    public function testLoansCountAsIncomeAndTheirInstalmentsAsSpending(): void
    {
        $balance = $this->balance(
            actual: [
                self::FEES => [1 => '1000.00'],
                self::WAGES => [1 => '-600.00'],
                self::TRACTOR => [1 => '-3000.00'],
                self::LOAN => [1 => '5000.00', 2 => '-197.90'],
                self::TRANSFER => [1 => '500.00'],
            ],
            budget: [],
            throughMonth: 2,
        );

        $this->assertSame(6000.0, $balance['income']['actualToDate']);
        $this->assertSame(-3797.9, $balance['expense']['actualToDate']);
        $this->assertSame(2202.1, $balance['difference']['actualToDate']);
        $this->assertSame(5000.0, $balance['loansIn']['actualToDate']);
        $this->assertSame(-197.9, $balance['loansOut']['actualToDate']);
    }

    /** La devolución de una compra es menos gasto, no un ingreso. */
    public function testRefundLowersSpending(): void
    {
        $balance = $this->balance(
            actual: [self::WAGES => [1 => '-600.00', 2 => '150.00']],
            budget: [],
            throughMonth: 2,
        );

        $this->assertSame(0.0, $balance['income']['actualToDate']);
        $this->assertSame(-450.0, $balance['expense']['actualToDate']);
    }

    /** Un año que no ha empezado es todo previsión: coincide con el presupuesto. */
    public function testWithoutAnyCompleteMonthTheForecastIsTheBudget(): void
    {
        $balance = $this->balance(
            actual: [],
            budget: [self::FEES => [1 => '7093.00', 6 => '2850.00'], self::WAGES => [1 => '-5251.00']],
            throughMonth: 0,
        );

        $this->assertSame(0.0, $balance['income']['actualToDate']);
        $this->assertSame(9943.0, $balance['income']['forecast']);
        $this->assertSame(4692.0, $balance['difference']['forecast']);
    }

    /** Un año sin apuntes ni presupuesto da ceros, no un error. */
    public function testEmptyYearIsZero(): void
    {
        $balance = $this->balance([], [], 0);

        $this->assertSame(0.0, $balance['income']['forecast']);
        $this->assertSame(0.0, $balance['difference']['actualToDate']);
    }

    /**
     * @param array<int, array<int, string>> $actual importes por partida y mes
     * @param array<int, array<int, string>> $budget importes por partida y mes
     *
     * @return array<string, array<string, mixed>>
     */
    private function balance(array $actual, array $budget, int $throughMonth): array
    {
        $entries = $this->createMock(AccountEntryRepository::class);
        $entries->method('totalsByCategoryAndMonth')->willReturn($actual);
        $lines = $this->createMock(BudgetLineRepository::class);
        $lines->method('totalsByCategoryAndMonth')->willReturn($budget);
        $groups = $this->createMock(BudgetCategoryGroupRepository::class);
        $groups->method('findAllWithCategories')->willReturn([
            $this->group('Cuotas', BudgetCategoryGroup::KIND_INCOME, self::FEES),
            $this->group('Sueldos', BudgetCategoryGroup::KIND_EXPENSE, self::WAGES),
            $this->group('Maquinaria', BudgetCategoryGroup::KIND_INVESTMENT, self::TRACTOR),
            $this->group('Préstamos', BudgetCategoryGroup::KIND_FINANCING, self::LOAN),
            $this->group('Traspasos', BudgetCategoryGroup::KIND_TRANSFER, self::TRANSFER),
        ]);

        return (new BudgetTracker($entries, $lines, $groups))->track(2026, new Budget(), $throughMonth)['balance'];
    }

    /** Un grupo con una sola partida, con el id que llevan sus importes. */
    private function group(string $name, int $kind, int $categoryId): BudgetCategoryGroup
    {
        $category = (new BudgetCategory())->setName($name);
        (new \ReflectionProperty(BudgetCategory::class, 'id'))->setValue($category, $categoryId);
        $group = (new BudgetCategoryGroup())->setName($name)->setKind($kind);
        $group->getCategories()->add($category);

        return $group;
    }
}
