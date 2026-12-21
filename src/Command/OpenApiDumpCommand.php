<?php

namespace App\Command;

use App\Service\OpenApiService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;

#[AsCommand(name: 'app:openapi:dump', description: 'Exporte la spécification OpenAPI de l’API v1')]
class OpenApiDumpCommand extends Command
{
    public function __construct(private readonly OpenApiService $openApi)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('file', InputArgument::OPTIONAL, 'Fichier de sortie', 'docs/openapi.json');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file = (string) $input->getArgument('file');
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $extension = strtolower(pathinfo($file, \PATHINFO_EXTENSION));
        if (in_array($extension, ['yaml', 'yml'], true)) {
            $content = Yaml::dump($this->openApi->build(), 12, 2);
        } else {
            $content = $this->openApi->toJson();
        }
        file_put_contents($file, $content."\n");
        $output->writeln('<info>Spécification OpenAPI exportée vers '.$file.'</info>');

        return Command::SUCCESS;
    }
}
