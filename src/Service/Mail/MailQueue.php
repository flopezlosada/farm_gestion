<?php

namespace App\Service\Mail;

use App\Entity\QueuedMail;
use App\Mailer\MailKind;
use App\Mailer\MailOrigin;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\BodyRendererInterface;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;

/**
 * Cola de espera de los correos que no caben en el cupo horario del servidor
 * ({@see \App\Mailer\MailBudget}). Guarda y entrega mensajes; decidir cuándo sale
 * cada uno es cosa de {@see MailQueueDrainer}.
 *
 * ESCRIBE POR DBAL, no por el EntityManager, por lo mismo que la bitácora: se
 * encola en mitad de la unidad de trabajo de quien envía y un `flush()` aquí
 * confirmaría a medias sus cambios.
 *
 * EL MENSAJE SE RENDERIZA ANTES DE GUARDARLO. Un correo de plantilla lleva en su
 * contexto entidades de Doctrine, y serializarlas arrastraría el gestor de
 * entidades entero (que no se puede serializar) o fotografiaría datos que
 * cambiarán antes de salir. Renderizado, es un correo plano con su HTML dentro.
 * El tipo de aviso se saca ANTES de renderizar, porque después la plantilla ya
 * no consta.
 */
class MailQueue
{
    private const TABLE = 'queued_mail';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly BodyRendererInterface $renderer,
    ) {
    }

    /**
     * Deja un correo esperando turno.
     *
     * @param RawMessage    $message    Mensaje a diferir.
     * @param Envelope|null $envelope   Sobre, si lo traía.
     * @param MailOrigin    $origin     Quién lo provocó: define su prioridad al salir.
     * @param int           $recipients Destinatarios, para contarlos sin deserializar.
     */
    public function enqueue(RawMessage $message, ?Envelope $envelope, MailOrigin $origin, int $recipients): void
    {
        $kind = MailKind::of($message);

        if ($message instanceof Message) {
            $this->renderer->render($message);
        }

        $this->connection()->insert(self::TABLE, [
            'queued_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            'origin' => $origin->value,
            'kind' => mb_substr($kind, 0, 60),
            'recipients' => $recipients,
            'payload' => base64_encode(serialize([$message, $envelope])),
            'attempts' => 0,
        ]);
    }

    /**
     * Los correos que esperan, en el orden en que deben salir: primero los
     * manuales y dentro de cada clase, por antigüedad. Se saltan los que ya
     * agotaron sus intentos.
     *
     * @param int $limit Máximo de filas a traer.
     *
     * @return list<array{id: int|string, queued_at: string, origin: string, kind: string, recipients: int|string, payload: string}>
     */
    public function pending(int $limit): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT id, queued_at, origin, kind, recipients, payload FROM ' . self::TABLE
            . ' WHERE attempts < :max ORDER BY (origin = :manual) DESC, id ASC LIMIT ' . max(1, $limit),
            ['max' => QueuedMail::MAX_ATTEMPTS, 'manual' => MailOrigin::Manual->value],
        );
    }

    /**
     * Cuántos correos esperan todavía.
     */
    public function countPending(): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM ' . self::TABLE . ' WHERE attempts < :max',
            ['max' => QueuedMail::MAX_ATTEMPTS],
        );
    }

    /**
     * Cuántos correos se dieron por perdidos —agotaron sus intentos, caducaron o
     * no se pudieron reconstruir— y se quedan en la tabla para revisarlos a mano.
     */
    public function countParked(): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM ' . self::TABLE . ' WHERE attempts >= :max',
            ['max' => QueuedMail::MAX_ATTEMPTS],
        );
    }

    /**
     * Recompone el mensaje y el sobre de una fila.
     *
     * @param string $payload Contenido guardado por {@see self::enqueue()}.
     *
     * @return array{0: RawMessage, 1: ?Envelope}
     *
     * @throws \UnexpectedValueException Si el contenido no se puede recomponer.
     */
    public function unpack(string $payload): array
    {
        $decoded = base64_decode($payload, true);
        $data = $decoded === false ? false : @unserialize($decoded);

        if (!\is_array($data) || !($data[0] ?? null) instanceof RawMessage) {
            throw new \UnexpectedValueException('El correo guardado en la cola no se puede reconstruir.');
        }

        return [$data[0], $data[1] ?? null];
    }

    /**
     * Borra un correo ya entregado.
     *
     * @param int $id Id de la fila.
     */
    public function remove(int $id): void
    {
        $this->connection()->delete(self::TABLE, ['id' => $id]);
    }

    /**
     * Apunta un intento fallido; tras {@see QueuedMail::MAX_ATTEMPTS} la fila se
     * queda quieta y deja de intentarse.
     *
     * @param int    $id    Id de la fila.
     * @param string $error Motivo del fallo.
     * @param bool   $final Si es irrecuperable (no se puede ni reconstruir) y no hay que reintentarlo.
     */
    public function recordFailure(int $id, string $error, bool $final = false): void
    {
        $this->connection()->executeStatement(
            'UPDATE ' . self::TABLE . ' SET attempts = IF(:final = 1, :max, attempts + 1), last_error = :error WHERE id = :id',
            [
                'final' => (int) $final,
                'max' => QueuedMail::MAX_ATTEMPTS,
                'error' => mb_substr($error, 0, 255),
                'id' => $id,
            ],
        );
    }

    /** Conexión DBAL, pedida en cada uso: sigue viva aunque el EM se haya cerrado. */
    private function connection(): Connection
    {
        return $this->em->getConnection();
    }
}
