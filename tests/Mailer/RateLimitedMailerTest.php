<?php

namespace App\Tests\Mailer;

use App\Mailer\MailBudget;
use App\Mailer\MailDeliveryContext;
use App\Mailer\MailOrigin;
use App\Mailer\RateLimitedMailer;
use App\Service\Cron\CronRunContext;
use App\Service\Mail\MailQueue;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * El guardián del cupo horario: lo que cabe sale, lo que no espera, y nunca se
 * pierde un correo por culpa del propio guardián.
 */
class RateLimitedMailerTest extends TestCase
{
    public function testSiCabeSaleAlMomentoYNoSeEncola(): void
    {
        $inner = $this->createMock(MailerInterface::class);
        $inner->expects($this->once())->method('send');
        $queue = $this->createMock(MailQueue::class);
        $queue->expects($this->never())->method('enqueue');
        $budget = $this->createMock(MailBudget::class);
        $budget->method('allows')->willReturn(true);

        $this->mailer($inner, $budget, $queue)->send($this->email('a@test.org'));
    }

    public function testSiNoCabeSeEncolaConSuOrigenYNoSale(): void
    {
        $inner = $this->createMock(MailerInterface::class);
        $inner->expects($this->never())->method('send');
        $queue = $this->createMock(MailQueue::class);
        $queue->expects($this->once())->method('enqueue')->with($this->anything(), null, MailOrigin::Manual, 1);
        $budget = $this->createMock(MailBudget::class);
        $budget->method('allows')->willReturn(false);

        $this->mailer($inner, $budget, $queue)->send($this->email('a@test.org'));
    }

    /**
     * "Puntual" se mide por operación: seis correos de un destinatario seguidos
     * son una operación de seis, y el sexto ya no es puntual.
     */
    public function testLaOperacionDejaDeSerPuntualAlPasarDeCincoDestinatarios(): void
    {
        $seen = [];
        $budget = $this->createMock(MailBudget::class);
        $budget->method('allows')->willReturnCallback(function (MailOrigin $o, int $n, bool $punctual) use (&$seen): bool {
            $seen[] = $punctual;

            return true;
        });

        $mailer = $this->mailer($this->createMock(MailerInterface::class), $budget, $this->createMock(MailQueue::class));
        foreach (range(1, 6) as $i) {
            $mailer->send($this->email("u$i@test.org"));
        }

        $this->assertSame([true, true, true, true, true, false], $seen);
    }

    /** Entre peticiones la cuenta de la operación se vacía. */
    public function testResetEmpiezaOperacionNueva(): void
    {
        $seen = [];
        $budget = $this->createMock(MailBudget::class);
        $budget->method('allows')->willReturnCallback(function (MailOrigin $o, int $n, bool $punctual) use (&$seen): bool {
            $seen[] = $punctual;

            return true;
        });

        $mailer = $this->mailer($this->createMock(MailerInterface::class), $budget, $this->createMock(MailQueue::class));
        $mailer->send($this->email('a@test.org', 'b@test.org', 'c@test.org', 'd@test.org', 'e@test.org', 'f@test.org'));
        $mailer->reset();
        $mailer->send($this->email('g@test.org'));

        $this->assertSame([false, true], $seen);
    }

    /** Si aplazar falla, lo puntual sale igualmente: perder un enlace de acceso es peor. */
    public function testSiFallaEncolarLoPuntualSale(): void
    {
        $inner = $this->createMock(MailerInterface::class);
        $inner->expects($this->once())->method('send');
        $queue = $this->createMock(MailQueue::class);
        $queue->method('enqueue')->willThrowException(new \RuntimeException('Table queued_mail doesn\'t exist'));
        $budget = $this->createMock(MailBudget::class);
        $budget->method('allows')->willReturn(false);

        $this->mailer($inner, $budget, $queue)->send($this->email('a@test.org'));
    }

    /**
     * Si aplazar falla, lo masivo NO sale de golpe —sería el bloqueo que se
     * quiere evitar—: el error se propaga y la tarea queda como fallida.
     */
    public function testSiFallaEncolarLoMasivoPropagaElError(): void
    {
        $inner = $this->createMock(MailerInterface::class);
        $inner->expects($this->never())->method('send');
        $queue = $this->createMock(MailQueue::class);
        $queue->method('enqueue')->willThrowException(new \RuntimeException('Got a packet bigger than max_allowed_packet'));
        $budget = $this->createMock(MailBudget::class);
        $budget->method('allows')->willReturn(false);

        $this->expectException(\RuntimeException::class);

        $this->mailer($inner, $budget, $queue)->send($this->email('a@test.org', 'b@test.org', 'c@test.org', 'd@test.org', 'e@test.org', 'f@test.org'));
    }

    /** El camino de la cola entrega sin volver a preguntar por el cupo. */
    public function testDeliverNoMiraElCupo(): void
    {
        $inner = $this->createMock(MailerInterface::class);
        $inner->expects($this->once())->method('send');
        $budget = $this->createMock(MailBudget::class);
        $budget->expects($this->never())->method('allows');

        $this->mailer($inner, $budget, $this->createMock(MailQueue::class))->deliver($this->email('a@test.org'));
    }

    private function email(string ...$to): Email
    {
        return (new Email())->from('noreply@test.org')->to(...$to)->subject('Asunto')->text('hola');
    }

    private function mailer(MailerInterface $inner, MailBudget $budget, MailQueue $queue): RateLimitedMailer
    {
        return new RateLimitedMailer(
            $inner,
            $budget,
            $queue,
            new MailDeliveryContext(new CronRunContext()),
            $this->createMock(LoggerInterface::class),
        );
    }
}
