<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Service;

use TYPO3\CMS\Core\Database\ConnectionPool;

final class TemplateService
{
    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly RootlineService $rootlineService,
    ) {}

    /**
     * @return list<array{uid: int, pid: int, title: string, description: string, siteroot: string, rootline: string, includeStaticFiles: list<string>}>
     */
    public function getTemplates(bool $rootOnly): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_template');
        $queryBuilder->select('uid', 'pid', 'title', 'description', 'include_static_file')->from('sys_template');
        if ($rootOnly) {
            $queryBuilder->where($queryBuilder->expr()->eq('root', 1));
        }

        $templates = [];
        foreach ($queryBuilder->executeQuery()->fetchAllAssociative() as $row) {
            $rootline = $this->rootlineService->get((int)$row['pid']);
            $templates[] = [
                'uid' => (int)$row['uid'],
                'pid' => (int)$row['pid'],
                'title' => (string)$row['title'],
                'description' => (string)$row['description'],
                'siteroot' => $rootline['siteroot'] ?? '-',
                'rootline' => $rootline['rootline'] ?? '',
                'includeStaticFiles' => array_values(array_filter(explode(',', (string)$row['include_static_file']))),
            ];
        }
        usort($templates, static fn(array $a, array $b): int => strnatcasecmp($a['siteroot'], $b['siteroot']));

        return $templates;
    }
}
