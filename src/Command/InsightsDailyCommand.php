<?php

namespace App\Command;

use App\Entity\Company;
use App\Service\InsightService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:insights:daily', description: 'Affiche le résumé quotidien d’activité et les alertes de chaque société')]
class InsightsDailyCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly InsightService $insights)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        foreach ($this->em->getRepository(Company::class)->findAll() as $company) {
            $s = $this->insights->dailySummary($company);
            $output->writeln(sprintf('<info>%s — %s</info>', $company->name, $s['date']->format('d/m/Y')));
            foreach ($s['lines'] as $l) {
                $output->writeln('  '.$l);
            }
            foreach ($s['alerts'] as $a) {
                $output->writeln('  ! '.$a);
            }
        }

        return Command::SUCCESS;
    }
}
