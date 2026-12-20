<?php

namespace App\Tests\Service\Partner\Fee;

use App\Entity\BasketShare;
use App\Entity\DonationInitiative;
use App\Entity\EggAmount;
use App\Entity\EggPeriod;
use App\Entity\FeeAdjustment;
use App\Entity\FeeConcept;
use App\Entity\FeeRate;
use App\Entity\IssuedInvoice;
use App\Entity\Partner;
use App\Entity\PartnerBasketShare;
use App\Entity\PartnerEvent;
use App\Entity\PartnerPaymentMethod;
use App\Entity\PartnerPause;
use App\Entity\TransportRate;
use App\Entity\WeeklyBasketGroup;
use App\Entity\Worker;
use App\Entity\WorkerLeaveBasket;
use App\Service\Partner\Fee\FeeCharge;
use App\Service\Partner\Fee\FeeSchedule;
use App\Service\Partner\Fee\FeeStatement;
use App\Service\Partner\Fee\MonthlyFeeCalculator;
use PHPUnit\Framework\TestCase;

/**
 * La cuota de un mes, sin base de datos: agosto de 2026, que tiene cuatro viernes.
 * Cada caso es algo que pasa de verdad: un cambio de modalidad a mitad de mes, una
 * subida de tarifa el día 15, una pausa, una compartida en una familia, una cesta que
 * paga otra persona, una cerrada sin fecha y un precio que falta.
 */
class MonthlyFeeCalculatorTest extends TestCase
{
    private const WEEKS = ['2026-08-07', '2026-08-14', '2026-08-21', '2026-08-28'];

    /** @param class-string $class */
    private static function withId(string $class, int $id): object
    {
        $entity = new $class();
        (new \ReflectionProperty($class, 'id'))->setValue($entity, $id);

        return $entity;
    }

    /** Le pone un id a una cesta, como si estuviera guardada. */
    private static function withShareId(PartnerBasketShare $share, int $id): PartnerBasketShare
    {
        $share->setId($id);

        return $share;
    }

    /** Le pone un id a un socix, como si estuviera guardado. */
    private static function withIdOn(Partner $partner, int $id): Partner
    {
        (new \ReflectionProperty(Partner::class, 'id'))->setValue($partner, $id);

        return $partner;
    }

    private static function partner(string $name, ?Partner $head = null): Partner
    {
        return (new Partner())->setname($name)->setParent($head);
    }

    private static function share(Partner $partner, int $basketShare, ?string $start = null, ?string $end = null, bool $active = true, ?int $eggAmount = null, ?int $eggPeriod = null, ?Partner $payer = null, int $amount = 1): PartnerBasketShare
    {
        $share = new PartnerBasketShare();
        $share->setPartner($partner);
        $share->setBasketShare(self::withId(BasketShare::class, $basketShare));
        $share->setAmount($amount);
        $share->setStartDate($start !== null ? new \DateTime($start) : null);
        $share->setEndDate($end !== null ? new \DateTime($end) : null);
        $share->setIsActive($active);
        $share->setEggAmount($eggAmount !== null ? self::withId(EggAmount::class, $eggAmount) : null);
        $share->setEggPeriod($eggPeriod !== null ? self::withId(EggPeriod::class, $eggPeriod) : null);
        $share->setPayerPartner($payer);

        return $share;
    }

    /** Un grupo de recogida que paga transporte: el de Carla y el de las pruebas de transporte. */
    private static ?WeeklyBasketGroup $far = null;

    private static function far(): WeeklyBasketGroup
    {
        return self::$far ??= self::withId(WeeklyBasketGroup::class, 900);
    }

    private static function schedule(): FeeSchedule
    {
        $rate = static fn (FeeConcept $c, string $price, string $from): FeeRate => new FeeRate($c, $price, new \DateTimeImmutable($from), null);

        // Sin precio de la docena mensual: lo que la lleve no se puede calcular.
        return new FeeSchedule([
            $rate(FeeConcept::VegWeekly, '100', '2026-01-01'),
            $rate(FeeConcept::VegBiweekly, '55', '2026-01-01'),
            $rate(FeeConcept::VegBiweekly, '60', '2026-08-15'),
            $rate(FeeConcept::VegBiweeklyShared, '30', '2026-01-01'),
            $rate(FeeConcept::VegMonthly, '30', '2026-01-01'),
            $rate(FeeConcept::EggWeekly, '20', '2026-01-01'),
        ], [
            new TransportRate(self::far(), '2', new \DateTimeImmutable('2026-01-01'), null),
        ]);
    }

    /** @return list<\DateTimeImmutable> */
    private static function weeks(): array
    {
        return array_map(static fn (string $d): \DateTimeImmutable => new \DateTimeImmutable($d), self::WEEKS);
    }

    /** @param list<FeeStatement> $statements */
    private static function of(array $statements, Partner $payer): FeeStatement
    {
        foreach ($statements as $statement) {
            if ($statement->payer === $payer) {
                return $statement;
            }
        }
        self::fail(sprintf('%s no tiene cuota.', $payer->getLegalName()));
    }

    public function testUnMesConTodoLoQuePasa(): void
    {
        $ana = self::partner('Ana');                 // semanal todo el mes con una docena semanal
        $bea = self::partner('Bea');                 // de semanal a quincenal el día 15
        $hogar = self::partner('Hogar');             // encabeza la familia de Carla
        $carla = self::partner('Carla', $hogar);     // quincenal compartida en un grupo con transporte; paga la familia
        $carla->setWeeklyBasketGroup(self::far());
        $dani = self::partner('Dani');               // semanal, en pausa del 10 al 25
        $eva = self::partner('Eva');                 // semanal; se la paga Fran
        $fran = self::partner('Fran');
        $gil = self::partner('Gil');                 // cesta cerrada sin fecha de fin
        $hugo = self::partner('Hugo');               // mensual con docena mensual: sin precio de los huevos
        $rsp = (new DonationInitiative())->setName('Cestas para la RSP');

        $shares = [
            self::share($ana, BasketShare::ID_WEEKLY, eggAmount: 2, eggPeriod: EggPeriod::ID_WEEKLY),
            self::share($bea, BasketShare::ID_WEEKLY, end: '2026-08-14', active: false),
            self::share($bea, BasketShare::ID_BIWEEKLY, start: '2026-08-15'),
            self::share($carla, BasketShare::ID_BIWEEKLY_SHARED, start: '2025-01-01'),
            self::share($dani, BasketShare::ID_WEEKLY),
            self::share($eva, BasketShare::ID_WEEKLY, payer: $fran),
            self::share($gil, BasketShare::ID_WEEKLY, active: false),
            self::share($hugo, BasketShare::ID_MONTHLY, eggAmount: 2, eggPeriod: EggPeriod::ID_MONTHLY),
        ];
        $adjustments = [
            new FeeAdjustment($ana, '20', 'aporta a la RSP', new \DateTimeImmutable('2026-06-01'), null, $rsp),
            new FeeAdjustment($dani, '-10', 'no llega', new \DateTimeImmutable('2026-08-01'), new \DateTimeImmutable('2026-08-01')),
            new FeeAdjustment($ana, '-99', 'ya terminó', new \DateTimeImmutable('2026-05-01'), new \DateTimeImmutable('2026-07-01')),
        ];
        $pauses = [new PartnerPause($dani, new \DateTimeImmutable('2026-08-10'), new \DateTimeImmutable('2026-08-25'))];

        $fees = MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-08-01'), self::weeks(), $shares, self::schedule(), $adjustments, [], $pauses);
        $statements = $fees->getStatements();

        // Ana: 100 de verdura + 20 de una docena semanal + 20 a la RSP. El ajuste que
        // terminó en julio no cuenta.
        $this->assertSame('140.00', self::of($statements, $ana)->getTotal());
        $this->assertSame('120.00', self::of($statements, $ana)->getLines()[0]->getTotal());

        // Bea cambia el 15: paga entera la semanal que tenía al empezar el mes; la
        // quincenal, desde septiembre.
        $bea = self::of($statements, $bea);
        $this->assertSame(['100.00'], array_map(static fn ($l): string => $l->getTotal(), $bea->getLines()));
        $this->assertFalse($bea->getLines()[0]->isPartial());
        $this->assertSame('100.00', $bea->getTotal());

        // Carla, compartida: el precio de la quincenal compartida (30), que no sigue a la
        // quincenal cuando ésta sube el 15, más el transporte de su grupo (2 € por reparto,
        // dos repartos al mes); lo paga quien encabeza su familia.
        $this->assertSame('34.00', self::of($statements, $hogar)->getTotal());
        $this->assertSame([$carla], self::of($statements, $hogar)->getCoveredPartners());

        // Dani: en pausa del 10 al 25 paga el mes entero (la pausa surte efecto en septiembre) y no llega este mes.
        $this->assertSame('90.00', self::of($statements, $dani)->getTotal());

        // La cesta de Eva va en el recibo de Fran.
        $this->assertSame('100.00', self::of($statements, $fran)->getTotal());
        $this->assertSame([$eva], self::of($statements, $fran)->getCoveredPartners());
        $this->assertSame(self::of($statements, $fran), $fees->forPartner($eva), 'Lo de Eva está en el recibo de Fran.');

        // Gil: cerrada sin fecha, no se cobra.
        $payers = array_map(static fn (FeeStatement $s): Partner => $s->payer, $statements);
        $this->assertNotContains($gil, $payers);
        $this->assertNotContains($carla, $payers, 'Lo de la familia va en el recibo de quien la encabeza.');

        // Hugo: falta el precio de la docena mensual; su cuota no se puede dar por buena.
        $hugo = self::of($statements, $hugo);
        $this->assertSame([FeeConcept::EggMonthly], $hugo->getMissingConcepts());
        $this->assertFalse($hugo->isChargeable());
        $this->assertSame([FeeConcept::EggMonthly], $fees->getMissingConcepts());

        $this->assertSame(\count($shares) - 2, array_sum(array_map(static fn (FeeStatement $s): int => \count($s->getLines()), $statements)), 'Una línea por cesta, menos la cerrada de Gil y la nueva de Bea.');
    }

    /** Nadie tiene mandato en este test: ninguna cuota se puede cobrar todavía, y lo dice. */
    public function testSinMandatoNoSeCobra(): void
    {
        $ana = self::partner('Ana');
        $fees = MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-08-01'), self::weeks(), [self::share($ana, BasketShare::ID_WEEKLY)], self::schedule(), [], []);

        $this->assertSame([], $fees->getChargeable());
        $this->assertStringContainsString('mandato', $fees->getStatements()[0]->getProblems()[0]);

        $ana->setIban('ES9121000418450200051332')->setMandateReference('CUOTA MENSUAL 1')->setMandateSignedOn(new \DateTimeImmutable('2022-11-01'));
        $this->assertCount(1, $fees->getChargeable());
    }

    /** Una baja o una vuelta surten efecto el día 1 del mes siguiente: se paga el mes en que se avisa. */
    public function testLosPeriodosDeBajaSalenDeLosEventos(): void
    {
        $ana = self::partner('Ana');
        $bea = self::partner('Bea');
        $periods = MonthlyFeeCalculator::stopPeriods([
            new PartnerEvent($ana, PartnerEvent::TYPE_LEAVE, new \DateTimeImmutable('2026-06-29 10:00')),
            new PartnerEvent($ana, PartnerEvent::TYPE_JOIN, new \DateTimeImmutable('2026-06-29 18:00')),
            new PartnerEvent($ana, PartnerEvent::TYPE_LEAVE, new \DateTimeImmutable('2026-08-01')),
            new PartnerEvent($bea, PartnerEvent::TYPE_LEAVE, new \DateTimeImmutable('2026-08-20')),
            new PartnerEvent($bea, PartnerEvent::TYPE_JOIN, new \DateTimeImmutable('2026-08-22')),
        ]);

        $ana = $periods[spl_object_id($ana)];
        $this->assertCount(2, $ana);
        $this->assertSame('2026-07-01', $ana[0][0]->format('Y-m-d'), 'La baja del 29 de junio sale el 1 de julio.');
        $this->assertSame('2026-07-01', $ana[0][1]->format('Y-m-d'), 'Y la vuelta el mismo día: no se deja de pagar ningún mes.');
        $this->assertSame('2026-09-01', $ana[1][0]->format('Y-m-d'), 'Una baja el día 1 también es para el mes siguiente.');
        $this->assertNull($ana[1][1], 'La baja del 1 de agosto sigue abierta.');
        $this->assertSame('2026-09-01', $periods[spl_object_id($bea)][0][0]->format('Y-m-d'));
        $this->assertSame('2026-09-01', $periods[spl_object_id($bea)][0][1]->format('Y-m-d'), 'La vuelta del 22 de agosto paga desde septiembre.');

        $fees = MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-08-01'), self::weeks(), [self::share(self::partner('Ana'), BasketShare::ID_WEEKLY)], self::schedule(), [], []);
        $this->assertSame('100.00', $fees->getStatements()[0]->getTotal(), 'Sin eventos se cobra el mes entero.');
    }

    /**
     * Una pausa programada (aún no empezada, sin evento PAUSE todavía) ya cuenta: las
     * cuotas de un mes se preparan antes de que llegue, y leen el mismo periodo que el
     * reparto. Una pausa surte efecto el día 1 del mes siguiente: ese mes se paga entero.
     * La vuelta a mitad de mes paga desde el mes siguiente.
     */
    public function testLasPausasProgramadasYaDescuentan(): void
    {
        $ana = self::partner('Ana');
        $bea = self::partner('Bea');
        $carla = self::partner('Carla');
        $pauses = [
            new PartnerPause($ana, new \DateTimeImmutable('2026-08-15')),
            new PartnerPause($bea, new \DateTimeImmutable('2026-07-01'), new \DateTimeImmutable('2026-08-08')),
            new PartnerPause($carla, new \DateTimeImmutable('2026-06-10'), new \DateTimeImmutable('2026-08-01')),
        ];

        $fees = MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-08-01'), self::weeks(), [self::share($ana, BasketShare::ID_WEEKLY), self::share($bea, BasketShare::ID_WEEKLY), self::share($carla, BasketShare::ID_WEEKLY)], self::schedule(), [], [], $pauses);

        $this->assertSame('100.00', self::of($fees->getStatements(), $ana)->getTotal(), 'Se pausa el 15: paga agosto entero.');
        $this->assertCount(2, $fees->getStatements(), 'Bea sigue pausada en agosto: vuelve el 8 y paga desde septiembre.');
        $this->assertSame('100.00', self::of($fees->getStatements(), $carla)->getTotal(), 'Pausada desde junio, vuelve el día 1: paga agosto.');
    }

    /**
     * Un evento PAUSE suelto ya no cuenta para las cuotas: las pausas sólo salen de sus
     * periodos. Si contara, una pausa se descontaría dos veces o con la fecha en que se
     * anotó en vez de la suya.
     */
    public function testLosEventosDePausaNoCuentan(): void
    {
        $ana = self::partner('Ana');
        $fees = MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-08-01'), self::weeks(), [self::share($ana, BasketShare::ID_WEEKLY)], self::schedule(), [], [
            new PartnerEvent($ana, PartnerEvent::TYPE_PAUSE, new \DateTimeImmutable('2026-08-10')),
        ]);

        $this->assertSame('100.00', self::of($fees->getStatements(), $ana)->getTotal());
    }

    /**
     * El transporte lo pone el grupo de recogida, por cesta y reparto: a 4 € la cesta,
     * la quincenal paga 8 al mes. Se cobra por cada cesta, sigue al grupo de quien la
     * recoge aunque la pague otra persona, cambia de precio la semana en que cambia, y
     * no lo paga ni un grupo sin precio ni una cesta de solo huevos.
     */
    public function testElTransporteLoPoneElGrupoDeRecogida(): void
    {
        $cascorro = self::withId(WeeklyBasketGroup::class, 901);
        $berrueco = self::withId(WeeklyBasketGroup::class, 902);
        $finca = self::withId(WeeklyBasketGroup::class, 903);
        $schedule = new FeeSchedule([
            new FeeRate(FeeConcept::VegWeekly, '100', new \DateTimeImmutable('2026-01-01'), null),
            new FeeRate(FeeConcept::VegBiweekly, '55', new \DateTimeImmutable('2026-01-01'), null),
            new FeeRate(FeeConcept::VegMonthly, '30', new \DateTimeImmutable('2026-01-01'), null),
            new FeeRate(FeeConcept::EggWeekly, '24', new \DateTimeImmutable('2026-01-01'), null),
        ], [
            new TransportRate($cascorro, '4', new \DateTimeImmutable('2026-01-01'), null),
            new TransportRate($cascorro, '5', new \DateTimeImmutable('2026-08-15'), null),
            new TransportRate($berrueco, '3', new \DateTimeImmutable('2026-01-01'), null),
        ]);
        $in = static fn (string $name, WeeklyBasketGroup $group): Partner => self::partner($name)->setWeeklyBasketGroup($group);

        $irene = $in('Irene', $cascorro);   // dos quincenales en Cascorro
        $juan = $in('Juan', $berrueco);     // mensual en El Berrueco
        $kike = $in('Kike', $cascorro);     // solo huevos en Cascorro
        $lola = $in('Lola', $finca);        // semanal en la finca, y paga la de Mario
        $mario = $in('Mario', $berrueco);   // semanal en El Berrueco, la paga Lola

        $fees = MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-08-01'), self::weeks(), [
            self::share($irene, BasketShare::ID_BIWEEKLY, amount: 2),
            self::share($juan, BasketShare::ID_MONTHLY),
            self::share($kike, BasketShare::ID_ONLY_EGG, eggAmount: 1, eggPeriod: EggPeriod::ID_WEEKLY),
            self::share($lola, BasketShare::ID_WEEKLY),
            self::share($mario, BasketShare::ID_WEEKLY, payer: $lola),
        ], $schedule, [], []);
        $transport = static fn (Partner $payer): array => array_map(static fn ($l): int => $l->transportCents, self::of($fees->getStatements(), $payer)->getLines());

        // Dos cestas × dos repartos: 4 € las semanas del 7 y el 14, 5 € las del 21 y el 28.
        $this->assertSame([1800], $transport($irene));
        $this->assertSame([300], $transport($juan), 'El Berrueco: 3 € a la mensual.');
        $this->assertSame([0], $transport($kike), 'Solo huevos no es una cesta: no paga transporte.');
        $this->assertSame([0, 1200], $transport($lola), 'La de Lola no paga; la de Mario, la de su grupo, aunque la pague Lola.');
        $this->assertSame('212.00', self::of($fees->getStatements(), $lola)->getTotal());
    }

    /**
     * Las cuotas de socix: la inscripción, el mes de la primera cesta del hogar (una por
     * familia, en el recibo de quien paga su cesta); el mantenimiento, en diciembre a
     * cada hogar con cesta ese mes, pero no a quien está en pausa todo el mes. Sin precio
     * del mantenimiento, nadie se puede cobrar.
     */
    public function testLasCuotasDeSocixVanUnaVezPorHogar(): void
    {
        $dec = ['2026-12-04', '2026-12-11', '2026-12-18', '2026-12-25'];
        $weeks = array_map(static fn (string $d): \DateTimeImmutable => new \DateTimeImmutable($d), $dec);
        $rates = [
            new FeeRate(FeeConcept::VegWeekly, '100', new \DateTimeImmutable('2026-01-01'), null),
            new FeeRate(FeeConcept::VegMonthly, '30', new \DateTimeImmutable('2026-01-01'), null),
            new FeeRate(FeeConcept::MembershipSignup, '25', new \DateTimeImmutable('2026-01-01'), null),
        ];
        $withId = static fn (Partner $p, int $id): Partner => self::withIdOn($p, $id);

        $ana = $withId(self::partner('Ana'), 1);             // de siempre
        $nuria = $withId(self::partner('Nuria'), 2);         // nueva: encabeza su familia
        $oscar = $withId(self::partner('Óscar', $nuria), 3); // de la familia de Nuria, con su propia cesta
        $pepa = $withId(self::partner('Pepa'), 4);           // nueva; se la paga Ana; su mensual cae el 18
        $quim = $withId(self::partner('Quim'), 5);           // de siempre, en pausa todo diciembre
        $shares = [
            self::share($ana, BasketShare::ID_WEEKLY),
            self::share($nuria, BasketShare::ID_WEEKLY, start: '2026-12-01'),
            self::share($oscar, BasketShare::ID_MONTHLY, start: '2026-12-01'),
            self::withShareId(self::share($pepa, BasketShare::ID_MONTHLY, start: '2026-12-10', payer: $ana), 40),
            self::share($quim, BasketShare::ID_WEEKLY),
        ];
        $pauses = [new PartnerPause($quim, new \DateTimeImmutable('2026-11-20'), new \DateTimeImmutable('2027-01-10'))];
        $month = new \DateTimeImmutable('2026-12-01');
        $charges = static fn (FeeStatement $s): array => array_map(static fn (FeeCharge $c): string => $c->concept->value . ' ' . $c->household->getLegalName() . ' ' . $c->getTotal(), $s->getCharges());

        // Sin precio del mantenimiento: cada hogar con cesta lo debe y no se puede cobrar.
        $pepaReceives = [40 => ['2026-12-18']];
        $fees = MonthlyFeeCalculator::compute($month, $weeks, $shares, new FeeSchedule($rates), [], [], $pauses, [2, 4], [], $pepaReceives);
        $this->assertSame([FeeConcept::MembershipUpkeep], $fees->getMissingConcepts());

        $rates[] = new FeeRate(FeeConcept::MembershipUpkeep, '25', new \DateTimeImmutable('2026-01-01'), null);
        $fees = MonthlyFeeCalculator::compute($month, $weeks, $shares, new FeeSchedule($rates), [], [], $pauses, [2, 4], [], $pepaReceives);
        $of = static fn (Partner $p): FeeStatement => self::of($fees->getStatements(), $p);

        // Ana paga su mantenimiento y, con la cesta de Pepa, la inscripción y el mantenimiento de Pepa.
        $this->assertSame(['membership_upkeep Ana 25.00', 'membership_signup Pepa 25.00', 'membership_upkeep Pepa 25.00'], $charges($of($ana)));
        $this->assertSame('130.00', IssuedInvoice::fromCents($of($ana)->getBasketsCents()), 'Su semanal, más la mensual de Pepa entera: empezó el 10, pero su cesta cae el 18.');
        $this->assertSame('205.00', $of($ana)->getTotal());
        // Nuria y Óscar son un hogar: una inscripción y un mantenimiento, no dos.
        $this->assertSame(['membership_signup Nuria 25.00', 'membership_upkeep Nuria 25.00'], $charges($of($nuria)));
        $this->assertSame('180.00', $of($nuria)->getTotal(), '100 + 30 de las dos cestas y 50 de cuotas de socix.');
        // Quim no tiene cesta en diciembre: no hay recibo ni mantenimiento.
        $this->assertNotContains($quim, array_map(static fn (FeeStatement $s): Partner => $s->payer, $fees->getStatements()));

        // Fuera de junio y diciembre no hay mantenimiento; la inscripción sólo a quien empieza.
        $nov = MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-11-01'), self::weeks(), [self::share($ana, BasketShare::ID_WEEKLY)], new FeeSchedule($rates), [], []);
        $this->assertSame([], $nov->getStatements()[0]->getCharges());
    }

    /**
     * Un alta quincenal a mitad de mes paga medio mes si su turno ya tuvo una cesta antes
     * de empezar, y el mes entero si no: las dos empiezan el 10 de agosto, pero el turno
     * de Bea recogió el 7 (le queda el 21) y el de Ciro empieza el 14 (el 14 y el 28).
     */
    public function testUnAltaQuincenalAMitadPagaSegunSuTurno(): void
    {
        $bea = self::partner('Bea');
        $ciro = self::partner('Ciro');
        $shares = [
            self::withShareId(self::share($bea, BasketShare::ID_BIWEEKLY, start: '2026-08-10'), 1),
            self::withShareId(self::share($ciro, BasketShare::ID_BIWEEKLY, start: '2026-08-10'), 2),
        ];
        $deliveries = [1 => ['2026-08-21'], 2 => ['2026-08-14', '2026-08-28']];

        $statements = MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-08-01'), self::weeks(), $shares, self::schedule(), [], [], deliveries: $deliveries)->getStatements();

        // Bea: una cesta de dos, a la tarifa de la del 21 (60).
        $line = self::of($statements, $bea)->getLines()[0];
        $this->assertSame('30.00', $line->getTotal());
        $this->assertSame([1, 2, '1 de 2 semanas'], [$line->weeks, $line->monthWeeks, $line->getPartLabel()]);
        $this->assertTrue($line->isPartial());

        // Ciro: el mes entero, cada semana a su tarifa (55 hasta el 14, 60 desde el 15).
        $line = self::of($statements, $ciro)->getLines()[0];
        $this->assertSame('57.50', $line->getTotal());
        $this->assertFalse($line->isPartial());
    }

    /**
     * Un alta mensual a mitad de mes se paga entera si su cesta cae ese mes y nada si
     * no. La que no recibe nada deja su línea a cero sólo si el hogar es nuevo, porque
     * con ella va la inscripción, que si no se perdería (al mes siguiente ya no es
     * nuevo). Quien cambia a mensual paga entera la cesta que tenía y la mensual, nada.
     */
    public function testUnaMensualQueEmpiezaAMitadSePagaEnteraONada(): void
    {
        $hugo = self::withIdOn(self::partner('Hugo'), 1);
        $nuria = self::withIdOn(self::partner('Nuria'), 2);
        $olga = self::withIdOn(self::partner('Olga'), 3);   // de antes: deja su semanal el 19 y pasa a mensual
        $shares = [
            self::withShareId(self::share($hugo, BasketShare::ID_MONTHLY, start: '2026-08-10'), 1),
            self::withShareId(self::share($nuria, BasketShare::ID_MONTHLY, start: '2026-08-20'), 2),
            self::withShareId(self::share($olga, BasketShare::ID_WEEKLY, end: '2026-08-19', active: false), 3),
            self::withShareId(self::share($olga, BasketShare::ID_MONTHLY, start: '2026-08-20'), 4),
        ];
        $schedule = new FeeSchedule([
            new FeeRate(FeeConcept::VegWeekly, '100', new \DateTimeImmutable('2026-01-01'), null),
            new FeeRate(FeeConcept::VegMonthly, '30', new \DateTimeImmutable('2026-01-01'), null),
            new FeeRate(FeeConcept::MembershipSignup, '25', new \DateTimeImmutable('2026-01-01'), null),
        ]);
        $deliveries = [1 => ['2026-08-21'], 2 => [], 4 => []];

        $statements = MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-08-01'), self::weeks(), $shares, $schedule, [], [], [], [1, 2], [], $deliveries)->getStatements();

        $hugo = self::of($statements, $hugo);
        $this->assertSame('30.00', IssuedInvoice::fromCents($hugo->getBasketsCents()), 'Su cesta cae el 21: entera, no 2 de 4 semanas.');
        $this->assertFalse($hugo->getLines()[0]->isPartial());

        $nuria = self::of($statements, $nuria);
        $line = $nuria->getLines()[0];
        $this->assertSame('0.00', $line->getTotal(), 'Empieza el 20 y su cesta es la de primeros de mes: este mes no recibe nada.');
        $this->assertSame([0, 1, 'este mes no recibe cesta'], [$line->weeks, $line->monthWeeks, $line->getPartLabel()]);
        $this->assertSame([FeeConcept::MembershipSignup], array_map(static fn (FeeCharge $c): FeeConcept => $c->concept, $nuria->getCharges()));
        $this->assertSame('25.00', $nuria->getTotal());

        $olga = self::of($statements, $olga);
        $this->assertCount(1, $olga->getLines(), 'Sólo su semanal: la mensual cuenta desde septiembre.');
        $this->assertSame('100.00', $olga->getTotal(), 'La semanal entera, aunque la dejara el 19.');
    }

    /** Octubre de 2026: cinco viernes. */
    private static function october(): array
    {
        return array_map(static fn (string $d): \DateTimeImmutable => new \DateTimeImmutable($d), ['2026-10-02', '2026-10-09', '2026-10-16', '2026-10-23', '2026-10-30']);
    }

    /**
     * Un cambio de turno a mitad de mes no cambia la cuota, aunque al cambiar se pierda
     * la cesta del mes: la quincenal del turno de antes acaba el 10 y la del nuevo empieza
     * el 11. Se paga la cuota, no las cestas recogidas.
     */
    public function testUnCambioDeTurnoAMitadPagaLaCuotaEntera(): void
    {
        $rosa = self::partner('Rosa');
        $shares = [
            self::share($rosa, BasketShare::ID_BIWEEKLY, start: '2025-03-01', end: '2026-10-10', active: false),
            self::share($rosa, BasketShare::ID_BIWEEKLY, start: '2026-10-11'),
        ];

        $rosa = self::of(MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-10-01'), self::october(), $shares, self::schedule(), [], [])->getStatements(), $rosa);

        $this->assertCount(1, $rosa->getLines(), 'La del turno nuevo cuenta desde noviembre.');
        $this->assertSame('60.00', $rosa->getTotal());
        $this->assertFalse($rosa->getLines()[0]->isPartial());
    }

    /**
     * Un alta a mitad de un mes de cinco viernes paga las cestas que recibe, cada una a su
     * parte del mes, y nunca más que el mes: la semanal, tres de cinco; la quincenal, una
     * cesta de dos o las dos aunque reciba una de más; la mensual, entera si su cesta cae
     * después del alta.
     */
    public function testUnAltaAMitadPagaLasCestasQueRecibe(): void
    {
        $sara = self::partner('Sara');     // semanal desde el 12: el 16, el 23 y el 30
        $tomas = self::partner('Tomás');   // quincenal desde el 5; su turno es el del 2: el 16 y el 30
        $ulises = self::partner('Ulises'); // mensual desde el 5; su cesta es la del 9
        $vera = self::partner('Vera');     // quincenal desde el 3 con una cesta de más: tres cestas
        $wanda = self::partner('Wanda');   // quincenal desde el 20 con sólo la cesta del 30
        $shares = [
            self::withShareId(self::share($sara, BasketShare::ID_WEEKLY, start: '2026-10-12'), 1),
            self::withShareId(self::share($tomas, BasketShare::ID_BIWEEKLY, start: '2026-10-05'), 2),
            self::withShareId(self::share($ulises, BasketShare::ID_MONTHLY, start: '2026-10-05'), 3),
            self::withShareId(self::share($vera, BasketShare::ID_BIWEEKLY, start: '2026-10-03'), 4),
            self::withShareId(self::share($wanda, BasketShare::ID_BIWEEKLY, start: '2026-10-20'), 5),
        ];
        $deliveries = [2 => ['2026-10-16', '2026-10-30'], 3 => ['2026-10-09'], 4 => ['2026-10-09', '2026-10-23', '2026-10-30'], 5 => ['2026-10-30']];

        $statements = MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-10-01'), self::october(), $shares, self::schedule(), [], [], deliveries: $deliveries)->getStatements();

        $line = self::of($statements, $sara)->getLines()[0];
        $this->assertSame('60.00', $line->getTotal(), 'Tres cestas de cinco.');
        $this->assertSame('3 de 5 semanas', $line->getPartLabel());
        $this->assertSame('60.00', self::of($statements, $tomas)->getTotal(), 'Dos cestas de dos: el mes entero de una quincenal a 60.');
        $this->assertSame('30.00', self::of($statements, $ulises)->getTotal(), 'La mensual entera.');
        $this->assertSame('60.00', self::of($statements, $vera)->getTotal(), 'La tercera cesta no se cobra.');
        $this->assertSame('30.00', self::of($statements, $wanda)->getTotal(), 'Una cesta de dos.');
    }

    /**
     * Una cesta más a mitad de mes no se cobra hasta el mes siguiente (el aumento a
     * mitad va con un ajuste). Una cesta que se deja sin otra a cambio paga el mes entero.
     */
    public function testUnaCestaDeMasEsperaYUnaQueSeDejaPagaElMesEntero(): void
    {
        $vera = self::partner('Vera');
        $wally = self::partner('Wally');
        $shares = [
            self::share($vera, BasketShare::ID_WEEKLY, start: '2024-01-01'),
            self::share($vera, BasketShare::ID_WEEKLY, start: '2026-08-12'),
            self::share($wally, BasketShare::ID_WEEKLY, start: '2024-01-01', end: '2026-08-14', active: false),
        ];

        $statements = MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-08-01'), self::weeks(), $shares, self::schedule(), [], [])->getStatements();

        $this->assertCount(1, self::of($statements, $vera)->getLines());
        $this->assertSame('100.00', self::of($statements, $vera)->getTotal());
        $this->assertSame('100.00', self::of($statements, $wally)->getTotal(), 'Se va el 14: paga agosto entero.');
        $this->assertSame('4 de 4 semanas', self::of($statements, $wally)->getLines()[0]->getPartLabel());
    }

    /**
     * Una baja y su vuelta en el mismo mes no cortan ningún mes: se paga el de la baja y
     * el de la vuelta, que empieza a pagar el mes siguiente.
     */
    public function testUnaBajaYSuVueltaEnElMismoMesPaganEseMes(): void
    {
        $ana = self::partner('Ana');
        $events = [
            new PartnerEvent($ana, PartnerEvent::TYPE_LEAVE, new \DateTimeImmutable('2026-08-10')),
            new PartnerEvent($ana, PartnerEvent::TYPE_JOIN, new \DateTimeImmutable('2026-08-20')),
        ];

        $fees = MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-08-01'), self::weeks(), [self::share($ana, BasketShare::ID_WEEKLY, start: '2024-01-01')], self::schedule(), [], $events);

        $this->assertSame('100.00', self::of($fees->getStatements(), $ana)->getTotal());
    }

    /**
     * Una cesta que termina antes del primer reparto del mes no ha recogido nada ese mes:
     * no se cobra. Si ya recogió alguna, se paga entera (la regla de quien la deja).
     */
    public function testUnaCestaQueSeDejaAntesDelPrimerRepartoNoPagaEseMes(): void
    {
        $ana = self::partner('Ana');
        $bea = self::partner('Bea');
        $shares = [
            self::share($ana, BasketShare::ID_WEEKLY, start: '2024-01-01', end: '2026-08-03', active: false),
            self::share($bea, BasketShare::ID_WEEKLY, start: '2024-01-01', end: '2026-08-07', active: false),
        ];

        $statements = MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-08-01'), self::weeks(), $shares, self::schedule(), [], [])->getStatements();

        $this->assertCount(1, $statements);
        $this->assertSame('100.00', self::of($statements, $bea)->getTotal(), 'Recogió el 7: el mes entero.');
    }

    /**
     * Un hogar con una cesta de todo el mes y otra que entra a mitad (de otra persona
     * de la familia): paga la primera entera y la segunda por las cestas que recibe, en
     * el mismo recibo.
     */
    public function testUnHogarConUnaCestaDeTodoElMesYUnAltaAMitadPagaLasDos(): void
    {
        $ana = self::partner('Ana');
        $pablo = self::partner('Pablo', $ana);
        $shares = [
            self::share($ana, BasketShare::ID_WEEKLY, start: '2024-01-01'),
            self::share($pablo, BasketShare::ID_WEEKLY, start: '2026-08-12'),
        ];

        $statements = MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-08-01'), self::weeks(), $shares, self::schedule(), [], [])->getStatements();

        $this->assertCount(1, $statements);
        $this->assertSame('175.00', self::of($statements, $ana)->getTotal(), '100 de Ana y 3 cestas de 4 de Pablo (75).');
    }

    /** Sin semanas de reparto dadas de alta no hay nada que prorratear: nadie paga. */
    public function testSinSemanasNoHayCuotas(): void
    {
        $fees = MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-08-01'), [], [self::share(self::partner('Ana'), BasketShare::ID_WEEKLY)], self::schedule(), [], []);

        $this->assertSame([], $fees->getStatements());
    }

    /**
     * Trabajadorx con ficha de socix, como sale de la base: alta, baja y la decisión
     * sobre su cesta, con lo que esté a null si no se ha rellenado.
     */
    private static function worker(Partner $partner, string $hire, ?string $leave = null, ?WorkerLeaveBasket $after = null, ?string $giftUntil = null): Worker
    {
        return (new Worker())
            ->setName($partner->getName())
            ->setHireDate(new \DateTimeImmutable($hire))
            ->setLeaveDate($leave !== null ? new \DateTimeImmutable($leave) : null)
            ->setPartner($partner)
            ->setBasketAfterLeave($after)
            ->setBasketGiftUntil($giftUntil !== null ? new \DateTimeImmutable($giftUntil) : null);
    }

    /** Con mandato, para que lo único que pueda fallar sea lo de la cesta de trabajador. */
    private static function withMandate(Partner $partner): Partner
    {
        return $partner->setIban('ES9121000418450200051332')->setMandateReference('CUOTA 1')->setMandateSignedOn(new \DateTimeImmutable('2022-11-01'));
    }

    /** @param list<Worker> $workers */
    private static function fees(array $shares, array $workers): array
    {
        return MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-08-01'), self::weeks(), $shares, self::schedule(), [], [], [], [], $workers)->getStatements();
    }

    /**
     * Quien trabaja todo el mes no paga nada, ni verdura ni huevos, y no es un recibo
     * que falle: no hay recibo. Ni siquiera hace falta que tenga mandato.
     */
    public function testQuienTrabajaNoPagaSuCesta(): void
    {
        $alba = self::partner('Alba');
        $fees = MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-08-01'), self::weeks(), [self::share($alba, BasketShare::ID_WEEKLY, eggAmount: 2, eggPeriod: EggPeriod::ID_WEEKLY)], self::schedule(), [], [], [], [], [self::worker($alba, '2017-06-09')]);
        $statement = self::of($fees->getStatements(), $alba);

        $this->assertSame('0.00', $statement->getTotal());
        $this->assertTrue($statement->getLines()[0]->isFree());
        $this->assertSame(4, $statement->getLines()[0]->freeWeeks);
        $this->assertTrue($statement->isFree());
        $this->assertSame([], $statement->getProblems(), 'Sin mandato y a 0 €, pero no es un problema.');
        $this->assertSame([], $fees->getChargeable());
        $this->assertSame(0, $fees->getBasketTotals()->vegCents, 'Lo regalado no es ingreso.');
    }

    /** Quien entra a trabajar a mitad de mes paga las semanas de antes, y el desglose lo explica. */
    public function testQuienEntraAMitadDeMesPagaLasSemanasDeAntes(): void
    {
        $alba = self::withMandate(self::partner('Alba'));
        $statement = self::of(self::fees([self::share($alba, BasketShare::ID_WEEKLY)], [self::worker($alba, '2026-08-12')]), $alba);

        $this->assertSame('25.00', $statement->getTotal(), 'Sólo la semana del 7.');
        $this->assertSame(3, $statement->getLines()[0]->freeWeeks);
        $this->assertTrue($statement->needsBreakdown());
        $this->assertTrue($statement->isChargeable());
    }

    /**
     * Quien se va y nadie decide qué pasa con su cesta: las semanas que trabajó son
     * gratis, las de después se calculan, pero la cuota no se cobra hasta decidirlo.
     */
    public function testUnaBajaSinDecidirNoSeCobra(): void
    {
        $alba = self::withMandate(self::partner('Alba'));
        $statement = self::of(self::fees([self::share($alba, BasketShare::ID_WEEKLY)], [self::worker($alba, '2020-01-01', '2026-08-17')]), $alba);

        $this->assertSame('50.00', $statement->getTotal(), 'Gratis el 7 y el 14; el 21 y el 28, sin decidir.');
        $this->assertSame(2, $statement->getLines()[0]->undecidedWeeks);
        $this->assertFalse($statement->isChargeable());
        $this->assertStringContainsString('decidir', $statement->getProblems()[0]);
    }

    /** Tras la baja, o la paga como cualquiera o se le regala, sin fin o hasta un día. */
    public function testTrasLaBajaLaPagaOSeLeRegala(): void
    {
        $paga = self::withMandate(self::partner('Paga'));
        $hasta = self::withMandate(self::partner('Hasta'));
        $siempre = self::partner('Siempre');
        $statements = self::fees(
            [self::share($paga, BasketShare::ID_WEEKLY), self::share($hasta, BasketShare::ID_WEEKLY), self::share($siempre, BasketShare::ID_WEEKLY)],
            [
                self::worker($paga, '2020-01-01', '2026-08-17', WorkerLeaveBasket::Paid),
                self::worker($hasta, '2020-01-01', '2026-08-17', WorkerLeaveBasket::Gift, '2026-08-24'),
                self::worker($siempre, '2020-01-01', '2026-08-17', WorkerLeaveBasket::Gift),
            ],
        );

        $this->assertSame('50.00', self::of($statements, $paga)->getTotal());
        $this->assertTrue(self::of($statements, $paga)->isChargeable());
        $this->assertSame('25.00', self::of($statements, $hasta)->getTotal(), 'Regalo hasta el 24: sólo paga el 28.');
        $this->assertTrue(self::of($statements, $hasta)->isChargeable());
        $this->assertTrue(self::of($statements, $siempre)->isFree());
    }

    /** Un ajuste que suma convierte la cuota gratis en un recibo normal: lo de más sí se cobra. */
    public function testUnaAportacionSobreLaCestaGratisSeCobra(): void
    {
        $alba = self::withMandate(self::partner('Alba'));
        $statement = self::of(MonthlyFeeCalculator::compute(
            new \DateTimeImmutable('2026-08-01'), self::weeks(), [self::share($alba, BasketShare::ID_WEEKLY)], self::schedule(),
            [new FeeAdjustment($alba, '10', 'aporta a la RSP', new \DateTimeImmutable('2026-08-01'), null)], [], [], [], [self::worker($alba, '2017-06-09')],
        )->getStatements(), $alba);

        $this->assertFalse($statement->isFree());
        $this->assertSame('10.00', $statement->getTotal());
        $this->assertTrue($statement->isChargeable());
    }

    /**
     * En diciembre, con mantenimiento: quien trabaja y no paga ninguna cesta tampoco paga
     * las cuotas de socix, aunque acabe de entrar; quien tras la baja la paga, sí; y si en
     * su familia hay otra cesta que se paga, el hogar paga el mantenimiento una vez.
     */
    public function testQuienTrabajaNoPagaCuotasDeSocixSiNoPagaCesta(): void
    {
        $dec = ['2026-12-04', '2026-12-11', '2026-12-18', '2026-12-25'];
        $weeks = array_map(static fn (string $d): \DateTimeImmutable => new \DateTimeImmutable($d), $dec);
        $schedule = new FeeSchedule([
            new FeeRate(FeeConcept::VegWeekly, '100', new \DateTimeImmutable('2026-01-01'), null),
            new FeeRate(FeeConcept::MembershipSignup, '25', new \DateTimeImmutable('2026-01-01'), null),
            new FeeRate(FeeConcept::MembershipUpkeep, '25', new \DateTimeImmutable('2026-01-01'), null),
        ]);
        $alba = self::withIdOn(self::partner('Alba'), 1);                      // trabaja; nueva, sin mandato
        $paga = self::withIdOn(self::withMandate(self::partner('Paga')), 2);    // se fue y la paga
        $hogar = self::withIdOn(self::withMandate(self::partner('Hogar')), 3);  // paga su semanal
        $iris = self::withIdOn(self::partner('Iris', $hogar), 4);               // de la familia de Hogar; trabaja
        $shares = [
            self::share($alba, BasketShare::ID_WEEKLY, start: '2026-12-01'),
            self::share($paga, BasketShare::ID_WEEKLY),
            self::share($iris, BasketShare::ID_WEEKLY),
            self::share($hogar, BasketShare::ID_WEEKLY),
        ];
        $workers = [
            self::worker($alba, '2026-11-15'),
            self::worker($paga, '2020-01-01', '2026-11-30', WorkerLeaveBasket::Paid),
            self::worker($iris, '2019-03-01'),
        ];
        $fees = MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-12-01'), $weeks, $shares, $schedule, [], [], [], [1], $workers);
        $concepts = static fn (FeeStatement $s): array => array_map(static fn (FeeCharge $c): string => $c->concept->value, $s->getCharges());

        $albaFees = self::of($fees->getStatements(), $alba);
        $this->assertSame([], $albaFees->getCharges(), 'Ni inscripción ni mantenimiento.');
        $this->assertTrue($albaFees->isFree());
        $this->assertSame([], $albaFees->getProblems(), 'Sin mandato, pero no hay nada que cobrar.');
        $this->assertSame([FeeConcept::MembershipUpkeep->value], $concepts(self::of($fees->getStatements(), $paga)));
        $this->assertSame('125.00', self::of($fees->getStatements(), $paga)->getTotal());
        $household = self::of($fees->getStatements(), $hogar);
        $this->assertSame([FeeConcept::MembershipUpkeep->value], $concepts($household), 'Un mantenimiento por hogar, aunque Iris no pague su cesta.');
        $this->assertSame('125.00', $household->getTotal(), 'La semanal de Hogar y el mantenimiento; la de Iris, gratis.');
    }

    /**
     * En diciembre, con mantenimiento: quien su ficha dice que no paga (convenio, reparto)
     * no lleva cuotas de socix aunque reciba cesta y sea alta nueva; quien paga, sí.
     */
    public function testQuienNoPagaNoLlevaCuotasDeSocix(): void
    {
        $dec = ['2026-12-04', '2026-12-11', '2026-12-18', '2026-12-25'];
        $weeks = array_map(static fn (string $d): \DateTimeImmutable => new \DateTimeImmutable($d), $dec);
        $schedule = new FeeSchedule([
            new FeeRate(FeeConcept::VegBiweekly, '55', new \DateTimeImmutable('2026-01-01'), null),
            new FeeRate(FeeConcept::MembershipSignup, '25', new \DateTimeImmutable('2026-01-01'), null),
            new FeeRate(FeeConcept::MembershipUpkeep, '25', new \DateTimeImmutable('2026-01-01'), null),
        ]);
        $rsp = self::withIdOn(self::partner('Convenio'), 1);
        $rsp->setPaymentMethod(PartnerPaymentMethod::NotCharged)->setPaymentNote('Convenio: su cesta la pagan los donantes');
        $paga = self::withIdOn(self::withMandate(self::partner('Paga')), 2);
        $shares = [
            self::share($rsp, BasketShare::ID_BIWEEKLY, start: '2026-11-12'),
            self::share($paga, BasketShare::ID_BIWEEKLY, start: '2026-11-12'),
        ];
        $fees = MonthlyFeeCalculator::compute(new \DateTimeImmutable('2026-12-01'), $weeks, $shares, $schedule, [], [], [], [1, 2]);

        $convenio = self::of($fees->getStatements(), $rsp);
        $this->assertTrue($convenio->isNotCharged());
        $this->assertSame([], $convenio->getCharges(), 'Ni inscripción ni mantenimiento.');
        $this->assertSame([], $convenio->getProblems());
        $paying = self::of($fees->getStatements(), $paga);
        $this->assertFalse($paying->isNotCharged());
        $this->assertCount(2, $paying->getCharges(), 'Quien paga lleva inscripción y mantenimiento.');
    }

    /** Pagarla no tiene «hasta»: elegirlo borra la fecha del regalo, y sin regalo no se guarda. */
    public function testPagarlaNoTieneFechaDeRegalo(): void
    {
        $worker = self::worker(self::partner('Alba'), '2020-01-01', '2026-08-17', WorkerLeaveBasket::Gift, '2026-12-31');
        $worker->setBasketAfterLeave(WorkerLeaveBasket::Paid);
        $this->assertNull($worker->getBasketGiftUntil());

        $worker->setBasketGiftUntil(new \DateTimeImmutable('2026-12-31'));
        $this->assertNull($worker->getBasketGiftUntil());
    }
}
