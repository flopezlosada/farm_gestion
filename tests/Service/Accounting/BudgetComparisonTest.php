<?php

namespace App\Tests\Service\Accounting;

use App\Entity\Budget;
use App\Entity\BudgetCategory;
use App\Entity\BudgetCategoryGroup;
use App\Repository\AccountEntryRepository;
use App\Repository\BudgetCategoryGroupRepository;
use App\Repository\BudgetLineRepository;
use App\Service\Accounting\BudgetComparison;
use App\Service\Accounting\BudgetTracker;
use App\Service\Accounting\LoanFlow;
use PHPUnit\Framework\TestCase;

/**
 * Lo real y varios presupuestos en columnas, con las mismas filas.
 */
class BudgetComparisonTest extends TestCase
{
    private const FEES = 1;
    private const EGGS = 2;
    private const WAGES = 3;
    private const LOAN = 4;

    /** Un año que siempre está por empezar: su caja inicial es la tecleada. */
    private int $nextYear;

    protected function setUp(): void
    {
        $this->nextYear = (int) date('Y') + 1;
    }

    /**
     * La columna real corta en su último mes completo, también la caja: diciembre, a
     * medias, no entra.
     */
    public function testRealColumnStopsAtTheLastCompleteMonth(): void
    {
        $cash = [0 => 39064.47] + array_fill(1, 10, 20000.0) + [11 => 8716.0, 12 => 15000.0];
        $table = $this->comparison(
            actual: [self::FEES => [11 => '7100.50', 12 => '7399.80'], self::WAGES => [11 => '-5200.25']],
            cash: $cash,
        )->compare([2026 => 11], []);

        $this->assertSame([['year' => 2026, 'budget' => null, 'throughMonth' => 11]], $table['columns']);
        $this->assertSame([39064.47], $table['opening']);
        $this->assertSame([7100.5], $table['incomeTotal']);
        $this->assertSame([-5200.25], $table['expenseTotal']);
        $this->assertSame([8716.0], $table['closing']);
        $this->assertSame([[]], $table['inTheRed']);
    }

    /**
     * Cada presupuesto parte de su caja y dice en qué meses le falta dinero. Una
     * partida que sólo tiene uno sale en los dos, a cero en el otro.
     */
    public function testBudgetsShareRowsAndTellWhenMoneyRunsOut(): void
    {
        $short = $this->budget('Se quedan dos', '3000.00');
        $long = $this->budget('Se queda una', '12720.00');
        $table = $this->comparison(budgets: [
            [$short, [
                self::FEES => array_fill(1, 12, '5000.00'),
                self::WAGES => array_fill(1, 12, '-6000.00'),
            ]],
            [$long, [
                self::FEES => array_fill(1, 12, '5000.00'),
                self::EGGS => [1 => '150.00'],
                self::WAGES => array_fill(1, 12, '-5000.00'),
                self::LOAN => array_fill(1, 12, '-197.90'),
            ]],
        ])->compare([], [$short, $long]);

        $this->assertSame([$short, $long], array_column($table['columns'], 'budget'), 'Sin años reales elegidos no hay columna real.');
        $this->assertSame([
            ['name' => 'Cuotas', 'filter' => ['category' => self::FEES], 'values' => [60000.0, 60000.0]],
            ['name' => 'Huevos', 'filter' => ['category' => self::EGGS], 'values' => [0.0, 150.0]],
        ], $table['income'], 'Sin préstamos recibidos no sale su fila.');
        $this->assertSame([
            ['name' => 'SUELDOS', 'filter' => ['group' => 20], 'values' => [-72000.0, -60000.0]],
            ['name' => 'Cuotas de préstamo', 'filter' => ['loans' => 'out'], 'values' => [0.0, -2374.8]],
        ], $table['expense']);
        $this->assertSame([-72000.0, -62374.8], $table['expenseTotal']);
        $this->assertSame([-12000.0, -2224.8], $table['difference']);
        $this->assertSame([-9000.0, 10495.2], $table['closing']);
        $this->assertSame([[['from' => 4, 'to' => 12]], []], $table['inTheRed'], 'Con la caja a cero en marzo aún no falta dinero.');
    }

    /**
     * El detalle de cada fila suma justo la cifra de la tabla, también en los préstamos,
     * donde la misma partida puede entrar un mes y salir los demás.
     */
    public function testBreakdownAddsUpToEachRow(): void
    {
        $budget = $this->budget('Con préstamo', '0.00');
        $comparison = $this->comparison(budgets: [[$budget, [
            self::FEES => array_fill(1, 12, '7092.80'),
            self::EGGS => [3 => '150.00'],
            self::WAGES => array_fill(1, 12, '-5251.24'),
            self::LOAN => [1 => '3500.00'] + array_fill(2, 11, '-297.90'),
        ]]]);
        $table = $comparison->compare([], [$budget]);

        $rows = [...$table['income'], ...$table['expense']];
        $this->assertSame(['Cuotas', 'Huevos', 'Préstamos recibidos', 'SUELDOS', 'Cuotas de préstamo'], array_column($rows, 'name'));
        foreach ($rows as ['name' => $name, 'filter' => $filter, 'values' => $values]) {
            $breakdown = $comparison->breakdown(
                $budget,
                $filter['category'] ?? null,
                $filter['group'] ?? null,
                LoanFlow::tryFrom($filter['loans'] ?? ''),
            );
            $this->assertCount(1, $breakdown, $name);
            $this->assertSame($values, array_column($breakdown, 'total'), $name);
        }

        $repaid = $comparison->breakdown($budget, null, null, LoanFlow::Repaid);
        $this->assertSame(0.0, $repaid[0]['months'][1], 'Lo recibido en enero no es una cuota.');
        $this->assertSame(-297.9, $repaid[0]['months'][2]);
    }

    /** Lo que el presupuesto no prevé no tiene detalle, y no es un error. */
    public function testBreakdownOfNothingPlannedIsEmpty(): void
    {
        $budget = $this->budget('Sin huevos', '0.00');
        $comparison = $this->comparison(budgets: [[$budget, [self::FEES => [1 => '100.00']]]]);

        $this->assertSame([], $comparison->breakdown($budget, self::EGGS, null, null));
        $this->assertSame([], $comparison->breakdown($budget, null, null, LoanFlow::Received));
    }

    /** La caja puede salir del negativo y volver a caer: cada tramo se dice por separado. */
    public function testMonthsInTheRedAreGroupedInSpells(): void
    {
        $budget = $this->budget('Con baches', '100.00');
        $table = $this->comparison(budgets: [[$budget, [
            self::FEES => [3 => '500.00', 6 => '900.00'],
            self::WAGES => [1 => '-300.00', 5 => '-600.00'],
        ]]])->compare([], [$budget]);

        $this->assertSame([[['from' => 1, 'to' => 2], ['from' => 5, 'to' => 5]]], $table['inTheRed']);
        $this->assertSame([600.0], $table['closing']);
    }

    /** Un presupuesto recién creado, sin cifras, acaba con la caja con que empieza. */
    public function testEmptyBudgetKeepsItsOpeningCash(): void
    {
        $budget = $this->budget('Vacío', '500.00');
        $table = $this->comparison()->compare([], [$budget]);

        $this->assertSame([], $table['income']);
        $this->assertSame([0.0], $table['difference']);
        $this->assertSame([500.0], $table['closing']);
    }

    /** Sin nada elegido no hay columnas, y no es un error. */
    public function testNothingToCompare(): void
    {
        $this->assertSame([], $this->comparison()->compare([], [])['columns']);
    }

    /**
     * Se pueden ver varios años reales a la vez. Las columnas van por año, y dentro de
     * cada uno lo real antes que sus presupuestos, se pidan en el orden que se pidan.
     */
    public function testColumnsGoByYearWithRealFirst(): void
    {
        $next = $this->budget('El que viene', '0.00');
        $old = $this->budget('Aprobado', '0.00')->setYear(2025);
        $table = $this->comparison()->compare([2026 => 11, 2025 => 12], [$next, $old]);

        $this->assertSame([
            ['year' => 2025, 'budget' => null, 'throughMonth' => 12],
            ['year' => 2025, 'budget' => $old, 'throughMonth' => null],
            ['year' => 2026, 'budget' => null, 'throughMonth' => 11],
            ['year' => $this->nextYear, 'budget' => $next, 'throughMonth' => null],
        ], $table['columns']);
    }

    /** En enero el año nuevo aún no tiene mes completo, y el anterior sigue disponible entero. */
    public function testRealYearsInJanuaryKeepThePreviousYear(): void
    {
        $this->assertSame(
            [2027 => 0, 2026 => 12],
            $this->comparison()->realYears([2026, 2027], new \DateTimeImmutable('2027-01-15')),
        );
    }

    /** Un presupuesto del año que viene con su caja inicial. */
    private function budget(string $name, string $openingCash): Budget
    {
        return (new Budget())->setYear($this->nextYear)->setName($name)->setOpeningCash($openingCash);
    }

    /**
     * @param array<int, array<int, string>>                          $actual  importes reales por partida y mes
     * @param ?array<int, float>                                      $cash    saldo de las cuentas al cerrar cada mes
     * @param list<array{0: Budget, 1: array<int, array<int, string>>}> $budgets cifras de cada presupuesto
     */
    private function comparison(array $actual = [], ?array $cash = null, array $budgets = []): BudgetComparison
    {
        $entries = $this->createMock(AccountEntryRepository::class);
        $entries->method('totalsByCategoryAndMonth')->willReturn($actual);
        $entries->method('cashByMonthEnd')->willReturn($cash);
        $lines = $this->createMock(BudgetLineRepository::class);
        $lines->method('totalsByCategoryAndMonth')->willReturnCallback(static function (Budget $budget) use ($budgets): array {
            foreach ($budgets as [$candidate, $amounts]) {
                if ($candidate === $budget) {
                    return $amounts;
                }
            }

            return [];
        });
        $groups = $this->createMock(BudgetCategoryGroupRepository::class);
        $groups->method('findAllWithCategories')->willReturn([
            $this->group(10, 'INGRESOS', BudgetCategoryGroup::KIND_INCOME, [self::FEES => 'Cuotas', self::EGGS => 'Huevos']),
            $this->group(20, 'SUELDOS', BudgetCategoryGroup::KIND_EXPENSE, [self::WAGES => 'Nóminas']),
            $this->group(30, 'PRÉSTAMOS', BudgetCategoryGroup::KIND_FINANCING, [self::LOAN => 'Banco']),
        ]);

        return new BudgetComparison(new BudgetTracker($entries, $lines, $groups), $groups);
    }

    /** @param array<int, string> $categories nombre de cada partida, por id */
    private function group(int $id, string $name, int $kind, array $categories): BudgetCategoryGroup
    {
        $group = (new BudgetCategoryGroup())->setName($name)->setKind($kind);
        (new \ReflectionProperty(BudgetCategoryGroup::class, 'id'))->setValue($group, $id);
        foreach ($categories as $categoryId => $categoryName) {
            $category = (new BudgetCategory())->setName($categoryName);
            (new \ReflectionProperty(BudgetCategory::class, 'id'))->setValue($category, $categoryId);
            $group->getCategories()->add($category);
        }

        return $group;
    }
}
