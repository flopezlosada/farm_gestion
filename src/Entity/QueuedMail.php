<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Un correo que no cupo en el cupo horario del servidor y espera su turno.
 *
 * SOLO DEFINE LA TABLA. Se lee y se escribe por DBAL desde
 * {@see \App\Service\Mail\MailQueue}, por el mismo motivo que la bitácora
 * ({@see \App\Service\Notification\NotificationRecorder}): encolar ocurre en
 * mitad de la unidad de trabajo de quien envía, y un `flush()` ahí confirmaría
 * a medias sus cambios.
 *
 * Guarda el mensaje ya renderizado y serializado, no los datos para
 * reconstruirlo: lo que se manda es lo que se compuso en el momento, con los
 * datos de entonces, y no hay entidades de Doctrine dentro que serializar.
 *
 * @ORM\Table(
 *     name="queued_mail",
 *     indexes={
 *         @ORM\Index(name="IDX_queued_mail_pending", columns={"attempts", "origin", "id"})
 *     }
 * )
 * @ORM\Entity
 */
class QueuedMail
{
    /** Intentos fallidos tras los cuales la fila se deja quieta para revisarla a mano. */
    public const MAX_ATTEMPTS = 5;

    /**
     * @ORM\Column(name="id", type="integer")
     * @ORM\Id
     * @ORM\GeneratedValue(strategy="AUTO")
     */
    private ?int $id = null;

    /**
     * @ORM\Column(name="queued_at", type="datetime_immutable")
     */
    private \DateTimeImmutable $queuedAt;

    /**
     * Origen del correo ({@see \App\Mailer\MailOrigin}); decide qué cupo gasta y el orden de salida.
     *
     * @ORM\Column(name="origin", type="string", length=10)
     */
    private string $origin = '';

    /**
     * Tipo de aviso, deducido de la plantilla ANTES de renderizar: una vez
     * renderizado el mensaje ya no la lleva, y la bitácora lo necesita.
     *
     * @ORM\Column(name="kind", type="string", length=60)
     */
    private string $kind = '';

    /**
     * Destinatarios del mensaje, para no tener que deserializarlo y contarlos.
     *
     * @ORM\Column(name="recipients", type="smallint")
     */
    private int $recipients = 0;

    /**
     * Mensaje y sobre serializados en base64 (el formato de PHP lleva bytes
     * nulos que no conviene meter crudos en una columna de texto).
     *
     * @ORM\Column(name="payload", type="text")
     */
    private string $payload = '';

    /**
     * @ORM\Column(name="attempts", type="smallint", options={"default": 0})
     */
    private int $attempts = 0;

    /**
     * @ORM\Column(name="last_error", type="string", length=255, nullable=true)
     */
    private ?string $lastError = null;

    public function __construct()
    {
        $this->queuedAt = new \DateTimeImmutable();
    }
}
