<?php

namespace App\Tests\Service\Staff;

use App\Service\Staff\PanelItem;
use PHPUnit\Framework\TestCase;

class PanelItemTest extends TestCase
{
    public function testGuardaLoQueSeLePasa(): void
    {
        $item = new PanelItem('Registro de octubre sin aprobar', null, '/gestion/staff/close', '2', 'terra');

        $this->assertSame('Registro de octubre sin aprobar', $item->title);
        $this->assertNull($item->detail);
        $this->assertSame('terra', $item->tone);
    }

    public function testRechazaUnTonoQueLaPlantillaNoPinta(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PanelItem('x', null, '/', '1', 'rojo');
    }
}
