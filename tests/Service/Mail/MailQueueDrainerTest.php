<?php

namespace App\Tests\Service\Mail;

use App\Mailer\MailBudget;
use App\Mailer\MailDeliveryContext;
use App\Mailer\MailOrigin;
use App\Mailer\RateLimitedMailer;
use App\Service\Cron\CronRunContext;
use App\Service\Mail\MailQueue;
use App\Service\Mail\MailQueueDrainer;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/**
 * Vaciar la cola: sale lo que cabe, en orden, y se para en cuanto no cabe más.
 */
class MailQueueDrainerTest extends TestCase
{
    private const PAYLOAD = 'payload';

    /** Cada envío vuelve a mirar el cupo: se entrega hasta que se agota y el resto espera. */
    public function testSeParaAlAgotarseElCupo(): void
    {
        $queue = $this->queueWith([$this->row(1, 'manual'), $this->row(2, 'manual'), $this->row(3, 'automatic')]);
        $queue->expects($this->exactly(2))->method('remove');
        $queue->method('countPending')->willReturn(1);

        $budget = $this->createMock(MailBudget::class);
        $budget->method('allows')->willReturnOnConsecutiveCalls(true, true, false);

        $mailer = $this->createMock(RateLimitedMailer::class);
        $mailer->expects($this->exactly(2))->method('deliver');

        $this->assertSame(['sent' => 2, 'failed' => 0, 'waiting' => 1, 'parked' => 0], $this->drainer($queue, $budget, $mailer)->drain());
    }

    /** El correo se entrega con el origen y el tipo que tenía al encolarse, no con los de la tarea que lo vacía. */
    public function testEntregaConSuOrigenYSuTipoOriginales(): void
    {
        $context = new MailDeliveryContext(new CronRunContext());
        $queue = $this->queueWith([$this->row(1, 'manual', 'volunteer_call')]);
        $budget = $this->createMock(MailBudget::class);
        $budget->method('allows')->willReturn(true);

        $seen = null;
        $mailer = $this->createMock(RateLimitedMailer::class);
        $mailer->method('deliver')->willReturnCallback(function () use ($context, &$seen): void {
            $seen = [$context->current(), $context->kindOverride()];
        });

        $this->drainer($queue, $budget, $mailer, $context)->drain();

        $this->assertSame([MailOrigin::Manual, 'volunteer_call'], $seen);
    }

    /** Un fallo de entrega apunta el intento y detiene la pasada, sin borrar la fila. */
    public function testUnFalloDelTransporteSeApuntaYDetieneLaPasada(): void
    {
        $queue = $this->queueWith([$this->row(1, 'manual'), $this->row(2, 'manual')]);
        $queue->expects($this->never())->method('remove');
        $queue->expects($this->once())->method('recordFailure')->with(1, 'servidor caído');
        $queue->method('countPending')->willReturn(2);

        $budget = $this->createMock(MailBudget::class);
        $budget->method('allows')->willReturn(true);
        $mailer = $this->createMock(RateLimitedMailer::class);
        $mailer->expects($this->once())->method('deliver')->willThrowException(new TransportException('servidor caído'));

        $this->assertSame(['sent' => 0, 'failed' => 1, 'waiting' => 2, 'parked' => 0], $this->drainer($queue, $budget, $mailer)->drain());
    }

    /** Una fila que no se puede reconstruir se aparta para siempre y la pasada sigue con las demás. */
    public function testUnaFilaCorruptaSeApartaYSigue(): void
    {
        $queue = $this->createMock(MailQueue::class);
        $queue->method('pending')->willReturn([$this->row(1, 'manual'), $this->row(2, 'manual')]);
        $queue->method('unpack')->willReturnCallback(
            static fn (): array => throw new \UnexpectedValueException('ilegible')
        );
        $queue->expects($this->exactly(2))->method('recordFailure')->with($this->anything(), 'ilegible', true);
        $queue->method('countPending')->willReturn(0);
        $queue->method('countParked')->willReturn(2);

        $budget = $this->createMock(MailBudget::class);
        $budget->method('allows')->willReturn(true);

        $this->assertSame(['sent' => 0, 'failed' => 2, 'waiting' => 0, 'parked' => 2], $this->drainer($queue, $budget, $this->createMock(RateLimitedMailer::class))->drain());
    }

    /**
     * Un correo con una dirección inválida falla siempre y no tiene que bloquear
     * la cabeza de la cola: se aparta y los de detrás salen.
     */
    public function testUnFalloDelPropioCorreoLoApartaYSigueConLosDemas(): void
    {
        $queue = $this->queueWith([$this->row(1, 'manual'), $this->row(2, 'manual')]);
        $queue->expects($this->once())->method('recordFailure')->with(1, 'dirección inválida', true);
        $queue->expects($this->once())->method('remove')->with(2);
        $queue->method('countPending')->willReturn(0);

        $budget = $this->createMock(MailBudget::class);
        $budget->method('allows')->willReturn(true);
        $mailer = $this->createMock(RateLimitedMailer::class);
        $calls = 0;
        $mailer->method('deliver')->willReturnCallback(static function () use (&$calls): void {
            if (++$calls === 1) {
                throw new RfcComplianceException('dirección inválida');
            }
        });

        $this->assertSame(['sent' => 1, 'failed' => 1, 'waiting' => 0, 'parked' => 0], $this->drainer($queue, $budget, $mailer)->drain());
    }

    /** Lo que lleva más de un día esperando ya no sirve: se aparta sin enviarlo. */
    public function testLoCaducadoSeApartaSinEnviar(): void
    {
        $old = $this->row(1, 'manual');
        $old['queued_at'] = (new \DateTimeImmutable('-25 hours'))->format('Y-m-d H:i:s');
        $queue = $this->queueWith([$old]);
        $queue->expects($this->once())->method('recordFailure')->with(1, $this->stringContains('Caducado'), true);

        $budget = $this->createMock(MailBudget::class);
        $budget->method('allows')->willReturn(true);
        $mailer = $this->createMock(RateLimitedMailer::class);
        $mailer->expects($this->never())->method('deliver');

        $this->drainer($queue, $budget, $mailer)->drain();
    }

    /**
     * Si el correo salió pero borrar la fila falla, se aparta para que la
     * siguiente pasada no lo mande otra vez.
     */
    public function testSiNoSePuedeBorrarLoEntregadoSeApartaParaNoDuplicar(): void
    {
        $queue = $this->queueWith([$this->row(1, 'manual')]);
        $queue->method('remove')->willThrowException(new \RuntimeException('Lost connection'));
        $queue->expects($this->once())->method('recordFailure')->with(1, $this->anything(), true);

        $budget = $this->createMock(MailBudget::class);
        $budget->method('allows')->willReturn(true);

        $result = $this->drainer($queue, $budget, $this->createMock(RateLimitedMailer::class))->drain();

        $this->assertSame(1, $result['sent']);
    }

    /**
     * @return array{id: int, queued_at: string, origin: string, kind: string, recipients: int, payload: string}
     */
    private function row(int $id, string $origin, string $kind = 'news'): array
    {
        return ['id' => $id, 'queued_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'), 'origin' => $origin, 'kind' => $kind, 'recipients' => 1, 'payload' => self::PAYLOAD];
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function queueWith(array $rows): MailQueue&\PHPUnit\Framework\MockObject\MockObject
    {
        $queue = $this->createMock(MailQueue::class);
        $queue->method('pending')->willReturn($rows);
        $queue->method('unpack')->willReturn([(new Email())->from('a@test.org')->to('b@test.org')->text('x'), null]);

        return $queue;
    }

    private function drainer(MailQueue $queue, MailBudget $budget, RateLimitedMailer $mailer, ?MailDeliveryContext $context = null): MailQueueDrainer
    {
        return new MailQueueDrainer(
            $queue,
            $budget,
            $mailer,
            $context ?? new MailDeliveryContext(new CronRunContext()),
            $this->createMock(LoggerInterface::class),
        );
    }
}
