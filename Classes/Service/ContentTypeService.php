<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Service;

use TYPO3\CMS\Core\Database\ConnectionPool;

final class ContentTypeService
{
    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly RootlineService $rootlineService,
    ) {}

    /**
     * @return list<array{CType: string, cnt: int}>
     */
    public function getContentTypes(): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('tt_content');
        $rows = $queryBuilder
            ->select('CType')
            ->addSelectLiteral($queryBuilder->expr()->count('uid', 'cnt'))
            ->from('tt_content')
            ->where($queryBuilder->expr()->neq('CType', $queryBuilder->createNamedParameter('')))
            ->groupBy('CType')
            ->orderBy('CType')
            ->executeQuery()
            ->fetchAllAssociative();

        return array_map(
            static fn(array $row): array => ['CType' => (string)$row['CType'], 'cnt' => (int)$row['cnt']],
            $rows
        );
    }

    /**
     * Includes hidden and deleted records and pages, flagged per row.
     *
     * @return list<array<string, mixed>>
     */
    public function getUsages(string $cType): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('tt_content');
        $queryBuilder->getRestrictions()->removeAll();
        $rows = $queryBuilder
            ->select('c.uid', 'c.pid', 'c.hidden AS cHidden', 'c.deleted AS cDeleted',
                'p.title AS pTitle', 'p.hidden AS pHidden', 'p.deleted AS pDeleted')
            ->from('tt_content', 'c')
            ->join('c', 'pages', 'p', $queryBuilder->expr()->eq('p.uid', $queryBuilder->quoteIdentifier('c.pid')))
            ->where($queryBuilder->expr()->eq('c.CType', $queryBuilder->createNamedParameter($cType)))
            ->orderBy('c.pid')
            ->addOrderBy('c.uid')
            ->executeQuery()
            ->fetchAllAssociative();

        $usages = [];
        foreach ($rows as $row) {
            $rootline = $this->rootlineService->get((int)$row['pid']);
            $usages[] = [
                'uid' => (int)$row['uid'],
                'pid' => (int)$row['pid'],
                'pTitle' => (string)$row['pTitle'],
                'cHidden' => (bool)$row['cHidden'],
                'cDeleted' => (bool)$row['cDeleted'],
                'pHidden' => (bool)$row['pHidden'],
                'pDeleted' => (bool)$row['pDeleted'],
                'siteroot' => $rootline['siteroot'] ?? '-',
                'rootline' => $rootline['rootline'] ?? '',
            ];
        }
        return $usages;
    }
}
