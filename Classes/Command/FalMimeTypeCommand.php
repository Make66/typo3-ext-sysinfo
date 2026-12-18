<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Taketool\Sysinfo\Service\MimeTypeService;
use TYPO3\CMS\Core\Core\Bootstrap;

#[AsCommand(
    name: MimeTypeService::COMMAND,
    description: 'Repairs sys_file records whose mime type does not match the file extension (reports module: FAL consistency check).',
)]
final class FalMimeTypeCommand extends Command
{
    public function __construct(
        private readonly MimeTypeService $mimeTypeService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setHelp(
                'reindex: TYPO3 detects a matching type now (e.g. fonts, SCSS, see MimeTypeService::COMPATIBILITY), the record is updated.' . LF
                . 'convert: the image content does not match its extension (e.g. PNG saved as favicon.ico); with --convert it is rewritten'
                . ' in the format of its extension, so file name and references stay. JPEG content saved as .png grows in size.' . LF
                . 'review: anything else, e.g. HTML in a .js file. Check these files by hand; they are not changed.' . LF
                . 'missing: the record exists, the file does not. Not changed; update the storage index (scheduler task) first.'
            )
            ->addOption('path', 'p', InputOption::VALUE_REQUIRED, 'Only files whose identifier starts with this, e.g. /templates/')
            ->addOption('convert', 'c', InputOption::VALUE_NONE, 'Also convert images whose content does not match their extension')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only list the files')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Do not ask for confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $path = $input->getOption('path');
        $files = $this->mimeTypeService->check(is_string($path) ? $path : '');
        if ($files === []) {
            $io->success('No files with inconsistent mime types.');
            return Command::SUCCESS;
        }

        $io->table(
            ['sys_file', 'File', 'Stored', 'Detected now', 'Expected', 'Action'],
            array_map(
                static fn(array $file): array => [$file['uid'], $file['path'], $file['stored'], $file['detected'], $file['expected'], $file['action']],
                $files
            )
        );
        $actions = [MimeTypeService::ACTION_REINDEX];
        if ($input->getOption('convert')) {
            $actions[] = MimeTypeService::ACTION_CONVERT;
        }
        $count = array_count_values(array_column($files, 'action')) + [
            MimeTypeService::ACTION_REINDEX => 0,
            MimeTypeService::ACTION_CONVERT => 0,
            MimeTypeService::ACTION_REVIEW => 0,
            MimeTypeService::ACTION_MISSING => 0,
        ];
        $summary = sprintf(
            '%d files: %d to re-index, %d images to convert%s, %d to review by hand, %d missing.',
            count($files),
            $count[MimeTypeService::ACTION_REINDEX],
            $count[MimeTypeService::ACTION_CONVERT],
            in_array(MimeTypeService::ACTION_CONVERT, $actions, true) ? '' : ' (needs --convert)',
            $count[MimeTypeService::ACTION_REVIEW],
            $count[MimeTypeService::ACTION_MISSING]
        );
        $toFix = array_values(array_filter($files, static fn(array $file): bool => in_array($file['action'], $actions, true)));
        if ($input->getOption('dry-run') || $toFix === []) {
            $io->note($summary . ' Nothing changed.');
            return Command::SUCCESS;
        }
        if (!$input->getOption('force') && !$io->confirm($summary . ' Fix ' . count($toFix) . ' files?', false)) {
            $io->note('Nothing changed.');
            return Command::SUCCESS;
        }

        Bootstrap::initializeBackendAuthentication();
        $failed = 0;
        foreach ($toFix as $file) {
            try {
                $mimeType = $this->mimeTypeService->fix($file['uid'], $actions);
                $io->writeln(sprintf('%s: %s', $file['path'], $mimeType), OutputInterface::VERBOSITY_VERBOSE);
            } catch (\Throwable $e) {
                $failed++;
                $io->error(sprintf('%s: %s', $file['path'], $e->getMessage()));
            }
        }
        $io->success(sprintf('%d files fixed, %d failed.', count($toFix) - $failed, $failed));
        return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
