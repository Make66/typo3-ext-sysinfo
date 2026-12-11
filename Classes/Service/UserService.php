<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Service;

use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class UserService
{
    private const MAX_DEPTH = 10;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
    ) {}

    /**
     * One node per group with its users and (recursively) its subgroups.
     *
     * @return list<array{uid: int, title: string, users: list<array>, children: list<array>, selfReference: bool, maxDepthReached: bool}>
     */
    public function getGroupTree(): array
    {
        $groups = [];
        foreach ($this->fetch('be_groups', ['uid', 'title', 'subgroup']) as $row) {
            $groups[(int)$row['uid']] = $row;
        }
        $usersByGroup = [];
        foreach ($this->fetch('be_users', ['uid', 'username', 'usergroup', 'realName', 'admin']) as $user) {
            foreach (GeneralUtility::intExplode(',', (string)$user['usergroup'], true) as $groupUid) {
                $usersByGroup[$groupUid][] = [
                    'username' => (string)$user['username'],
                    'realName' => (string)$user['realName'],
                    'admin' => (bool)$user['admin'],
                ];
            }
        }
        foreach ($usersByGroup as &$users) {
            usort($users, static fn(array $a, array $b): int => strnatcasecmp($a['username'], $b['username']));
        }
        unset($users);

        $tree = [];
        foreach (array_keys($groups) as $uid) {
            $tree[] = $this->buildNode($uid, $groups, $usersByGroup, 1);
        }
        return $tree;
    }

    private function buildNode(int $uid, array $groups, array $usersByGroup, int $depth): array
    {
        $node = [
            'uid' => $uid,
            'title' => (string)($groups[$uid]['title'] ?? '?'),
            'users' => $usersByGroup[$uid] ?? [],
            'children' => [],
            'selfReference' => false,
            'maxDepthReached' => false,
        ];
        $subgroups = GeneralUtility::intExplode(',', (string)($groups[$uid]['subgroup'] ?? ''), true);
        if ($subgroups === []) {
            return $node;
        }
        if ($depth >= self::MAX_DEPTH) {
            $node['maxDepthReached'] = true;
            return $node;
        }
        foreach ($subgroups as $subgroup) {
            if ($subgroup === $uid) {
                $node['selfReference'] = true;
                continue;
            }
            $node['children'][] = $this->buildNode($subgroup, $groups, $usersByGroup, $depth + 1);
        }
        return $node;
    }

    private function fetch(string $table, array $fields): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        return $queryBuilder->select(...$fields)->from($table)->orderBy('uid')->executeQuery()->fetchAllAssociative();
    }
}
