<?php

namespace App\Command;

use App\Repository\WorkerRepository;
use App\Service\Staff\VacationBalanceCalculator;
use App\Service\Staff\VacationBalanceNotifier;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Avisa de los días de vacaciones del año anterior que siguen sin gastarse y
 * caducan el 31 de marzo.
 *
 * Tres escalones: el 2 de enero (que se enteren de que arrastran días), el 15 de
 * febrero y el 15 de marzo (última llamada). A cada trabajador con días por
 * gastar le llega a la bandeja, al móvil y al correo; a quien gestiona el
 * personal le llega un único resumen por escalón con todos los afectados.
 *
 * La tarea corre a diario y manda el escalón más alto alcanzado si aún no salió,
 * anclado en el año, el escalón y la persona: si el reloj se cae el 15 de
 * febrero, el aviso sale el 16 en vez de perderse, y nadie recibe el mismo
 * escalón dos veces. Pasado el 31 de marzo ya no hay nada que avisar.
 */
#[AsCommand(name: 'app:send-vacation-carryover-notices', description: 'Avisa de las vacaciones arrastradas que caducan el 31 de marzo.')]
class SendVacationCarryoverNoticesCommand extends AbstractCronCommand
{
    /** Clase de efecto en el guardián de idempotencia y en la bitácora de avisos. */
    private const KIND = 'vacation_carryover_notice';

    /** Escalones (mes, día) en que se avisa, de menor a mayor. */
    private const STEPS = [[1, 2], [2, 15], [3, 15]];

    public function __construct(
        private readonly WorkerRepository $workers,
        private readonly VacationBalanceCalculator $balances,
        private readonly VacationBalanceNotifier $notifier,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('date', null, InputOption::VALUE_REQUIRED, 'Día de referencia (YYYY-MM-DD), para probar escalones sin esperar')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Ignora el gate de la tarea programada (ejecución manual)')
            ->addOption('resend', null, InputOption::VALUE_NONE, 'Reenvía aunque el aviso de este escalón ya conste emitido')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'No envía, sólo lista a quién avisaría');
    }

    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $date = $this->optionalDate($input, $io);
        if (false === $date) {
            return Command::FAILURE;
        }
        $madrid = new \DateTimeZone('Europe/Madrid');
        $today = null !== $date
            ? new \DateTimeImmutable($date->format('Y-m-d'), $madrid)
            : new \DateTimeImmutable('today', $madrid);

        $year = (int) $today->format('Y');
        $step = self::stepFor($today);
        if (null === $step) {
            return $this->nothingToDo('fuera de la temporada de avisos (2 de enero a 31 de marzo)');
        }

        // Fecha FIJA del escalón: la clave de idempotencia incluye el día, y con
        // «hoy» el mismo aviso saldría cada mañana hasta el siguiente escalón.
        [$stepMonth, $stepDay] = self::STEPS[$step - 1];
        $stepDate = new \DateTimeImmutable(sprintf('%d-%02d-%02d', $year, $stepMonth, $stepDay), $madrid);

        $owing = [];
        $sent = 0;
        foreach ($this->workers->findActive() as $worker) {
            $balance = $this->balances->forYear($worker, $year, $today);
            if ($balance->carryPending() <= 0) {
                continue;
            }
            $owing[] = ['name' => $worker->getName(), 'days' => $balance->carryPending()];
            $io->writeln(sprintf('· %s: %d día(s) por gastar', $worker->getName(), $balance->carryPending()));
            if ($input->getOption('dry-run')) {
                continue;
            }
            if (!$this->notifier->canReach($worker)) {
                // Sin cuenta no se apunta como emitido: cuando se le dé acceso, el aviso tiene que salir.
                $io->warning(sprintf('%s no tiene cuenta de acceso: no se le puede avisar.', $worker->getName()));
                continue;
            }

            $emitted = $this->emitOnce(
                self::KIND,
                fn () => $this->notifier->carryoverPending($worker, $balance),
                $input,
                reference: sprintf('%d:step-%d:worker-%d', $year, $step, $worker->getId()),
                on: $stepDate,
                target: $worker->getName(),
            );
            if ($emitted) {
                ++$sent;
            }
        }

        if ([] === $owing) {
            return $this->nothingToDo('nadie tiene vacaciones arrastradas por gastar');
        }
        if ($input->getOption('dry-run')) {
            return Command::SUCCESS;
        }

        $this->emitOnce(
            self::KIND,
            fn () => $this->notifier->carryoverDigest($year, $owing),
            $input,
            reference: sprintf('%d:step-%d:staff', $year, $step),
            on: $stepDate,
            target: 'gestión de personal',
        );

        $io->success(sprintf('%d aviso(s) a trabajadores y resumen a gestión.', $sent));

        return $this->didWork(sprintf('%d trabajador(es) avisados de %d con días por gastar', $sent, \count($owing)));
    }

    /**
     * El escalón alcanzado un día, o null si está fuera de temporada (antes del
     * primero o pasado el 31 de marzo).
     *
     * @param \DateTimeImmutable $today Día de referencia.
     *
     * @return int|null Índice del escalón (1 a 3).
     */
    public static function stepFor(\DateTimeImmutable $today): ?int
    {
        if ($today > VacationBalanceCalculator::deadline((int) $today->format('Y'))) {
            return null;
        }

        $monthDay = (int) $today->format('n') * 100 + (int) $today->format('j');
        $reached = null;
        foreach (self::STEPS as $index => [$month, $day]) {
            if ($month * 100 + $day <= $monthDay) {
                $reached = $index + 1;
            }
        }

        return $reached;
    }
}
