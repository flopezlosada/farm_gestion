<?php

namespace App\Mailer;

use App\Service\Mail\MailQueue;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Guarda el cupo horario del servidor de correo: lo que cabe sale al momento y
 * lo que no espera en la cola ({@see MailQueue}) a que el tick horario lo suelte.
 *
 * Es el decorador MÁS EXTERNO, por fuera de la bitácora ({@see RecordingMailer}):
 * un correo que se aplaza no ha salido, así que no debe figurar como enviado
 * hasta que lo haga de verdad, y entonces pasa por la bitácora como cualquier
 * otro. La regla de reparto está en {@see MailBudget}.
 *
 * "PUNTUAL" SE MIDE POR OPERACIÓN, no por mensaje: un envío manual a 300 personas
 * son 300 mensajes de un destinatario, y todos serían puntuales si se mirara cada
 * uno suelto. Se cuentan los destinatarios de la petición web o del comando en
 * curso; mientras no pasen de {@see MailBudget::PUNCTUAL_MAX_RECIPIENTS} la
 * operación es puntual. El contador se vacía solo entre peticiones
 * ({@see ResetInterface}).
 *
 * SI APLAZAR FALLA, SÓLO SALE LO PUNTUAL. Un fallo de la cola (tabla sin crear,
 * mensaje mayor que `max_allowed_packet`, plantilla que no renderiza) no puede
 * convertirse en trescientos correos de golpe, que es justo lo que hay que
 * evitar. Lo masivo propaga el error: la tarea queda como fallida a la vista y,
 * como el aviso no se llegó a apuntar como enviado, se reintenta en la
 * siguiente pasada. Lo puntual sale igualmente, porque un enlace de acceso
 * perdido es peor que unos pocos correos de más.
 */
class RateLimitedMailer implements MailerInterface, ResetInterface
{
    /** Destinatarios ya enviados o aplazados por la operación en curso. */
    private int $operationRecipients = 0;

    public function __construct(
        private readonly MailerInterface $inner,
        private readonly MailBudget $budget,
        private readonly MailQueue $queue,
        private readonly MailDeliveryContext $context,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Envía el mensaje si cabe en el cupo de la hora y, si no, lo deja en cola.
     *
     * @param RawMessage    $message  Mensaje a enviar.
     * @param Envelope|null $envelope Sobre opcional (remitente/destinatarios).
     */
    public function send(RawMessage $message, ?Envelope $envelope = null): void
    {
        $recipients = $this->recipientsOf($message, $envelope);
        $this->operationRecipients += $recipients;

        $origin = $this->context->current();
        $punctual = $this->operationRecipients <= MailBudget::PUNCTUAL_MAX_RECIPIENTS;

        if ($this->budget->allows($origin, $recipients, $punctual)) {
            $this->inner->send($message, $envelope);

            return;
        }

        try {
            $this->queue->enqueue($message, $envelope, $origin, $recipients);
        } catch (\Throwable $e) {
            $this->logger->error('No se pudo aplazar el correo: {error}', ['error' => $e->getMessage()]);

            if (!$punctual) {
                throw $e;
            }

            $this->inner->send($message, $envelope);
        }
    }

    /**
     * Entrega el mensaje sin mirar el cupo. Es el camino de la tarea que vacía la
     * cola, que ya ha comprobado el cupo por su cuenta antes de cada envío.
     *
     * @param RawMessage    $message  Mensaje a enviar.
     * @param Envelope|null $envelope Sobre opcional.
     */
    public function deliver(RawMessage $message, ?Envelope $envelope = null): void
    {
        $this->inner->send($message, $envelope);
    }

    /**
     * Vacía la cuenta de la operación al terminar la petición.
     */
    public function reset(): void
    {
        $this->operationRecipients = 0;
    }

    /**
     * A cuántas personas va el mensaje ({@see MailRecipients}). Como mínimo una:
     * un correo sin destinatario legible también gasta cupo.
     */
    private function recipientsOf(RawMessage $message, ?Envelope $envelope): int
    {
        return max(1, \count(MailRecipients::of($message, $envelope)));
    }
}
