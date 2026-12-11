<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Taketool\Sysinfo\Service\Sha1Service;

#[AsCommand(
    name: 'sysinfo:sha1:generate',
    description: 'Writes the SHA1 baseline of all installed TYPO3 core packages for the running core version.',
)]
final class Sha1GenerateCommand extends Command
{
    public function __construct(
        private readonly Sha1Service $sha1Service,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $packages = $this->sha1Service->getCorePackages();
        if ($packages === []) {
            $io->error('No core packages found for TYPO3 ' . $this->sha1Service->getVersion() . '.');
            return Command::FAILURE;
        }
        $io->writeln('Core packages (' . count($packages) . '): ' . implode(', ', array_keys($packages)));

        $counts = $this->sha1Service->generateBaseline();

        $io->success(sprintf(
            'Baseline %s written to %s (php: %d, js: %d files).',
            $this->sha1Service->getVersion(),
            $this->sha1Service->getBaselineDirectory(),
            $counts['php'],
            $counts['js']
        ));
        return Command::SUCCESS;
    }
}
