<?php

namespace App\Command;

use App\Entity\Company;
use App\Entity\User;
use App\Service\ContractService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:contracts:invoice', description: 'Génère les factures des contrats périodiques arrivés à échéance')]
class ContractInvoicingCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly ContractService $contracts)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('date', null, InputOption::VALUE_REQUIRED, 'Date de référence (AAAA-MM-JJ), aujourd’hui par défaut');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $today = $input->getOption('date') ? (\DateTimeImmutable::createFromFormat('!Y-m-d', (string) $input->getOption('date')) ?: null) : new \DateTimeImmutable('today');
        if (!$today) {
            $io->error('Date invalide.');

            return Command::FAILURE;
        }
        $total = 0;
        foreach ($this->em->getRepository(Company::class)->findBy(['active' => true]) as $company) {
            $user = null;
            $users = $this->em->getRepository(User::class)->findBy(['company' => $company, 'active' => true], ['id' => 'ASC']);
            foreach (['facturier', 'admin', 'direction'] as $role) {
                foreach ($users as $u) {
                    if ($u->role === $role) {
                        $user = $u;
                        break 2;
                    }
                }
            }
            $user ??= $users[0] ?? null;
            if (!$user) {
                continue;
            }
            $res = $this->contracts->run($user, $company, $today);
            foreach ($res['invoices'] as $n) {
                $io->writeln(sprintf('%s : facture %s générée', $company->name, $n));
            }
            foreach ($res['errors'] as $e) {
                $io->warning($e);
            }
            $total += count($res['invoices']);
        }
        $io->success(sprintf('%d facture(s) générée(s).', $total));

        return Command::SUCCESS;
    }
}
