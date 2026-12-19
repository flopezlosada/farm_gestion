<?php

namespace App\Mailer;

use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mime\RawMessage;

/**
 * Qué aviso es un correo, deducido del nombre de su plantilla.
 *
 * Vive aparte porque lo necesitan dos sitios: la bitácora al registrar el envío
 * ({@see RecordingMailer}) y la cola de espera, que renderiza el mensaje —y con
 * ello pierde la plantilla— antes de guardarlo.
 */
final class MailKind
{
    /** Tipo con el que se apunta un correo del que no se puede deducir cuál es. */
    public const UNKNOWN = 'sin_clasificar';

    /**
     * "email/pickup_reminder.html.twig" → "pickup_reminder".
     *
     * Un correo sin plantilla (los pocos que se componen a mano) se apunta como
     * sin clasificar en vez de quedarse fuera: en el registro tiene que estar
     * todo, aunque de algunos sólo se sepa el asunto.
     *
     * @param RawMessage $message Mensaje a clasificar.
     */
    public static function of(RawMessage $message): string
    {
        if (!$message instanceof TemplatedEmail) {
            return self::UNKNOWN;
        }

        $template = $message->getHtmlTemplate() ?? $message->getTextTemplate();
        if ($template === null) {
            return self::UNKNOWN;
        }

        $name = basename($template);
        foreach (['.html.twig', '.txt.twig', '.twig'] as $suffix) {
            if (str_ends_with($name, $suffix)) {
                return substr($name, 0, -\strlen($suffix));
            }
        }

        return $name;
    }
}
