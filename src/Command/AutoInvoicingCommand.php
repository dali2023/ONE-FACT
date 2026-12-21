<?php

namespace App\Command;

use App\Entity\Company;
use App\Service\InvoicingSchedulerService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:invoicing:auto', description: 'Génère les factures regroupées automatiques planifiées')]
class AutoInvoicingCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InvoicingSchedulerService $scheduler,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'Identifiant de société à traiter uniquement')
            ->addOption('date', null, InputOption::VALUE_REQUIRED, 'Date de référence (YYYY-MM-DD), aujourd’hui par défaut')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Exécute même si la planification n’est pas due');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $company = null;
        if ($input->getOption('company')) {
            $company = $this->em->getRepository(Company::class)->find((int) $input->getOption('company'));
            if (!$company) {
                $io->error('Société introuvable.');

                return Command::FAILURE;
            }
        }
        $today = null;
        if ($input->getOption('date')) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $input->getOption('date'));
            if (!$parsed) {
                $io->error('Date invalide (format attendu YYYY-MM-DD).');

                return Command::FAILURE;
            }
            $today = $parsed;
        }
        $result = $this->scheduler->run($company, $today, (bool) $input->getOption('force'));
        $io->writeln(sprintf('Sociétés traitées : %d — factures créées : %d — clients ignorés : %d', $result['companies'], count($result['invoices']), $result['skipped']));
        foreach ($result['invoices'] as $number) {
            $io->writeln('  + '.$number);
        }
        foreach ($result['errors'] as $error) {
            $io->warning($error);
        }

        return Command::SUCCESS;
    }
}
