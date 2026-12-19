<?php

namespace App\Entity;

use ADesigns\CalendarBundle\Entity\EventEntity as CalendarEventEntity;
use Symfony\Component\Routing\RouterInterface;

/**
 * Adapter para mostrar un día de reparto como evento en el calendario. Al
 * pinchar se abre la pantalla de reparto de ese ciclo (Basket) en el primer
 * nodo que reparte ese día.
 *
 * Marrón terracota para diferenciarlo del resto de eventos de granja.
 */
class BasketDeliveryEntity extends CalendarEventEntity
{
    protected $bgColor = '#A8553A';

    /**
     * @param RouterInterface $router        Genera el enlace al reparto.
     * @param int             $basketId      Ciclo semanal al que pertenece el reparto.
     * @param int             $nodeId        Nodo al que lleva el enlace.
     * @param string          $title         Texto del evento.
     * @param \DateTime       $startDatetime Día físico del reparto.
     */
    public function __construct(RouterInterface $router, int $basketId, int $nodeId, string $title, \DateTime $startDatetime)
    {
        parent::__construct($title, $startDatetime, null, true);
        $this->setId($basketId);
        $this->url = $router->generate('delivery_by_node', ['nodeId' => $nodeId, 'basketId' => $basketId]);
    }
}
