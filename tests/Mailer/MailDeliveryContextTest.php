<?php

namespace App\Tests\Mailer;

use App\Entity\CronRun;
use App\Mailer\MailDeliveryContext;
use App\Mailer\MailOrigin;
use App\Service\Cron\CronRunContext;
use PHPUnit\Framework\TestCase;

/**
 * De dónde sale un correo: del reloj o de una persona.
 */
class MailDeliveryContextTest extends TestCase
{
    /** Una petición web no abre tarea: lo que manda es de una persona. */
    public function testSinTareaEsManual(): void
    {
        $this->assertSame(MailOrigin::Manual, (new MailDeliveryContext(new CronRunContext()))->current());
    }

    public function testUnaTareaDelTickOEDelCrontabEsAutomatica(): void
    {
        foreach ([CronRun::TRIGGER_TICK, CronRun::TRIGGER_SCHEDULE] as $trigger) {
            $cron = new CronRunContext();
            $cron->enter('cron.pickup_reminder', 7, $trigger);

            $this->assertSame(MailOrigin::Automatic, (new MailDeliveryContext($cron))->current(), $trigger);
        }
    }

    /** La misma tarea, pulsada a mano desde la pantalla de ajustes, es de una persona. */
    public function testUnaTareaLanzadaAManoEsManual(): void
    {
        $cron = new CronRunContext();
        $cron->enter('cron.pickup_reminder', 7, CronRun::TRIGGER_MANUAL);

        $this->assertSame(MailOrigin::Manual, (new MailDeliveryContext($cron))->current());
    }

    /** Al salir de la tarea el origen vuelve a deducirse, no se queda pegado. */
    public function testAlSalirDeLaTareaVuelveASerManual(): void
    {
        $cron = new CronRunContext();
        $context = new MailDeliveryContext($cron);

        $cron->enter('cron.pickup_reminder', 7, CronRun::TRIGGER_TICK);
        $cron->leave();

        $this->assertSame(MailOrigin::Manual, $context->current());
    }

    /** Imponer origen y tipo vale sólo mientras corre la función, y se suelta aunque reviente. */
    public function testRunAsImponeYSuelta(): void
    {
        $context = new MailDeliveryContext(new CronRunContext());

        $seen = $context->runAs(MailOrigin::Automatic, 'pickup_reminder', fn () => [$context->current(), $context->kindOverride()]);
        $this->assertSame([MailOrigin::Automatic, 'pickup_reminder'], $seen);

        try {
            $context->runAs(MailOrigin::Automatic, 'x', static fn () => throw new \RuntimeException('boom'));
        } catch (\RuntimeException) {
        }

        $this->assertSame(MailOrigin::Manual, $context->current());
        $this->assertNull($context->kindOverride());
    }
}
