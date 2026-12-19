<?php

namespace App\Mailer;

use App\Service\Mail\MailQueue;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Email;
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
 * NO PIERDE CORREO. Si aplazar falla (la tabla de la cola aún no existe en una
 * base) el correo sale igualmente y se avisa en el log: el cupo es una
 * protección, no una razón para tragarse un aviso.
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
            $this->logger->error('No se pudo aplazar el correo; se envía sin esperar: {error}', ['error' => $e->getMessage()]);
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
     * A cuántas personas va el mensaje: los destinatarios del sobre si lo hay y,
     * si no, el "To" del mensaje. Como mínimo uno: un correo sin destinatario
     * legible también gasta cupo.
     */
    private function recipientsOf(RawMessage $message, ?Envelope $envelope): int
    {
        $count = $envelope !== null
            ? \count($envelope->getRecipients())
            : ($message instanceof Email ? \count($message->getTo()) : 0);

        return max(1, $count);
    }
}
