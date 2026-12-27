<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Service;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\Index\FileIndexRepository;
use TYPO3\CMS\Core\Resource\Index\MetaDataRepository;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\StorageRepository;

/**
 * Finds and removes the T3D/XML export files listed by the reports module (Security: "XML/T3D export files").
 * The report only reads sys_file, so it also lists files that no longer exist.
 */
final class ExportFileService
{
    public const COMMAND = 'sysinfo:fal:exports';

    /** The record exists, the file does not */
    public const STATE_MISSING = 'missing';
    public const STATE_EXISTS = 'exists';
    /** Storage offline or not available: nothing can be said about the file */
    public const STATE_UNKNOWN = 'unknown';

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly StorageRepository $storageRepository,
        private readonly ResourceFactory $resourceFactory,
        private readonly FileIndexRepository $fileIndexRepository,
        private readonly MetaDataRepository $metaDataRepository,
    ) {}

    /**
     * Same conditions as \TYPO3\CMS\Reports\Report\Status\SecurityStatus::getExportedFilesStatus()
     *
     * @return list<array{uid: int, path: string, state: string, references: int}>
     */
    public function find(string $identifierPrefix = ''): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_file');
        $expr = $queryBuilder->expr();
        $queryBuilder
            ->select('uid', 'storage', 'identifier')
            ->from('sys_file')
            ->where(
                $expr->like('identifier', $queryBuilder->createNamedParameter('%/_temp_/importexport/%')),
                $expr->or(
                    $expr->like('identifier', $queryBuilder->createNamedParameter('%.xml')),
                    $expr->like('identifier', $queryBuilder->createNamedParameter('%.t3d')),
                ),
            )
            ->orderBy('storage')
            ->addOrderBy('identifier');
        if ($identifierPrefix !== '') {
            $queryBuilder->andWhere($expr->like(
                'identifier',
                $queryBuilder->createNamedParameter($queryBuilder->escapeLikeWildcards($identifierPrefix) . '%')
            ));
        }

        $files = [];
        foreach ($queryBuilder->executeQuery()->fetchAllAssociative() as $row) {
            $files[] = [
                'uid' => (int)$row['uid'],
                'path' => $row['storage'] . ':' . $row['identifier'],
                'state' => $this->getState((int)$row['storage'], (string)$row['identifier']),
                'references' => $this->countReferences((int)$row['uid']),
            ];
        }
        return $files;
    }

    /**
     * Removes the record of a file that no longer exists.
     */
    public function removeRecord(int $uid): void
    {
        $this->metaDataRepository->removeByFileUid($uid);
        $this->connectionPool->getConnectionForTable('sys_file_processedfile')
            ->delete('sys_file_processedfile', ['original' => $uid]);
        $this->fileIndexRepository->remove($uid);
        $this->connectionPool->getConnectionForTable('sys_refindex')
            ->delete('sys_refindex', ['ref_table' => 'sys_file', 'ref_uid' => $uid]);
    }

    /**
     * Deletes the file through FAL, which also removes its record. If a recycler folder applies, FAL moves the file there.
     *
     * @return bool false if the file was moved to a recycler folder
     */
    public function deleteFile(int $uid): bool
    {
        $file = $this->resourceFactory->getFileObject($uid);
        $file->getStorage()->deleteFile($file);
        return $file->isDeleted();
    }

    private function getState(int $storageUid, string $identifier): string
    {
        try {
            $storage = $this->storageRepository->findByUid($storageUid);
            if ($storage === null || !$storage->isOnline()) {
                return self::STATE_UNKNOWN;
            }
            return $storage->hasFile($identifier) ? self::STATE_EXISTS : self::STATE_MISSING;
        } catch (\Exception) {
            return self::STATE_UNKNOWN;
        }
    }

    /**
     * File references plus links and other relations from the reference index.
     */
    private function countReferences(int $uid): int
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_file_reference');
        $queryBuilder->getRestrictions()->removeAll();
        $references = (int)$queryBuilder
            ->count('uid')
            ->from('sys_file_reference')
            ->where(
                $queryBuilder->expr()->eq('uid_local', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('deleted', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
            )
            ->executeQuery()
            ->fetchOne();

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_refindex');
        return $references + (int)$queryBuilder
            ->count('hash')
            ->from('sys_refindex')
            ->where(
                $queryBuilder->expr()->eq('ref_table', $queryBuilder->createNamedParameter('sys_file')),
                $queryBuilder->expr()->eq('ref_uid', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)),
                $queryBuilder->expr()->neq('tablename', $queryBuilder->createNamedParameter('sys_file_metadata')),
                $queryBuilder->expr()->neq('tablename', $queryBuilder->createNamedParameter('sys_file_reference')),
            )
            ->executeQuery()
            ->fetchOne();
    }
}
