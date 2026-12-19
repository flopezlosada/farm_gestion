<?php

namespace App\Tests\Service\Delivery;

use App\Entity\Basket;
use App\Entity\DeliveryException;
use App\Entity\Node;
use App\Repository\DeliveryExceptionRepository;
use App\Service\Delivery\NodeDeliveryDate;
use PHPUnit\Framework\TestCase;

/**
 * Unit test del NodeDeliveryDate. Verifica el cálculo de fecha física por
 * nodo, la alternancia de semanas operativas en nodos biweekly y el
 * override por excepciones de calendario.
 *
 * Sub-fase 8.8b (2026-05-26). Excepciones añadidas en 8.8d (2026-05-27).
 */
class NodeDeliveryDateTest extends TestCase
{
    private NodeDeliveryDate $resolver;

    protected function setUp(): void
    {
        // Por defecto, sin excepciones de calendario: el resolver se
        // comporta según el calendario teórico (día + cadencia).
        $this->resolver = $this->makeResolver(null);
    }

    public function testTorremochaWeeklyDevuelveMismoViernes(): void
    {
        $node = $this->makeNode('Torremocha', 5, Node::CADENCE_WEEKLY);
        $basket = $this->makeBasket('2026-05-08'); // viernes

        $physical = $this->resolver->physicalDateFor($basket, $node);

        $this->assertNotNull($physical);
        $this->assertSame('2026-05-08', $physical->format('Y-m-d'));
    }

    public function testCascorroMiercolesPreviasFuncionaParaSemanaConAncla(): void
    {
        $node = $this->makeNode('Cascorro', 3, Node::CADENCE_BIWEEKLY, '2026-05-06');
        $basket = $this->makeBasket('2026-05-08'); // viernes-ciclo del ancla

        $physical = $this->resolver->physicalDateFor($basket, $node);

        $this->assertNotNull($physical);
        $this->assertSame('2026-05-06', $physical->format('Y-m-d'));
    }

    public function testCascorroNoRepartLaSemanaSiguiente(): void
    {
        $node = $this->makeNode('Cascorro', 3, Node::CADENCE_BIWEEKLY, '2026-05-06');
        $basket = $this->makeBasket('2026-05-15'); // 1 semana después del ancla → impar

        $physical = $this->resolver->physicalDateFor($basket, $node);

        $this->assertNull($physical, 'Una semana impar respecto al ancla no debe repartir.');
    }

    public function testCascorroRepartIDosSemanasDespues(): void
    {
        $node = $this->makeNode('Cascorro', 3, Node::CADENCE_BIWEEKLY, '2026-05-06');
        $basket = $this->makeBasket('2026-05-22'); // 2 semanas después → par

        $physical = $this->resolver->physicalDateFor($basket, $node);

        $this->assertNotNull($physical);
        $this->assertSame('2026-05-20', $physical->format('Y-m-d'));
    }

    public function testCascorroFuncionaEnSemanasPreviasAlAncla(): void
    {
        $node = $this->makeNode('Cascorro', 3, Node::CADENCE_BIWEEKLY, '2026-05-06');
        $basket = $this->makeBasket('2026-04-24'); // 2 semanas antes del ancla → par

        $physical = $this->resolver->physicalDateFor($basket, $node);

        $this->assertNotNull($physical);
        $this->assertSame('2026-04-22', $physical->format('Y-m-d'));
    }

    public function testDeliversInBasketAtajoBooleano(): void
    {
        $node = $this->makeNode('Cascorro', 3, Node::CADENCE_BIWEEKLY, '2026-05-06');

        $this->assertTrue($this->resolver->deliversInBasket($this->makeBasket('2026-05-08'), $node));
        $this->assertFalse($this->resolver->deliversInBasket($this->makeBasket('2026-05-15'), $node));
    }

    public function testNodoBiweeklySinAnchorLanzaExcepcion(): void
    {
        $node = $this->makeNode('Roto', 3, Node::CADENCE_BIWEEKLY);

        $this->expectException(\LogicException::class);
        $this->resolver->physicalDateFor($this->makeBasket('2026-05-08'), $node);
    }

    public function testDiasPosterioresAlViernes(): void
    {
        $node = $this->makeNode('Fantasia', 6, Node::CADENCE_WEEKLY); // sábado
        $basket = $this->makeBasket('2026-05-08'); // viernes

        $physical = $this->resolver->physicalDateFor($basket, $node);

        $this->assertNotNull($physical);
        $this->assertSame('2026-05-09', $physical->format('Y-m-d'));
    }

    public function testExcepcionQueCancelaDevuelveNull(): void
    {
        $node = $this->makeNode('Torremocha', 5, Node::CADENCE_WEEKLY);
        $basket = $this->makeBasket('2026-12-25'); // viernes de Navidad

        $exception = new DeliveryException();
        $exception->setBasket($basket);
        $exception->setShiftedDate(null); // sin reparto

        $resolver = $this->makeResolver($exception);

        $this->assertNull($resolver->physicalDateFor($basket, $node));
        $this->assertFalse($resolver->deliversInBasket($basket, $node));
    }

    public function testExcepcionQueTrasladaDevuelveLaFechaMovida(): void
    {
        $node = $this->makeNode('Torremocha', 5, Node::CADENCE_WEEKLY);
        $basket = $this->makeBasket('2026-12-25'); // viernes festivo

        $exception = new DeliveryException();
        $exception->setBasket($basket);
        $exception->setShiftedDate(new \DateTimeImmutable('2026-12-23')); // se adelanta al miércoles

        $resolver = $this->makeResolver($exception);

        $physical = $resolver->physicalDateFor($basket, $node);

        $this->assertNotNull($physical);
        $this->assertSame('2026-12-23', $physical->format('Y-m-d'));
    }

    public function testCierreGlobalDesplazaLaCadenciaBiweekly(): void
    {
        // Cascorro (anchor 6-may) sin cierres repartiría 6, 20, 3-jun. Con un
        // cierre global intermedio (festivo: no reparte nadie), la cadencia se
        // corre una semana: pasa a repartir 13-may, 27-may...
        $node = $this->makeNode('Cascorro', 3, Node::CADENCE_BIWEEKLY, '2026-05-06');
        $resolver = $this->makeResolverWithClosures(1);

        // 15-may (físico 13-may): sin cierre no repartía; con un cierre, sí.
        $physical = $resolver->physicalDateFor($this->makeBasket('2026-05-15'), $node);
        $this->assertNotNull($physical, 'Con un cierre intermedio la cadencia se corre y sí reparte.');
        $this->assertSame('2026-05-13', $physical->format('Y-m-d'));

        // 22-may (físico 20-may): sin cierre repartía; con un cierre, ya no.
        $this->assertNull($resolver->physicalDateFor($this->makeBasket('2026-05-22'), $node));
    }

    /**
     * baselineDateFor es la fecha para CONTAR posiciones mensuales (semántica
     * pegajosa): una CANCELACIÓN conserva la fecha (la semana sigue ocupando
     * su posición) y un TRASLADO tampoco la mueve: el mes que cuenta es el del
     * día normal de reparto del nodo.
     */
    public function testBaselineDateForConservaLaFechaAnteCancelacion(): void
    {
        $node = $this->makeNode('Torremocha', 5, Node::CADENCE_WEEKLY);
        $basket = $this->makeBasket('2026-12-25');

        $exception = new DeliveryException();
        $exception->setBasket($basket);
        $exception->setShiftedDate(null); // cancelación

        $resolver = $this->makeResolver($exception);

        $baseline = $resolver->baselineDateFor($basket, $node);
        $this->assertNotNull($baseline, 'La semana cancelada sigue ocupando su posición.');
        $this->assertSame('2026-12-25', $baseline->format('Y-m-d'));
        $this->assertNull($resolver->physicalDateFor($basket, $node), 'Pero físicamente no reparte.');
    }

    public function testBaselineDateForIgnoraLosTraslados(): void
    {
        $node = $this->makeNode('Torremocha', 5, Node::CADENCE_WEEKLY);
        $basket = $this->makeBasket('2026-12-25');

        $exception = new DeliveryException();
        $exception->setBasket($basket);
        $exception->setShiftedDate(new \DateTimeImmutable('2026-12-23'));

        $resolver = $this->makeResolver($exception);

        $baseline = $resolver->baselineDateFor($basket, $node);
        $this->assertNotNull($baseline);
        $this->assertSame('2026-12-25', $baseline->format('Y-m-d'));
        $this->assertSame('2026-12-23', $resolver->physicalDateFor($basket, $node)->format('Y-m-d'));
    }

    public function testBaselineDateForRespetaLaCadenciaBiweekly(): void
    {
        // Semana fuera de fase del nodo biweekly: no es posición de su mes.
        $node = $this->makeNode('Cascorro', 3, Node::CADENCE_BIWEEKLY, '2026-05-06');

        $this->assertNull($this->resolver->baselineDateFor($this->makeBasket('2026-05-15'), $node));
        $baseline = $this->resolver->baselineDateFor($this->makeBasket('2026-05-22'), $node);
        $this->assertNotNull($baseline);
        $this->assertSame('2026-05-20', $baseline->format('Y-m-d'));
    }

    public function testOperativeDateForIgnoraLosCierres(): void
    {
        // El picker del CRUD usa operativeDateFor (semanas crudas): aunque haya
        // un cierre, NO desplaza la cadencia teórica, a diferencia de
        // physicalDateFor. Es la garantía que justifica separar ambos caminos.
        $node = $this->makeNode('Cascorro', 3, Node::CADENCE_BIWEEKLY, '2026-05-06');
        $resolver = $this->makeResolverWithClosures(1);

        $this->assertNull($resolver->operativeDateFor($this->makeBasket('2026-05-15'), $node));

        $physical = $resolver->operativeDateFor($this->makeBasket('2026-05-22'), $node);
        $this->assertNotNull($physical);
        $this->assertSame('2026-05-20', $physical->format('Y-m-d'));
    }

    /**
     * Un punto mensual sólo abre su semana del mes. El Berrueco (miércoles, 2ª
     * semana) reparte el 2º miércoles y ninguno más.
     */
    public function testNodoMensualSoloRepartEnSuSemanaDelMes(): void
    {
        $node = $this->makeMonthlyNode('El Berrueco', 3, 2);

        // Julio 2026 tiene miércoles 1, 8, 15, 22 y 29.
        $this->assertNull($this->resolver->physicalDateFor($this->makeBasket('2026-07-03'), $node), '1er miércoles: no es su semana.');

        $physical = $this->resolver->physicalDateFor($this->makeBasket('2026-07-10'), $node);
        $this->assertNotNull($physical);
        $this->assertSame('2026-07-08', $physical->format('Y-m-d'));

        $this->assertNull($this->resolver->physicalDateFor($this->makeBasket('2026-07-17'), $node), '3er miércoles: no es su semana.');
    }

    /**
     * "Última semana" es la 5ª en un mes de 5 y la 4ª en uno de 4. Es la razón
     * de que se guarde como índice negativo y no como un 4 fijo.
     */
    public function testNodoMensualUltimaSemanaSigueAlMesTengaCuatroOCinco(): void
    {
        $node = $this->makeMonthlyNode('El Berrueco', 3, Node::MONTHLY_WEEK_LAST);

        // Julio 2026: 5 miércoles, el último el 29.
        $this->assertNull($this->resolver->physicalDateFor($this->makeBasket('2026-07-24'), $node), 'El 4º miércoles no es el último en julio.');
        $julio = $this->resolver->physicalDateFor($this->makeBasket('2026-07-31'), $node);
        $this->assertNotNull($julio);
        $this->assertSame('2026-07-29', $julio->format('Y-m-d'));

        // Octubre 2026: 4 miércoles, el último el 28.
        $octubre = $this->resolver->physicalDateFor($this->makeBasket('2026-10-30'), $node);
        $this->assertNotNull($octubre);
        $this->assertSame('2026-10-28', $octubre->format('Y-m-d'));
    }

    /**
     * La semana se cuenta sobre la FECHA FÍSICA del nodo, no sobre la del
     * Basket. El ciclo del viernes 2-10-2026 se entrega el miércoles 30-09,
     * que es el último miércoles de SEPTIEMBRE.
     */
    public function testNodoMensualCuentaSobreLaFechaFisicaNoLaDelBasket(): void
    {
        $ultima = $this->makeMonthlyNode('El Berrueco', 3, Node::MONTHLY_WEEK_LAST);
        $physical = $this->resolver->physicalDateFor($this->makeBasket('2026-10-02'), $ultima);
        $this->assertNotNull($physical, 'El 30-09 es el último miércoles de septiembre.');
        $this->assertSame('2026-09-30', $physical->format('Y-m-d'));

        $primera = $this->makeMonthlyNode('El Berrueco', 3, 1);
        $this->assertNull(
            $this->resolver->physicalDateFor($this->makeBasket('2026-10-02'), $primera),
            'El 30-09 no es el primer miércoles de ningún mes.'
        );
    }

    /**
     * A diferencia de la alternancia quincenal, un cierre global NO corre la
     * semana de un punto mensual: su posición es del calendario natural, no de
     * una cadena que se desplace. Si esa semana cae en festivo lo resuelve una
     * DeliveryException, no la cadencia.
     */
    public function testCierreGlobalNoDesplazaLaSemanaMensual(): void
    {
        $resolver = $this->makeResolverWithClosures(1);
        $node = $this->makeMonthlyNode('El Berrueco', 3, 2);

        $physical = $resolver->physicalDateFor($this->makeBasket('2026-07-10'), $node);
        $this->assertNotNull($physical, 'Un cierre previo no cambia cuál es el 2º miércoles.');
        $this->assertSame('2026-07-08', $physical->format('Y-m-d'));

        $this->assertNull($resolver->physicalDateFor($this->makeBasket('2026-07-17'), $node));
    }

    /**
     * Mismo guardián que en los quincenales sin ancla: sin semana no hay
     * calendario que calcular, y es preferible el error explícito a repartir
     * en una semana inventada.
     */
    public function testNodoMensualSinSemanaLanzaExcepcion(): void
    {
        $node = $this->makeNode('El Berrueco', 3, Node::CADENCE_MONTHLY);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('monthly_week');

        $this->resolver->physicalDateFor($this->makeBasket('2026-07-10'), $node);
    }

    /**
     * Las otras dos lecturas del calendario (base para el orden mensual y
     * teórica para el picker de excepciones) respetan igual la semana del mes.
     */
    public function testBaselineYOperativeRespetanLaSemanaMensual(): void
    {
        $node = $this->makeMonthlyNode('El Berrueco', 3, 2);

        $this->assertNull($this->resolver->baselineDateFor($this->makeBasket('2026-07-17'), $node));
        $this->assertSame(
            '2026-07-08',
            $this->resolver->baselineDateFor($this->makeBasket('2026-07-10'), $node)?->format('Y-m-d')
        );

        $this->assertNull($this->resolver->operativeDateFor($this->makeBasket('2026-07-17'), $node));
        $this->assertSame(
            '2026-07-08',
            $this->resolver->operativeDateFor($this->makeBasket('2026-07-10'), $node)?->format('Y-m-d')
        );
    }

    /**
     * Construye un NodeDeliveryDate con un repositorio de excepciones
     * simulado que siempre devuelve la excepción dada (o null si no hay).
     *
     * @param DeliveryException|null $exception Excepción a devolver, o null.
     * @return NodeDeliveryDate
     */
    private function makeResolver(?DeliveryException $exception): NodeDeliveryDate
    {
        $repo = $this->createMock(DeliveryExceptionRepository::class);
        $repo->method('findForBasketAndNode')->willReturn($exception);

        return new NodeDeliveryDate($repo);
    }

    /**
     * Resolver cuyo repositorio simula un número fijo de cierres globales
     * cancelados en cualquier rango, y ninguna excepción concreta de nodo.
     *
     * @param int $closures Cierres globales a devolver en countGlobalCancellationsBetween.
     * @return NodeDeliveryDate
     */
    private function makeResolverWithClosures(int $closures): NodeDeliveryDate
    {
        $repo = $this->createMock(DeliveryExceptionRepository::class);
        $repo->method('findForBasketAndNode')->willReturn(null);
        $repo->method('countGlobalCancellationsBetween')->willReturn($closures);

        return new NodeDeliveryDate($repo);
    }

    private function makeNode(string $name, int $weekday, string $cadence, ?string $anchor = null): Node
    {
        $node = new Node();
        $node->setName($name)
            ->setDeliveryWeekday($weekday)
            ->setCadence($cadence);
        if ($anchor !== null) {
            $node->setAnchorDate(new \DateTimeImmutable($anchor));
        }

        return $node;
    }

    /**
     * @param string $name
     * @param int $weekday Día ISO 1=Lunes..7=Domingo.
     * @param int $week Semana del mes: 1, 2, 3 o Node::MONTHLY_WEEK_LAST.
     * @return Node
     */
    private function makeMonthlyNode(string $name, int $weekday, int $week): Node
    {
        return $this->makeNode($name, $weekday, Node::CADENCE_MONTHLY)
            ->setMonthlyWeek($week);
    }

    private function makeBasket(string $isoDate): Basket
    {
        $basket = new Basket();
        $basket->setDate(new \DateTime($isoDate));

        return $basket;
    }
}
