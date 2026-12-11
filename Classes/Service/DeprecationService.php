<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Service;

use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class DeprecationService
{
    private const FILE_PATTERN = '/^typo3_deprecations_[A-Za-z0-9_.-]+\.log$/';

    public function __construct(
        private readonly ExtensionConfiguration $extensionConfiguration,
    ) {}

    /**
     * @return array{logFile: string, logFiles: list<string>, res: array, cntHidden: int}
     */
    public function getLog(string $logFile = ''): array
    {
        $logFiles = $this->getLogFiles();
        if ($logFile === '' && count($logFiles) === 1) {
            $logFile = $logFiles[0];
        }
        $path = $this->resolveLogFile($logFile);

        return [
            'logFile' => $path === null ? '' : $logFile,
            'logFiles' => $logFiles,
            'res' => $path === null ? [] : $this->parse($path),
            'cntHidden' => count($this->getHides()),
        ];
    }

    public function deleteLog(string $logFile): bool
    {
        $path = $this->resolveLogFile($logFile);
        return $path !== null && @unlink($path);
    }

    public function hide(string $hash): void
    {
        if (!preg_match('/^[0-9a-f]{40}$/', $hash)) {
            return;
        }
        $hides = $this->getHides();
        $hides[] = $hash;
        $this->writeHides(array_unique($hides));
    }

    public function clearHides(): void
    {
        $this->writeHides([]);
    }

    /**
     * @return list<string>
     */
    private function getLogFiles(): array
    {
        $files = array_values(array_filter(
            array_map('basename', glob($this->getLogPath() . 'typo3_deprecations_*.log') ?: []),
            static fn(string $file): bool => (bool)preg_match(self::FILE_PATTERN, $file)
        ));
        sort($files);
        return $files;
    }

    private function resolveLogFile(string $logFile): ?string
    {
        if (!preg_match(self::FILE_PATTERN, $logFile)) {
            return null;
        }
        $path = $this->getLogPath() . $logFile;
        return is_file($path) ? $path : null;
    }

    private function getLogPath(): string
    {
        return Environment::getVarPath() . '/log/';
    }

    /**
     * @return array<string, array{what: string, issue: string, row: string}>
     */
    private function parse(string $path): array
    {
        $hides = array_flip($this->getHides());
        $result = [];
        foreach (file($path) ?: [] as $row) {
            if (str_contains($row, 'Automatic TCA migration done during bootstrap')) {
                continue;
            }
            $entry = null;
            if (str_contains($row, '[NOTICE]') && str_contains($row, 'TYPO3 Deprecation Notice:')) {
                $issue = trim(substr($row, strpos($row, 'TYPO3 Deprecation Notice:') + 26));
                $entry = [sha1($issue), 'Notice', $issue];
            } elseif (str_contains($row, 'The TCA field') || str_contains($row, 'The TCA property')) {
                $parts = explode('.', $row);
                $entry = [
                    sha1(trim($parts[array_key_last($parts)])),
                    str_contains($row, 'The TCA field') ? 'TCA field' : 'TCA property',
                    trim($parts[0]),
                ];
            }
            if ($entry !== null && !isset($hides[$entry[0]])) {
                $result[$entry[0]] = ['what' => $entry[1], 'issue' => $entry[2], 'row' => trim($row)];
            }
        }
        return $result;
    }

    /**
     * @return list<string>
     */
    private function getHides(): array
    {
        try {
            $value = (string)($this->extensionConfiguration->get('sysinfo', 'hideDeprecations') ?? '');
        } catch (\Throwable) {
            $value = '';
        }
        return GeneralUtility::trimExplode(',', $value, true);
    }

    /**
     * @param array<string> $hides
     */
    private function writeHides(array $hides): void
    {
        $configuration = $this->extensionConfiguration->get('sysinfo');
        $configuration['hideDeprecations'] = implode(',', $hides);
        $this->extensionConfiguration->set('sysinfo', $configuration);
    }
}
