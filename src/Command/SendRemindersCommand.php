<?php

namespace App\Command;

use App\Entity\Company;
use App\Service\ReminderService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:reminders:send', description: 'Envoie les relances e-mail automatiques des factures échues')]
class SendRemindersCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ReminderService $reminders,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'Identifiant de société à traiter uniquement')
            ->addOption('date', null, InputOption::VALUE_REQUIRED, 'Date de référence (YYYY-MM-DD), aujourd’hui par défaut');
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
        $result = $this->reminders->sendDueReminders($company, $today);
        $io->writeln(sprintf('Sociétés traitées : %d — relances envoyées : %d — ignorées : %d', $result['companies'], $result['sent'], $result['skipped']));
        foreach ($result['errors'] as $error) {
            $io->warning($error);
        }

        return Command::SUCCESS;
    }
}
