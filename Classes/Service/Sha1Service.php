<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Service;

use Composer\InstalledVersions;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

final class Sha1Service
{
    public const FILE_TYPES = ['php', 'js'];
    public const INDEX_PHP_KEY = './public/index.php';
    private const PACKAGE_TYPE = 'typo3-cms-framework';

    public function __construct(
        private readonly Typo3Version $typo3Version,
    ) {}

    public function getVersion(): string
    {
        return $this->typo3Version->getVersion();
    }

    public function getBaselineDirectory(?string $version = null): string
    {
        return ExtensionManagementUtility::extPath('sysinfo') . 'Resources/Private/SHA1/' . ($version ?? $this->getVersion());
    }

    public function getBaselineFile(string $fileType, ?string $version = null): string
    {
        return $this->getBaselineDirectory($version) . '/typo3_files_' . $fileType . '.txt.gz';
    }

    /**
     * Core packages in lockstep with the running core version: key "./typo3/cms-core" => absolute install path.
     *
     * @return array<string, string>
     */
    public function getCorePackages(): array
    {
        $packages = [];
        foreach (InstalledVersions::getInstalledPackagesByType(self::PACKAGE_TYPE) as $name) {
            if (ltrim((string)InstalledVersions::getPrettyVersion($name), 'v') !== $this->getVersion()) {
                continue;
            }
            $path = realpath((string)InstalledVersions::getInstallPath($name));
            if ($path !== false) {
                $packages['./' . $name] = $path;
            }
        }
        ksort($packages);
        return $packages;
    }

    /**
     * @return array<string, string> key "./typo3/cms-core/Classes/..." => sha1
     */
    public function hashInstalledFiles(string $fileType): array
    {
        $hashes = [];
        foreach ($this->getCorePackages() as $key => $path) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if ($file->isFile() && strtolower($file->getExtension()) === $fileType) {
                    $hashes[$key . substr($file->getPathname(), strlen($path))] = (string)sha1_file($file->getPathname());
                }
            }
        }
        if ($fileType === 'php' && is_file(Environment::getPublicPath() . '/index.php')) {
            $hashes[self::INDEX_PHP_KEY] = (string)sha1_file(Environment::getPublicPath() . '/index.php');
        }
        ksort($hashes);
        return $hashes;
    }

    /**
     * @return array<string, int> fileType => number of hashed files
     */
    public function generateBaseline(): array
    {
        $directory = $this->getBaselineDirectory();
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create directory ' . $directory, 1765459200);
        }
        $counts = [];
        foreach (self::FILE_TYPES as $fileType) {
            $lines = '';
            foreach ($this->hashInstalledFiles($fileType) as $key => $sha1) {
                $lines .= $sha1 . '  ' . $key . "\n";
            }
            if (file_put_contents($this->getBaselineFile($fileType), gzencode($lines, 9)) === false) {
                throw new \RuntimeException('Cannot write ' . $this->getBaselineFile($fileType), 1765459201);
            }
            $counts[$fileType] = substr_count($lines, "\n");
        }
        return $counts;
    }

    /**
     * @return array<string, string>|null key => sha1, null if no baseline exists for the running version
     */
    public function loadBaseline(string $fileType): ?array
    {
        $file = $this->getBaselineFile($fileType);
        if (!is_file($file)) {
            return null;
        }
        $content = gzdecode((string)file_get_contents($file));
        if ($content === false) {
            throw new \RuntimeException('Baseline is not a valid gzip file: ' . $file, 1765459202);
        }
        $baseline = [];
        foreach (explode("\n", $content) as $line) {
            $parts = explode('  ', $line, 2);
            if (count($parts) === 2) {
                $baseline[$parts[1]] = $parts[0];
            }
        }
        return $baseline;
    }

    /**
     * @return array{baselineFile: string, hasBaseline: bool, cntChecked: int, altered: list<string>, unknown: list<string>, missing: list<string>}
     */
    public function compare(string $fileType): array
    {
        $result = [
            'baselineFile' => $this->getBaselineFile($fileType),
            'hasBaseline' => false,
            'cntChecked' => 0,
            'altered' => [],
            'unknown' => [],
            'missing' => [],
        ];
        $baseline = $this->loadBaseline($fileType);
        if ($baseline === null) {
            return $result;
        }
        $installed = $this->hashInstalledFiles($fileType);
        unset($baseline[self::INDEX_PHP_KEY], $installed[self::INDEX_PHP_KEY]);

        $result['hasBaseline'] = true;
        $result['cntChecked'] = count($installed);
        foreach ($installed as $key => $sha1) {
            if (!isset($baseline[$key])) {
                $result['unknown'][] = $key;
            } elseif ($baseline[$key] !== $sha1) {
                $result['altered'][] = $key;
            }
        }
        $packageKeys = array_keys($this->getCorePackages());
        foreach (array_diff_key($baseline, $installed) as $key => $_) {
            foreach ($packageKeys as $packageKey) {
                if (str_starts_with($key, $packageKey . '/')) {
                    $result['missing'][] = $key;
                    break;
                }
            }
        }
        return $result;
    }

    /**
     * @return bool|null null if no baseline exists for the running version
     */
    public function isIndexPhpUnchanged(): ?bool
    {
        $expected = $this->loadBaseline('php')[self::INDEX_PHP_KEY] ?? null;
        $file = Environment::getPublicPath() . '/index.php';
        if ($expected === null || !is_file($file)) {
            return null;
        }
        return sha1_file($file) === $expected;
    }
}
