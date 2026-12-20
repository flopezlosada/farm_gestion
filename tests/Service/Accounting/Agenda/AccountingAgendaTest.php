<?php

namespace App\Tests\Service\Accounting\Agenda;

use App\Entity\AccountantDelivery;
use App\Entity\AccountEntry;
use App\Entity\BankStatementLine;
use App\Entity\CashCount;
use App\Entity\Customer;
use App\Entity\FinancialAccount;
use App\Entity\IssuedInvoice;
use App\Entity\IssuedInvoiceLine;
use App\Entity\OfficialNotice;
use App\Entity\PendingTransfer;
use App\Entity\ReceivedInvoice;
use App\Entity\Remittance;
use App\Entity\RemittanceLine;
use App\Entity\RemittanceReturn;
use App\Entity\User;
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
use App\Service\Accounting\Agenda\AccountingAgenda;
use App\Service\Accounting\Agenda\AgendaAction;
use App\Service\Accounting\Agenda\AgendaItem;
use App\Service\Accounting\Agenda\AgendaUrgency;
use App\Service\Accounting\CashCount\DayBalances;
use App\Service\Accounting\Closing\ClosedPeriods;
use App\Service\Accounting\Invoice\AccountantPackage;
use App\Service\Accounting\Invoice\InvoiceFileStore;
use App\Service\Accounting\Invoice\InvoiceQuarter;
use App\Service\Accounting\IssuedInvoice\IssuedInvoiceBook;
use App\Service\Accounting\Norma43\BankLineMatcher;
use App\Service\Accounting\Norma43\Norma43Movement;
use App\Service\Accounting\Remittance\MembershipFeeSemester;
use App\Service\Accounting\Remittance\RemittanceChargeWatch;
use App\Service\Accounting\Remittance\RemittanceCredits;
use App\Service\ConsumerGroup\ConsumerGroupTransfers;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * La lista de «Por hacer» de la portada de contabilidad, sin base de datos: cada
 * repositorio devuelve lo que pondría la base en ese caso.
 */
class AccountingAgendaTest extends TestCase
{
    private int $nextId = 1;

    /** Nada pendiente (el trimestre, entregado): la lista sale vacía y la portada dice «Todo al día». */
    public function testSinNadaPendienteNoHayTareas(): void
    {
        $this->assertSame([], $this->agenda()->items(new \DateTimeImmutable('2026-11-15')));
    }

    /**
     * Del 1 al 5 del mes siguiente al trimestre toca la gestoría: apremia desde el
     * primer día, el último aún vale, y pasado el plazo sin entregar sigue apremiando.
     */
    public function testLaGestoriaHastaQueConsteEntregado(): void
    {
        $agenda = $this->agenda(deliveries: []);

        $early = $this->only($agenda->items(new \DateTimeImmutable('2026-10-01')));
        $this->assertSame('Mandar el 3T2026 a la gestoría: plazo hasta el 5 de octubre', $early->title);
        $this->assertSame(AgendaUrgency::Soon, $early->urgency);
        $this->assertSame(['year' => 2026, 'quarter' => 3], $early->routeParams);

        $this->assertSame('Mandar el 3T2026 a la gestoría: plazo hasta el 5 de octubre', $this->only($agenda->items(new \DateTimeImmutable('2026-10-05 18:00')))->title, 'el último día aún vale');

        $late = $this->only($agenda->items(new \DateTimeImmutable('2026-10-06')));
        $this->assertSame('Mandar el 3T2026 a la gestoría: el plazo acabó el 5 de octubre', $late->title);
        $this->assertSame(AgendaUrgency::Soon, $late->urgency);
    }

    /**
     * Los movimientos de los extractos que el libro no tiene, todos en un mismo extracto:
     * la tarea lleva directa a lo que le falta en su ficha, en singular y en plural.
     */
    public function testLosMovimientosDelBancoSinAnotarDeUnExtractoVanASuFicha(): void
    {
        $one = $this->only($this->agenda(unlinkedBankLines: 1, unlinkedByStatement: [14 => 1])->items(new \DateTimeImmutable('2026-11-15')));
        $this->assertSame('1 movimiento del banco sin anotar', $one->title);
        $this->assertSame('accounting_bank_statement_show', $one->route);
        $this->assertSame(['id' => 14], $one->routeParams);
        $this->assertSame('sin-apunte', $one->fragment);
        $this->assertSame(AgendaUrgency::Normal, $one->urgency);

        $many = $this->only($this->agenda(unlinkedBankLines: 12, unlinkedByStatement: [14 => 12])->items(new \DateTimeImmutable('2026-11-15')));
        $this->assertSame('12 movimientos del banco sin anotar', $many->title);
        $this->assertSame(['id' => 14], $many->routeParams);
    }

    /**
     * Repartidos entre varios extractos (uno de cada banco), la tarea lleva al listado,
     * que dice cuántos le faltan a cada uno.
     */
    public function testLosMovimientosDelBancoSinAnotarDeVariosExtractosVanAlListado(): void
    {
        $item = $this->only($this->agenda(unlinkedBankLines: 7, unlinkedByStatement: [14 => 5, 15 => 2])->items(new \DateTimeImmutable('2026-11-15')));
        $this->assertSame('7 movimientos del banco sin anotar', $item->title);
        $this->assertSame('accounting_bank_statements', $item->route);
        $this->assertSame([], $item->routeParams);
        $this->assertNull($item->fragment);
    }

    /** Entregado, el trimestre ya no es una tarea: ni dentro del plazo ni después. */
    public function testEntregadoNoSale(): void
    {
        $agenda = $this->agenda(deliveries: [$this->delivery(2026, 3)]);

        $this->assertSame([], $agenda->items(new \DateTimeImmutable('2026-10-05')));
        $this->assertSame([], $agenda->items(new \DateTimeImmutable('2026-11-15')));
    }

    /**
     * Reabierto hay que volver a mandarlo, y aprieta aunque el plazo haya pasado o sea
     * un trimestre anterior al que toca ahora.
     */
    public function testReabiertoHayQueVolverAMandarlo(): void
    {
        $agenda = $this->agenda(deliveries: [
            $this->delivery(2026, 2, reopenedOn: '2026-10-08'),
            $this->delivery(2026, 3),
        ]);

        $item = $this->only($agenda->items(new \DateTimeImmutable('2026-11-15')));

        $this->assertSame('Volver a mandar el 2T2026 a la gestoría: se reabrió el 08/10/2026', $item->title);
        $this->assertSame(AgendaUrgency::Soon, $item->urgency);
        $this->assertSame(['year' => 2026, 'quarter' => 2], $item->routeParams);
    }

    /**
     * Reabierto el trimestre que toca ahora, sale una vez, como reabierto, y no
     * además como «mandar dentro del plazo».
     */
    public function testElTrimestreQueTocaReabiertoSaleUnaVez(): void
    {
        $item = $this->only($this->agenda(deliveries: [$this->delivery(2026, 3, reopenedOn: '2026-10-12')])
            ->items(new \DateTimeImmutable('2026-10-14')));

        $this->assertSame('Volver a mandar el 3T2026 a la gestoría: se reabrió el 12/10/2026', $item->title);
    }

    /** Los gastos del trimestre que piden factura y no la tienen, en singular y en plural. */
    public function testLaGestoriaCuentaLosGastosSinFactura(): void
    {
        $one = $this->only($this->agenda(withoutInvoice: [new AccountEntry()], deliveries: [])->items(new \DateTimeImmutable('2026-10-05')));
        $this->assertContains('1 gasto del trimestre sin factura.', $one->details);

        $many = $this->only($this->agenda(withoutInvoice: [new AccountEntry(), new AccountEntry()], deliveries: [])->items(new \DateTimeImmutable('2026-10-05')));
        $this->assertContains('2 gastos del trimestre sin factura.', $many->details);

        $none = $this->only($this->agenda(deliveries: [])->items(new \DateTimeImmutable('2026-10-05')));
        $this->assertSame(['0 facturas recibidas y 0 emitidas.'], $none->details);
    }

    /** El cuarto trimestre, también el 5: el de enero del año siguiente. */
    public function testElCuartoTrimestreHastaElCincoDeEnero(): void
    {
        $item = $this->only($this->agenda()->items(new \DateTimeImmutable('2027-01-03')));

        $this->assertSame('Mandar el 4T2026 a la gestoría: plazo hasta el 5 de enero', $item->title);
    }

    /**
     * Lo que se manda, cuántas tienen avisos y qué banco tiene el libro sin llegar al
     * cierre. Una caja sin moverse o una cuenta sin ningún apunte no son atraso.
     */
    public function testLaGestoriaCuentaFacturasAvisosYLibrosAtrasados(): void
    {
        $fiare = $this->account('Fiare', FinancialAccount::KIND_BANK);
        $caixa = $this->account('La Caixa', FinancialAccount::KIND_BANK);
        $paypal = $this->account('PayPal', FinancialAccount::KIND_BANK);
        $caja = $this->account('Caja de la huerta', FinancialAccount::KIND_CASH);

        $items = $this->agenda(
            deliveries: [],
            received: [$this->received(), $this->received()],
            accounts: [$fiare, $caixa, $paypal, $caja],
            lastDates: [
                $fiare->getId() => new \DateTimeImmutable('2026-09-30'),
                $caixa->getId() => new \DateTimeImmutable('2026-08-13'),
                $caja->getId() => new \DateTimeImmutable('2026-06-25'),
            ],
        )->items(new \DateTimeImmutable('2026-10-05'));
        // La Caixa lleva además más de un mes sin meter: esa es otra tarea.
        $item = $this->only(array_values(array_filter($items, static fn (AgendaItem $i): bool => $i->route === 'accounting_accountant_export')));

        $this->assertSame([
            '2 facturas recibidas y 0 emitidas.',
            '2 con avisos que mirar antes de mandarlas.',
            'El libro de La Caixa sólo llega al 13/08/2026.',
        ], $item->details);
    }

    /**
     * Un banco con más de un mes sin apuntes: cuántos días lleva y adónde ir a meterlos.
     * A los 30 días justos todavía no es atraso.
     */
    public function testElLibroDeUnBancoSinMeter(): void
    {
        $fiare = $this->account('Fiare', FinancialAccount::KIND_BANK);
        $agenda = fn (string $last): AccountingAgenda => $this->agenda(
            accounts: [$fiare],
            lastDates: [$fiare->getId() => new \DateTimeImmutable($last)],
        );
        $today = new \DateTimeImmutable('2026-10-18');

        $item = $this->only($agenda('2026-08-31')->items($today));
        $this->assertSame('Meter los movimientos de Fiare: el libro lleva 48 días sin apuntes', $item->title);
        $this->assertSame(['El último es del 31/08/2026. Se anotan desde el extracto que se descarga de la banca online.'], $item->details);
        $this->assertSame('accounting_ledger', $item->route);
        $this->assertSame(['account' => $fiare->getId()], $item->routeParams);

        $this->assertSame([], $agenda('2026-09-18')->items($today), '30 días justos aún no es atraso');
        $this->assertCount(1, $agenda('2026-09-17')->items($today), '31 días sí');
    }

    /**
     * Ni una caja quieta, ni una cuenta sin ningún apunte, ni un apunte con fecha futura
     * (una errata) son un libro atrasado.
     */
    public function testElLibroSinMeterSoloMiraBancosConApuntesPasados(): void
    {
        $caja = $this->account('Caja de la huerta', FinancialAccount::KIND_CASH);
        $paypal = $this->account('PayPal', FinancialAccount::KIND_BANK);
        $caixa = $this->account('La Caixa', FinancialAccount::KIND_BANK);

        // Contada este mes, para que no salga el arqueo pendiente, que es otra tarea.
        $counted = new CashCount($caja, new \DateTimeImmutable('2026-10-01'), 0, 0, null, new \DateTimeImmutable('2026-10-01 20:00'), 'caja huerta 0', null);

        $this->assertSame([], $this->agenda(
            accounts: [$caja, $paypal, $caixa],
            lastDates: [
                $caja->getId() => new \DateTimeImmutable('2026-03-01'),
                $caixa->getId() => new \DateTimeImmutable('2027-03-01'),
            ],
            cashCounts: [$counted],
        )->items(new \DateTimeImmutable('2026-10-18')));
    }

    /**
     * Una tarjeta en positivo es una liquidación sin las compras que paga: hay que
     * anotarlas. En negativo, lo comprado sin liquidar, es lo normal; y un banco en
     * positivo, claro, tampoco es tarea. Una tarjeta sin apuntes recientes no es un
     * libro atrasado: las compras llegan de golpe con la liquidación.
     */
    public function testLaTarjetaPagadaSinSusCompras(): void
    {
        $card = $this->account('Tarjeta Fiare', FinancialAccount::KIND_CARD);
        $fiare = $this->account('Fiare', FinancialAccount::KIND_BANK);
        $agenda = fn (string $balance): AccountingAgenda => $this->agenda(
            accounts: [$fiare, $card],
            lastDates: [$card->getId() => new \DateTimeImmutable('2026-06-05')],
            balances: [$card->getId() => $balance, $fiare->getId() => '10838.85'],
        );
        $today = new \DateTimeImmutable('2026-10-18');

        $item = $this->only($agenda('246.90')->items($today));
        $this->assertSame('Anotar las compras de Tarjeta Fiare: 246,90 € pagados sin explicar', $item->title);
        $this->assertSame('accounting_ledger', $item->route);
        $this->assertSame(['account' => $card->getId()], $item->routeParams);

        $this->assertSame([], $agenda('-75.20')->items($today), 'en negativo es lo pendiente de liquidar');
        $this->assertSame([], $agenda('0.00')->items($today), 'liquidada y explicada');
    }

    /** Varios bancos atrasados: una sola tarea, con lo de cada uno, que lleva a todos los movimientos. */
    public function testElLibroDeVariosBancosSinMeter(): void
    {
        $fiare = $this->account('Fiare', FinancialAccount::KIND_BANK);
        $caixa = $this->account('La Caixa', FinancialAccount::KIND_BANK);

        $item = $this->only($this->agenda(
            accounts: [$fiare, $caixa],
            lastDates: [
                $fiare->getId() => new \DateTimeImmutable('2026-08-31'),
                $caixa->getId() => new \DateTimeImmutable('2026-08-13'),
            ],
        )->items(new \DateTimeImmutable('2026-10-18')));

        $this->assertSame('Meter los movimientos de 2 bancos: llevan más de 30 días sin apuntes', $item->title);
        $this->assertSame([
            'Fiare: el último apunte es del 31/08/2026, hace 48 días.',
            'La Caixa: el último apunte es del 13/08/2026, hace 66 días.',
        ], $item->details);
        $this->assertSame([], $item->routeParams);
    }

    /** Las facturas de la bandeja, en singular y en plural. */
    public function testLaBandejaDeRecibidas(): void
    {
        $item = $this->only($this->agenda(open: [$this->received()])->items(new \DateTimeImmutable('2026-11-15')));

        $this->assertSame('Revisar 1 factura recibida', $item->title);
        $this->assertSame('accounting_invoices', $item->route);
    }

    /** Una emitida sin cobrar, con su cliente, su número y los días que lleva. */
    public function testEmitidaSinCobrar(): void
    {
        $imidra = $this->issued('1000.00', '2026-10-12');

        $item = $this->only($this->agenda(unpaid: [$imidra])->items(new \DateTimeImmutable('2026-11-15')));

        $this->assertSame('Cobrar 1.210,00 € de IMIDRA (10/2026)', $item->title);
        $this->assertSame(['Emitida el 12/10/2026, hace 34 días. Cuando esté en el banco, se liga al apunte desde la factura.'], $item->details);
        $this->assertSame(['id' => $imidra->getId()], $item->routeParams);
    }

    /** Anulada del todo por su rectificativa y sin cobrar: no queda nada que pedir. */
    public function testEmitidaAnuladaPorSuRectificativaNoCuenta(): void
    {
        $original = $this->issued('100.00', '2026-10-01');
        $rect = $this->rectification($original);

        $this->assertSame([], $this->agenda(unpaid: [$original, $rect])->items(new \DateTimeImmutable('2026-11-15')));
    }

    /** Cobrada y luego rectificada: lo que queda es devolver, a quien se cobró. */
    public function testCobradaYRectificadaEsUnaDevolucion(): void
    {
        $original = $this->issued('100.00', '2026-10-01');
        $original->markPaid((new AccountEntry())->setAmount('121.00'));
        $rect = $this->rectification($original);

        $item = $this->only($this->agenda(unpaid: [$rect])->items(new \DateTimeImmutable('2026-11-15')));

        $this->assertSame('Devolver 121,00 € a IMIDRA (RECT-01/2026)', $item->title);
        $this->assertSame(['id' => $rect->getId()], $item->routeParams);
    }

    /**
     * La remesa del mes: sólo si ya se llevan remesas aquí; sin preparar, preparada
     * sin enviar, o enviada (y entonces nada).
     */
    public function testLaRemesaDelMes(): void
    {
        $today = new \DateTimeImmutable('2026-11-15');
        $september = Remittance::fromImport(Remittance::KIND_BASKET, new \DateTimeImmutable('2026-09-01'), 'Cuotas', 'x.xlsx', [], null);

        $this->assertSame([], $this->agenda()->items($today), 'nunca se ha hecho una remesa aquí');

        $item = $this->only($this->agenda(latestRemittance: $september)->items($today));
        $this->assertSame('Preparar la remesa de cuotas de noviembre', $item->title);

        $draft = new Remittance(Remittance::KIND_BASKET, $today, 'Cuotas', Remittance::SOURCE_APP, null);
        $this->setId($draft);
        $item = $this->only($this->agenda(latestRemittance: $draft, monthRemittance: $draft)->items($today));
        $this->assertSame('Enviar la remesa de cuotas de noviembre', $item->title);
        $this->assertSame(['id' => $draft->getId()], $item->routeParams);

        $sent = Remittance::fromImport(Remittance::KIND_BASKET, $today, 'Cuotas', 'x.xlsx', [], null);
        $this->assertSame([], $this->agenda(latestRemittance: $sent, monthRemittance: $sent)->items($today));
    }

    /** Lo que aprieta va primero; a igual urgencia, en el orden del trabajo. */
    public function testLoQueAprietaVaPrimero(): void
    {
        $fiare = $this->account('Fiare', FinancialAccount::KIND_BANK);
        $items = $this->agenda(
            deliveries: [],
            open: [$this->received()],
            unpaid: [$this->issued('50.00', '2026-10-01')],
            unpaired: [new AccountEntry()],
            accounts: [$fiare],
            lastDates: [$fiare->getId() => new \DateTimeImmutable('2026-08-31')],
        )->items(new \DateTimeImmutable('2026-10-16'));

        // La gestoría aprieta (última semana del plazo); el libro, primero de lo demás.
        $this->assertSame(
            ['Mandar el 3T2026', 'Meter los movimientos', 'Revisar 1 factura', 'Cobrar 60,50 €', 'Revisar 1 traspaso'],
            array_map(static fn (AgendaItem $i): string => implode(' ', \array_slice(explode(' ', $i->title), 0, 3)), $items),
        );
        $this->assertSame('traspasos', $items[4]->fragment);
    }

    /**
     * Los recibos devueltos: los del banco sin saber de quién son (sólo desde que se
     * llevan las remesas aquí) y los ya ligados con algo por hacer, contados por lo
     * que falta.
     */
    public function testLosRecibosDevueltosSalenPorLoQueFalta(): void
    {
        $august = Remittance::fromImport(Remittance::KIND_BASKET, new \DateTimeImmutable('2026-08-01'), 'Recibos AGOSTO 2026', 'agosto.xlsx', [
            $ana = (new RemittanceLine())->setDebtorName('ZZTEST ANA')->setAmount('55.00'),
            $luis = (new RemittanceLine())->setDebtorName('ZZTEST LUIS')->setAmount('36.00'),
        ], null);
        $pending = new RemittanceReturn($ana, null, null);
        $toRecharge = new RemittanceReturn($luis, null, null);
        $toRecharge->recharge(null);
        $bank = [(new AccountEntry())->setConcept('bel-liq.rem.devol20260016561')->setAmount('-55.00')];

        $items = $this->agenda(latestRemittance: $august, monthRemittance: $august, openReturns: [$pending, $toRecharge], unlinkedReturns: $bank)
            ->items(new \DateTimeImmutable('2026-08-20'));
        $titles = array_map(static fn (AgendaItem $i): string => $i->title, $items);
        $this->assertContains('Saber de quién es 1 recibo devuelto por el banco', $titles);
        $this->assertContains('Resolver 2 recibos devueltos', $titles);
        $resolve = array_values(array_filter($items, static fn (AgendaItem $i): bool => $i->route === 'accounting_returns'))[0];
        $this->assertSame([
            '1 sin decidir qué se hace: es deuda de esa persona.',
            '1 por volver a cobrar: se añaden desde el próximo borrador de remesa.',
        ], $resolve->details);
    }

    /**
     * Una remesa que entró en el banco por menos de lo pedido: recibos rechazados antes
     * de cobrarlos, que hay que marcar; lleva a las devoluciones de su ficha. Si entró
     * por más, se dice también, con otro consejo.
     */
    public function testLaRemesaQueEntroConMenosDeLoPedido(): void
    {
        $september = new Remittance(Remittance::KIND_BASKET, new \DateTimeImmutable('2026-09-01'), 'Recibos SEPTIEMBRE 2026', Remittance::SOURCE_IMPORT, null);
        $this->setId($september);

        $item = $this->only($this->agenda(creditMismatches: [['remittance' => $september, 'lots' => [], 'missingCents' => 10900]])
            ->items(new \DateTimeImmutable('2026-10-20')));

        $this->assertSame(AgendaUrgency::Normal, $item->urgency);
        $this->assertSame('La remesa «Recibos SEPTIEMBRE 2026» entró en el banco con 109,00 € menos de lo pedido', $item->title);
        $this->assertStringContainsString('«sin apunte»', $item->details[0]);
        $this->assertSame(['accounting_remittance_show', ['id' => $september->getId()], 'devoluciones'], [$item->route, $item->routeParams, $item->fragment]);

        $over = $this->only($this->agenda(creditMismatches: [['remittance' => $september, 'lots' => [], 'missingCents' => -2500]])
            ->items(new \DateTimeImmutable('2026-10-20')));
        $this->assertSame('La remesa «Recibos SEPTIEMBRE 2026» entró en el banco con 25,00 € más de lo pedido', $over->title);
    }

    /**
     * Una remesa enviada que no ha entrado en el banco aprieta: qué remesa, cuánto,
     * qué día se pidió, hasta dónde llega el extracto y qué hacer; lleva a su ficha.
     */
    public function testLaRemesaQueNoHaEntradoEnElBanco(): void
    {
        $remittance = new Remittance(Remittance::KIND_BASKET, new \DateTimeImmutable('2026-10-01'), 'Recibos OCTUBRE 2026', Remittance::SOURCE_APP, null);
        $remittance->addLine((new RemittanceLine())->setDebtorName('ZZTEST ANA')->setIban('ES91 2100 0418 4502 0005 1332')->setMandateReference('CUOTA MENSUAL 900')
            ->setMandateSignedOn(new \DateTimeImmutable('2022-11-01'))->setDebitReference('CUOTA MENSUAL 900 202610')->setSequenceType('RCUR')->setAmount('6842.50'));
        $remittance->markSent(null, new \DateTimeImmutable('2026-10-19'));
        $this->setId($remittance);

        $item = $this->only($this->agenda(uncredited: [['remittance' => $remittance, 'bookUpTo' => new \DateTimeImmutable('2026-10-28')]])
            ->items(new \DateTimeImmutable('2026-10-29')));

        $this->assertSame(AgendaUrgency::Soon, $item->urgency);
        $this->assertSame('La remesa «Recibos OCTUBRE 2026» (6.842,50 €, cargo pedido el 19/10) no ha entrado en el banco y el extracto ya llega al 28/10', $item->title);
        $this->assertSame(['Entra en la banca, mira si está rechazada o pendiente y, si se rechazó entera, vuelve a subirla con fecha nueva y cámbiala en su ficha.'], $item->details);
        $this->assertSame('accounting_remittance_show', $item->route);
        $this->assertSame(['id' => $remittance->getId()], $item->routeParams);

        // Importar otro extracto mueve «ya llega al…», pero es la misma tarea: el
        // vigilante no vuelve a avisar por eso.
        $later = $this->only($this->agenda(uncredited: [['remittance' => $remittance, 'bookUpTo' => new \DateTimeImmutable('2026-10-31')]])
            ->items(new \DateTimeImmutable('2026-10-31')));
        $this->assertNotSame($item->title, $later->title);
        $this->assertSame($item->key(), $later->key());

        // Vuelta a subir con otro día de cargo, ya es otra tarea.
        $remittance->rescheduleCharge(new \DateTimeImmutable('2026-11-03'));
        $resent = $this->only($this->agenda(uncredited: [['remittance' => $remittance, 'bookUpTo' => new \DateTimeImmutable('2026-11-10')]])
            ->items(new \DateTimeImmutable('2026-11-10')));
        $this->assertNotSame($item->key(), $resent->key());
    }

    /**
     * Lo contado por el bot sale hasta que se confirma o se descarta, uno por uno: con
     * lo que se entendió (o «¿?» donde no se entendió), un enlace al formulario relleno
     * y el botón de descartar, que no es la acción principal.
     */
    public function testLosTraspasosDelBotPorConfirmar(): void
    {
        $caja = $this->account('Caja Cerrada', FinancialAccount::KIND_CASH);
        $fiare = $this->account('Fiare', FinancialAccount::KIND_BANK);
        $understood = (new PendingTransfer((new User())->setUsername('tesorera'), new \DateTimeImmutable('2026-10-26')))
            ->setAccounts($caja, $fiare)->setAmount('150.00');
        $this->setId($understood);
        $garbled = new PendingTransfer((new User())->setUsername('tesorera'), new \DateTimeImmutable('2026-10-27'));
        $this->setId($garbled);

        $items = $this->agenda(botTransfers: [$understood, $garbled])->items(new \DateTimeImmutable('2026-10-27'));

        $this->assertSame([
            'Confirmar el traspaso de 150,00 € de Caja Cerrada a Fiare que contó tesorera por el bot',
            'Confirmar el traspaso de ¿? € de ¿? a ¿? que contó tesorera por el bot',
        ], array_map(static fn (AgendaItem $i): string => $i->title, $items));
        $this->assertSame(['Con fecha del 26/10/2026. No entra en el libro hasta que alguien lo revisa.'], $items[0]->details);
        [$review, $discard] = $items[0]->actions;
        $this->assertFalse($review->isPost());
        $this->assertSame(['accounting_transfer_pending_confirm', ['id' => $understood->getId()]], [$review->route, $review->routeParams]);
        $this->assertTrue($discard->isPost());
        $this->assertFalse($discard->primary);
        $this->assertSame('accounting_transfer_pending_discard', $discard->route);
        $this->assertSame('accounting_transfer_pending_discard_'.$understood->getId(), $discard->csrfId);
    }

    /**
     * El movimiento del banco con un único apunte posible sale como pregunta, con el
     * botón que los liga mandando el apunte. Como mucho diez: la portada no es la ficha
     * del extracto.
     */
    public function testLasPropuestasDeLigarMovimientos(): void
    {
        $fiare = $this->account('Fiare', FinancialAccount::KIND_BANK);
        $pairs = array_map(function (int $day) use ($fiare): array {
            $date = new \DateTimeImmutable(sprintf('2026-10-%02d', $day));
            $line = new BankStatementLine($fiare, new Norma43Movement($date, $date, '02', '000', -6050, '', '', '', ['RECIBO LUZ OCTUBRE']), 1);
            $this->setId($line);
            $entry = (new AccountEntry())->setAccount($fiare)->setDate($date->modify('+5 days'))->setAmount('-60.50')->setConcept('Luz de la nave');
            $this->setId($entry);

            return [$line, $entry];
        }, range(1, 12));

        $items = $this->agenda(bankProposals: $pairs)->items(new \DateTimeImmutable('2026-10-31'));

        $this->assertCount(AccountingAgenda::MAX_BANK_PROPOSALS, $items);
        [$line, $entry] = $pairs[0];
        $this->assertSame('¿El movimiento de Fiare del 01/10/2026 (-60,50 €) es el apunte «Luz de la nave» del 06/10/2026?', $items[0]->title);
        $this->assertSame('En el banco pone «RECIBO LUZ OCTUBRE».', $items[0]->details[0]);
        $this->assertEquals([AgendaAction::post(
            'Sí, es ése',
            'Se ligan: el movimiento queda anotado por ese apunte. El apunte no cambia.',
            'accounting_bank_line_link',
            ['id' => $line->getId()],
            'bank_line_link_'.$line->getId(),
            ['entry' => $entry->getId()],
        )], $items[0]->actions);
    }

    /**
     * El pago del Ayuntamiento anotado dos veces (desde el libro y otra vez desde el
     * extracto): sale una tarea por pareja que lleva a la ficha del segundo, que es el
     * que suele sobrar, con la misma identidad mientras sean los mismos dos.
     */
    public function testElApunteRepetido(): void
    {
        $fiare = $this->account('Fiare', FinancialAccount::KIND_BANK);
        $pair = array_map(function (string $date) use ($fiare): AccountEntry {
            $entry = (new AccountEntry())->setAccount($fiare)->setDate(new \DateTimeImmutable($date))->setAmount('-108.95')
                ->setConcept('TRF. AYUNTAMIENTO DE TORREMOCHA DE JARAMA');
            $this->setId($entry);

            return $entry;
        }, ['2026-10-09', '2026-10-09']);

        $items = array_values(array_filter(
            $this->agenda(duplicates: [$pair])->items(new \DateTimeImmutable('2026-11-05')),
            static fn (AgendaItem $i): bool => $i->route === 'accounting_entry_show',
        ));

        $item = $this->only($items);
        $this->assertSame('¿Apunte repetido? TRF. AYUNTAMIENTO DE TORREMOCHA DE JARAMA -108,95 € en Fiare, el 09/10/2026 y el 09/10/2026', $item->title);
        $this->assertSame(['id' => $pair[1]->getId()], $item->routeParams);
        $this->assertSame(AgendaUrgency::Normal, $item->urgency);
        $this->assertSame($item->key(), $this->only(array_values(array_filter(
            $this->agenda(duplicates: [$pair])->items(new \DateTimeImmutable('2026-11-08')),
            static fn (AgendaItem $i): bool => $i->route === 'accounting_entry_show',
        )))->key(), 'mismos dos apuntes, misma tarea: el vigilante no repite el aviso como nuevo');
    }

    /**
     * Un arqueo que no cuadra sale con la diferencia con signo, por qué suele pasar y
     * un enlace a anotar el apunte con la caja y la fecha puestas. Si cuadra con el
     * saldo de antes o el de después de los apuntes del día, no sale.
     */
    public function testElArqueoQueNoCuadra(): void
    {
        $garden = $this->account('Caja de la huerta', FinancialAccount::KIND_CASH);
        $local = $this->account('Caja del local', FinancialAccount::KIND_CASH);
        $counts = [
            new CashCount($garden, new \DateTimeImmutable('2026-10-30'), 40056, 41296, null, new \DateTimeImmutable('2026-10-30 20:15'), 'caja huerta 400,56', 7001),
            new CashCount($local, new \DateTimeImmutable('2026-10-30'), 12000, 12000, null, new \DateTimeImmutable('2026-10-30 20:20'), 'caja local 120', null),
        ];

        $items = $this->agenda(cashCounts: $counts, dayBalances: [
            $garden->getId() => new DayBalances(45000, 41296),
            $local->getId() => new DayBalances(12000, 9500),
        ])->items(new \DateTimeImmutable('2026-11-15'));

        $count = array_values(array_filter($items, static fn (AgendaItem $i): bool => $i->route === 'accounting_entry_new'));
        $this->assertCount(1, $count, 'la del local cuadra con el saldo de antes del ticket de ese día');
        $this->assertSame('El arqueo de Caja de la huerta del 30/10/2026 no cuadra: -12,40 €', $count[0]->title);
        $this->assertSame(AgendaUrgency::Normal, $count[0]->urgency);
        $this->assertSame([
            'Se contaron 400,56 € y el libro dice 412,96 € al cerrar ese día: faltan 12,40 € en la caja. Suele ser un ticket sin anotar o un traspaso sin registrar.',
            'Al anotar lo que falta con fecha del 30/10/2026 o anterior, este aviso desaparece solo. No se hace ningún apunte automático.',
        ], $count[0]->details);
        $this->assertSame(['account' => $garden->getId(), 'date' => '2026-10-30'], $count[0]->routeParams);
    }

    /** El arqueo que no cuadra ofrece anotar la diferencia, con el importe y el concepto puestos. */
    public function testElArqueoQueNoCuadraOfreceAnotarElDescuadre(): void
    {
        $garden = $this->account('Caja de la huerta', FinancialAccount::KIND_CASH);
        $count = new CashCount($garden, new \DateTimeImmutable('2026-10-30'), 40056, 41296, null, new \DateTimeImmutable('2026-10-30 20:15'), 'caja huerta 400,56', null);

        $item = $this->only($this->agenda(cashCounts: [$count], dayBalances: [$garden->getId() => new DayBalances(41296, 41296)])
            ->items(new \DateTimeImmutable('2026-11-15')));

        $this->assertCount(1, $item->actions);
        $action = $item->actions[0];
        $this->assertFalse($action->isPost(), 'Lleva al alta, donde se elige la partida: no anota nada solo.');
        $this->assertSame('accounting_entry_new', $action->route);
        $this->assertSame([
            'account' => $garden->getId(),
            'date' => '2026-10-30',
            'amount' => '-12.40',
            'concept' => 'Descuadre del arqueo del 30/10/2026',
        ], $action->routeParams);
        $this->assertStringContainsString('-12,40 €', $action->consequence);
    }

    /**
     * Una caja sin arqueo este mes sale desde el día 5 (antes es normal que falte); el
     * recuento de la última semana del mes anterior ya cuenta como hecho.
     */
    public function testElArqueoQueFalta(): void
    {
        $garden = $this->account('Caja de la huerta', FinancialAccount::KIND_CASH);
        $local = $this->account('Caja del local', FinancialAccount::KIND_CASH);
        $fiare = $this->account('Fiare', FinancialAccount::KIND_BANK);
        $lastWeek = new CashCount($local, new \DateTimeImmutable('2026-10-28'), 0, 0, null, new \DateTimeImmutable('2026-10-28 20:00'), 'caja local 0', null);
        $agenda = $this->agenda(accounts: [$garden, $local, $fiare], cashCounts: [$lastWeek]);

        $this->assertSame([], $agenda->items(new \DateTimeImmutable('2026-11-04')));
        $item = $this->only($agenda->items(new \DateTimeImmutable('2026-11-05')));
        $this->assertSame('Falta el arqueo de octubre: Caja de la huerta', $item->title);
        $this->assertSame(['accounting_ledger', ['account' => $garden->getId()]], [$item->route, $item->routeParams]);
    }

    /** Si sobra dinero, el signo es positivo; con el libro en negativo, también lo dice. */
    public function testElArqueoQueSobraYElLibroEnNegativo(): void
    {
        $garden = $this->account('Caja de la huerta', FinancialAccount::KIND_CASH);
        $count = new CashCount($garden, new \DateTimeImmutable('2026-10-30'), 500, -1500, null, new \DateTimeImmutable('2026-10-30 20:15'), 'caja huerta 5', null);

        $item = $this->only($this->agenda(cashCounts: [$count], dayBalances: [$garden->getId() => new DayBalances(-1500, -1500)])
            ->items(new \DateTimeImmutable('2026-11-15')));

        $this->assertSame('El arqueo de Caja de la huerta del 30/10/2026 no cuadra: +20,00 €', $item->title);
        $this->assertStringContainsString('el libro dice -15,00 € al cerrar ese día: sobran 20,00 €', $item->details[0]);
    }

    /**
     * Una notificación oficial sin revisar sale la primera, aunque la gestoría también
     * apriete: a los 10 días cuenta como notificada. Una tarea por aviso, con su
     * organismo y el día que llegó, y lleva a la lista donde se marca como revisada.
     */
    public function testLaNotificacionOficialSinRevisarVaLaPrimera(): void
    {
        $dehu = new OfficialNotice(str_repeat('a', 64), 'DEHú', 'noreply.dehu@correo.gob.es', new \DateTimeImmutable('2026-10-14 09:12'));
        $aeat = new OfficialNotice(str_repeat('b', 64), 'Agencia Tributaria', 'agenciatributaria@correo.aeat.es', new \DateTimeImmutable('2026-10-15 17:40'));
        $this->setId($dehu);
        $this->setId($aeat);

        $items = $this->agenda(deliveries: [], officialNotices: [$dehu, $aeat])->items(new \DateTimeImmutable('2026-10-16'));

        $this->assertSame([
            'Notificación oficial sin revisar (DEHú)',
            'Notificación oficial sin revisar (Agencia Tributaria)',
            'Mandar el 3T2026 a la gestoría: el plazo acabó el 5 de octubre',
        ], array_map(static fn (AgendaItem $i): string => $i->title, $items));
        $this->assertSame(AgendaUrgency::Soon, $items[0]->urgency);
        $this->assertSame('accounting_official_notices', $items[0]->route);
        $this->assertSame([
            'El aviso llegó el 14/10/2026. Escribe tú dehu.redsara.es (o la sede del organismo) y entra con certificado; no uses el enlace del correo.',
            'Si nadie la abre en 10 días naturales desde que se puso a disposición, cuenta como notificada y corren los plazos.',
        ], $items[0]->details);
        $this->assertCount(1, $items[0]->actions);
        $this->assertSame('accounting_official_notice_reviewed', $items[0]->actions[0]->route);
        $this->assertSame(['id' => $dehu->getId()], $items[0]->actions[0]->routeParams);
        $this->assertSame('accounting_official_notice_reviewed_'.$dehu->getId(), $items[0]->actions[0]->csrfId);
        $this->assertSame($dehu->getCreatedAt(), $items[0]->alertedOn, 'El buzón ya avisó al guardarla.');
    }

    /** Dos notificaciones del mismo organismo son dos tareas para la vigilancia, no una. */
    public function testDosNotificacionesDelMismoOrganismoSonDosTareas(): void
    {
        $first = new OfficialNotice(str_repeat('a', 64), 'DEHú', 'noreply.dehu@correo.gob.es', new \DateTimeImmutable('2026-10-14 09:12'));
        $second = new OfficialNotice(str_repeat('c', 64), 'DEHú', 'noreply.dehu@correo.gob.es', new \DateTimeImmutable('2026-10-15 11:00'));
        $this->setId($first);
        $this->setId($second);

        $items = $this->agenda(deliveries: [], officialNotices: [$first, $second])->items(new \DateTimeImmutable('2026-10-16'));

        $this->assertSame($items[0]->title, $items[1]->title);
        $this->assertNotSame($items[0]->key(), $items[1]->key());
    }

    /**
     * Las transferencias del grupo de consumo sin pedido son UNA tarea: que entre otra
     * cambia el número, no la tarea, y no vuelve a avisar.
     */
    public function testTransferenciasDelGrupoDeConsumoPorElegir(): void
    {
        $this->assertSame([], array_values(array_filter(
            $this->agenda()->items(new \DateTimeImmutable('2026-11-11')),
            static fn (AgendaItem $i): bool => $i->route === 'accounting_cg_transfers',
        )));

        $items = fn (int $n): array => array_values(array_filter(
            $this->agenda(consumerGroupTransfers: $n)->items(new \DateTimeImmutable('2026-11-11')),
            static fn (AgendaItem $i): bool => $i->route === 'accounting_cg_transfers',
        ));
        $one = $items(1);
        $three = $items(3);

        $this->assertSame('Elegir qué pedido del grupo de consumo paga 1 transferencia', $one[0]->title);
        $this->assertSame('Elegir qué pedido del grupo de consumo paga cada una de 3 transferencias', $three[0]->title);
        $this->assertSame($one[0]->key(), $three[0]->key());
    }

    /** La cuota de socix del semestre es una tarea desde su mes de aviso y se quita al haber remesa en el semestre. */
    public function testLaCuotaDeSocixDelSemestreAvisaHastaQueHayRemesa(): void
    {
        $semester = [new \DateTimeImmutable('2026-07-01'), new \DateTimeImmutable('2026-12-01')];
        $items = static fn (AccountingAgenda $agenda): array => array_values(array_filter(
            $agenda->items(new \DateTimeImmutable('2026-12-21')),
            static fn (AgendaItem $i): bool => str_starts_with($i->title, 'Pasar la cuota de socix'),
        ));

        $this->assertSame([], $items($this->agenda()), 'Antes de su mes de aviso no avisa.');
        $due = $items($this->agenda(membershipSemester: $semester));
        $this->assertCount(1, $due);
        $this->assertSame('Pasar la cuota de socix del 2.º semestre', $due[0]->title);
        $this->assertSame('accounting_remittances', $due[0]->route);
        $this->assertSame([], $items($this->agenda(membershipSemester: $semester, membershipCovered: true)), 'Con una remesa de cuota de socix en el semestre, importada o no, se quita.');
    }

    /**
     * @param list<ReceivedInvoice>               $received  del trimestre, para la gestoría
     * @param list<ReceivedInvoice>               $open      en la bandeja
     * @param list<IssuedInvoice>                 $unpaid    emitidas sin apunte
     * @param list<FinancialAccount>              $accounts  activas
     * @param array<int, \DateTimeImmutable>      $lastDates último apunte por cuenta
     * @param list<AccountEntry>                  $unpaired  traspasos sin pareja
     * @param list<AccountEntry>                  $withoutInvoice gastos sin factura del trimestre
     * @param list<AccountantDelivery>|null       $deliveries la última entrega de cada trimestre; por omisión,
     *                                                        el 3T2026 entregado, para que la gestoría no salga
     * @param array<int, string>                  $balances  saldo por cuenta; por omisión, 0
     * @param list<RemittanceReturn>              $openReturns recibos devueltos por resolver
     * @param list<AccountEntry>                  $unlinkedReturns devoluciones del banco sin recibo
     * @param list<OfficialNotice>                $officialNotices notificaciones oficiales sin revisar
     * @param list<PendingTransfer>               $botTransfers traspasos del bot sin confirmar
     * @param list<array{remittance: Remittance, bookUpTo: \DateTimeImmutable}> $uncredited remesas enviadas que no han entrado
     * @param list<CashCount>                     $cashCounts el último arqueo de cada caja abierta
     * @param array<int, DayBalances>             $dayBalances saldo de cada cuenta el día de su arqueo; por omisión, 0
     * @param list<array{0: BankStatementLine, 1: AccountEntry}> $bankProposals movimientos con un único apunte posible
     */
    private function agenda(
        array $received = [],
        array $open = [],
        array $unpaid = [],
        array $accounts = [],
        array $lastDates = [],
        array $unpaired = [],
        ?Remittance $latestRemittance = null,
        ?Remittance $monthRemittance = null,
        array $withoutInvoice = [],
        ?array $deliveries = null,
        array $balances = [],
        array $openReturns = [],
        array $unlinkedReturns = [],
        array $botTransfers = [],
        array $uncredited = [],
        array $cashCounts = [],
        array $dayBalances = [],
        array $officialNotices = [],
        int $unlinkedBankLines = 0,
        array $unlinkedByStatement = [],
        array $bankProposals = [],
        array $creditMismatches = [],
        array $duplicates = [],
        int $consumerGroupTransfers = 0,
        ?array $membershipSemester = null,
        bool $membershipCovered = false,
    ): AccountingAgenda {
        $receivedRepo = $this->createStub(ReceivedInvoiceRepository::class);
        $receivedRepo->method('findOpen')->willReturn($open);
        $issuedRepo = $this->createStub(IssuedInvoiceRepository::class);
        $issuedRepo->method('findUnpaid')->willReturn($unpaid);
        $remittances = $this->createStub(RemittanceRepository::class);
        $remittances->method('findLatestOfKind')->willReturn($latestRemittance);
        $remittances->method('findOneBy')->willReturn($monthRemittance);
        $remittances->method('firstPeriod')->willReturn($latestRemittance?->getPeriod());
        $remittances->method('existsBetween')->willReturn($membershipCovered);
        $entries = $this->createStub(AccountEntryRepository::class);
        $entries->method('lastDateByAccount')->willReturn($lastDates);
        $entries->method('findUnpairedTransfers')->willReturn($unpaired);
        $entries->method('findExpensesWithoutInvoice')->willReturn($withoutInvoice);
        $entries->method('findLikelyDuplicates')->willReturn($duplicates);
        $entries->method('balanceFor')->willReturnCallback(static fn (FinancialAccount $a): string => $balances[$a->getId()] ?? '0.00');
        $entries->method('dayBalances')->willReturnCallback(static fn (FinancialAccount $a): DayBalances => $dayBalances[$a->getId()] ?? new DayBalances(0, 0));
        $latest = [];
        foreach ($deliveries ?? [$this->delivery(2026, 3)] as $delivery) {
            $latest[$delivery->getQuarter()->label()] = $delivery;
        }
        $closed = $this->createStub(ClosedPeriods::class);
        $closed->method('latestOf')->willReturnCallback(static fn (InvoiceQuarter $q): ?AccountantDelivery => $latest[$q->label()] ?? null);
        $closed->method('reopened')->willReturn(array_values(array_filter($latest, static fn (AccountantDelivery $d): bool => !$d->isStanding())));
        $accountRepo = $this->createStub(FinancialAccountRepository::class);
        $accountRepo->method('findActive')->willReturn($accounts);
        $package = $this->createStub(AccountantPackage::class);
        $package->method('invoicesOf')->willReturn($received);
        $book = $this->createStub(IssuedInvoiceBook::class);
        $book->method('invoicesOf')->willReturn([]);
        $returns = $this->createStub(RemittanceReturnRepository::class);
        $returns->method('findOpen')->willReturn($openReturns);
        $pendingTransfers = $this->createStub(PendingTransferRepository::class);
        $pendingTransfers->method('findUnconfirmed')->willReturn($botTransfers);
        $chargeWatch = $this->createStub(RemittanceChargeWatch::class);
        $chargeWatch->method('uncredited')->willReturn($uncredited);
        $counts = $this->createStub(CashCountRepository::class);
        $counts->method('findLatestOfActiveCashAccounts')->willReturn($cashCounts);
        $notices = $this->createStub(OfficialNoticeRepository::class);
        $notices->method('findUnreviewed')->willReturn($officialNotices);
        $bankLines = $this->createStub(BankStatementLineRepository::class);
        $bankLines->method('countUnlinked')->willReturn($unlinkedBankLines);
        $bankLines->method('findUnlinked')->willReturn(array_map(static fn (array $pair): BankStatementLine => $pair[0], $bankProposals));
        $matcher = $this->createStub(BankLineMatcher::class);
        $matcher->method('proposalsFor')->willReturn($bankProposals);
        $statements = $this->createStub(BankStatementRepository::class);
        $statements->method('unlinkedCounts')->willReturn($unlinkedByStatement);
        $credits = $this->createStub(RemittanceCredits::class);
        $credits->method('unidentifiedReturns')->willReturn($unlinkedReturns);
        $credits->method('mismatches')->willReturn($creditMismatches);

        $cgTransfers = $this->createStub(ConsumerGroupTransfers::class);
        $cgTransfers->method('countPending')->willReturn($consumerGroupTransfers);
        $semester = $this->createStub(MembershipFeeSemester::class);
        $semester->method('dueOn')->willReturn($membershipSemester);

        return new AccountingAgenda(
            $receivedRepo,
            $issuedRepo,
            $remittances,
            $entries,
            $accountRepo,
            $package,
            new InvoiceFileStore(sys_get_temp_dir().'/agenda-test-no-existe', new AsciiSlugger(), new Filesystem()),
            $book,
            $closed,
            $returns,
            $pendingTransfers,
            $chargeWatch,
            $counts,
            $notices,
            $bankLines,
            $matcher,
            $credits,
            $statements,
            $cgTransfers,
            $semester,
        );
    }

    /** La entrega de un trimestre; reabierta ese día si se dice. */
    private function delivery(int $year, int $quarter, ?string $reopenedOn = null): AccountantDelivery
    {
        $delivery = new AccountantDelivery(InvoiceQuarter::of($year, $quarter), null, new \DateTimeImmutable('2026-10-01'));
        if ($reopenedOn !== null) {
            $delivery->reopen(null, new \DateTimeImmutable($reopenedOn));
        }

        return $delivery;
    }

    /**
     * @param list<AgendaItem> $items
     */
    private function only(array $items): AgendaItem
    {
        $this->assertCount(1, $items);

        return $items[0];
    }

    private function account(string $name, int $kind): FinancialAccount
    {
        $account = (new FinancialAccount())->setName($name)->setKind($kind);
        (new \ReflectionProperty(FinancialAccount::class, 'id'))->setValue($account, $this->nextId++);

        return $account;
    }

    /** Una factura recibida tal como llega: sin desglose y sin documento guardado. */
    private function received(): ReceivedInvoice
    {
        return new ReceivedInvoice('no-existe-'.$this->nextId++.'.pdf', 'ticket.jpg', 'image/jpeg', ReceivedInvoice::SOURCE_WEB, null);
    }

    /** Emitida a IMIDRA por una base con el 21 % de IVA. */
    private function issued(string $base, string $date): IssuedInvoice
    {
        $invoice = (new IssuedInvoice(IssuedInvoice::SERIES_ORDINARY))
            ->setCustomer((new Customer())->setName('IMIDRA')->setTaxId('S7800035C'))
            ->setIssueDate(new \DateTimeImmutable($date))
            ->addLine(new IssuedInvoiceLine('Formación', $base, '21'));
        $invoice->issue(10, null, new \DateTimeImmutable());
        $this->setId($invoice);

        return $invoice;
    }

    /** Rectificativa que anula la factura entera. */
    private function rectification(IssuedInvoice $original): IssuedInvoice
    {
        $rect = IssuedInvoice::rectificationOf($original);
        $rect->setIssueDate(new \DateTimeImmutable('2026-10-20'));
        $rect->issue(1, null, new \DateTimeImmutable());
        $this->setId($rect);

        return $rect;
    }

    private function setId(object $entity): void
    {
        (new \ReflectionProperty($entity::class, 'id'))->setValue($entity, $this->nextId++);
    }
}
