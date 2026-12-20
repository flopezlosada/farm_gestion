<?php

namespace App\Tests\Repository;

use App\Entity\Partner;
use App\Entity\Remittance;
use App\Entity\RemittanceLine;
use App\Repository\RemittanceRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\Proxy;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Las consultas de las remesas contra la base. Periodos en 2097 y un prefijo de
 * mandato propio para no cruzarse con nada.
 */
class RemittanceRepositoryTest extends KernelTestCase
{
    private const PREFIX = 'REPOTEST MENSUAL';

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ($em->getRepository(Remittance::class)->findAll() as $remittance) {
            if ($remittance->getPeriod()->format('Y') === '2097') {
                $em->remove($remittance);
            }
        }
        $em->flush();
        parent::tearDown();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function repo(): RemittanceRepository
    {
        return static::getContainer()->get(RemittanceRepository::class);
    }

    /** @param list<string> $mandates */
    private function imported(string $period, array $mandates, ?Partner $partner = null): Remittance
    {
        $lines = array_map(static fn (string $m): RemittanceLine => (new RemittanceLine())
            ->setPartner($partner)->setDebtorName('SOCIX ' . $m)->setIban('ES9121000418450200051332')
            ->setMandateReference($m)->setMandateSignedOn(new \DateTimeImmutable('2022-11-01'))
            ->setDebitReference($m . ' ' . $period)->setSequenceType('RCUR')->setAmount('50.00'), $mandates);
        $remittance = Remittance::fromImport(Remittance::KIND_BASKET, new \DateTimeImmutable($period . '-01'), 'Recibos ' . $period, 'x.xlsx', $lines, null);
        $this->em()->persist($remittance);
        $this->em()->flush();

        return $remittance;
    }

    /**
     * Una remesa de cuota de socix cuenta para el semestre sólo si ya se envió o se
     * importó, y sólo si su mes de cobro cae dentro: un borrador, o una de otro semestre o
     * de otro tipo, no apagan el aviso.
     */
    public function testExisteUnaRemesaDeCuotaDeSocixEnElSemestreSoloSiNoEsBorrador(): void
    {
        $draft = new Remittance(Remittance::KIND_MEMBERSHIP, new \DateTimeImmutable('2097-02-01'), 'Borrador', Remittance::SOURCE_APP, null);
        $this->em()->persist($draft);
        $this->em()->flush();
        $first = new \DateTimeImmutable('2097-01-01');
        $last = new \DateTimeImmutable('2097-06-01');

        $this->assertFalse($this->repo()->existsBetween(Remittance::KIND_MEMBERSHIP, $first, $last), 'Un borrador no se ha pasado.');

        $this->imported('2097-03', ['REPOTEST MENSUAL 1']);
        $this->assertFalse($this->repo()->existsBetween(Remittance::KIND_MEMBERSHIP, $first, $last), 'Una remesa de cestas no es la cuota de socix.');

        $sent = Remittance::fromImport(Remittance::KIND_MEMBERSHIP, new \DateTimeImmutable('2097-07-01'), 'Julio', 'x.xlsx', [], null);
        $this->em()->persist($sent);
        $this->em()->flush();
        $this->assertFalse($this->repo()->existsBetween(Remittance::KIND_MEMBERSHIP, $first, $last), 'La de julio es del otro semestre.');
        $this->assertTrue($this->repo()->existsBetween(Remittance::KIND_MEMBERSHIP, new \DateTimeImmutable('2097-07-01'), new \DateTimeImmutable('2097-12-01')));
    }

    /**
     * El mandato nuevo lleva uno más que el mayor usado, aunque haya huecos y aunque
     * el mayor sea de una remesa vieja: el banco prohíbe reutilizar referencias.
     */
    public function testElSiguienteMandatoNoRellenaHuecos(): void
    {
        self::bootKernel();
        $this->imported('2097-01', [self::PREFIX . ' 200', self::PREFIX . ' 214', self::PREFIX . ' 9 BIS']);
        $this->imported('2097-02', [self::PREFIX . ' 200', self::PREFIX . ' 203']);

        $this->assertSame(self::PREFIX . ' 215', $this->repo()->nextMandateReference(self::PREFIX));
        $this->assertSame('REPOTEST_SIN_USAR 1', $this->repo()->nextMandateReference('REPOTEST_SIN_USAR'));
    }

    /**
     * La anterior llega con TODOS sus recibos: con un LIMIT 1 y los recibos en la
     * misma consulta, llegaba con uno solo y la lista de cambios decía que entraba
     * todo el mundo.
     */
    public function testLaAnteriorLlegaConTodosSusRecibos(): void
    {
        self::bootKernel();
        $this->imported('2097-05', ['A 1', 'A 2', 'A 3']);
        $june = $this->imported('2097-06', ['A 1', 'A 2', 'A 3', 'A 4']);
        $this->em()->clear();

        $june = $this->em()->find(Remittance::class, $june->getId());
        $previous = $this->repo()->findLatestOfKind(Remittance::KIND_BASKET, $june->getPeriod());

        $this->assertSame('2097-05', $previous->getPeriod()->format('Y-m'));
        $this->assertCount(3, $previous->getLines());
        $this->assertTrue($this->repo()->existsFor(Remittance::KIND_BASKET, new \DateTimeImmutable('2097-06-20')));
        $this->assertFalse($this->repo()->existsFor(Remittance::KIND_MEMBERSHIP, new \DateTimeImmutable('2097-06-20')));
    }

    /**
     * Una cesta nueva o un cambio de cesta empieza como pronto el mes siguiente a la
     * última remesa de cuotas MANDADA: ni un borrador ni una remesa de otro tipo cuentan.
     */
    public function testElPrimerMesSinCobrarEsElSiguienteALaUltimaRemesaMandada(): void
    {
        self::bootKernel();
        $this->imported('2097-04', ['C 1']);
        $this->imported('2097-05', ['C 1']);
        $this->em()->persist(new Remittance(Remittance::KIND_BASKET, new \DateTimeImmutable('2097-09-01'), 'Borrador de septiembre', Remittance::SOURCE_APP, null));
        $this->em()->persist(Remittance::fromImport(Remittance::KIND_MEMBERSHIP, new \DateTimeImmutable('2097-11-01'), 'Inscripciones', 'x.xlsx', [], null));
        $this->em()->flush();

        $this->assertSame('2097-06-01', $this->repo()->firstUnchargedBasketMonth()?->format('Y-m-d'));
    }

    /**
     * La ficha y la revisión leen el socix de cada recibo: tienen que llegar cargados
     * en la misma consulta, no uno por recibo. Con una nula (la primera de su tipo no
     * tiene anterior) no falla.
     */
    public function testCargaLosRecibosConSuSocixDeUnaVez(): void
    {
        self::bootKernel();
        $partner = $this->em()->getRepository(Partner::class)->findOneBy([], ['id' => 'ASC']);
        $this->assertNotNull($partner, 'db_test necesita al menos un socix de las fixtures.');
        $remittance = $this->imported('2097-07', ['B 1', 'B 2'], $partner);
        $this->em()->clear();

        $remittance = $this->em()->find(Remittance::class, $remittance->getId());
        $this->repo()->loadLinesWithPartners($remittance, null);

        $this->assertTrue($remittance->getLines()->isInitialized());
        foreach ($remittance->getLines() as $line) {
            $loaded = $line->getPartner();
            $this->assertFalse($loaded instanceof Proxy && !$loaded->__isInitialized(), 'El socix del recibo tiene que venir ya cargado.');
        }
    }

    /**
     * El grupo de consumo admite varias remesas en un mes, numeradas; el resto de tipos,
     * una: la base lo impide.
     */
    public function testElGrupoDeConsumoAdmiteVariasRemesasEnUnMesYElRestoUna(): void
    {
        self::bootKernel();
        $month = new \DateTimeImmutable('2097-05-01');
        $this->assertSame(1, $this->repo()->nextConsumerGroupSequence($month));

        foreach ([1, 2] as $sequence) {
            $this->em()->persist(new Remittance(Remittance::KIND_CONSUMER_GROUP, $month, 'GC ' . $sequence, Remittance::SOURCE_APP, null, $sequence));
        }
        $this->em()->flush();

        $this->assertSame(3, $this->repo()->nextConsumerGroupSequence($month));
        $this->assertSame(1, $this->repo()->nextConsumerGroupSequence(new \DateTimeImmutable('2097-06-01')), 'Cada mes empieza en 1.');

        $this->em()->persist(new Remittance(Remittance::KIND_BASKET, $month, 'Cuotas 1', Remittance::SOURCE_APP, null));
        $this->em()->flush();
        $this->em()->persist(new Remittance(Remittance::KIND_BASKET, $month, 'Cuotas 2', Remittance::SOURCE_APP, null));
        $rejected = false;
        try {
            $this->em()->flush();
        } catch (UniqueConstraintViolationException) {
            $rejected = true;
            // Tras el error el gestor queda cerrado: uno nuevo para limpiar al acabar.
            static::getContainer()->get('doctrine')->resetManager();
        }
        $this->assertTrue($rejected, 'Dos remesas de cuotas del mismo mes serían cobrar dos veces.');
    }
}
