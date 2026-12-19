<?php

namespace App\Service\Mail;

use App\Mailer\MailBudget;
use App\Mailer\MailDeliveryContext;
use App\Mailer\MailOrigin;
use App\Mailer\RateLimitedMailer;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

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

    /** Antigüedad máxima de un correo en la cola. */
    private const MAX_AGE = '24 hours';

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
     * Un fallo del TRANSPORTE (servidor caído, conexión rechazada) detiene la
     * pasada: insistir con el resto quemaría los intentos de todos de golpe. Un
     * fallo del PROPIO correo (dirección inválida, mensaje corrupto) no tiene
     * remedio ni tiene que bloquear a los demás: esa fila se aparta y la pasada
     * sigue. Una fila que lleva esperando más de {@see self::MAX_AGE} se aparta
     * también: un recordatorio de hace dos días ya no sirve.
     *
     * @return array{sent: int, failed: int, waiting: int, parked: int} Enviados ahora, fallidos
     *                                                                  ahora, los que siguen esperando
     *                                                                  y los dados por perdidos.
     */
    public function drain(): array
    {
        $sent = 0;
        $failed = 0;
        $expiry = new \DateTimeImmutable('-' . self::MAX_AGE);

        foreach ($this->queue->pending(self::BATCH) as $row) {
            $id = (int) $row['id'];
            $origin = MailOrigin::from($row['origin']);

            if (new \DateTimeImmutable($row['queued_at']) < $expiry) {
                $this->queue->recordFailure($id, 'Caducado: esperó más de ' . self::MAX_AGE . ' en la cola.', final: true);
                ++$failed;
                continue;
            }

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
            } catch (TransportExceptionInterface $e) {
                $this->logger->error('No se pudo entregar el correo aplazado {id}: {error}', ['id' => $id, 'error' => $e->getMessage()]);
                $this->queue->recordFailure($id, $e->getMessage());
                ++$failed;

                break;
            } catch (\Throwable $e) {
                $this->logger->error('El correo aplazado {id} no tiene arreglo: {error}', ['id' => $id, 'error' => $e->getMessage()]);
                $this->queue->recordFailure($id, $e->getMessage(), final: true);
                ++$failed;
                continue;
            }

            $this->forget($id);
            ++$sent;
        }

        return [
            'sent' => $sent,
            'failed' => $failed,
            'waiting' => $this->queue->countPending(),
            'parked' => $this->queue->countParked(),
        ];
    }

    /**
     * Saca de la cola un correo que ya salió. Si borrarlo falla, la fila se
     * aparta para que la siguiente pasada no lo mande otra vez: un correo
     * duplicado es peor que uno que se queda sin borrar de la tabla.
     *
     * @param int $id Id de la fila.
     */
    private function forget(int $id): void
    {
        try {
            $this->queue->remove($id);
        } catch (\Throwable $e) {
            $this->logger->critical('El correo aplazado {id} salió pero no se pudo borrar de la cola: {error}', ['id' => $id, 'error' => $e->getMessage()]);

            try {
                $this->queue->recordFailure($id, 'Entregado, pero no se pudo borrar de la cola.', final: true);
            } catch (\Throwable) {
                // Sin base de datos no hay más que hacer; el log ya lo dice.
            }
        }
    }
}
