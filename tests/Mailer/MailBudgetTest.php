<?php

namespace App\Tests\Mailer;

use App\Mailer\MailBudget;
use App\Mailer\MailOrigin;
use App\Repository\NotificationLogRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * El reparto del cupo horario del servidor de correo (200 destinatarios por
 * hora, con 10 de margen): automáticos hasta 100, todo hasta 150 y sólo lo
 * puntual hasta 190.
 */
class MailBudgetTest extends TestCase
{
    /**
     * @return iterable<string, array{MailOrigin, int, bool, int, int, bool}>
     */
    public static function reglas(): iterable
    {
        // origen, destinatarios, puntual, total ya enviado, automáticos ya enviados, ¿cabe?
        yield 'automático con hueco' => [MailOrigin::Automatic, 1, false, 10, 10, true];
        yield 'automático justo en su tope' => [MailOrigin::Automatic, 1, false, 99, 99, true];
        yield 'automático que pasaría de 100' => [MailOrigin::Automatic, 2, false, 99, 99, false];
        yield 'automático con 100 hechos' => [MailOrigin::Automatic, 1, false, 100, 100, false];
        yield 'automático bajo su tope pero con el total lleno por manuales' => [MailOrigin::Automatic, 1, false, 150, 40, false];
        yield 'automático puntual NO se salta su tope' => [MailOrigin::Automatic, 1, true, 100, 100, false];
        yield 'manual con hueco, aunque los automáticos estén agotados' => [MailOrigin::Manual, 1, false, 100, 100, true];
        yield 'manual masivo hasta 150' => [MailOrigin::Manual, 1, false, 149, 100, true];
        yield 'manual masivo que pasaría de 150' => [MailOrigin::Manual, 2, false, 149, 100, false];
        yield 'manual masivo con 150 hechos' => [MailOrigin::Manual, 1, false, 150, 100, false];
        yield 'manual puntual pasa del 150' => [MailOrigin::Manual, 1, true, 150, 100, true];
        yield 'manual puntual hasta el techo de 190' => [MailOrigin::Manual, 1, true, 189, 100, true];
        yield 'manual puntual con el techo lleno' => [MailOrigin::Manual, 1, true, 190, 100, false];
        yield 'manual puntual de 5 que pasaría de 190' => [MailOrigin::Manual, 5, true, 186, 100, false];
    }

    #[DataProvider('reglas')]
    public function testLaReglaDeReparto(MailOrigin $origin, int $recipients, bool $punctual, int $total, int $automatic, bool $expected): void
    {
        $this->assertSame($expected, MailBudget::fits($origin, $recipients, $punctual, $total, $automatic));
    }

    /** Lo ya enviado en la ventana sale de la bitácora. */
    public function testCuentaLoEnviadoEnLaUltimaHora(): void
    {
        $logs = $this->createMock(NotificationLogRepository::class);
        $logs->expects($this->once())
            ->method('countSentEmailsSince')
            ->with($this->callback(static fn (\DateTimeImmutable $since): bool => abs($since->getTimestamp() - (time() - MailBudget::WINDOW_MINUTES * 60)) < 5))
            ->willReturn(['total' => 150, 'automatic' => 10]);

        $budget = new MailBudget($logs, $this->createMock(LoggerInterface::class));

        $this->assertFalse($budget->allows(MailOrigin::Manual, 1, false));
    }

    /**
     * Si no se puede contar (columna nueva aún sin aplicar en una base), no se
     * abre el grifo: sólo pasa lo puntual, y lo masivo se aplaza.
     */
    public function testSiNoSePuedeContarSoloPasaLoPuntual(): void
    {
        $logs = $this->createMock(NotificationLogRepository::class);
        $logs->method('countSentEmailsSince')->willThrowException(new \RuntimeException('Unknown column origin'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('error');
        $budget = new MailBudget($logs, $logger);

        $this->assertTrue($budget->allows(MailOrigin::Manual, 1, true));
        $this->assertFalse($budget->allows(MailOrigin::Automatic, 50, false));
    }
}
