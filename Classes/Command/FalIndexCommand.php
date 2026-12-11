<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Taketool\Sysinfo\Service\FileCheckService;

#[AsCommand(
    name: FileCheckService::COMMAND_INDEX,
    description: 'Creates FAL records (sys_file, metadata) for files in local storages that have none.',
)]
final class FalIndexCommand extends Command
{
    public function __construct(
        private readonly FileCheckService $fileCheckService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('directory', 'd', InputOption::VALUE_REQUIRED, 'Only this directory (not recursive), e.g. /fileadmin/user_upload/')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only list the files')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Do not ask for confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $directory = $input->getOption('directory');
        $files = $this->fileCheckService->findExcessive(is_string($directory) ? $directory : null);
        if ($files === []) {
            $io->success('No files without FAL record.');
            return Command::SUCCESS;
        }

        $io->listing(array_column($files, 'path'));
        $summary = sprintf('%d files without FAL record.', count($files));
        if ($input->getOption('dry-run')) {
            $io->note($summary . ' Dry run, nothing changed.');
            return Command::SUCCESS;
        }
        if (!$input->getOption('force') && !$io->confirm($summary . ' Index them?', false)) {
            $io->note('Nothing changed.');
            return Command::SUCCESS;
        }

        $result = $this->fileCheckService->indexFiles($files);
        if ($result['failed'] !== []) {
            $io->warning(array_merge(['Not indexed:'], $result['failed']));
        }
        $io->success(sprintf('%d files indexed.', $result['indexed']));
        return $result['failed'] === [] ? Command::SUCCESS : Command::FAILURE;
    }
}
