<?php

namespace App\Command;

use App\Service\AppSettings;
use App\Service\ConsumerGroup\ConsumerGroupClosingReminder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Recuerda el cierre de un pedido del grupo de consumo a las familias que aún no
 * se han apuntado ({@see ConsumerGroupClosingReminder}).
 *
 * Pensado para correr a diario: avisa de los pedidos que cierran EXACTAMENTE
 * «hoy + N días», con N en {@see AppSettings::CONSUMER_GROUP_CLOSING_DAYS_BEFORE}.
 * Con --date se fuerza el día de cierre (pruebas y reenvíos).
 *
 * --dry-run muestra qué pedidos y a cuánta gente avisaría, sin enviar nada.
 */
#[AsCommand(name: 'app:send-consumer-group-closing-reminders', description: 'Recordatorio del cierre de un pedido del grupo de consumo a quien aún no se ha apuntado.')]
class SendConsumerGroupClosingRemindersCommand extends AbstractCronCommand
{
    public function __construct(
        private readonly ConsumerGroupClosingReminder $reminder,
        private readonly AppSettings $settings,
    ) {
        parent::__construct();
    }

    /**
     * {@inheritdoc}
     */
    protected function configure(): void
    {
        $this
            ->addOption('date', null, InputOption::VALUE_REQUIRED, 'Día de cierre de los pedidos (YYYY-MM-DD); ignora la antelación')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Ignora el interruptor de la tarea programada (ejecución manual)')
            ->addOption('resend', null, InputOption::VALUE_NONE, 'Reenvía el correo aunque ya conste emitido')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'No envía, sólo lista pedidos y destinatarios');
    }

    /**
     * {@inheritdoc}
     */
    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $target = $this->optionalDate($input, $io);
        if ($target === false) {
            return Command::FAILURE;
        }
        $target ??= (new \DateTimeImmutable('today'))
            ->modify(sprintf('+%d days', $this->settings->getInt(AppSettings::CONSUMER_GROUP_CLOSING_DAYS_BEFORE)));

        $rounds = $this->reminder->roundsClosingOn($target);
        $io->section(sprintf('Pedidos del grupo de consumo que cierran el %s', $target->format('Y-m-d')));

        if ($rounds === []) {
            $io->note('Ningún pedido abierto cierra ese día. No se envía nada.');

            return $this->nothingToDo(sprintf('Ningún pedido cierra el %s', $target->format('Y-m-d')));
        }

        $dryRun = (bool) $input->getOption('dry-run');
        $sent = ['inbox' => 0, 'email' => 0, 'push' => 0];
        foreach ($rounds as $round) {
            $pending = count($this->reminder->pendingPartners($round));
            $io->writeln(sprintf('%s: %d persona(s) sin apuntarse.', $round->getTitle(), $pending));
            if ($dryRun) {
                continue;
            }
            foreach ($this->reminder->notify($round, (bool) $input->getOption('resend')) as $channel => $count) {
                $sent[$channel] += $count;
            }
        }

        if ($dryRun) {
            $io->success('Dry-run: no se ha enviado nada.');

            return Command::SUCCESS;
        }

        $summary = sprintf(
            '%d pedido(s) que cierran el %s · %d correo(s) · %d aviso(s) al móvil · %d en la bandeja',
            count($rounds),
            $target->format('Y-m-d'),
            $sent['email'],
            $sent['push'],
            $sent['inbox'],
        );
        $io->success($summary);

        return array_sum($sent) > 0 ? $this->didWork($summary) : $this->nothingToDo($summary . ' (ya avisados o todo apuntado)');
    }
}
