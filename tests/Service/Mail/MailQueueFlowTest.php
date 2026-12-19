<?php

namespace App\Tests\Service\Mail;

use App\Entity\CronRun;
use App\Mailer\MailOrigin;
use App\Service\Cron\CronRunContext;
use App\Service\Mail\MailQueue;
use App\Service\Mail\MailQueueDrainer;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;

/**
 * El limitador de punta a punta, contra el contenedor y la base reales: el
 * escenario que justifica la cola. Un proceso automático manda más de lo que
 * cabe en la hora, otro llega después, y lo aplazado sale por tandas en las
 * horas siguientes sin pasar nunca del tope.
 */
class MailQueueFlowTest extends KernelTestCase
{
    private const PREFIJO = 'cupo-flujo-';

    private Connection $db;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $this->limpiar();
    }

    protected function tearDown(): void
    {
        $this->limpiar();
        parent::tearDown();
    }

    /**
     * 105 automáticos: salen 100 y 5 esperan. Otro proceso manda 140 más en la
     * misma hora: no cabe ninguno y la cola llega a 145. En la hora siguiente
     * salen 100 (no más) y el resto sigue esperando.
     */
    public function testLaColaSeVaciaPorTandasSinPasarDelTope(): void
    {
        $this->comoTarea(fn () => $this->mandar(105, 'a'));
        $this->assertSame(100, $this->enviadosEnLaBitacora());
        $this->assertSame(5, $this->enCola());

        $this->comoTarea(fn () => $this->mandar(140, 'b'));
        $this->assertSame(100, $this->enviadosEnLaBitacora(), 'En la misma hora no cabe ninguno más.');
        $this->assertSame(145, $this->enCola());

        // Misma hora: la tarea de vaciado no puede soltar nada.
        $this->assertSame(0, $this->comoTarea(fn () => self::getContainer()->get(MailQueueDrainer::class)->drain())['sent']);

        // Pasa la hora: lo ya enviado sale de la ventana.
        $this->db->executeStatement("UPDATE notification_log SET sent_at = sent_at - INTERVAL 61 MINUTE WHERE target LIKE :p", ['p' => self::PREFIJO . '%']);

        $result = $this->comoTarea(fn () => self::getContainer()->get(MailQueueDrainer::class)->drain());
        $this->assertSame(100, $result['sent'], 'Sale una tanda de 100, no más.');
        $this->assertSame(45, $result['waiting']);
        $this->assertSame(0, $result['parked']);
    }

    /** En la cola, lo manual sale antes que lo automático aunque llegara después. */
    public function testLoManualSaleAntesQueLoAutomatico(): void
    {
        $queue = self::getContainer()->get(MailQueue::class);
        $queue->enqueue($this->correo('auto'), null, MailOrigin::Automatic, 1);
        $queue->enqueue($this->correo('manual'), null, MailOrigin::Manual, 1);

        $origins = array_column($queue->pending(10), 'origin');

        $this->assertSame(['manual', 'automatic'], $origins);
    }

    /** Un correo con imagen incrustada vuelve de la cola con su imagen, ya renderizado. */
    public function testElCorreoVuelveDeLaColaConSuImagen(): void
    {
        $queue = self::getContainer()->get(MailQueue::class);
        $queue->enqueue($this->correo('con-imagen'), null, MailOrigin::Manual, 1);

        [$message] = $queue->unpack($queue->pending(1)[0]['payload']);

        $this->assertInstanceOf(Email::class, $message);
        $parts = $message->getAttachments();
        $this->assertCount(1, $parts);
        $this->assertSame('inline', $parts[0]->getDisposition());
        $this->assertSame('IMAGEN-DE-PRUEBA', $parts[0]->getBody());
    }

    private function mandar(int $cuantos, string $lote): void
    {
        $mailer = self::getContainer()->get(MailerInterface::class);
        for ($i = 1; $i <= $cuantos; $i++) {
            $mailer->send($this->correo("$lote-$i"));
        }
    }

    private function correo(string $quien): Email
    {
        return (new Email())
            ->from('noreply@test.org')
            ->to(self::PREFIJO . $quien . '@test.invalid')
            ->subject('Cupo')
            ->text('hola')
            ->addPart((new DataPart('IMAGEN-DE-PRUEBA', 'logo.png', 'image/png'))->asInline());
    }

    /**
     * Ejecuta el trabajo como si lo lanzara el tick horario.
     *
     * @template T
     *
     * @param callable():T $work
     *
     * @return T
     */
    private function comoTarea(callable $work): mixed
    {
        $context = self::getContainer()->get(CronRunContext::class);
        $context->enter('cron.test_cupo', null, CronRun::TRIGGER_TICK);
        try {
            return $work();
        } finally {
            $context->leave();
        }
    }

    private function enviadosEnLaBitacora(): int
    {
        return (int) $this->db->fetchOne("SELECT COUNT(*) FROM notification_log WHERE target LIKE :p AND status = 'sent'", ['p' => self::PREFIJO . '%']);
    }

    private function enCola(): int
    {
        return self::getContainer()->get(MailQueue::class)->countPending();
    }

    /**
     * Deja la bitácora de correo vacía: el cupo se cuenta sobre TODA la bitácora
     * de la última hora y, en una suite completa, los tests anteriores ya han
     * apuntado correos en la misma base, que se comerían el cupo del escenario.
     */
    private function limpiar(): void
    {
        $this->db->executeStatement('DELETE FROM queued_mail');
        $this->db->executeStatement("DELETE FROM notification_log WHERE channel = 'email'");
        $this->db->executeStatement('DELETE FROM notification_log WHERE target LIKE :p', ['p' => self::PREFIJO . '%']);
    }
}
