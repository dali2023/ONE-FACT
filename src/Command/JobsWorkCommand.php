<?php

namespace App\Command;

use App\Service\JobQueue;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:jobs:work', description: 'Traite la file de tâches asynchrones (webhooks…). À planifier chaque minute ou à lancer en boucle avec --loop.')]
class JobsWorkCommand extends Command
{
    public function __construct(private readonly JobQueue $queue)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre maximal de tâches par passage', '50')
            ->addOption('loop', null, InputOption::VALUE_NONE, 'Boucle continue (pause 5 s entre deux passages)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        do {
            [$n, $ok, $ko] = $this->queue->work(max(1, (int) $input->getOption('limit')));
            if ($n || !$input->getOption('loop')) {
                $output->writeln(sprintf('%d tâche(s) traitée(s) : %d réussie(s), %d en échec définitif.', $n, $ok, $ko));
            }
            if ($input->getOption('loop')) {
                sleep(5);
            }
        } while ($input->getOption('loop'));

        return Command::SUCCESS;
    }
}
