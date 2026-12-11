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
use TYPO3\CMS\Core\Core\Bootstrap;

#[AsCommand(
    name: FileCheckService::COMMAND_MISSING,
    description: 'Removes FAL records (sys_file, metadata, processed files) whose file is missing in a local storage and marks their file references deleted.',
)]
final class FalMissingCommand extends Command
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
        $files = $this->fileCheckService->findMissing(is_string($directory) ? $directory : null);
        if ($files === []) {
            $io->success('No missing files.');
            return Command::SUCCESS;
        }

        $references = $this->fileCheckService->countReferences(array_column($files, 'uid'));
        $io->table(
            ['sys_file', 'Path', 'References'],
            array_map(static fn(array $file): array => [$file['uid'], $file['path'], $references[$file['uid']] ?? 0], $files)
        );
        $summary = sprintf('%d missing files with %d file references.', count($files), array_sum($references));
        if ($input->getOption('dry-run')) {
            $io->note($summary . ' Dry run, nothing changed.');
            return Command::SUCCESS;
        }
        if (!$input->getOption('force') && !$io->confirm($summary . ' Delete the FAL records and mark the references deleted?', false)) {
            $io->note('Nothing changed.');
            return Command::SUCCESS;
        }

        Bootstrap::initializeBackendAuthentication();
        $result = $this->fileCheckService->deleteMissing($files);
        $io->success(sprintf(
            '%d sys_file records deleted, %d file references marked deleted, %d parent records updated.',
            $result['files'],
            $result['references'],
            $result['parents']
        ));
        return Command::SUCCESS;
    }
}
