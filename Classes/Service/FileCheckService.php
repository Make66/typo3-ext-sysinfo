<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Service;

use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\ReferenceIndex;
use TYPO3\CMS\Core\Resource\Index\Indexer;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class FileCheckService
{
    public const COMMAND_MISSING = 'sysinfo:fal:missing';
    public const COMMAND_INDEX = 'sysinfo:fal:index';

    private const ALWAYS_EXCLUDED = ['/_processed_/', '/_temp_/', '/.htaccess', '/index.html'];
    private const CHUNK_SIZE = 500;

    /** @var array<int, array{display: string, absolute: string}>|null */
    private ?array $storages = null;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly ExtensionConfiguration $extensionConfiguration,
        private readonly StorageRepository $storageRepository,
        private readonly ReferenceIndex $referenceIndex,
    ) {}

    public function check(): array
    {
        $missingFiles = $this->findMissing();
        $references = $this->countReferences(array_column($missingFiles, 'uid'));

        $missing = [];
        foreach ($missingFiles as $file) {
            $directory = $file['directory'];
            $missing[$directory] ??= ['count' => 0, 'references' => 0, 'command' => $this->getCommand(self::COMMAND_MISSING, $directory)];
            $missing[$directory]['count']++;
            $missing[$directory]['references'] += $references[$file['uid']] ?? 0;
        }

        $excessive = [];
        foreach ($this->findExcessive() as $file) {
            $directory = $file['directory'];
            $excessive[$directory] ??= ['count' => 0, 'references' => 0, 'command' => $this->getCommand(self::COMMAND_INDEX, $directory)];
            $excessive[$directory]['count']++;
        }

        $referenced = [];
        foreach ($this->getReferencedDirectories() as $directory => $count) {
            $referenced[$directory] = ['count' => $count, 'references' => 0, 'command' => ''];
        }
        ksort($missing);
        ksort($excessive);

        return [
            'cntFiles' => $this->countFiles(),
            'cntMissing' => count($missingFiles),
            'cntMissingReferences' => array_sum($references),
            'missing' => $missing,
            'missingCommand' => $this->getCommand(self::COMMAND_MISSING),
            'cntExcessive' => array_sum(array_column($excessive, 'count')),
            'excessive' => $excessive,
            'excessiveCommand' => $this->getCommand(self::COMMAND_INDEX),
            'referenced' => $referenced,
            'cntReferenced' => count($referenced),
            'storages' => array_column($this->getLocalStorages(), 'display'),
            'excludes' => $this->getExcludes(),
        ];
    }

    /**
     * sys_file records of local storages whose file does not exist.
     *
     * @return list<array{uid: int, storage: int, identifier: string, path: string, directory: string}>
     */
    public function findMissing(?string $directory = null): array
    {
        $storages = $this->getLocalStorages();
        $excludes = $this->getExcludes();
        $rows = $this->connectionPool->getConnectionForTable('sys_file')
            ->select(['uid', 'storage', 'identifier'], 'sys_file')
            ->fetchAllAssociative();

        $missing = [];
        foreach ($rows as $row) {
            $storage = $storages[(int)$row['storage']] ?? null;
            if ($storage === null) {
                continue;
            }
            $file = $this->buildFile((int)$row['storage'], (string)$row['identifier'], $storage['display'], (int)$row['uid']);
            if (($directory === null || $file['directory'] === $directory)
                && !$this->isExcluded($file['path'], $excludes)
                && !is_file($storage['absolute'] . $file['identifier'])
            ) {
                $missing[] = $file;
            }
        }
        return $missing;
    }

    /**
     * Files of local storages without sys_file record.
     *
     * @return list<array{uid: int, storage: int, identifier: string, path: string, directory: string}>
     */
    public function findExcessive(?string $directory = null): array
    {
        $known = [];
        $rows = $this->connectionPool->getConnectionForTable('sys_file')
            ->select(['storage', 'identifier'], 'sys_file')
            ->fetchAllAssociative();
        foreach ($rows as $row) {
            $known[(int)$row['storage'] . ':' . $row['identifier']] = true;
        }

        $excludes = $this->getExcludes();
        $excessive = [];
        foreach ($this->getLocalStorages() as $storageUid => $storage) {
            if (!is_dir($storage['absolute'])) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($storage['absolute'], \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($iterator as $fileInfo) {
                if (!$fileInfo->isFile()) {
                    continue;
                }
                $identifier = substr($fileInfo->getPathname(), strlen($storage['absolute']));
                if (isset($known[$storageUid . ':' . $identifier])) {
                    continue;
                }
                $file = $this->buildFile($storageUid, $identifier, $storage['display']);
                if (($directory === null || $file['directory'] === $directory) && !$this->isExcluded($file['path'], $excludes)) {
                    $excessive[] = $file;
                }
            }
        }
        usort($excessive, static fn(array $a, array $b): int => $a['path'] <=> $b['path']);
        return $excessive;
    }

    /**
     * @param list<int> $fileUids
     * @return array<int, int> sys_file uid => number of not deleted sys_file_reference records
     */
    public function countReferences(array $fileUids): array
    {
        $counts = [];
        foreach (array_chunk($fileUids, self::CHUNK_SIZE) as $chunk) {
            $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_file_reference');
            $queryBuilder->getRestrictions()->removeAll();
            $rows = $queryBuilder
                ->select('uid_local')
                ->addSelectLiteral($queryBuilder->expr()->count('uid', 'cnt'))
                ->from('sys_file_reference')
                ->where(
                    $queryBuilder->expr()->in('uid_local', $queryBuilder->createNamedParameter($chunk, Connection::PARAM_INT_ARRAY)),
                    $queryBuilder->expr()->eq('deleted', 0)
                )
                ->groupBy('uid_local')
                ->executeQuery()
                ->fetchAllAssociative();
            foreach ($rows as $row) {
                $counts[(int)$row['uid_local']] = (int)$row['cnt'];
            }
        }
        return $counts;
    }

    /**
     * Removes sys_file, sys_file_metadata and sys_file_processedfile records of the given missing files.
     * Their sys_file_reference records are marked deleted, the file counter of the parent records
     * and the reference index are updated.
     *
     * @param list<array{uid: int}> $files
     * @return array{files: int, references: int, parents: int}
     */
    public function deleteMissing(array $files): array
    {
        $result = ['files' => 0, 'references' => 0, 'parents' => 0];
        $parents = [];
        foreach (array_chunk(array_column($files, 'uid'), self::CHUNK_SIZE) as $chunk) {
            $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_file_reference');
            $queryBuilder->getRestrictions()->removeAll();
            $references = $queryBuilder
                ->select('uid', 'tablenames', 'fieldname', 'uid_foreign')
                ->from('sys_file_reference')
                ->where(
                    $queryBuilder->expr()->in('uid_local', $queryBuilder->createNamedParameter($chunk, Connection::PARAM_INT_ARRAY)),
                    $queryBuilder->expr()->eq('deleted', 0)
                )
                ->executeQuery()
                ->fetchAllAssociative();
            foreach ($references as $reference) {
                $parents[$reference['tablenames'] . ':' . $reference['uid_foreign'] . ':' . $reference['fieldname']] = $reference;
            }
            if ($references !== []) {
                $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_file_reference');
                $result['references'] += $queryBuilder
                    ->update('sys_file_reference')
                    ->set('deleted', 1)
                    ->set('tstamp', time())
                    ->where($queryBuilder->expr()->in('uid', $queryBuilder->createNamedParameter(array_column($references, 'uid'), Connection::PARAM_INT_ARRAY)))
                    ->executeStatement();
            }
            $this->deleteWhereIn('sys_file_metadata', 'file', $chunk);
            $this->deleteWhereIn('sys_file_processedfile', 'original', $chunk);
            $this->deleteWhereIn('sys_refindex', 'ref_uid', $chunk, ['ref_table' => 'sys_file']);
            $result['files'] += $this->deleteWhereIn('sys_file', 'uid', $chunk);
        }

        foreach ($parents as $parent) {
            $this->updateParent((string)$parent['tablenames'], (int)$parent['uid_foreign'], (string)$parent['fieldname']);
            $result['parents']++;
        }
        return $result;
    }

    /**
     * @param list<array{storage: int, identifier: string}> $files
     * @return array{indexed: int, failed: list<string>}
     */
    public function indexFiles(array $files): array
    {
        $result = ['indexed' => 0, 'failed' => []];
        $indexers = [];
        foreach ($files as $file) {
            try {
                $indexers[$file['storage']] ??= GeneralUtility::makeInstance(
                    Indexer::class,
                    $this->storageRepository->findByUid($file['storage'])
                );
                $indexers[$file['storage']]->createIndexEntry($file['identifier']);
                $result['indexed']++;
            } catch (\Throwable $e) {
                $result['failed'][] = $file['path'] . ': ' . $e->getMessage();
            }
        }
        return $result;
    }

    private function updateParent(string $table, int $uid, string $field): void
    {
        $fieldConfig = $GLOBALS['TCA'][$table]['columns'][$field]['config'] ?? [];
        if (($fieldConfig['type'] ?? '') === 'file') {
            $count = $this->countActiveReferences($table, $uid, $field);
            $this->connectionPool->getConnectionForTable($table)->update($table, [$field => $count], ['uid' => $uid]);
        }
        if (isset($GLOBALS['TCA'][$table])) {
            $this->referenceIndex->updateRefIndexTable($table, $uid);
        }
    }

    private function countActiveReferences(string $table, int $uid, string $field): int
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_file_reference');
        $queryBuilder->getRestrictions()->removeAll();
        return (int)$queryBuilder
            ->count('uid')
            ->from('sys_file_reference')
            ->where(
                $queryBuilder->expr()->eq('tablenames', $queryBuilder->createNamedParameter($table)),
                $queryBuilder->expr()->eq('fieldname', $queryBuilder->createNamedParameter($field)),
                $queryBuilder->expr()->eq('uid_foreign', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('deleted', 0)
            )
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * @param list<int> $values
     * @param array<string, string> $additional
     */
    private function deleteWhereIn(string $table, string $field, array $values, array $additional = []): int
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->delete($table)
            ->where($queryBuilder->expr()->in($field, $queryBuilder->createNamedParameter($values, Connection::PARAM_INT_ARRAY)));
        foreach ($additional as $column => $value) {
            $queryBuilder->andWhere($queryBuilder->expr()->eq($column, $queryBuilder->createNamedParameter($value)));
        }
        return $queryBuilder->executeStatement();
    }

    private function getCommand(string $command, ?string $directory = null): string
    {
        $line = (Environment::isComposerMode() ? 'vendor/bin/typo3 ' : 'typo3/sysext/core/bin/typo3 ') . $command;
        return $directory === null ? $line : $line . ' --directory=' . escapeshellarg($directory);
    }

    private function countFiles(): int
    {
        $storageUids = array_keys($this->getLocalStorages());
        if ($storageUids === []) {
            return 0;
        }
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_file');
        return (int)$queryBuilder
            ->count('uid')
            ->from('sys_file')
            ->where($queryBuilder->expr()->in('storage', $queryBuilder->createNamedParameter($storageUids, Connection::PARAM_INT_ARRAY)))
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * @return array{uid: int, storage: int, identifier: string, path: string, directory: string}
     */
    private function buildFile(int $storage, string $identifier, string $display, int $uid = 0): array
    {
        $path = $display . $identifier;
        return [
            'uid' => $uid,
            'storage' => $storage,
            'identifier' => $identifier,
            'path' => $path,
            'directory' => dirname($path) . '/',
        ];
    }

    /**
     * @return array<string, int> directory => number of references
     */
    private function getReferencedDirectories(): array
    {
        $storages = $this->getLocalStorages();
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_file');
        $rows = $queryBuilder
            ->select('sf.identifier', 'sf.storage')
            ->from('sys_file', 'sf')
            ->join('sf', 'sys_file_reference', 'sfr', $queryBuilder->expr()->eq('sfr.uid_local', $queryBuilder->quoteIdentifier('sf.uid')))
            ->executeQuery()
            ->fetchAllAssociative();

        $directories = [];
        foreach ($rows as $row) {
            $prefix = $storages[(int)$row['storage']]['display'] ?? '[' . $row['storage'] . ']';
            $directory = dirname($prefix . $row['identifier']) . '/';
            $directories[$directory] = ($directories[$directory] ?? 0) + 1;
        }
        ksort($directories);
        return $directories;
    }

    /**
     * @return array<int, array{display: string, absolute: string}>
     */
    private function getLocalStorages(): array
    {
        if ($this->storages !== null) {
            return $this->storages;
        }
        $publicPath = Environment::getPublicPath();
        $this->storages = [];
        foreach ($this->storageRepository->findAll() as $storage) {
            if ($storage->getDriverType() !== 'Local') {
                continue;
            }
            $configuration = $storage->getConfiguration();
            $basePath = rtrim((string)($configuration['basePath'] ?? ''), '/');
            $isRelative = ($configuration['pathType'] ?? 'relative') === 'relative';
            $display = $isRelative ? '/' . ltrim($basePath, '/') : $basePath;
            $this->storages[$storage->getUid()] = [
                'display' => $display,
                'absolute' => $isRelative ? $publicPath . $display : $basePath,
            ];
        }
        return $this->storages;
    }

    /**
     * @return list<string>
     */
    private function getExcludes(): array
    {
        try {
            $configured = (string)($this->extensionConfiguration->get('sysinfo', 'fileCheckExcludes') ?? '');
        } catch (\Throwable) {
            $configured = '';
        }
        return array_values(array_unique(array_merge(
            self::ALWAYS_EXCLUDED,
            GeneralUtility::trimExplode(',', $configured, true)
        )));
    }

    /**
     * @param list<string> $excludes
     */
    private function isExcluded(string $path, array $excludes): bool
    {
        foreach ($excludes as $exclude) {
            if (str_contains($path, $exclude)) {
                return true;
            }
        }
        return false;
    }
}
