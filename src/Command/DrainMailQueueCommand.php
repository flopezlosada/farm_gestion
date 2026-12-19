<?php

namespace App\Command;

use App\Entity\QueuedMail;
use App\Service\Mail\MailQueue;
use App\Service\Mail\MailQueueDrainer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Entrega los correos que esperan en la cola porque no cupieron en el cupo
 * horario del servidor de salida. Corre en el tick horario: cada pasada suelta
 * lo que quepa y lo demás espera a la siguiente.
 *
 * --dry-run sólo cuenta lo que espera.
 */
#[AsCommand(name: 'app:drain-mail-queue', description: 'Entrega los correos aplazados por el cupo horario del servidor.')]
class DrainMailQueueCommand extends AbstractCronCommand
{
    public function __construct(
        private readonly MailQueue $queue,
        private readonly MailQueueDrainer $drainer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('force', null, InputOption::VALUE_NONE, 'Ignora el gate de la tarea programada (ejecución manual)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'No entrega; solo cuenta lo que espera');
    }

    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($input->getOption('dry-run')) {
            $io->note(sprintf('Dry-run: esperan %d correos en la cola.', $this->queue->countPending()));

            return Command::SUCCESS;
        }

        $result = $this->drainer->drain();
        $io->success(sprintf(
            'Entregados %d correos aplazados; fallan %d; siguen esperando %d.',
            $result['sent'],
            $result['failed'],
            $result['waiting'],
        ));

        if ($result['parked'] > 0) {
            $io->warning(sprintf('%d correos se dieron por perdidos (intentos agotados, caducados o ilegibles): están en queued_mail con attempts >= %d y su motivo en last_error.', $result['parked'], QueuedMail::MAX_ATTEMPTS));
        }

        return $result['sent'] + $result['failed'] > 0
            ? $this->didWork(sprintf('%d entregados, %d fallidos, %d en espera, %d perdidos', $result['sent'], $result['failed'], $result['waiting'], $result['parked']))
            : $this->nothingToDo($result['waiting'] > 0 ? sprintf('%d en espera, sin cupo esta hora', $result['waiting']) : 'Cola vacía');
    }
}
