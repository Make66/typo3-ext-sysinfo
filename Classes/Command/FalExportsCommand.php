<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Taketool\Sysinfo\Service\ExportFileService;
use TYPO3\CMS\Core\Core\Bootstrap;

#[AsCommand(
    name: ExportFileService::COMMAND,
    description: 'Removes records of T3D/XML export files that no longer exist, optionally the files too (reports module: XML/T3D export files).',
)]
final class FalExportsCommand extends Command
{
    public function __construct(
        private readonly ExportFileService $exportFileService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setHelp(
                'Handles the .t3d and .xml files in _temp_/importexport/ that the reports module lists.' . LF
                . 'By default only records whose file is gone are removed; with --delete-files existing files are deleted as well.' . LF
                . 'Files that are still referenced and files in storages that are offline are never touched.'
            )
            ->addOption('path', 'p', InputOption::VALUE_REQUIRED, 'Only files whose identifier starts with this, e.g. /user_upload/')
            ->addOption('delete-files', null, InputOption::VALUE_NONE, 'Also delete export files that still exist')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only list the files')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Do not ask for confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $path = $input->getOption('path');
        $files = $this->exportFileService->find(is_string($path) ? $path : '');
        if ($files === []) {
            $io->success('No export files.');
            return Command::SUCCESS;
        }

        $deleteFiles = (bool)$input->getOption('delete-files');
        $rows = [];
        $toRemove = [];
        $toDelete = [];
        foreach ($files as $file) {
            if ($file['references'] > 0) {
                $action = 'skip (referenced)';
            } elseif ($file['state'] === ExportFileService::STATE_MISSING) {
                $action = 'remove record';
                $toRemove[] = $file;
            } elseif ($file['state'] === ExportFileService::STATE_UNKNOWN) {
                $action = 'skip (storage not available)';
            } elseif ($deleteFiles) {
                $action = 'delete file';
                $toDelete[] = $file;
            } else {
                $action = 'skip (needs --delete-files)';
            }
            $rows[] = [$file['uid'], $file['path'], $file['state'], $file['references'], $action];
        }
        $io->table(['sys_file', 'File', 'State', 'References', 'Action'], $rows);

        $summary = sprintf(
            '%d export files: %d records to remove, %d files to delete, %d skipped.',
            count($files),
            count($toRemove),
            count($toDelete),
            count($files) - count($toRemove) - count($toDelete)
        );
        if ($input->getOption('dry-run') || ($toRemove === [] && $toDelete === [])) {
            $io->note($summary . ' Nothing changed.');
            return Command::SUCCESS;
        }
        if (!$input->getOption('force') && !$io->confirm($summary . ' Continue?', false)) {
            $io->note('Nothing changed.');
            return Command::SUCCESS;
        }

        Bootstrap::initializeBackendAuthentication();
        $removed = $deleted = $recycled = $failed = 0;
        foreach ($toRemove as $file) {
            try {
                $this->exportFileService->removeRecord($file['uid']);
                $removed++;
            } catch (\Throwable $e) {
                $failed++;
                $io->error(sprintf('%s: %s', $file['path'], $e->getMessage()));
            }
        }
        foreach ($toDelete as $file) {
            try {
                $this->exportFileService->deleteFile($file['uid']) ? $deleted++ : $recycled++;
            } catch (\Throwable $e) {
                $failed++;
                $io->error(sprintf('%s: %s', $file['path'], $e->getMessage()));
            }
        }
        if ($recycled > 0) {
            $io->warning($recycled . ' files were moved to a recycler folder. They still exist; empty the folder to delete them.');
        }
        $result = sprintf('%d records removed, %d files deleted, %d failed.', $removed, $deleted, $failed);
        if ($failed > 0) {
            $io->warning($result);
            return Command::FAILURE;
        }
        $io->success($result);
        return Command::SUCCESS;
    }
}
