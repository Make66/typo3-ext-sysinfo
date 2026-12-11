<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Service;

use TYPO3\CMS\Belog\Domain\Model\Constraint;
use TYPO3\CMS\Belog\Domain\Repository\LogEntryRepository;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class SyslogService
{
    public const LOG_TYPES = [0, 1, 2, 3, 4];
    private const MAX_READ = 10000;
    private const MAX_SHOWN = 20;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly LogEntryRepository $logEntryRepository,
    ) {}

    public function getLog(int $logType): array
    {
        $constraint = new Constraint();
        $constraint->setStartTimestamp(0);
        $constraint->setEndTimestamp(time());
        $constraint->setNumber(self::MAX_READ);
        $logs = $this->logEntryRepository->findByConstraint($constraint);

        $logsCount = array_fill_keys(self::LOG_TYPES, 0);
        $grouped = [];
        foreach ($logs as $log) {
            $logsCount[$log->getError()] = ($logsCount[$log->getError()] ?? 0) + 1;
            if ($log->getError() !== $logType) {
                continue;
            }
            $hash = md5($log->getDetails());
            $grouped[$hash] ??= ['cnt' => 0, 'detail' => $log->getDetails(), 'uids' => [], 'ts' => $log->getTstamp()];
            $grouped[$hash]['cnt']++;
            $grouped[$hash]['uids'][] = $log->getUid();
        }
        usort($grouped, static fn(array $a, array $b): int => $b['cnt'] <=> $a['cnt']);

        $shown = array_slice($grouped, 0, self::MAX_SHOWN);
        foreach ($shown as &$entry) {
            $entry['uidList'] = implode(',', $entry['uids']);
            unset($entry['uids']);
        }
        unset($entry);

        return [
            'cntLogs' => count($logs),
            'cntErrors' => $logsCount[$logType] ?? 0,
            'cntErrorsShown' => array_sum(array_column($shown, 'cnt')),
            'logs' => $shown,
            'logsCount' => $logsCount,
            'maxShown' => self::MAX_SHOWN,
        ];
    }

    public function deleteByUidList(string $uidList): int
    {
        $uids = array_filter(GeneralUtility::intExplode(',', $uidList, true));
        if ($uids === []) {
            return 0;
        }
        $deleted = 0;
        foreach (array_chunk($uids, 1000) as $chunk) {
            $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_log');
            $deleted += $queryBuilder
                ->delete('sys_log')
                ->where($queryBuilder->expr()->in('uid', $queryBuilder->createNamedParameter($chunk, Connection::PARAM_INT_ARRAY)))
                ->executeStatement();
        }
        return $deleted;
    }

    public function deleteByLogType(int $logType): int
    {
        return $this->connectionPool->getConnectionForTable('sys_log')
            ->delete('sys_log', ['error' => $logType], [Connection::PARAM_INT]);
    }
}
