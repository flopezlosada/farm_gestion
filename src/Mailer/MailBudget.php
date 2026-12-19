<?php

namespace App\Mailer;

use App\Repository\NotificationLogRepository;
use Psr\Log\LoggerInterface;

/**
 * Reparte el cupo horario de destinatarios del servidor de correo.
 *
 * El hosting corta el buzón de salida al pasar de 200 destinatarios por hora,
 * y una tarea que avisa a todo el grupo de consumo manda de golpe más de los que
 * caben. Esta clase decide, para cada correo, si cabe ahora o tiene que esperar
 * en la cola ({@see \App\Service\Mail\MailQueue}).
 *
 * REGLAS, sobre lo ya enviado en los últimos 60 minutos:
 * - Automático (tarea programada): cabe mientras los automáticos no pasen de 100.
 * - Manual (una persona): cabe mientras el total no pase de 150. Los 50 de
 *   diferencia con el tope automático quedan reservados para ellas.
 * - Manual puntual (hasta 5 destinatarios en toda la operación): puede usar
 *   también el tramo de 150 a 190, para que un enlace de acceso no espere
 *   detrás de un aviso masivo. El techo de 190 deja 10 de margen con el límite
 *   real del servidor.
 * - El total nunca pasa de 150 para nada que no sea puntual.
 *
 * SI NO SE PUEDE CONTAR, SE DEJA PASAR. Un fallo al leer la bitácora (la columna
 * nueva aún no está en una base) no debe convertirse en correo que no sale: el
 * cupo es una protección, y perder un enlace de acceso es peor que arriesgar un
 * corte del servidor.
 */
class MailBudget
{
    /** Destinatarios por hora que pueden gastar las tareas programadas. */
    public const AUTOMATIC_LIMIT = 100;

    /** Destinatarios por hora para todo lo que no es puntual. */
    public const TOTAL_LIMIT = 150;

    /** Techo duro por hora, con margen bajo el límite real del servidor (200). */
    public const HARD_LIMIT = 190;

    /** Destinatarios de toda una operación para considerarla puntual. */
    public const PUNCTUAL_MAX_RECIPIENTS = 5;

    public function __construct(
        private readonly NotificationLogRepository $logs,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * ¿Cabe ahora un correo con estos destinatarios?
     *
     * @param MailOrigin $origin     Quién lo provoca.
     * @param int        $recipients Destinatarios de este correo.
     * @param bool       $punctual   Si la operación entera es puntual (≤5 destinatarios).
     */
    public function allows(MailOrigin $origin, int $recipients, bool $punctual): bool
    {
        try {
            $used = $this->logs->countSentEmailsSince(new \DateTimeImmutable('-60 minutes'));
        } catch (\Throwable $e) {
            $this->logger->error('No se pudo contar el correo de la última hora; se deja pasar: {error}', ['error' => $e->getMessage()]);

            return true;
        }

        return self::fits($origin, $recipients, $punctual, $used['total'], $used['automatic']);
    }

    /**
     * La regla en sí, sin acceso a datos.
     *
     * @param int $total     Destinatarios ya enviados en la última hora.
     * @param int $automatic De ésos, los que salieron de tareas programadas.
     */
    public static function fits(MailOrigin $origin, int $recipients, bool $punctual, int $total, int $automatic): bool
    {
        if ($origin === MailOrigin::Automatic) {
            return $automatic + $recipients <= self::AUTOMATIC_LIMIT && $total + $recipients <= self::TOTAL_LIMIT;
        }

        $ceiling = $punctual ? self::HARD_LIMIT : self::TOTAL_LIMIT;

        return $total + $recipients <= $ceiling;
    }
}
