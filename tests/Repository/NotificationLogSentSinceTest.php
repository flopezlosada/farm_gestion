<?php

namespace App\Tests\Repository;

use App\Entity\NotificationLog;
use App\Repository\NotificationLogRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * La cuenta del cupo horario del correo
 * ({@see NotificationLogRepository::countSentEmailsSince}): cuenta el correo
 * ENVIADO o fallido (pudo llegar al servidor), desde el instante dado, y separa los automáticos.
 *
 * Autocontenido: siembra con una fecha imposible (2099) para no contar lo que
 * otros tests hayan dejado en db_test, y lo borra al terminar.
 */
class NotificationLogSentSinceTest extends KernelTestCase
{
    private const DESDE = '2099-05-02 10:00:00';

    public function testCuentaCorreoEnviadoOFallidoDesdeElInstanteYSeparaLosAutomaticos(): void
    {
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        /** @var NotificationLogRepository $repo */
        $repo = $em->getRepository(NotificationLog::class);

        $filas = [
            // dentro de la ventana
            $this->fila('2099-05-02 10:05:00', NotificationLog::CHANNEL_EMAIL, NotificationLog::STATUS_SENT, 'automatic'),
            $this->fila('2099-05-02 10:30:00', NotificationLog::CHANNEL_EMAIL, NotificationLog::STATUS_SENT, 'automatic'),
            $this->fila('2099-05-02 10:45:00', NotificationLog::CHANNEL_EMAIL, NotificationLog::STATUS_SENT, 'manual'),
            // el fallido también gasta cupo: pudo llegar al servidor
            $this->fila('2099-05-02 10:10:00', NotificationLog::CHANNEL_EMAIL, NotificationLog::STATUS_FAILED, 'automatic'),
            // fuera: anterior a la ventana, descartado y push
            $this->fila('2099-05-02 09:59:00', NotificationLog::CHANNEL_EMAIL, NotificationLog::STATUS_SENT, 'automatic'),
            $this->fila('2099-05-02 10:10:00', NotificationLog::CHANNEL_EMAIL, NotificationLog::STATUS_DISCARDED, 'manual'),
            $this->fila('2099-05-02 10:10:00', NotificationLog::CHANNEL_PUSH, NotificationLog::STATUS_SENT, 'automatic'),
        ];
        foreach ($filas as $fila) {
            $em->persist($fila);
        }
        $em->flush();

        try {
            $this->assertSame(
                ['total' => 4, 'automatic' => 3],
                $repo->countSentEmailsSince(new \DateTimeImmutable(self::DESDE)),
            );
        } finally {
            foreach ($filas as $fila) {
                $em->remove($fila);
            }
            $em->flush();
        }
    }

    private function fila(string $cuando, string $canal, string $estado, string $origen): NotificationLog
    {
        return (new NotificationLog())
            ->setSentAt(new \DateTimeImmutable($cuando))
            ->setChannel($canal)
            ->setKind('test_cupo')
            ->setTarget(uniqid('cupo-') . '@test.org')
            ->setStatus($estado)
            ->setOrigin($origen);
    }
}
