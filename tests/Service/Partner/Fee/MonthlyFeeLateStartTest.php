<?php

namespace App\Tests\Service\Partner\Fee;

use App\Entity\Basket;
use App\Entity\BasketShare;
use App\Entity\FeeConcept;
use App\Entity\Partner;
use App\Entity\PartnerBasketShare;
use App\Service\Partner\Fee\FeeCharge;
use App\Service\Partner\Fee\MonthlyFeeCalculator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * El alta a mitad de mes, contra db_test: no paga nada ese mes y empieza a pagar el
 * siguiente, con su inscripción. Vale para cualquier modalidad.
 *
 * Marzo y abril de 2094, que nadie más usa (db_test no deshace entre tests): viernes 5,
 * 12, 19 y 26 de marzo y 2 de abril. Todo empieza después del día 5. Socixs sin grupo,
 * que reparten el viernes.
 */
class MonthlyFeeLateStartTest extends KernelTestCase
{
    private const FRIDAYS = ['2094-03-05', '2094-03-12', '2094-03-19', '2094-03-26', '2094-04-02', '2094-04-09'];

    /** @var list<object> Lo creado, para borrarlo al acabar. */
    private array $created = [];

    protected function tearDown(): void
    {
        $em = $this->em();
        foreach (array_reverse($this->created) as $row) {
            $em->remove($row);
        }
        $em->flush();

        parent::tearDown();
    }

    public function testUnAltaAMitadEmpiezaAPagarElMesSiguienteConSuInscripcion(): void
    {
        foreach (self::FRIDAYS as $friday) {
            $this->basket($friday);
        }
        $weekly = $this->partner('ZZTEST Semanal', BasketShare::ID_WEEKLY, '2094-03-10');
        $biweekly = $this->partner('ZZTEST Quincenal', BasketShare::ID_BIWEEKLY, '2094-03-10');
        $monthly = $this->partner('ZZTEST Mensual', BasketShare::ID_MONTHLY, '2094-03-20', dayMonthOrder: 3);
        $calculator = static::getContainer()->get(MonthlyFeeCalculator::class);

        $march = $calculator->forMonth(new \DateTimeImmutable('2094-03-01'));
        foreach ([$weekly, $biweekly, $monthly] as $partner) {
            $this->assertNull($march->forPartner($partner), 'Empieza a mitad de marzo: este mes no paga nada.');
        }

        $april = $calculator->forMonth(new \DateTimeImmutable('2094-04-01'));
        foreach ([$weekly, $biweekly, $monthly] as $partner) {
            $statement = $april->forPartner($partner);
            $this->assertNotNull($statement, 'En abril ya paga.');
            $this->assertSame([FeeConcept::MembershipSignup], array_map(static fn (FeeCharge $c): FeeConcept => $c->concept, $statement->getCharges()), 'Su primer mes de pago: paga la inscripción.');
        }
        $this->assertSame([2, 2], [$april->forPartner($weekly)->getLines()[0]->weeks, $april->forPartner($weekly)->getLines()[0]->monthWeeks], 'La semanal paga el mes entero.');
    }

    private function partner(string $name, int $basketShare, string $start, ?int $dayMonthOrder = null): Partner
    {
        $em = $this->em();
        $partner = (new Partner())->setname($name);
        $em->persist($partner);
        $share = new PartnerBasketShare();
        $share->setPartner($partner);
        $share->setBasketShare($em->getRepository(BasketShare::class)->find($basketShare));
        $share->setIsActive(true);
        $share->setAmount(1);
        $share->setStartDate(new \DateTime($start));
        $share->setDayMonthOrder($dayMonthOrder);
        $em->persist($share);
        $em->flush();
        array_push($this->created, $partner, $share);

        return $partner;
    }

    private function basket(string $date): Basket
    {
        $basket = new Basket();
        $basket->setDate(new \DateTime($date));
        $basket->setWeek((int) (new \DateTime($date))->format('W'));
        $basket->setAmount(1);
        $this->em()->persist($basket);
        $this->em()->flush();
        $this->created[] = $basket;

        return $basket;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }
}
