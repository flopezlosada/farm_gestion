<?php

namespace App\Service\Mail;

use App\Mailer\MailBudget;
use App\Mailer\MailDeliveryContext;
use App\Mailer\MailOrigin;
use App\Mailer\RateLimitedMailer;
use Psr\Log\LoggerInterface;

/**
 * Suelta los correos que esperan en la cola mientras quepa cupo en la hora.
 *
 * Los saca en el orden de {@see MailQueue::pending()} (manuales primero) y para
 * en el primero que no cabe: como están ordenados por clase, si no cabe ése
 * tampoco caben los siguientes de su clase, y los automáticos no deben adelantar
 * a los manuales. Cada envío vuelve a mirar el cupo, de modo que lo que acaba de
 * salir cuenta para el siguiente.
 *
 * Se entrega con el origen y el tipo originales del mensaje: la tarea que lo
 * vacía es automática aunque el correo lo hubiera pedido una persona, y la
 * bitácora tiene que contarlo como lo que fue.
 */
class MailQueueDrainer
{
    /** Filas que se miran por pasada: más de las que caben en una hora. */
    private const BATCH = 300;

    public function __construct(
        private readonly MailQueue $queue,
        private readonly MailBudget $budget,
        private readonly RateLimitedMailer $mailer,
        private readonly MailDeliveryContext $context,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Entrega lo que quepa.
     *
     * @return array{sent: int, failed: int, waiting: int} Enviados ahora, fallidos
     *                                                     ahora y los que siguen esperando.
     */
    public function drain(): array
    {
        $sent = 0;
        $failed = 0;

        foreach ($this->queue->pending(self::BATCH) as $row) {
            $id = (int) $row['id'];
            $origin = MailOrigin::from($row['origin']);

            if (!$this->budget->allows($origin, (int) $row['recipients'], false)) {
                break;
            }

            try {
                [$message, $envelope] = $this->queue->unpack($row['payload']);
            } catch (\UnexpectedValueException $e) {
                $this->queue->recordFailure($id, $e->getMessage(), final: true);
                ++$failed;
                continue;
            }

            try {
                $this->context->runAs($origin, $row['kind'], fn () => $this->mailer->deliver($message, $envelope));
            } catch (\Throwable $e) {
                $this->logger->error('No se pudo entregar el correo aplazado {id}: {error}', ['id' => $id, 'error' => $e->getMessage()]);
                $this->queue->recordFailure($id, $e->getMessage());
                ++$failed;

                // Un servidor que falla una vez suele seguir fallando: insistir
                // con el resto quemaría los intentos de todos de golpe.
                break;
            }

            $this->queue->remove($id);
            ++$sent;
        }

        return ['sent' => $sent, 'failed' => $failed, 'waiting' => $this->queue->countPending()];
    }
}
