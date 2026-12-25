<?php

namespace App\Service\Accounting;

use App\Entity\Budget;
use App\Entity\BudgetCategoryGroup;
use App\Repository\BudgetCategoryGroupRepository;

/**
 * Varios presupuestos y lo real de uno o varios años, en columnas y con las mismas filas: de qué
 * caja se parte, qué entra, qué sale y con cuánto se acaba.
 *
 * Los ingresos van por partida y los gastos por grupo: de los ingresos interesa cuáles
 * cuenta cada presupuesto, y de los gastos cuánto se lleva cada bloque. Los
 * préstamos van dentro, como en {@see BudgetTracker::track}: lo recibido es una fila de
 * ingresos y sus cuotas una de gastos.
 */
class BudgetComparison
{
    private const SPENDING_KINDS = [BudgetCategoryGroup::KIND_EXPENSE, BudgetCategoryGroup::KIND_INVESTMENT];

    /** Clave de la fila de préstamos, que no es una partida ni un grupo: ningún id vale 0. */
    private const LOANS = 0;

    public function __construct(
        private readonly BudgetTracker $tracker,
        private readonly BudgetCategoryGroupRepository $groups,
    ) {
    }

    /**
     * Hasta qué mes se puede contar lo real de cada año, del más reciente al más antiguo:
     * 0 si aún no tiene ninguno completo, como el año recién empezado en enero.
     *
     * @param int[]               $years        años con apuntes
     * @param ?\DateTimeImmutable $bankBookUpTo hasta dónde llega el libro de los bancos
     *
     * @return array<int, int> último mes completo, por año
     */
    public function realYears(array $years, ?\DateTimeImmutable $bankBookUpTo): array
    {
        rsort($years);

        return array_combine($years, array_map(
            fn (int $year): int => $this->tracker->lastCompleteMonth($year, $bankBookUpTo),
            $years,
        ));
    }

    /**
     * La tabla: una columna por año real y otra por presupuesto, ordenadas por año y,
     * dentro de cada uno, lo real primero. Cada lista de importes sigue el orden de
     * `columns`.
     *
     * `inTheRed` son los tramos de meses seguidos que cierran con la caja en negativo.
     * No basta con el primero: un año puede empezar sin dinero y acabar con él.
     *
     * El `filter` de cada fila dice qué suma (`category`, `group` o `loans`), con los
     * nombres que entienden tanto Movimientos como el detalle de un presupuesto.
     *
     * @param array<int, int> $realYears hasta qué mes cuenta lo real de cada año, de 1 a 12
     * @param Budget[]        $budgets
     *
     * @return array{
     *     columns: list<array{year: int, budget: ?Budget, throughMonth: ?int}>,
     *     opening: list<float>,
     *     income: list<array{name: string, filter: array<string, int|string>, values: list<float>}>,
     *     incomeTotal: list<float>,
     *     expense: list<array{name: string, filter: array<string, int|string>, values: list<float>}>,
     *     expenseTotal: list<float>,
     *     difference: list<float>,
     *     closing: list<float>,
     *     inTheRed: list<list<array{from: int, to: int}>>
     * }
     */
    public function compare(array $realYears, array $budgets): array
    {
        $columns = [
            ...array_map($this->realColumn(...), array_keys($realYears), array_values($realYears)),
            ...array_map($this->budgetColumn(...), array_values($budgets)),
        ];
        usort($columns, static fn (array $a, array $b): int => [$a['head']['year'], $a['head']['budget'] !== null]
            <=> [$b['head']['year'], $b['head']['budget'] !== null]);

        $pick = static fn (string $key): array => array_column($columns, $key);

        return [
            'columns' => $pick('head'),
            'opening' => $pick('opening'),
            'income' => $this->rows($this->incomeNames(), 'category', LoanFlow::Received, $pick('income')),
            'incomeTotal' => $pick('incomeTotal'),
            'expense' => $this->rows($this->expenseNames(), 'group', LoanFlow::Repaid, $pick('expense')),
            'expenseTotal' => $pick('expenseTotal'),
            'difference' => $pick('difference'),
            'closing' => $pick('closing'),
            'inTheRed' => $pick('inTheRed'),
        ];
    }

    /**
     * Las partidas de un presupuesto que suman una fila de la tabla, mes a mes. Salen de
     * las mismas filas de {@see BudgetTracker::track}, así que su total es esa cifra.
     *
     * Sin nada previsto, la lista va vacía. Un préstamo se reparte por el signo de cada
     * mes, igual que en las cuentas gordas del año.
     *
     * @return list<array{name: string, months: array<int, float>, total: float}>
     */
    public function breakdown(Budget $budget, ?int $categoryId, ?int $groupId, ?LoanFlow $loans): array
    {
        $rows = [];
        foreach ($this->tracker->track((int) $budget->getYear(), $budget, 0)['groups'] as $group) {
            if (($groupId !== null && $group['id'] !== $groupId)
                || ($loans !== null && $group['kind'] !== BudgetCategoryGroup::KIND_FINANCING)) {
                continue;
            }
            foreach ($group['categories'] as $category) {
                $months = $loans === null
                    ? $category['budget']
                    : array_map(static fn (float $amount): float => $loans->matches($amount) ? $amount : 0.0, $category['budget']);
                if (($categoryId === null || $category['id'] === $categoryId) && array_filter($months) !== []) {
                    $rows[] = ['name' => $category['name'], 'months' => $months, 'total' => round(array_sum($months), 2)];
                }
            }
        }

        return $rows;
    }

    /**
     * Lo real de un año hasta su último mes completo: la caja con que «acaba» es la que
     * había en las cuentas al cerrar ese mes.
     *
     * @return array<string, mixed>
     */
    private function realColumn(int $year, int $throughMonth): array
    {
        return $this->column(
            ['year' => $year, 'budget' => null, 'throughMonth' => $throughMonth],
            $this->tracker->track($year, null, $throughMonth),
            $this->tracker->cashFlow($year, null, $throughMonth),
            'actualToDate',
            $throughMonth,
        );
    }

    /**
     * Un presupuesto entero, de enero a diciembre, sin mezclarlo con lo que ya haya
     * pasado: por eso todo él se cuenta como previsión.
     *
     * @return array<string, mixed>
     */
    private function budgetColumn(Budget $budget): array
    {
        $year = (int) $budget->getYear();

        return $this->column(
            ['year' => $year, 'budget' => $budget, 'throughMonth' => null],
            $this->tracker->track($year, $budget, 0),
            $this->tracker->cashFlow($year, $budget, 0),
            'budgetTotal',
            12,
        );
    }

    /**
     * Las cifras de una columna, sacadas de las filas de {@see BudgetTracker::track}.
     *
     * @param array{year: int, budget: ?Budget, throughMonth: ?int} $head
     * @param array<string, mixed>                                  $tracked
     * @param array<string, mixed>                                  $cash
     * @param string                                                $amount    qué importe de cada fila se lee
     * @param int                                                   $lastMonth último mes que cuenta en la caja
     *
     * @return array<string, mixed>
     */
    private function column(array $head, array $tracked, array $cash, string $amount, int $lastMonth): array
    {
        $income = array_filter($tracked['groups'], static fn (array $group): bool => $group['kind'] === BudgetCategoryGroup::KIND_INCOME);
        $expense = array_filter($tracked['groups'], static fn (array $group): bool => \in_array($group['kind'], self::SPENDING_KINDS, true));
        $months = \array_slice($cash['months'], 0, $lastMonth);
        $balance = $tracked['balance'];

        return [
            'head' => $head,
            'opening' => $cash['opening'],
            'income' => array_column(array_merge(...array_column($income, 'categories')), $amount, 'id')
                + [self::LOANS => $balance['loansIn'][$amount]],
            'incomeTotal' => $balance['income'][$amount],
            'expense' => array_column($expense, $amount, 'id') + [self::LOANS => $balance['loansOut'][$amount]],
            'expenseTotal' => $balance['expense'][$amount],
            'difference' => $balance['difference'][$amount],
            'closing' => $months[$lastMonth - 1]['cumulative'],
            'inTheRed' => $this->spellsInTheRed($months),
        ];
    }

    /**
     * Los meses que cierran en negativo, agrupados en tramos seguidos.
     *
     * @param list<array{month: int, net: float, cumulative: float, projected: bool}> $months
     *
     * @return list<array{from: int, to: int}>
     */
    private function spellsInTheRed(array $months): array
    {
        $spells = [];
        foreach ($months as ['month' => $month, 'cumulative' => $cash]) {
            if ($cash >= 0) {
                continue;
            }
            $last = array_key_last($spells);
            if ($last !== null && $spells[$last]['to'] === $month - 1) {
                $spells[$last]['to'] = $month;
            } else {
                $spells[] = ['from' => $month, 'to' => $month];
            }
        }

        return $spells;
    }

    /**
     * Las filas de un bloque, en el orden del catálogo, los préstamos al final y con un
     * importe por columna. La que está a cero en todas no se pinta.
     *
     * @param array<int, string>      $names   nombre de cada partida o grupo, por id
     * @param 'category'|'group'      $idKind  de qué son esos ids
     * @param LoanFlow                $loans   qué préstamos van en este bloque, en la última fila
     * @param list<array<int, float>> $amounts importes por id, una lista por columna
     *
     * @return list<array{name: string, filter: array<string, int|string>, values: list<float>}>
     */
    private function rows(array $names, string $idKind, LoanFlow $loans, array $amounts): array
    {
        $rows = [];
        foreach ($names + [self::LOANS => $loans->label()] as $id => $name) {
            $values = array_map(static fn (array $column): float => $column[$id] ?? 0.0, $amounts);
            if (array_filter($values) !== []) {
                $rows[] = [
                    'name' => $name,
                    'filter' => $id === self::LOANS ? ['loans' => $loans->value] : [$idKind => $id],
                    'values' => $values,
                ];
            }
        }

        return $rows;
    }

    /** @return array<int, string> las partidas de ingresos, por id y en orden */
    private function incomeNames(): array
    {
        $names = [];
        foreach ($this->groups->findAllWithCategories() as $group) {
            if ($group->getKind() !== BudgetCategoryGroup::KIND_INCOME) {
                continue;
            }
            foreach ($group->getCategories() as $category) {
                $names[(int) $category->getId()] = $category->getName();
            }
        }

        return $names;
    }

    /** @return array<int, string> los grupos de gasto e inversión, por id y en orden */
    private function expenseNames(): array
    {
        $names = [];
        foreach ($this->groups->findAllWithCategories() as $group) {
            if (\in_array($group->getKind(), self::SPENDING_KINDS, true)) {
                $names[(int) $group->getId()] = $group->getName();
            }
        }

        return $names;
    }
}
