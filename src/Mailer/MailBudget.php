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
 * REGLAS, sobre lo ya enviado (o intentado) en los últimos 60 minutos:
 * - Automático (tarea programada): cabe mientras los automáticos no pasen de 100.
 * - Manual (una persona): cabe mientras el total no pase de 150. Los 50 de
 *   diferencia con el tope automático quedan reservados para ellas.
 * - Manual puntual (hasta 5 destinatarios en toda la operación): puede usar
 *   también el tramo de 150 a 190, para que un enlace de acceso no espere
 *   detrás de un aviso masivo. El techo de 190 deja 10 de margen con el límite
 *   real del servidor.
 * - El total nunca pasa de 150 para nada que no sea puntual.
 *
 * LOS FALLOS TAMBIÉN GASTAN CUPO. Un envío que reventó puede haber llegado al
 * servidor y contarse allí; del lado de la seguridad, se cuenta como gastado.
 *
 * SI NO SE PUEDE CONTAR, SÓLO PASA LO PUNTUAL. Un fallo al leer la bitácora (la
 * columna nueva aún no está en una base) no puede abrir el grifo: lo masivo se
 * aplaza, y lo puntual —un enlace de acceso— sale, porque perderlo es peor que
 * arriesgar unos pocos correos de más.
 */
class MailBudget
{
    /** Destinatarios por hora que pueden gastar las tareas programadas. */
    public const AUTOMATIC_LIMIT = 100;

    /** Destinatarios por hora para todo lo que no es puntual. */
    public const TOTAL_LIMIT = 150;

    /** Techo duro por hora, con margen bajo el límite real del servidor (200). */
    public const HARD_LIMIT = 190;

    /**
     * Minutos hacia atrás que se cuentan. Una ventana deslizante de 60 cubre
     * cualquier hora de reloj, así que vale tanto si el servidor cuenta por hora
     * de reloj como si cuenta con ventana. NO se ensancha para ganar margen: el
     * margen ya está en los topes (150 y 190 frente a 200), y una ventana mayor
     * que el tick horario deja pasar una hora de cada dos, porque lo que la cola
     * soltó en el tick anterior seguiría contando en el siguiente.
     */
    public const WINDOW_MINUTES = 60;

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
            $used = $this->logs->countSentEmailsSince(new \DateTimeImmutable(sprintf('-%d minutes', self::WINDOW_MINUTES)));
        } catch (\Throwable $e) {
            $this->logger->error('No se pudo contar el correo de la última hora; sólo pasa lo puntual: {error}', ['error' => $e->getMessage()]);

            return $punctual;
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
