<?php

namespace App\Mailer;

use App\Entity\CronRun;
use App\Service\Cron\CronRunContext;

/**
 * Dice de dónde sale el correo que se está enviando —de una tarea programada o
 * de una persona— y, al vaciar la cola, de qué tipo de aviso era.
 *
 * Se deduce de la tarea en curso ({@see CronRunContext}) y no de quien manda el
 * correo, por la misma razón que la bitácora se escribe en el transporte: hay
 * una treintena de emisores y ninguno tiene que acordarse de declararlo. Una
 * petición web no abre tarea, así que cuenta como manual; una tarea lanzada a
 * mano desde la pantalla de ajustes también.
 *
 * La vaciada de la cola ({@see \App\Service\Mail\MailQueueDrainer}) fuerza el
 * origen y el tipo originales del mensaje: corre dentro de una tarea automática
 * aunque el correo lo hubiera pedido una persona, y el mensaje ya viene
 * renderizado, así que la plantilla de la que se deducía el tipo ya no está.
 */
class MailDeliveryContext
{
    private ?MailOrigin $forced = null;

    private ?string $forcedKind = null;

    public function __construct(private readonly CronRunContext $cronRun)
    {
    }

    /** Origen del correo que se envía ahora mismo. */
    public function current(): MailOrigin
    {
        if ($this->forced !== null) {
            return $this->forced;
        }

        $scheduled = $this->cronRun->taskKey() !== null && $this->cronRun->trigger() !== CronRun::TRIGGER_MANUAL;

        return $scheduled ? MailOrigin::Automatic : MailOrigin::Manual;
    }

    /** Tipo de aviso impuesto, o null si hay que deducirlo del propio mensaje. */
    public function kindOverride(): ?string
    {
        return $this->forcedKind;
    }

    /**
     * Ejecuta algo dando por bueno un origen y un tipo concretos, y los suelta
     * al acabar pase lo que pase.
     *
     * @template T
     *
     * @param MailOrigin   $origin Origen a aplicar mientras corre la función.
     * @param string       $kind   Tipo de aviso a apuntar en la bitácora.
     * @param callable():T $work   Trabajo que envía el correo.
     *
     * @return T
     */
    public function runAs(MailOrigin $origin, string $kind, callable $work): mixed
    {
        $previous = [$this->forced, $this->forcedKind];
        [$this->forced, $this->forcedKind] = [$origin, $kind];

        try {
            return $work();
        } finally {
            [$this->forced, $this->forcedKind] = $previous;
        }
    }
}
