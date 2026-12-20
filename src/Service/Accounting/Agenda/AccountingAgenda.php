<?php

namespace App\Service\Accounting\Agenda;

use App\Entity\AccountantDelivery;
use App\Entity\CashCount;
use App\Entity\FinancialAccount;
use App\Entity\IssuedInvoice;
use App\Entity\OfficialNotice;
use App\Entity\PendingTransfer;
use App\Entity\Remittance;
use App\Entity\RemittanceReturn;
use App\Entity\ReturnStatus;
use App\Repository\AccountEntryRepository;
use App\Repository\BankStatementLineRepository;
use App\Repository\BankStatementRepository;
use App\Repository\CashCountRepository;
use App\Repository\FinancialAccountRepository;
use App\Repository\IssuedInvoiceRepository;
use App\Repository\OfficialNoticeRepository;
use App\Repository\PendingTransferRepository;
use App\Repository\ReceivedInvoiceRepository;
use App\Repository\RemittanceRepository;
use App\Repository\RemittanceReturnRepository;
use App\Service\Accounting\CashCount\CashCountDue;
use App\Service\Accounting\CashCount\DayBalances;
use App\Service\Accounting\Duplicate\DuplicateEntryRule;
use App\Service\Accounting\Closing\ClosedPeriods;
use App\Service\Accounting\Invoice\AccountantPackage;
use App\Service\Accounting\Invoice\InvoiceFileStore;
use App\Service\Accounting\Invoice\InvoiceQuarter;
use App\Service\Accounting\IssuedInvoice\IssuedInvoiceBook;
use App\Service\Accounting\MonthNames;
use App\Service\Accounting\Norma43\BankLineMatcher;
use App\Service\Accounting\OfficialNotice\OfficialNoticeAlert;
use App\Service\Accounting\Remittance\MembershipFeeSemester;
use App\Service\Accounting\Remittance\RemittanceChargeWatch;
use App\Service\Accounting\Remittance\RemittanceCredits;
use App\Service\ConsumerGroup\ConsumerGroupTransfers;

/**
 * Lo que queda por hacer en la contabilidad, para la portada: las notificaciones
 * oficiales sin revisar, el libro de los bancos sin meter, los movimientos de los
 * extractos sin anotar, la entrega del trimestre a la gestoría (o volver a mandarlo, si se
 * reabrió), la bandeja de facturas, lo
 * emitido sin cobrar, la remesa del mes, las remesas que no han entrado en el
 * banco, los recibos devueltos, los traspasos a medias y los que se han contado por
 * el bot, y las cajas cuyo último arqueo no cuadra con el libro. Si no devuelve nada,
 * todo está al día.
 *
 * El módulo existe para que el libro esté al día y el paquete de la gestoría llegue
 * completo; esta lista es exactamente eso, ordenado por lo que aprieta. Cada tarea
 * lleva adónde se resuelve; las que se deciden con un «sí» o un «no» (una notificación
 * ya mirada, un traspaso del bot, un movimiento del banco con un solo apunte posible)
 * llevan además sus botones ({@see AgendaAction}), que usan las rutas de siempre.
 */
class AccountingAgenda
{

    /** Días sin apuntes a partir de los que el libro de una cuenta de banco se da por atrasado. */
    public const STALE_BOOK_DAYS = 30;

    /**
     * Movimientos del banco que se proponen ligar como mucho. Tras subir un extracto
     * pueden ser muchos y la portada es para lo que hay que hacer, no un listado: el
     * resto sigue en la ficha del extracto.
     */
    public const MAX_BANK_PROPOSALS = 10;

    /** Desde qué día del mes se avisa de que falta el arqueo del mes anterior. */
    public const CASH_COUNT_DUE_DAY = 5;

    public function __construct(
        private readonly ReceivedInvoiceRepository $receivedInvoices,
        private readonly IssuedInvoiceRepository $issuedInvoices,
        private readonly RemittanceRepository $remittances,
        private readonly AccountEntryRepository $entries,
        private readonly FinancialAccountRepository $accounts,
        private readonly AccountantPackage $package,
        private readonly InvoiceFileStore $files,
        private readonly IssuedInvoiceBook $issuedBook,
        private readonly ClosedPeriods $closed,
        private readonly RemittanceReturnRepository $returns,
        private readonly PendingTransferRepository $pendingTransfers,
        private readonly RemittanceChargeWatch $chargeWatch,
        private readonly CashCountRepository $cashCounts,
        private readonly OfficialNoticeRepository $officialNotices,
        private readonly BankStatementLineRepository $bankLines,
        private readonly BankLineMatcher $matcher,
        private readonly RemittanceCredits $credits,
        private readonly BankStatementRepository $statements,
        private readonly ConsumerGroupTransfers $consumerGroupTransfers,
        private readonly MembershipFeeSemester $membershipSemester,
    ) {
    }

    /**
     * Las tareas pendientes a una fecha, las que aprietan primero y, a igual urgencia,
     * en el orden del ritmo de trabajo: notificaciones oficiales, libro, tarjetas,
     * gestoría, facturas, cobros, remesa, traspasos, arqueos.
     *
     * @param \DateTimeImmutable $today Hoy.
     *
     * @return list<AgendaItem>
     */
    public function items(\DateTimeImmutable $today): array
    {
        $items = array_values(array_filter([
            ...$this->unreviewedOfficialNotices(),
            $this->staleBankBooks($today),
            $this->unlinkedBankLines(),
            ...$this->bankLineProposals(),
            ...$this->unexplainedCardPayments(),
            ...$this->accountantDeliveries($today),
            $this->openReceivedInvoices(),
            ...$this->uncollectedIssuedInvoices($today),
            $this->consumerGroupTransfers(),
            $this->monthlyRemittance($today),
            $this->membershipFee($today),
            ...$this->uncreditedRemittances(),
            ...$this->creditMismatches(),
            $this->unidentifiedReturns(),
            $this->openReturns(),
            ...$this->likelyDuplicates($today),
            $this->unpairedTransfers(),
            ...$this->botTransfers(),
            ...$this->cashCountMismatches(),
            $this->cashCountsDue($today),
        ]));

        // usort es estable: a igual urgencia se respeta el orden de arriba.
        usort($items, static fn (AgendaItem $a, AgendaItem $b): int => $a->urgency->value <=> $b->urgency->value);

        return $items;
    }

    /**
     * Las notificaciones oficiales que han avisado por correo y nadie ha mirado en la
     * sede. Una por aviso (llegan pocas) y siempre apremian: a los 10 días cuentan como
     * notificadas, se abran o no.
     *
     * Cada una es su propia tarea aunque dos sean del mismo organismo (si no, la segunda
     * no tendría recordatorio propio), y consta avisada desde que se guardó: el buzón
     * avisa al momento de guardarla ({@see \App\Service\Accounting\OfficialNotice\OfficialNoticeIntake}).
     *
     * @return list<AgendaItem>
     */
    private function unreviewedOfficialNotices(): array
    {
        return array_map(static fn (OfficialNotice $notice): AgendaItem => new AgendaItem(
            AgendaUrgency::Soon,
            sprintf('Notificación oficial sin revisar (%s)', $notice->getAgency()),
            [
                sprintf('El aviso llegó el %s. %s', $notice->getReceivedAt()->format('d/m/Y'), OfficialNoticeAlert::HOW_TO),
                OfficialNoticeAlert::DEEMED_NOTIFIED,
            ],
            'accounting_official_notices',
            [],
            null,
            [AgendaAction::post(
                'Ya la he mirado en la sede',
                'Queda como revisada, con tu nombre, y deja de avisar. El correo del aviso no basta: hay que haberla abierto en la sede.',
                'accounting_official_notice_reviewed',
                ['id' => $notice->getId()],
                'accounting_official_notice_reviewed_'.$notice->getId(),
            )],
            sprintf('notificación %d', $notice->getId()),
            $notice->getCreatedAt(),
        ), $this->officialNotices->findUnreviewed());
    }

    /**
     * Lo que hay que mandar a la gestoría: los trimestres reabiertos para corregirlos,
     * que hay que volver a mandar, y el último trimestre cerrado mientras no conste
     * entregado. Siempre aprieta: el plazo cae a los pocos días de acabar el trimestre
     * ({@see InvoiceQuarter::DELIVERY_DAY}). Entregado, ya no sale: es una tarea hecha.
     *
     * @return list<AgendaItem>
     */
    private function accountantDeliveries(\DateTimeImmutable $today): array
    {
        $items = array_map(fn (AccountantDelivery $d): AgendaItem => $this->deliveryItem(
            $d->getQuarter(),
            AgendaUrgency::Soon,
            sprintf('Volver a mandar el %s a la gestoría: se reabrió el %s', $d->getQuarter()->label(), $d->getReopenedAt()?->format('d/m/Y')),
        ), $this->closed->reopened());

        $quarter = InvoiceQuarter::lastClosed($today);
        if ($this->closed->latestOf($quarter) !== null) {
            return $items;
        }

        $deadline = $quarter->deliveryDeadline();
        $day = $today->setTime(0, 0);
        $deadlineText = sprintf('%d de %s', (int) $deadline->format('j'), mb_strtolower(MonthNames::LONG[(int) $deadline->format('n')]));

        // El plazo cae a los pocos días de acabar el trimestre: desde que sale, apremia.
        $items[] = $this->deliveryItem($quarter, AgendaUrgency::Soon, $day > $deadline
            ? sprintf('Mandar el %s a la gestoría: el plazo acabó el %s', $quarter->label(), $deadlineText)
            : sprintf('Mandar el %s a la gestoría: plazo hasta el %s', $quarter->label(), $deadlineText));

        return $items;
    }

    /**
     * La tarea de mandar un trimestre: cuántas facturas lleva el paquete, cuántas con
     * avisos, qué gastos no tienen factura y qué banco tiene el libro sin llegar al
     * cierre. Es lo que conviene arreglar antes de mandarlo.
     */
    private function deliveryItem(InvoiceQuarter $quarter, AgendaUrgency $urgency, string $title): AgendaItem
    {
        $received = $this->package->invoicesOf($quarter);
        $issued = $this->issuedBook->invoicesOf($quarter);
        $withWarnings = \count(array_filter(
            $received,
            fn ($i): bool => AccountantPackage::warnings($i, $this->files->pathTo($i->getFileName())) !== [],
        )) + \count(array_filter(
            $issued,
            fn ($i): bool => IssuedInvoiceBook::warnings($i, $this->issuedBook->pdfPath($i)) !== [],
        ));
        $withoutInvoice = \count($this->entries->findExpensesWithoutInvoice($quarter->from(), $quarter->to()));

        $details = [sprintf(
            '%d %s y %d %s.',
            \count($received),
            \count($received) === 1 ? 'factura recibida' : 'facturas recibidas',
            \count($issued),
            \count($issued) === 1 ? 'emitida' : 'emitidas',
        )];
        if ($withWarnings > 0) {
            $details[] = sprintf('%d con avisos que mirar antes de mandarlas.', $withWarnings);
        }
        if ($withoutInvoice > 0) {
            $details[] = $withoutInvoice === 1
                ? '1 gasto del trimestre sin factura.'
                : sprintf('%d gastos del trimestre sin factura.', $withoutInvoice);
        }
        foreach ($this->bankAccountsBehind($quarter->to()) as $line) {
            $details[] = $line;
        }

        return new AgendaItem(
            $urgency,
            $title,
            $details,
            'accounting_accountant_export',
            ['year' => $quarter->year, 'quarter' => $quarter->quarter],
        );
    }

    /**
     * Si el libro de una cuenta de banco, con su último apunte en esa fecha, está
     * atrasado a día de hoy. Lo usa también la portada para pintar en rojo la cuenta.
     * Compara fechas y no `diff()->days`, que es absoluto: un apunte con fecha futura
     * (una errata) no es un libro atrasado.
     *
     * @param \DateTimeImmutable $last  Fecha del último apunte de la cuenta.
     * @param \DateTimeImmutable $today Hoy.
     */
    public static function isStaleBook(\DateTimeImmutable $last, \DateTimeImmutable $today): bool
    {
        return $last < $today->modify(sprintf('-%d days', self::STALE_BOOK_DAYS));
    }

    /**
     * Las cuentas de banco cuyo libro no llega al cierre del trimestre: su libro de
     * caja saldría incompleto.
     *
     * @return list<string>
     */
    private function bankAccountsBehind(\DateTimeImmutable $quarterEnd): array
    {
        return array_values(array_map(
            static fn (array $row): string => sprintf('El libro de %s sólo llega al %s.', $row['account']->getName(), $row['last']->format('d/m/Y')),
            array_filter($this->bankBooks(), static fn (array $row): bool => $row['last'] < $quarterEnd),
        ));
    }

    /**
     * El libro de los bancos sin meter: las cuentas de banco que llevan más de
     * {@see STALE_BOOK_DAYS} días sin apuntes. Todo lo demás (el paquete de la gestoría,
     * los cobros, el cuadre con el banco) sale de ese libro, así que va la primera de las
     * tareas sin plazo. Con una sola cuenta lleva a sus movimientos; con varias, a todos.
     */
    private function staleBankBooks(\DateTimeImmutable $today): ?AgendaItem
    {
        $stale = array_values(array_filter(
            $this->bankBooks(),
            static fn (array $row): bool => self::isStaleBook($row['last'], $today),
        ));
        if ($stale === []) {
            return null;
        }

        if (\count($stale) === 1) {
            ['account' => $account, 'last' => $last] = $stale[0];

            return new AgendaItem(
                AgendaUrgency::Normal,
                sprintf('Meter los movimientos de %s: el libro lleva %d días sin apuntes', $account->getName(), $last->diff($today)->days),
                [sprintf('El último es del %s. Se anotan desde el extracto que se descarga de la banca online.', $last->format('d/m/Y'))],
                'accounting_ledger',
                ['account' => $account->getId()],
            );
        }

        return new AgendaItem(
            AgendaUrgency::Normal,
            sprintf('Meter los movimientos de %d bancos: llevan más de %d días sin apuntes', \count($stale), self::STALE_BOOK_DAYS),
            array_map(
                static fn (array $row): string => sprintf('%s: el último apunte es del %s, hace %d días.', $row['account']->getName(), $row['last']->format('d/m/Y'), $row['last']->diff($today)->days),
                $stale,
            ),
            'accounting_ledger',
        );
    }

    /**
     * Los movimientos de los extractos subidos que el libro aún no tiene: el banco dice
     * que el dinero se movió y no hay apunte que lo diga. Va junto al libro atrasado
     * porque es lo mismo visto desde el banco. Si están todos en un mismo extracto, la
     * tarea lleva directa a lo que le falta en su ficha; si están repartidos, al listado,
     * que dice cuántos tiene cada uno.
     */
    private function unlinkedBankLines(): ?AgendaItem
    {
        $count = $this->bankLines->countUnlinked();
        if ($count === 0) {
            return null;
        }
        $title = $count === 1 ? '1 movimiento del banco sin anotar' : sprintf('%d movimientos del banco sin anotar', $count);
        $pending = array_keys($this->statements->unlinkedCounts(activeAccountsOnly: true));

        return \count($pending) === 1
            ? new AgendaItem(
                AgendaUrgency::Normal,
                $title,
                ['En la ficha del extracto se anotan, o se ligan al apunte que ya los tenía.'],
                'accounting_bank_statement_show',
                ['id' => $pending[0]],
                'sin-apunte',
            )
            : new AgendaItem(
                AgendaUrgency::Normal,
                $title,
                ['Están en varios extractos: el listado dice cuántos le faltan a cada uno, y en su ficha se anotan o se ligan al apunte que ya los tenía.'],
                'accounting_bank_statements',
            );
    }

    /**
     * Los movimientos del banco con un único apunte posible que nadie más reclama
     * ({@see BankLineMatcher::proposalsFor}): se confirman con un botón. Los que se ligan
     * solos ya lo hicieron al subir el extracto; éstos son los que quedan a más días o
     * cuyo apunte se anotó después. Como mucho {@see MAX_BANK_PROPOSALS}, los más
     * recientes.
     *
     * @return list<AgendaItem>
     */
    private function bankLineProposals(): array
    {
        $proposals = \array_slice($this->matcher->proposalsFor($this->bankLines->findUnlinked()), 0, self::MAX_BANK_PROPOSALS);

        return array_map(static function (array $pair): AgendaItem {
            // Un movimiento y su único apunte posible.
            [$line, $entry] = $pair;

            return new AgendaItem(
                AgendaUrgency::Normal,
                sprintf(
                    '¿El movimiento de %s del %s (%s €) es el apunte «%s» del %s?',
                    $line->getAccount()->getName(),
                    $line->getOperationDate()->format('d/m/Y'),
                    number_format($line->getAmountCents() / 100, 2, ',', '.'),
                    $entry->getConcept(),
                    $entry->getDate()?->format('d/m/Y'),
                ),
                [
                    sprintf('En el banco pone «%s».', $line->getSuggestedConcept()),
                    'Mismo importe al céntimo y ningún otro movimiento puede ser ese apunte.',
                ],
                'accounting_bank_statements',
                [],
                null,
                [AgendaAction::post(
                    'Sí, es ése',
                    'Se ligan: el movimiento queda anotado por ese apunte. El apunte no cambia.',
                    'accounting_bank_line_link',
                    ['id' => $line->getId()],
                    'bank_line_link_'.$line->getId(),
                    ['entry' => (int) $entry->getId()],
                )],
            );
        }, $proposals);
    }

    /**
     * Las cuentas de banco activas con la fecha de su último apunte. Las cajas de
     * efectivo no se miran, porque pueden pasar meses sin moverse; tampoco una cuenta
     * sin ningún apunte, que es que no se usa.
     *
     * @return list<array{account: FinancialAccount, last: \DateTimeImmutable}>
     */
    private function bankBooks(): array
    {
        $lastDates = $this->entries->lastDateByAccount();
        $rows = [];
        foreach ($this->accounts->findActive() as $account) {
            /** @var FinancialAccount $account */
            $last = $lastDates[(int) $account->getId()] ?? null;
            if ($account->isBank() && $last !== null) {
                $rows[] = ['account' => $account, 'last' => $last];
            }
        }

        return $rows;
    }

    /**
     * Tarjetas en positivo: la liquidación está anotada y faltan las compras que paga.
     * En negativo es lo normal, lo comprado que el banco aún no ha liquidado. Un saldo
     * por tarjeta: hay una o dos.
     *
     * @return list<AgendaItem>
     */
    private function unexplainedCardPayments(): array
    {
        $items = [];
        foreach ($this->accounts->findActive() as $account) {
            /** @var FinancialAccount $account */
            $balance = $account->isCard() ? (float) $this->entries->balanceFor($account) : 0.0;
            if ($balance > 0) {
                $items[] = new AgendaItem(
                    AgendaUrgency::Normal,
                    sprintf('Anotar las compras de %s: %s € pagados sin explicar', $account->getName(), number_format($balance, 2, ',', '.')),
                    ['La liquidación ya está anotada y faltan las compras que paga. Salen en los movimientos de la tarjeta o en la hoja de gastos.'],
                    'accounting_ledger',
                    ['account' => $account->getId()],
                );
            }
        }

        return $items;
    }

    /** Lo que espera en la bandeja de facturas recibidas. */
    private function openReceivedInvoices(): ?AgendaItem
    {
        $open = \count($this->receivedInvoices->findOpen());
        if ($open === 0) {
            return null;
        }

        return new AgendaItem(
            AgendaUrgency::Normal,
            $open === 1 ? 'Revisar 1 factura recibida' : sprintf('Revisar %d facturas recibidas', $open),
            ['Están en la bandeja: hay que confirmarlas para que entren en el libro y en el paquete de la gestoría.'],
            'accounting_invoices',
        );
    }

    /**
     * Lo emitido que no está ligado a ningún apunte. Una factura y sus rectificativas
     * cuentan juntas, por su neto: anulada del todo no queda nada que cobrar, y si se
     * cobró y luego se rectificó, lo que queda es una devolución.
     *
     * @return list<AgendaItem>
     */
    private function uncollectedIssuedInvoices(\DateTimeImmutable $today): array
    {
        $groups = [];
        foreach ($this->issuedInvoices->findUnpaid() as $invoice) {
            $head = $invoice->getRectifies() ?? $invoice;
            $groups[spl_object_id($head)][] = $invoice;
        }

        $items = [];
        foreach ($groups as $members) {
            $cents = array_sum(array_map(static fn (IssuedInvoice $i): int => (int) round((float) $i->getTotal() * 100), $members));
            if ($cents === 0) {
                continue;
            }
            $first = $members[0];
            $customer = $first->getCustomerName() ?? $first->getCustomer()?->getName() ?? 'sin cliente';
            $amount = number_format(abs($cents) / 100, 2, ',', '.');
            $issuedOn = $first->getIssueDate();

            $items[] = new AgendaItem(
                AgendaUrgency::Normal,
                $cents > 0
                    ? sprintf('Cobrar %s € de %s (%s)', $amount, $customer, $first->getNumberLabel())
                    : sprintf('Devolver %s € a %s (%s)', $amount, $customer, $first->getNumberLabel()),
                $issuedOn !== null
                    ? [sprintf('Emitida el %s, hace %d días. Cuando esté en el banco, se liga al apunte desde la factura.', $issuedOn->format('d/m/Y'), $issuedOn->diff($today)->days)]
                    : [],
                'accounting_issued_invoice_show',
                ['id' => $first->getId()],
            );
        }

        return $items;
    }

    /**
     * La remesa de cuotas del mes, si todavía no se ha enviado. Sólo cuando ya se
     * llevan las remesas aquí (hay alguna de cuotas): si no, avisar cada mes de algo
     * que se hace por otro lado sería ruido.
     */
    private function monthlyRemittance(\DateTimeImmutable $today): ?AgendaItem
    {
        if ($this->remittances->findLatestOfKind(Remittance::KIND_BASKET) === null) {
            return null;
        }

        $period = Remittance::firstOfMonth($today);
        $month = mb_strtolower(MonthNames::LONG[(int) $period->format('n')]);
        $remittance = $this->remittances->findOneBy(['kind' => Remittance::KIND_BASKET, 'period' => $period]);

        if ($remittance === null) {
            return new AgendaItem(
                AgendaUrgency::Normal,
                sprintf('Preparar la remesa de cuotas de %s', $month),
                ['Se prepara a partir de la del mes anterior o del cálculo de cuotas.'],
                'accounting_remittances',
            );
        }
        if ($remittance->getStatus() === Remittance::STATUS_SENT) {
            return null;
        }

        return new AgendaItem(
            AgendaUrgency::Normal,
            sprintf('Enviar la remesa de cuotas de %s', $month),
            ['Está preparada pero no se ha marcado como enviada al banco.'],
            'accounting_remittance_show',
            ['id' => $remittance->getId()],
        );
    }

    /**
     * La cuota de socix del semestre, desde el mes de aviso configurado, mientras no haya
     * una remesa de ese tipo en el semestre (de la app o importada). Se cobra dos veces al
     * año, aparte de las cestas, y no tiene por qué ser en el mes del aviso.
     */
    private function membershipFee(\DateTimeImmutable $today): ?AgendaItem
    {
        $semester = $this->membershipSemester->dueOn($today);
        if ($semester === null || $this->remittances->existsBetween(Remittance::KIND_MEMBERSHIP, $semester[0], $semester[1])) {
            return null;
        }

        return new AgendaItem(
            AgendaUrgency::Normal,
            sprintf('Pasar la cuota de socix del %s', MembershipFeeSemester::label($today)),
            ['Se cobra aparte de las cestas, dos veces al año. Si ya la has pasado por otro lado, importa su Excel (tipo «Cuota de socix») y este aviso se quita.'],
            'accounting_remittances',
        );
    }

    /**
     * Las remesas enviadas que no han entrado en el banco cuando el libro ya llega más
     * allá de su día de cargo ({@see RemittanceChargeWatch}). Aprieta: son las cuotas
     * de un mes sin cobrar. Se quita sola al anotar el abono, o al cambiar en la ficha
     * el día de cargo cuando se vuelve a subir.
     *
     * @return list<AgendaItem>
     */
    private function uncreditedRemittances(): array
    {
        return array_map(static fn (array $row): AgendaItem => new AgendaItem(
            AgendaUrgency::Soon,
            sprintf(
                'La remesa «%s» (%s €, cargo pedido el %s) no ha entrado en el banco y el extracto ya llega al %s',
                $row['remittance']->getLabel(),
                number_format((float) $row['remittance']->getTotal(), 2, ',', '.'),
                $row['remittance']->getChargeDate()?->format('d/m'),
                $row['bookUpTo']->format('d/m'),
            ),
            ['Entra en la banca, mira si está rechazada o pendiente y, si se rechazó entera, vuelve a subirla con fecha nueva y cámbiala en su ficha.'],
            'accounting_remittance_show',
            ['id' => $row['remittance']->getId()],
            // Cada extracto importado mueve «el extracto ya llega al…»: sin esto, cada
            // importación avisaría otra vez de la misma remesa. Un día de cargo nuevo
            // (se volvió a subir) sí es otra tarea.
            identity: sprintf('sin entrar, cargo del %s', $row['remittance']->getChargeDate()?->format('Y-m-d')),
        ), $this->chargeWatch->uncredited());
    }

    /**
     * Las remesas que entraron en el banco por menos (o más) de lo pedido. Lo que falta
     * son recibos que el banco rechazó antes de cobrarlos: no traen apunte de
     * devolución y, si no se marcan, esa gente queda como pagada sin haber pagado. Se
     * quita sola al darlos por devueltos sin apunte en la ficha de la remesa
     * ({@see RemittanceCredits}).
     *
     * @return list<AgendaItem>
     */
    private function creditMismatches(): array
    {
        return array_map(static function (array $row): AgendaItem {
            $missing = $row['missingCents'];
            $amount = number_format(abs($missing) / 100, 2, ',', '.');

            return new AgendaItem(
                AgendaUrgency::Normal,
                $missing > 0
                    ? sprintf('La remesa «%s» entró en el banco con %s € menos de lo pedido', $row['remittance']->getLabel(), $amount)
                    : sprintf('La remesa «%s» entró en el banco con %s € más de lo pedido', $row['remittance']->getLabel(), $amount),
                $missing > 0
                    ? ['Son recibos que el banco rechazó antes de cobrarlos (cuenta mal, mandato…): Fiare dice cuáles. Dalos por devueltos «sin apunte» en la ficha de la remesa, en «Devoluciones».']
                    : ['Mira en el banco los abonos de ese día: puede haber un cobro suelto que no es de la remesa.'],
                'accounting_remittance_show',
                ['id' => $row['remittance']->getId()],
                'devoluciones',
            );
        }, $this->credits->mismatches());
    }

    /**
     * Las devoluciones que trae el banco sin saber aún de quién son, de los lotes de
     * las remesas de aquí: las de antes, o las de un cobro suelto, no tienen recibo con
     * el que ligarse ({@see RemittanceCredits::unidentifiedReturns()}).
     */
    private function unidentifiedReturns(): ?AgendaItem
    {
        $count = \count($this->credits->unidentifiedReturns());
        if ($count === 0) {
            return null;
        }

        return new AgendaItem(
            AgendaUrgency::Normal,
            $count === 1 ? 'Saber de quién es 1 recibo devuelto por el banco' : sprintf('Saber de quién son %d recibos devueltos por el banco', $count),
            ['El nombre sale en el detalle del movimiento en la web de Fiare. Se elige en la ficha de su remesa, en «Devoluciones».'],
            'accounting_remittances',
        );
    }

    /** Los recibos devueltos con algo por hacer: decidir, o meterlos en una remesa. */
    private function openReturns(): ?AgendaItem
    {
        $open = $this->returns->findOpen();
        if ($open === []) {
            return null;
        }

        $byStatus = array_count_values(array_map(static fn (RemittanceReturn $r): string => $r->getStatus()->value, $open));
        $details = array_values(array_filter([
            isset($byStatus[ReturnStatus::Pending->value]) ? sprintf('%d sin decidir qué se hace: es deuda de esa persona.', $byStatus[ReturnStatus::Pending->value]) : null,
            isset($byStatus[ReturnStatus::ToRecharge->value]) ? sprintf('%d por volver a cobrar: se añaden desde el próximo borrador de remesa.', $byStatus[ReturnStatus::ToRecharge->value]) : null,
            isset($byStatus[ReturnStatus::Recharging->value]) ? sprintf('%d en un borrador de remesa que falta enviar.', $byStatus[ReturnStatus::Recharging->value]) : null,
        ]));

        return new AgendaItem(
            AgendaUrgency::Normal,
            \count($open) === 1 ? 'Resolver 1 recibo devuelto' : sprintf('Resolver %d recibos devueltos', \count($open)),
            $details,
            'accounting_returns',
        );
    }

    /**
     * Apuntes que parecen el mismo pago anotado dos veces ({@see DuplicateEntryRule}), del
     * último año: uno por pareja, a la ficha del anotado después, que es el que suele
     * sobrar. Como mucho {@see MAX_BANK_PROPOSALS}. Si los dos son pagos de verdad, se
     * deja de avisar al ligarlos a sus movimientos del banco.
     *
     * @return list<AgendaItem>
     */
    private function likelyDuplicates(\DateTimeImmutable $today): array
    {
        $pairs = \array_slice($this->entries->findLikelyDuplicates($today->modify('-1 year')), 0, self::MAX_BANK_PROPOSALS);

        return array_map(static fn (array $pair): AgendaItem => new AgendaItem(
            AgendaUrgency::Normal,
            sprintf(
                '¿Apunte repetido? %s %s € en %s, el %s y el %s',
                $pair[1]->getConcept(),
                number_format((float) $pair[1]->getAmount(), 2, ',', '.'),
                $pair[1]->getAccount()?->getName(),
                $pair[0]->getDate()?->format('d/m/Y'),
                $pair[1]->getDate()?->format('d/m/Y'),
            ),
            [
                'Mismo importe, misma cuenta y lo mismo en el concepto o el proveedor: puede ser un pago que entró por dos caminos (factura y extracto, o extracto y a mano).',
                'Si sobra uno, bórralo. Si son dos pagos de verdad, deja de avisar al ligar cada uno a su movimiento del banco.',
            ],
            'accounting_entry_show',
            ['id' => $pair[1]->getId()],
            identity: sprintf('duplicate:%d-%d', $pair[0]->getId(), $pair[1]->getId()),
        ), $pairs);
    }

    /**
     * Transferencias que pueden ser el pago de un pedido del grupo de consumo y el cruce
     * no supo asignar solas: falta elegir qué pedido paga cada una. Una tarea para todas,
     * con identidad propia: que entre otra no es una tarea nueva.
     */
    private function consumerGroupTransfers(): ?AgendaItem
    {
        $count = $this->consumerGroupTransfers->countPending();
        if ($count === 0) {
            return null;
        }

        return new AgendaItem(
            AgendaUrgency::Normal,
            $count === 1
                ? 'Elegir qué pedido del grupo de consumo paga 1 transferencia'
                : sprintf('Elegir qué pedido del grupo de consumo paga cada una de %d transferencias', $count),
            ['No traen el concepto y el importe o el nombre de quien paga no deja claro el pedido. Lo que elijas se aprende para la próxima vez.'],
            'accounting_cg_transfers',
            [],
            'por-elegir',
            identity: 'consumer-group-transfers',
        );
    }

    /** Traspasos a los que les falta la otra mitad: el saldo de una cuenta no cuadra. */
    private function unpairedTransfers(): ?AgendaItem
    {
        $count = \count($this->entries->findUnpairedTransfers());
        if ($count === 0) {
            return null;
        }

        return new AgendaItem(
            AgendaUrgency::Normal,
            $count === 1 ? 'Revisar 1 traspaso sin la otra mitad' : sprintf('Revisar %d traspasos sin la otra mitad', $count),
            ['O falta anotar el otro lado, o las dos mitades llevan importes distintos.'],
            'accounting_index',
            [],
            'traspasos',
        );
    }

    /**
     * Traspasos contados por el bot que esperan a que alguien los revise, uno por uno
     * (llegan pocos): revisarlo lleva al formulario ya relleno, porque lo entendido de
     * una nota de voz puede estar mal; descartarlo se hace desde aquí.
     *
     * @return list<AgendaItem>
     */
    private function botTransfers(): array
    {
        return array_map(static fn (PendingTransfer $t): AgendaItem => new AgendaItem(
            AgendaUrgency::Normal,
            sprintf(
                'Confirmar el traspaso de %s € de %s a %s que contó %s por el bot',
                $t->getAmount() !== null ? number_format((float) $t->getAmount(), 2, ',', '.') : '¿?',
                $t->getFrom()?->getName() ?? '¿?',
                $t->getTo()?->getName() ?? '¿?',
                $t->getSentBy()->getDisplayName(),
            ),
            [sprintf('Con fecha del %s. No entra en el libro hasta que alguien lo revisa.', $t->getDate()->format('d/m/Y'))],
            'accounting_transfer_pending',
            [],
            null,
            [
                AgendaAction::link(
                    'Revisar y anotar',
                    'Abre el traspaso ya relleno para corregirlo; se anota al guardarlo.',
                    'accounting_transfer_pending_confirm',
                    ['id' => $t->getId()],
                ),
                AgendaAction::post(
                    'Descartar',
                    'Se tira lo que contó el bot. El libro no se toca.',
                    'accounting_transfer_pending_discard',
                    ['id' => $t->getId()],
                    'accounting_transfer_pending_discard_'.$t->getId(),
                    [],
                    false,
                ),
            ],
        ), $this->pendingTransfers->findUnconfirmed());
    }

    /**
     * Las cajas cuyo último arqueo no cuadra con el libro. Se recalcula cada vez y no
     * se usa la diferencia guardada al llegar: si después se anota el ticket olvidado
     * con fecha de ese día o anterior, el aviso se va solo. Lleva a anotar el apunte
     * que falta, con la caja y la fecha puestas; nunca se apunta nada solo.
     *
     * Una consulta de saldo por caja con arqueo: hay dos o tres.
     *
     * @return list<AgendaItem>
     */
    private function cashCountMismatches(): array
    {
        $items = [];
        foreach ($this->cashCounts->findLatestOfActiveCashAccounts() as $count) {
            /** @var CashCount $count */
            $balances = $this->entries->dayBalances($count->getAccount(), $count->getCountDate());
            if ($balances->matches($count->getCountedCents())) {
                continue;
            }
            $difference = $count->getCountedCents() - $balances->closingCents;
            $day = $count->getCountDate()->format('d/m/Y');

            $items[] = new AgendaItem(
                AgendaUrgency::Normal,
                sprintf('El arqueo de %s del %s no cuadra: %s%s', $count->getAccount()->getName(), $day, $difference > 0 ? '+' : '', DayBalances::euros($difference)),
                [
                    sprintf(
                        'Se contaron %s y el libro dice %s al cerrar ese día: %s %s en la caja. Suele ser un ticket sin anotar o un traspaso sin registrar.',
                        DayBalances::euros($count->getCountedCents()),
                        DayBalances::euros($balances->closingCents),
                        $difference < 0 ? 'faltan' : 'sobran',
                        DayBalances::euros(abs($difference)),
                    ),
                    sprintf('Al anotar lo que falta con fecha del %s o anterior, este aviso desaparece solo. No se hace ningún apunte automático.', $day),
                ],
                'accounting_entry_new',
                ['account' => $count->getAccount()->getId(), 'date' => $count->getCountDate()->format('Y-m-d')],
                null,
                [AgendaAction::link(
                    'Anotar la diferencia como descuadre',
                    sprintf('Abre el alta con %s, fecha del %s y concepto de descuadre; eliges la partida y, al guardarlo, la caja cuadra. Sólo si ya has buscado lo que falta y no aparece.', DayBalances::euros($difference), $day),
                    'accounting_entry_new',
                    [
                        'account' => $count->getAccount()->getId(),
                        'date' => $count->getCountDate()->format('Y-m-d'),
                        'amount' => number_format($difference / 100, 2, '.', ''),
                        'concept' => sprintf('Descuadre del arqueo del %s', $day),
                    ],
                )],
            );
        }

        return $items;
    }

    /**
     * Las cajas sin arqueo este mes ({@see CashCountDue}). Se pide por el bot; si
     * nadie lo manda, aquí se ve. Sólo a partir del día 5: los primeros días es normal
     * que aún no esté.
     */
    private function cashCountsDue(\DateTimeImmutable $today): ?AgendaItem
    {
        if ((int) $today->format('j') < self::CASH_COUNT_DUE_DAY) {
            return null;
        }
        $cash = array_values(array_filter($this->accounts->findActive(), static fn (FinancialAccount $a): bool => $a->getKind() === FinancialAccount::KIND_CASH));
        $pending = CashCountDue::pending($cash, $this->cashCounts->findLatestOfActiveCashAccounts(), $today);
        if ($pending === []) {
            return null;
        }
        $names = implode(', ', array_map(static fn (FinancialAccount $a): string => $a->getName(), $pending));
        $month = mb_strtolower(MonthNames::LONG[(int) $today->modify('first day of last month')->format('n')]);

        return new AgendaItem(
            AgendaUrgency::Normal,
            sprintf('Falta el arqueo de %s: %s', $month, $names),
            ['Quien tiene el permiso de arqueo lo manda al bot de Telegram («caja huerta 450,50»); el bot se lo pide el día 1.'],
            'accounting_ledger',
            ['account' => $pending[0]->getId()],
        );
    }
}
