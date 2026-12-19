<?php

namespace App\Tests\Service\Mail;

use App\Mailer\MailOrigin;
use App\Service\Mail\MailQueue;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\BodyRendererInterface;
use Symfony\Component\Mime\Message;

/**
 * La cola de espera: lo que se guarda tiene que poder salir idéntico, con su
 * tipo de aviso, y sin arrastrar el contexto de la plantilla.
 */
class MailQueueTest extends TestCase
{
    /**
     * Un correo de plantilla se renderiza al encolar (pierde la plantilla y el
     * contexto, que lleva entidades) y su tipo de aviso se saca ANTES, porque
     * después ya no se puede deducir.
     */
    public function testEncolaRenderizadoConElTipoSacadoDeLaPlantilla(): void
    {
        $row = null;
        $connection = $this->createMock(Connection::class);
        $connection->method('insert')->willReturnCallback(function (string $table, array $data) use (&$row): int {
            $row = $data;

            return 1;
        });

        $renderer = $this->createMock(BodyRendererInterface::class);
        $renderer->expects($this->once())->method('render')->willReturnCallback(
            static function (Message $m): void {
                $m->html('<p>ya renderizado</p>');
                $m->markAsRendered();
            }
        );

        $email = (new TemplatedEmail())
            ->from('noreply@test.org')->to('socia@test.org')->subject('Tu cesta')
            ->htmlTemplate('email/pickup_reminder.html.twig')
            ->context(['partner' => new \stdClass()]);

        $envelope = new Envelope(new Address('noreply@test.org'), [new Address('socia@test.org')]);
        $this->queue($connection, $renderer)->enqueue($email, $envelope, MailOrigin::Manual, 1);

        $this->assertSame('pickup_reminder', $row['kind']);
        $this->assertSame('manual', $row['origin']);
        $this->assertSame(1, $row['recipients']);

        [$restored, $restoredEnvelope] = $this->queue($connection, $renderer)->unpack($row['payload']);
        $this->assertInstanceOf(TemplatedEmail::class, $restored);
        $this->assertTrue($restored->isRendered());
        $this->assertSame([], $restored->getContext());
        $this->assertSame('<p>ya renderizado</p>', $restored->getHtmlBody());
        $this->assertSame('socia@test.org', $restoredEnvelope->getRecipients()[0]->getAddress());
    }

    /** Un contenido corrupto se avisa con una excepción propia, no con un fatal. */
    public function testUnContenidoIlegibleLanzaExcepcion(): void
    {
        $this->expectException(\UnexpectedValueException::class);

        $this->queue($this->createMock(Connection::class), $this->createMock(BodyRendererInterface::class))->unpack('esto-no-es-base64-ni-nada!');
    }

    private function queue(Connection $connection, BodyRendererInterface $renderer): MailQueue
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        return new MailQueue($em, $renderer);
    }
}
