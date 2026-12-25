<?php

namespace App\Repository;

use App\Entity\AccountEntry;
use App\Entity\BankStatementLine;
use App\Entity\BudgetCategoryGroup;
use App\Entity\FinancialAccount;
use App\Entity\IssuedInvoice;
use App\Entity\Provider;
use App\Entity\ReceivedInvoice;
use App\Entity\RemittanceReturn;
use App\Service\Accounting\CashCount\DayBalances;
use App\Service\Accounting\Duplicate\DuplicateEntryRule;
use App\Service\Accounting\LoanFlow;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Los apuntes del libro. Aquí viven las sumas de las que salen el saldo de cada
 * cuenta, el resumen del mes, el del año y el seguimiento del presupuesto: ninguna de
 * esas cifras se guarda en ningún sitio, todas se calculan sobre esta tabla.
 *
 * @extends ServiceEntityRepository<AccountEntry>
 */
class AccountEntryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AccountEntry::class);
    }

    /**
     * Saldo de una cuenta a una fecha: su saldo de apertura más todos los apuntes
     * desde esa apertura. Sin fecha, el saldo de hoy.
     */
    public function balanceFor(FinancialAccount $account, ?\DateTimeInterface $upTo = null): string
    {
        $qb = $this->createQueryBuilder('e')
            ->select('COALESCE(SUM(e.amount), 0) AS total')
            ->andWhere('e.account = :account')->setParameter('account', $account)
            ->andWhere('e.date >= :opening')->setParameter('opening', $account->getOpeningDate());

        if ($upTo !== null) {
            $qb->andWhere('e.date <= :upTo')->setParameter('upTo', $upTo);
        }

        $moved = (string) $qb->getQuery()->getSingleScalarResult();

        return $this->money((float) $account->getOpeningBalance() + (float) $moved);
    }

    /**
     * El saldo de una cuenta al empezar y al cerrar un día, en una consulta: lo que se
     * compara con un arqueo, porque los apuntes no llevan hora. Siempre desde la
     * apertura de la cuenta, como {@see balanceFor}.
     *
     * @param FinancialAccount   $account La cuenta.
     * @param \DateTimeInterface $day     El día.
     */
    public function dayBalances(FinancialAccount $account, \DateTimeInterface $day): DayBalances
    {
        $row = $this->createQueryBuilder('e')
            ->select(
                'COALESCE(SUM(CASE WHEN e.date < :day THEN e.amount ELSE 0 END), 0) AS earlier',
                'COALESCE(SUM(e.amount), 0) AS upToDay',
            )
            ->andWhere('e.account = :account')->setParameter('account', $account)
            ->andWhere('e.date >= :opening')->setParameter('opening', $account->getOpeningDate())
            ->andWhere('e.date <= :day')->setParameter('day', $day->format('Y-m-d'))
            ->getQuery()
            ->getSingleResult();
        $opening = IssuedInvoice::toCents($account->getOpeningBalance());

        return new DayBalances(
            $opening + IssuedInvoice::toCents((string) $row['earlier']),
            $opening + IssuedInvoice::toCents((string) $row['upToDay']),
        );
    }

    /**
     * Saldo de la cuenta tras cada apunte de la lista, como la columna «saldo» del
     * extracto del banco: `[id del apunte => saldo]`. Los apuntes tienen que ser todos
     * de esa cuenta y venir en el orden del libro ({@see listingQueryBuilder}), y sin
     * huecos: con un filtro de partida o de texto el saldo de una fila no se deduce
     * de la anterior.
     *
     * Una sola consulta, para el primer apunte; el resto se arrastra fila a fila. Un
     * apunte anterior a la apertura no entra en el saldo y se queda sin cifra.
     *
     * @param AccountEntry[] $entries
     * @param bool $ascending El sentido en que vienen.
     *
     * @return array<int, string>
     */
    public function runningBalances(FinancialAccount $account, array $entries, bool $ascending): array
    {
        $counted = array_values(array_filter($entries, static fn (AccountEntry $e): bool => $account->isOpenOn($e->getDate())));
        if ($counted === []) {
            return [];
        }

        $balances = [];
        $cents = IssuedInvoice::toCents($this->balanceAfter($account, $counted[0]));
        foreach ($counted as $i => $entry) {
            if ($i > 0) {
                $cents += $ascending
                    ? IssuedInvoice::toCents($entry->getAmount())
                    : -IssuedInvoice::toCents($counted[$i - 1]->getAmount());
            }
            $balances[(int) $entry->getId()] = IssuedInvoice::fromCents($cents);
        }

        return $balances;
    }

    /** Saldo de la cuenta justo después de un apunte: lo de días anteriores y lo anotado antes ese mismo día. */
    private function balanceAfter(FinancialAccount $account, AccountEntry $entry): string
    {
        $moved = (string) $this->createQueryBuilder('e')
            ->select('COALESCE(SUM(e.amount), 0)')
            ->andWhere('e.account = :account')->setParameter('account', $account)
            ->andWhere('e.date >= :opening')->setParameter('opening', $account->getOpeningDate())
            ->andWhere('e.date < :date OR (e.date = :date AND e.id <= :id)')
            ->setParameter('date', $entry->getDate())
            ->setParameter('id', $entry->getId())
            ->getQuery()
            ->getSingleScalarResult();

        return IssuedInvoice::fromCents(IssuedInvoice::toCents($account->getOpeningBalance()) + IssuedInvoice::toCents($moved));
    }

    /**
     * Cuántos apuntes tiene cada cuenta: `[accountId => nº]`. Sirve para saber si una
     * cuenta ya está en uso, y por tanto si su saldo de apertura todavía se puede
     * corregir o hay que dejarlo quieto.
     *
     * @return array<int, int>
     */
    public function countByAccount(): array
    {
        $rows = $this->createQueryBuilder('e')
            ->select('IDENTITY(e.account) AS accountId', 'COUNT(e.id) AS total')
            ->groupBy('e.account')
            ->getQuery()
            ->getScalarResult();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['accountId']] = (int) $row['total'];
        }

        return $out;
    }

    /**
     * Fecha del último apunte de cada cuenta: `[accountId => fecha]`. Las cuentas sin
     * apuntes no salen. Es «hasta dónde está el libro al día» de cada cuenta, en una
     * sola consulta para todas.
     *
     * @return array<int, \DateTimeImmutable>
     */
    public function lastDateByAccount(): array
    {
        $rows = $this->createQueryBuilder('e')
            ->select('IDENTITY(e.account) AS accountId', 'MAX(e.date) AS lastDate')
            ->groupBy('e.account')
            ->getQuery()
            ->getScalarResult();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['accountId']] = new \DateTimeImmutable($row['lastDate']);
        }

        return $out;
    }

    /**
     * Años con algún apunte, del más reciente al más antiguo.
     *
     * @return int[]
     */
    public function findYears(): array
    {
        return array_map('intval', $this->createQueryBuilder('e')
            ->select('DISTINCT YEAR(e.date) AS y')
            ->orderBy('y', 'DESC')
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * Hasta dónde está al día el libro de los bancos: el último apunte de la cuenta
     * bancaria abierta que va más atrasada. Las cajas de efectivo no cuentan (se
     * apuntan a su ritmo) ni las cuentas sin ningún apunte (no se usan). Null si
     * ningún banco tiene apuntes.
     */
    public function bankBookUpTo(): ?\DateTimeImmutable
    {
        $rows = $this->createQueryBuilder('e')
            ->select('MAX(e.date) AS lastDate')
            ->join('e.account', 'a')
            ->andWhere('a.kind = :bank')
            ->andWhere('a.active = true')
            ->setParameter('bank', FinancialAccount::KIND_BANK)
            ->groupBy('a.id')
            ->getQuery()
            ->getSingleColumnResult();

        return $rows === [] ? null : new \DateTimeImmutable(min($rows));
    }

    /**
     * Cuántos apuntes hay en cada partida: `[categoryId => nº]`. Igual que el de
     * cuentas, dice qué partidas están en uso y cuáles se pueden retirar sin ruido.
     *
     * @return array<int, int>
     */
    public function countByCategory(): array
    {
        $rows = $this->createQueryBuilder('e')
            ->select('IDENTITY(e.category) AS categoryId', 'COUNT(e.id) AS total')
            ->groupBy('e.category')
            ->getQuery()
            ->getScalarResult();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['categoryId']] = (int) $row['total'];
        }

        return $out;
    }

    /**
     * Lo movido en cada partida y mes de un año: `[categoryId][month] => importe`.
     * Es la mitad «real» de la rejilla de seguimiento, y también el resumen anual.
     * Una consulta para los doce meses y todas las partidas.
     *
     * @return array<int, array<int, string>>
     */
    public function totalsByCategoryAndMonth(int $year): array
    {
        $rows = $this->createQueryBuilder('e')
            ->select('IDENTITY(e.category) AS categoryId', 'MONTH(e.date) AS m', 'SUM(e.amount) AS total')
            ->andWhere('e.date BETWEEN :from AND :to')
            ->setParameter('from', $year.'-01-01')
            ->setParameter('to', $year.'-12-31')
            ->groupBy('e.category', 'm')
            ->getQuery()
            ->getScalarResult();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['categoryId']][(int) $row['m']] = (string) $row['total'];
        }

        return $out;
    }

    /**
     * Lo que había en todas las cuentas juntas al cerrar cada mes de un año, y al
     * empezarlo (índice 0): `[0..12] => saldo`. Es el dinero de verdad, con todo lo
     * que mueve el banco: también los apuntes aún sin partida, y sin que los traspasos
     * cuenten (una mitad sale de una cuenta y la otra entra en otra).
     *
     * Es la suma de {@see balancesByMonthEnd}: el total y el saldo de cada cuenta no
     * pueden contar distinto. Null si ninguna cuenta estaba abierta en el año: entonces
     * no hay saldo real del que partir.
     *
     * @return array<int, float>|null
     */
    public function cashByMonthEnd(int $year): ?array
    {
        $rows = $this->balancesByMonthEnd($year);
        if ($rows === []) {
            return null;
        }

        return array_map(
            static fn (int $m): float => round(array_sum(array_map(static fn (array $row): float => $row['balances'][$m] ?? 0.0, $rows)), 2),
            range(0, 12),
        );
    }

    /**
     * El saldo de cada cuenta al cerrar cada mes de un año, y al empezarlo (índice 0,
     * el saldo de partida que viene del año anterior), en el orden de las cuentas:
     * `[['account' => cuenta, 'balances' => [0..12 => saldo]]]`.
     *
     * Una cuenta suma desde su fecha de apertura, con su saldo de apertura, como en
     * {@see balanceFor}; antes no existe y sus meses van a null. Las que abren después
     * del año no salen.
     *
     * Dos consultas para todas las cuentas y meses, en vez de un saldo por cuenta y mes.
     *
     * @return list<array{account: FinancialAccount, balances: array<int, float|null>}>
     */
    public function balancesByMonthEnd(int $year): array
    {
        $accounts = $this->getEntityManager()->getRepository(FinancialAccount::class)->findBy([], ['sortOrder' => 'ASC', 'name' => 'ASC']);
        $yearStart = new \DateTimeImmutable($year.'-01-01');
        $yearEnd = new \DateTimeImmutable($year.'-12-31');
        $opened = array_values(array_filter($accounts, static fn (FinancialAccount $a) => $a->getOpeningDate() <= $yearEnd));
        if ($opened === []) {
            return [];
        }

        // Lo movido antes del año y dentro de él, mes a mes; siempre desde la apertura
        // de cada cuenta, como en balanceFor().
        $before = $this->createQueryBuilder('e')
            ->select('IDENTITY(e.account) AS accountId', 'SUM(e.amount) AS total')
            ->join('e.account', 'a')
            ->andWhere('e.date >= a.openingDate')
            ->andWhere('e.date < :from')->setParameter('from', $yearStart)
            ->groupBy('e.account')
            ->getQuery()
            ->getScalarResult();
        $within = $this->createQueryBuilder('e')
            ->select('IDENTITY(e.account) AS accountId', 'MONTH(e.date) AS m', 'SUM(e.amount) AS total')
            ->join('e.account', 'a')
            ->andWhere('e.date >= a.openingDate')
            ->andWhere('e.date BETWEEN :from AND :to')
            ->setParameter('from', $yearStart)
            ->setParameter('to', $yearEnd)
            ->groupBy('e.account', 'm')
            ->getQuery()
            ->getScalarResult();

        $beforeByAccount = array_column($before, 'total', 'accountId');
        $monthly = [];
        foreach ($within as $row) {
            $monthly[(int) $row['accountId']][(int) $row['m']] = (float) $row['total'];
        }

        return array_map(static function (FinancialAccount $account) use ($beforeByAccount, $monthly, $yearStart): array {
            $id = (int) $account->getId();
            $running = (float) $account->getOpeningBalance() + (float) ($beforeByAccount[$id] ?? 0);
            // Abierta el 1 de enero o antes, su saldo de apertura ya estaba al empezar el año.
            $openingMonth = $account->getOpeningDate() <= $yearStart ? 0 : (int) $account->getOpeningDate()->format('n');
            $balances = [];
            for ($m = 0; $m <= 12; ++$m) {
                $running += $monthly[$id][$m] ?? 0.0;
                $balances[$m] = $m >= $openingMonth ? round($running, 2) : null;
            }

            return ['account' => $account, 'balances' => $balances];
        }, $opened);
    }

    /**
     * Apuntes de un mes, con su cuenta y su partida ya cargadas y ordenados por fecha.
     * Es lo que pinta la pantalla del mes, agrupado después por grupo y partida.
     *
     * @return AccountEntry[]
     */
    public function findForMonth(int $year, int $month): array
    {
        $from = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));

        return $this->createQueryBuilder('e')
            ->innerJoin('e.account', 'a')->addSelect('a')
            ->innerJoin('e.category', 'c')->addSelect('c')
            ->innerJoin('c.group', 'g')->addSelect('g')
            ->andWhere('e.date BETWEEN :from AND :to')
            ->setParameter('from', $from)
            ->setParameter('to', $from->modify('last day of this month'))
            ->orderBy('g.sortOrder', 'ASC')
            ->addOrderBy('c.name', 'ASC')
            ->addOrderBy('e.date', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Consulta del libro con los filtros de la pantalla, lista para paginar. Devuelve
     * el constructor y no el resultado porque el paginador necesita la consulta sin
     * ejecutar para contar y trocear.
     *
     * Dentro de un mismo día manda el orden en que se anotaron (el id), en el mismo
     * sentido que la fecha: si no, al ordenar de antiguo a nuevo los movimientos de
     * cada día saldrían al revés y el saldo de cada fila no se podría seguir.
     *
     * @param array{account?: ?FinancialAccount, category?: ?int, group?: ?int, from?: ?\DateTimeInterface, to?: ?\DateTimeInterface, text?: ?string} $filters
     * @param bool $ascending De antiguo a nuevo; por defecto, lo último primero.
     */
    public function listingQueryBuilder(array $filters = [], bool $ascending = false): QueryBuilder
    {
        $direction = $ascending ? 'ASC' : 'DESC';
        $qb = $this->createQueryBuilder('e')
            ->innerJoin('e.account', 'a')->addSelect('a')
            ->innerJoin('e.category', 'c')->addSelect('c')
            ->innerJoin('c.group', 'g')->addSelect('g')
            ->orderBy('e.date', $direction)
            ->addOrderBy('e.id', $direction);

        if (!empty($filters['account'])) {
            $qb->andWhere('e.account = :account')->setParameter('account', $filters['account']);
        }
        if (!empty($filters['category'])) {
            $qb->andWhere('e.category = :category')->setParameter('category', $filters['category']);
        }
        if (!empty($filters['group'])) {
            $qb->andWhere('c.group = :group')->setParameter('group', $filters['group']);
        }
        if (!empty($filters['loans'])) {
            $qb->andWhere('g.kind = :financing')->setParameter('financing', BudgetCategoryGroup::KIND_FINANCING)
                ->andWhere($filters['loans'] === LoanFlow::Received ? 'e.amount > 0' : 'e.amount < 0');
        }
        if (!empty($filters['from'])) {
            $qb->andWhere('e.date >= :from')->setParameter('from', $filters['from']);
        }
        if (!empty($filters['to'])) {
            $qb->andWhere('e.date <= :to')->setParameter('to', $filters['to']);
        }
        if (!empty($filters['text'])) {
            $qb->andWhere('e.concept LIKE :text OR e.providerName LIKE :text OR e.invoiceNumber LIKE :text')
                ->setParameter('text', '%'.$filters['text'].'%');
        }
        if (!empty($filters['without_invoice'])) {
            self::missingInvoice($qb);
        }

        return $qb;
    }

    /**
     * Lo que suman todos los apuntes de {@see listingQueryBuilder}, no sólo los de la
     * página que se ve.
     *
     * @param array<string, mixed> $filters los mismos que el listado
     */
    public function listingTotal(array $filters): float
    {
        return (float) $this->listingQueryBuilder($filters)
            ->select('COALESCE(SUM(e.amount), 0)')
            ->resetDQLPart('orderBy')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Deja sólo los gastos que tendrían que llevar factura y no tienen ninguna recibida
     * ligada: partida de gasto o inversión que la pide ({@see \App\Entity\BudgetCategory::expectsInvoice()}).
     * Una sola definición para la pantalla de la gestoría y el filtro del libro.
     *
     * @param QueryBuilder $qb Consulta sobre apuntes `e` con su partida `c` y su grupo `g` ya unidos.
     */
    private static function missingInvoice(QueryBuilder $qb): QueryBuilder
    {
        return $qb->leftJoin(ReceivedInvoice::class, 'ri', 'WITH', 'ri.accountEntry = e')
            ->andWhere('ri.id IS NULL')
            ->andWhere('g.kind IN (:kinds)')->setParameter('kinds', BudgetCategoryGroup::INVOICED_KINDS)
            ->andWhere('c.requiresInvoice = true')
            ->andWhere('e.amount < 0');
    }

    /** Días antes de la fecha de una factura en que puede estar ya su pago en el libro. */
    public const PAYMENT_DAYS_BEFORE = 7;

    /**
     * Días después en que se busca el pago conjunto de varias facturas
     * ({@see findPaymentsAmong}): ahí se prueban combinaciones y conviene acotar. El
     * pago de una sola no tiene tope ({@see findPaymentCandidates}).
     */
    public const PAYMENT_DAYS_AFTER = 45;

    /**
     * Días después para el COBRO de una factura emitida: quien paga es otro y a su
     * ritmo; los clientes son sobre todo organismos públicos, que pagan tras aprobar
     * el gasto (IMIDRA tardó 28 días en la 10/2026).
     */
    public const COLLECTION_DAYS_AFTER = 90;

    /**
     * Apuntes que pueden ser el pago de una factura (recibida: un gasto; emitida: un
     * cobro, en positivo): el mismo importe exacto, en fechas cercanas, que aún no
     * explica ninguna otra factura, ni recibida ni emitida. El que más se
     * acerca en fecha, primero.
     *
     * Sin `$daysAfter`, sin tope hacia delante: hay proveedores que cobran meses
     * después (una factura de julio pagada en octubre), y si su pago no se ofrece, la
     * factura no tiene a qué engancharse. Lo que ya explica otra factura no sale, y el
     * más cercano va primero: uno lejano sólo aparece si no hay otro.
     *
     * Es lo que evita contar un gasto dos veces: el movimiento lo trae el banco (el
     * extracto ya está en el libro) y la factura sólo lo explica.
     *
     * Fuera los traspasos (no son pagos) y lo que cuelga de una cuenta o partida
     * retirada, que la revisión no podría ofrecer.
     *
     * @param string             $amount Importe con signo, como en el apunte (un gasto es negativo).
     * @param \DateTimeInterface $date   Fecha de la factura.
     * @param int                $limit     Cuántos como mucho.
     * @param int|null           $daysAfter Hasta cuántos días después de la factura buscar; null, sin tope.
     *
     * @return list<AccountEntry>
     */
    public function findPaymentCandidates(string $amount, \DateTimeInterface $date, int $limit = 3, ?int $daysAfter = null): array
    {
        $day = \DateTimeImmutable::createFromInterface($date);

        return $this->unexplainedPayments($day->modify(sprintf('-%d days', self::PAYMENT_DAYS_BEFORE)), $daysAfter === null ? null : $day->modify(sprintf('+%d days', $daysAfter)))
            ->addSelect('ABS(DATE_DIFF(e.date, :day)) AS HIDDEN distance')
            ->andWhere('e.amount = :amount')
            ->setParameter('amount', $amount)
            ->setParameter('day', $day->format('Y-m-d'))
            ->orderBy('distance', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Si el apunte puede ser el pago de una factura: lo mismo que pide
     * {@see findPaymentCandidates()} salvo importe y fechas, que mira quien llama.
     */
    public function canBePayment(AccountEntry $entry): bool
    {
        return $entry->getDate() !== null && (int) $this->unexplainedPayments($entry->getDate(), null)
            ->select('COUNT(e.id)')
            ->andWhere('e = :entry')->setParameter('entry', $entry)
            ->getQuery()
            ->getSingleScalarResult() === 1;
    }

    /**
     * Apuntes que pueden ser el pago de varias facturas a la vez: uno de esos importes,
     * entre dos fechas, y que aún no explica ninguna factura. Los más antiguos primero.
     *
     * @param list<string> $amounts Importes con signo, como en el apunte.
     *
     * @return list<AccountEntry>
     */
    public function findPaymentsAmong(array $amounts, \DateTimeInterface $from, \DateTimeInterface $to, int $limit = 3): array
    {
        if ($amounts === []) {
            return [];
        }

        return $this->unexplainedPayments($from, $to)
            ->andWhere('e.amount IN (:amounts)')
            ->setParameter('amounts', $amounts)
            ->orderBy('e.date', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Lo común a buscar el pago de una factura: desde una fecha (y hasta otra, si se da), sin ninguna factura
     * (recibida ni emitida) que ya lo explique, que no sea un traspaso, y en una
     * cuenta y una partida que se pueden elegir.
     */
    private function unexplainedPayments(\DateTimeInterface $from, ?\DateTimeInterface $to): QueryBuilder
    {
        $qb = $this->createQueryBuilder('e')
            ->innerJoin('e.account', 'a')->addSelect('a')
            ->innerJoin('e.category', 'c')->addSelect('c')
            ->innerJoin('c.group', 'g')
            ->leftJoin(ReceivedInvoice::class, 'ri', 'WITH', 'ri.accountEntry = e')
            ->leftJoin(IssuedInvoice::class, 'ii', 'WITH', 'ii.accountEntry = e')
            ->andWhere('e.date >= :from')
            ->andWhere('ri.id IS NULL')
            ->andWhere('ii.id IS NULL')
            ->andWhere('g.kind != :transfer')
            ->andWhere('a.active = true')
            ->andWhere('c.active = true')
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('transfer', BudgetCategoryGroup::KIND_TRANSFER);

        return $to === null ? $qb : $qb->andWhere('e.date <= :to')->setParameter('to', $to->format('Y-m-d'));
    }

    /**
     * Traspasos a los que les falta la otra mitad. Un traspaso sin pareja deja el
     * saldo de una cuenta mal sin que nada lo delate: en el libro de 2026 los
     * traspasos descuadran en 615 € por esto. La pantalla del libro los señala.
     *
     * @return AccountEntry[]
     */
    public function findUnpairedTransfers(): array
    {
        return $this->createQueryBuilder('e')
            ->innerJoin('e.category', 'c')->addSelect('c')
            ->innerJoin('c.group', 'g')->addSelect('g')
            ->andWhere('g.kind = :transfer')->setParameter('transfer', BudgetCategoryGroup::KIND_TRANSFER)
            ->andWhere('e.transferPeer IS NULL')
            ->orderBy('e.date', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Parejas de apuntes que parecen el mismo pago anotado dos veces, desde una fecha
     * ({@see DuplicateEntryRule}): misma cuenta de banco, mismo importe, a
     * {@see DuplicateEntryRule::DAYS} días como mucho, sin traspasos ni partes, no ligados
     * los dos a movimientos del banco, y que dicen lo mismo. Dos consultas en total.
     *
     * @return list<array{0: AccountEntry, 1: AccountEntry}> El anotado antes primero; las parejas, por fecha.
     */
    public function findLikelyDuplicates(\DateTimeImmutable $since): array
    {
        $pairs = $this->createQueryBuilder('e')
            ->select('e.id AS first, d.id AS second')
            ->innerJoin(AccountEntry::class, 'd', 'WITH', 'd.account = e.account AND d.amount = e.amount AND d.id > e.id')
            ->innerJoin('e.account', 'a')
            ->innerJoin('e.category', 'c')->innerJoin('c.group', 'g')
            ->innerJoin('d.category', 'dc')->innerJoin('dc.group', 'dg')
            ->andWhere('a.kind = :bank')->setParameter('bank', FinancialAccount::KIND_BANK)
            ->andWhere('g.kind <> :transfer AND dg.kind <> :transfer')->setParameter('transfer', BudgetCategoryGroup::KIND_TRANSFER)
            ->andWhere('e.splitFrom IS NULL AND d.splitFrom IS NULL')
            ->andWhere('e.date >= :since')->setParameter('since', $since->format('Y-m-d'))
            ->andWhere('ABS(DATE_DIFF(d.date, e.date)) <= :days')->setParameter('days', DuplicateEntryRule::DAYS)
            ->andWhere('NOT (EXISTS (SELECT l1.id FROM '.BankStatementLine::class.' l1 WHERE l1.entry = e)'
                .' AND EXISTS (SELECT l2.id FROM '.BankStatementLine::class.' l2 WHERE l2.entry = d))')
            ->orderBy('e.date', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->getQuery()
            ->getArrayResult();
        if ($pairs === []) {
            return [];
        }
        $ids = array_unique(array_merge(array_column($pairs, 'first'), array_column($pairs, 'second')));
        $byId = [];
        foreach ($this->findBy(['id' => $ids]) as $entry) {
            $byId[$entry->getId()] = $entry;
        }

        return array_values(array_filter(
            array_map(static fn (array $p): array => [$byId[$p['first']], $byId[$p['second']]], $pairs),
            static fn (array $p): bool => DuplicateEntryRule::isLikely($p[0], $p[1]),
        ));
    }

    /**
     * Traspasos sin pareja de otras cuentas a como mucho `$days` días de un apunte:
     * de donde sale la mitad que le falta. Quién casa de verdad lo dice
     * {@see \App\Service\Accounting\TransferRecorder::canPair}.
     *
     * @return list<AccountEntry>
     */
    public function findLooseTransfersNear(AccountEntry $entry, int $days): array
    {
        $date = \DateTimeImmutable::createFromInterface($entry->getDate());

        return $this->createQueryBuilder('e')
            ->innerJoin('e.account', 'a')->addSelect('a')
            ->innerJoin('e.category', 'c')->addSelect('c')
            ->innerJoin('c.group', 'g')->addSelect('g')
            ->andWhere('g.kind = :transfer')->setParameter('transfer', BudgetCategoryGroup::KIND_TRANSFER)
            ->andWhere('e.transferPeer IS NULL')
            ->andWhere('e.account != :account')->setParameter('account', $entry->getAccount())
            ->andWhere('e.date BETWEEN :from AND :to')
            ->setParameter('from', $date->modify(sprintf('-%d days', $days)))
            ->setParameter('to', $date->modify(sprintf('+%d days', $days)))
            ->orderBy('e.date', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Gastos de un periodo que tendrían que llevar factura y no tienen ninguna recibida
     * ligada: lo que la gestoría echará en falta. Sólo partidas de gasto o inversión
     * que la piden ({@see \App\Entity\BudgetCategory::expectsInvoice()}, que dice lo
     * mismo para un apunte suelto). Por fecha.
     *
     * @return list<AccountEntry>
     */
    public function findExpensesWithoutInvoice(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return self::missingInvoice($this->createQueryBuilder('e')
            ->innerJoin('e.account', 'a')->addSelect('a')
            ->innerJoin('e.category', 'c')->addSelect('c')
            ->innerJoin('c.group', 'g'))
            ->andWhere('e.date BETWEEN :from AND :to')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('e.date', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Los apuntes cuyo concepto empieza por un prefijo, entre dos fechas: los abonos y
     * las devoluciones de remesa de Fiare, que llevan la referencia del banco detrás.
     *
     * @return list<AccountEntry>
     */
    public function findByConceptPrefix(string $prefix, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return $this->createQueryBuilder('e')
            ->andWhere('e.concept LIKE :prefix')->setParameter('prefix', addcslashes($prefix, '%_') . '%')
            ->andWhere('e.date BETWEEN :from AND :to')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('e.date', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Los últimos apuntes cuyo concepto empieza por un prefijo, el más reciente
     * primero y con su cuenta: de los abonos de remesa sale en qué cuenta entran y qué
     * día del mes se suelen cargar.
     *
     * @return list<AccountEntry>
     */
    public function findLatestByConceptPrefix(string $prefix, int $limit): array
    {
        return $this->createQueryBuilder('e')
            ->innerJoin('e.account', 'a')->addSelect('a')
            ->andWhere('e.concept LIKE :prefix')->setParameter('prefix', addcslashes($prefix, '%_') . '%')
            ->orderBy('e.date', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Los apuntes con ese prefijo desde una fecha que aún no son la devolución de
     * ningún recibo: lo que el banco ha devuelto sin saber todavía de quién es.
     *
     * @return list<AccountEntry>
     */
    public function findUnlinkedReturnCharges(string $prefix, \DateTimeInterface $from): array
    {
        return $this->createQueryBuilder('e')
            ->leftJoin(RemittanceReturn::class, 'x', 'WITH', 'x.entry = e')
            ->andWhere('x.id IS NULL')
            ->andWhere('e.concept LIKE :prefix')->setParameter('prefix', addcslashes($prefix, '%_') . '%')
            ->andWhere('e.date >= :from')->setParameter('from', $from)
            ->orderBy('e.date', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Ingresos de un importe desde una fecha, que pueden ser el pago aparte de un
     * recibo devuelto: una transferencia o lo que se dejó en caja, que no pague ya otra
     * devolución. Los más antiguos primero, que el pago suele llegar poco después de la devolución.
     *
     * @param string $amount Importe positivo, «55.00».
     *
     * @return list<AccountEntry>
     */
    public function findIncomeOf(string $amount, \DateTimeInterface $from, int $limit = 10): array
    {
        return $this->createQueryBuilder('e')
            ->innerJoin('e.account', 'a')->addSelect('a')
            ->andWhere('e.amount = :amount')->setParameter('amount', $amount)
            ->andWhere('e.date >= :from')->setParameter('from', $from)
            ->andWhere('e.transferPeer IS NULL')
            ->leftJoin(RemittanceReturn::class, 'x', 'WITH', 'x.paidWith = e')
            ->andWhere('x.id IS NULL')
            ->orderBy('e.date', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Los saldos del libro de una cuenta alrededor de un extracto, en céntimos y en una
     * consulta: el de antes de empezar el primer día (apertura + apuntes anteriores) y
     * el de acabar el último (apertura + apuntes hasta ese día incluido). Es lo que se
     * compara con los saldos inicial y final que da el banco.
     *
     * @return array{before: int, through: int}
     */
    public function balancesAroundCents(FinancialAccount $account, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $row = $this->createQueryBuilder('e')
            ->select('COALESCE(SUM(CASE WHEN e.date < :from THEN e.amount ELSE 0 END), 0) AS beforeFrom')
            ->addSelect('COALESCE(SUM(e.amount), 0) AS throughTo')
            ->andWhere('e.account = :account')->setParameter('account', $account)
            ->andWhere('e.date >= :opening')->setParameter('opening', $account->getOpeningDate())
            ->andWhere('e.date <= :to')->setParameter('to', $to->format('Y-m-d'))
            ->setParameter('from', $from->format('Y-m-d'))
            ->getQuery()
            ->getSingleResult();
        $opening = IssuedInvoice::toCents($account->getOpeningBalance());

        return [
            'before' => $opening + IssuedInvoice::toCents((string) $row['beforeFrom']),
            'through' => $opening + IssuedInvoice::toCents((string) $row['throughTo']),
        ];
    }

    /**
     * Los apuntes con la ficha de un proveedor que no son el pago de ninguna factura
     * recibida, los más recientes primero: lo que se le paga sin papel.
     *
     * @return list<AccountEntry>
     */
    public function findWithoutInvoiceByProvider(Provider $provider): array
    {
        return $this->createQueryBuilder('e')
            ->leftJoin('e.category', 'c')->addSelect('c')
            ->leftJoin(ReceivedInvoice::class, 'i', 'WITH', 'i.accountEntry = e')
            ->andWhere('e.provider = :provider')->setParameter('provider', $provider)
            ->andWhere('i.id IS NULL')
            ->orderBy('e.date', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Los apuntes de una cuenta entre dos fechas que se partieron (alguno sale de
     * ellos), los más recientes primero: de donde se saca cómo se partió la última vez
     * un cargo que se repite.
     *
     * @return list<AccountEntry>
     */
    public function findSplitBetween(FinancialAccount $account, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return $this->createQueryBuilder('e')
            ->andWhere('e.account = :account')->setParameter('account', $account)
            ->andWhere('e.date >= :from AND e.date < :to')
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('to', $to->format('Y-m-d'))
            ->andWhere('EXISTS (SELECT p.id FROM '.AccountEntry::class.' p WHERE p.splitFrom = e)')
            ->orderBy('e.date', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Los apuntes con partida de unas cuentas desde una fecha, los más recientes
     * primero y con su partida: el historial del que sale la partida que se propone al
     * anotar un movimiento del banco.
     *
     * @param list<FinancialAccount> $accounts Las cuentas.
     *
     * @return list<AccountEntry>
     */
    public function findCategorizedSince(array $accounts, \DateTimeImmutable $since): array
    {
        if ($accounts === []) {
            return [];
        }

        return $this->createQueryBuilder('e')
            ->innerJoin('e.category', 'c')->addSelect('c')
            ->andWhere('e.account IN (:accounts)')->setParameter('accounts', $accounts)
            ->andWhere('e.date >= :since')->setParameter('since', $since->format('Y-m-d'))
            ->orderBy('e.date', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Las partes separadas de unos apuntes, con su partida, en el orden en que se
     * separaron. Una consulta para todos.
     *
     * @param list<AccountEntry> $entries Los apuntes partidos.
     *
     * @return list<AccountEntry>
     */
    public function findPartsOf(array $entries): array
    {
        if ($entries === []) {
            return [];
        }

        return $this->createQueryBuilder('p')
            ->innerJoin('p.category', 'c')->addSelect('c')
            ->andWhere('p.splitFrom IN (:entries)')->setParameter('entries', $entries)
            ->orderBy('p.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Los apuntes de unas cuentas entre dos fechas que no explican ningún movimiento
     * del banco, en una consulta: los candidatos a emparejar con un extracto y lo que
     * el extracto no trae. Desde la apertura de cada cuenta, por fecha.
     *
     * @param list<FinancialAccount> $accounts
     * @param list<string>|null      $amounts  Sólo estos importes con signo («-12.50»); null, todos.
     *
     * @return list<AccountEntry>
     */
    public function findWithoutBankLine(array $accounts, \DateTimeImmutable $from, \DateTimeImmutable $to, ?array $amounts = null): array
    {
        if ($accounts === [] || $amounts === []) {
            return [];
        }
        $qb = $this->withoutBankLine($accounts)
            ->andWhere('e.date BETWEEN :from AND :to')
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('to', $to->format('Y-m-d'));
        if ($amounts !== null) {
            // Uno partido no tiene ya el importe del banco: entra siempre y lo filtra
            // quien compara el movimiento entero.
            $qb->andWhere('e.amount IN (:amounts) OR EXISTS (SELECT s.id FROM '.AccountEntry::class.' s WHERE s.splitFrom = e)')
                ->setParameter('amounts', $amounts);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Los apuntes de una cuenta entre dos fechas que anotó la app sola desde el banco y
     * nadie ha corregido, con su partida, por fecha. Sin las partes: van con el suyo,
     * cargadas en la misma consulta con su partida.
     *
     * @return list<AccountEntry>
     */
    public function findAutoBookedIn(FinancialAccount $account, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->createQueryBuilder('e')
            ->innerJoin('e.category', 'c')->addSelect('c')
            ->leftJoin('e.parts', 'p')->addSelect('p')
            ->leftJoin('p.category', 'pc')->addSelect('pc')
            ->andWhere('e.account = :account')->setParameter('account', $account)
            ->andWhere('e.autoBooked = true')
            ->andWhere('e.splitFrom IS NULL')
            ->andWhere('e.date BETWEEN :from AND :to')
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('to', $to->format('Y-m-d'))
            ->orderBy('e.date', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->addOrderBy('p.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Los apuntes de unas cuentas en unos días concretos que no explican ningún
     * movimiento del banco, de cualquier importe, en una consulta: los que pueden
     * juntarse en un solo cargo del banco de ese día ({@see BankLineMatcher}).
     *
     * @param list<FinancialAccount>   $accounts
     * @param list<\DateTimeImmutable> $days
     *
     * @return list<AccountEntry>
     */
    public function findWithoutBankLineOn(array $accounts, array $days): array
    {
        if ($accounts === [] || $days === []) {
            return [];
        }

        return $this->withoutBankLine($accounts)
            ->andWhere('e.date IN (:days)')
            ->setParameter('days', array_values(array_unique(array_map(static fn (\DateTimeImmutable $d): string => $d->format('Y-m-d'), $days))))
            ->getQuery()
            ->getResult();
    }

    /**
     * Apuntes de unas cuentas, desde su apertura, que no explican ningún movimiento del
     * banco, por fecha. Trae las partes en la misma consulta: con ellas se sabe el
     * movimiento entero de un apunte partido. Una parte no sale: su movimiento es el
     * del original.
     *
     * @param list<FinancialAccount> $accounts
     */
    private function withoutBankLine(array $accounts): QueryBuilder
    {
        return $this->createQueryBuilder('e')
            ->innerJoin('e.account', 'a')
            ->leftJoin('e.parts', 'p')->addSelect('p')
            ->leftJoin(BankStatementLine::class, 'l', 'WITH', 'l.entry = e')
            ->andWhere('l.id IS NULL')
            ->andWhere('e.splitFrom IS NULL')
            ->andWhere('e.account IN (:accounts)')->setParameter('accounts', $accounts)
            ->andWhere('e.date >= a.openingDate')
            ->orderBy('e.date', 'ASC')
            ->addOrderBy('e.id', 'ASC');
    }

    /** Redondea a dos decimales con punto, como los espera una columna DECIMAL. */
    private function money(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
