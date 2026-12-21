<?php

namespace App\Command;

use App\Entity\Company;
use App\Service\NotificationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:notifications:scan', description: 'Génère les notifications périodiques (factures échues, stock bas, tâches) et purge les anciennes lues')]
class ScanNotificationsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NotificationService $notifications,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('purge-days', null, InputOption::VALUE_REQUIRED, 'Supprime les notifications lues depuis plus de N jours', '90');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $total = 0;
        foreach ($this->em->getRepository(Company::class)->findBy(['active' => true]) as $company) {
            $n = $this->notifications->scan($company);
            $io->writeln(sprintf('%s : %d notification(s) créée(s)', $company->name, $n));
            $total += $n;
        }
        $purged = $this->notifications->purge(max(1, (int) $input->getOption('purge-days')));
        $io->success(sprintf('%d créée(s), %d purgée(s).', $total, $purged));

        return Command::SUCCESS;
    }
}
