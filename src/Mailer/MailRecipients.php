<?php

namespace App\Mailer;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * A quién va un correo, con una sola definición para toda la aplicación.
 *
 * La necesitan dos sitios que tienen que contar lo mismo: la bitácora, que
 * apunta una línea por destinatario ({@see RecordingMailer}), y el cupo horario,
 * que gasta uno por destinatario ({@see RateLimitedMailer}). Si cada uno
 * calculara los suyos por separado, el cupo y la cuenta que lo alimenta
 * acabarían divergiendo el día que un correo lleve copia o un sobre explícito.
 */
final class MailRecipients
{
    /**
     * Las direcciones del "To" y, si no hubiera (un correo sólo con copia
     * oculta), las del sobre.
     *
     * @param RawMessage    $message  Mensaje a examinar.
     * @param Envelope|null $envelope Sobre opcional.
     *
     * @return list<string> Vacía si no se puede saber a quién iba.
     */
    public static function of(RawMessage $message, ?Envelope $envelope): array
    {
        $addresses = $message instanceof Email ? $message->getTo() : [];

        if ($addresses === [] && $envelope !== null) {
            $addresses = $envelope->getRecipients();
        }

        return array_values(array_map(static fn ($address) => $address->getAddress(), $addresses));
    }
}
