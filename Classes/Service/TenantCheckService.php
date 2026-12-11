<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Service;

use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Tenant check: finds files below fileadmin/<area>/<tenant>/ (area = templates, kunden)
 * that are referenced (sys_file_reference) from a page outside the tenant's site.
 *
 * Tenant folder => site(s) is resolved
 *  1. from extConf "tenantMap" (folder=site1|site2, comma separated), folder may be "<tenant>" or "<area>/<tenant>"
 *  2. exact: folder name equals the site identifier from the site configuration
 *  3. by name: normalized folder and site identifier are equal, one is prefix of the other,
 *     or both start with the same word (muehlrad_neu => muehlrad-budenheim)
 * Folders without a site are reported, but their references are not checked.
 */
final class TenantCheckService
{
    protected const AREAS = ['templates', 'kunden'];
    protected const CHUNK = 1000;

    /** @var array<int, array{site: string, title: string, deleted: bool, hidden: bool}> */
    protected array $pageCache = [];

    public function __construct(
        protected readonly ConnectionPool $connectionPool,
        protected readonly ExtensionConfiguration $extensionConfiguration,
        protected readonly SiteFinder $siteFinder,
    ) {}

    /**
     * check() grouped by the site the file is used in, ready for the template.
     */
    public function getReport(string $noSiteLabel): array
    {
        $result = $this->check();

        $groups = [];
        foreach ($result['violations'] as $violation) {
            $site = $violation['usedInSite'] ?: $noSiteLabel;
            $groups[$site] ??= ['site' => $site, 'violations' => [], 'files' => []];
            $groups[$site]['violations'][] = $violation;
            $groups[$site]['files'][$violation['path']] = true;
        }
        ksort($groups);
        foreach ($groups as &$group) {
            $group['cntViolations'] = count($group['violations']);
            $group['cntFiles'] = count($group['files']);
            unset($group['files']);
        }
        unset($group);

        return [
            'groups' => array_values($groups),
            'cntViolations' => count($result['violations']),
            'cntFiles' => count(array_unique(array_column($result['violations'], 'path'))),
            'cntChecked' => $result['cntChecked'],
            'tenants' => $result['tenants'],
            'unmapped' => $result['unmapped'],
        ];
    }

    /**
     * @return array{violations: array, tenants: array, unmapped: array, cntChecked: int}
     */
    public function check(): array
    {
        $siteIdentifiers = array_map(
            static fn($site) => $site->getIdentifier(),
            $this->siteFinder->getAllSites(false)
        );
        $tenantMap = $this->getTenantMap();

        $references = $this->getReferences();
        $deletedParents = $this->getDeletedParents($references);

        $tenants = [];     // "<area>/<folder>" => [sites, source, cnt]
        $unmapped = [];    // "<area>/<folder>" => cnt
        $violations = [];
        $cntChecked = 0;

        foreach ($references as $ref) {
            [$area, $folder] = $this->getTenantFolder($ref['identifier']);
            $key = $area . '/' . $folder;

            if (!isset($tenants[$key]) && !isset($unmapped[$key])) {
                $sites = $tenantMap[strtolower($key)] ?? $tenantMap[strtolower($folder)] ?? null;
                $source = 'config';
                if ($sites === null) {
                    $exact = array_values(array_filter($siteIdentifiers, static fn($id) => strtolower($id) === strtolower($folder)));
                    $sites = $exact ?: $this->guessSites($folder, $siteIdentifiers);
                    $source = $exact ? 'exact' : 'name';
                }
                if ($sites === []) {
                    $unmapped[$key] = 0;
                } else {
                    $tenants[$key] = ['folder' => $key, 'sites' => $sites, 'source' => $source, 'cnt' => 0, 'cntViolations' => 0];
                }
            }
            if (isset($unmapped[$key])) {
                $unmapped[$key]++;
                continue;
            }
            if (isset($deletedParents[$ref['tablenames']][(int)$ref['uid_foreign']])) {
                continue;
            }
            $page = $this->getPage((int)$ref['pid']);
            if ($page['deleted']) {
                continue;
            }

            $cntChecked++;
            $tenants[$key]['cnt']++;
            if (in_array($page['site'], $tenants[$key]['sites'], true)) {
                continue;
            }

            $tenants[$key]['cntViolations']++;
            $violations[] = [
                'path' => '/fileadmin' . $ref['identifier'],
                'tenant' => $key,
                'tenantSites' => implode(', ', $tenants[$key]['sites']),
                'usedInSite' => $page['site'],
                'pid' => (int)$ref['pid'],
                'pageTitle' => $page['title'],
                'pageHidden' => $page['hidden'],
                'table' => $ref['tablenames'],
                'field' => $ref['fieldname'],
                'uid' => (int)$ref['uid_foreign'],
                'sfrUid' => (int)$ref['uid'],
                'sfrHidden' => (bool)$ref['hidden'],
                'fileUid' => (int)$ref['fileUid'],
            ];
        }

        usort($violations, static fn($a, $b) => [$a['path'], $a['usedInSite'], $a['pid'], $a['uid']]
            <=> [$b['path'], $b['usedInSite'], $b['pid'], $b['uid']]);
        ksort($tenants);
        ksort($unmapped);

        return [
            'violations' => $violations,
            'tenants' => $tenants,
            'unmapped' => $unmapped,
            'cntChecked' => $cntChecked,
        ];
    }

    /**
     * All not deleted references to files in storage 1 (fileadmin) below /templates/<tenant>/ or /kunden/<tenant>/
     */
    protected function getReferences(): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_file_reference');
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $areaConstraints = [];
        foreach (self::AREAS as $area) {
            $areaConstraints[] = $queryBuilder->expr()->like(
                'sf.identifier',
                $queryBuilder->createNamedParameter('/' . $queryBuilder->escapeLikeWildcards($area) . '/%/%')
            );
        }
        return $queryBuilder
            ->select('sfr.uid', 'sfr.pid', 'sfr.hidden', 'sfr.tablenames', 'sfr.fieldname', 'sfr.uid_foreign',
                'sf.uid AS fileUid', 'sf.identifier')
            ->from('sys_file_reference', 'sfr')
            ->join('sfr', 'sys_file', 'sf', $queryBuilder->expr()->eq('sf.uid', $queryBuilder->quoteIdentifier('sfr.uid_local')))
            ->where(
                $queryBuilder->expr()->eq('sf.storage', $queryBuilder->createNamedParameter(1, Connection::PARAM_INT)),
                $queryBuilder->expr()->or(...$areaConstraints)
            )
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * Parent records (tt_content, pages, ...) that are deleted while their file reference is not
     *
     * @return array<string, array<int, true>>
     */
    protected function getDeletedParents(array $references): array
    {
        $uidsByTable = [];
        foreach ($references as $ref) {
            $uidsByTable[$ref['tablenames']][(int)$ref['uid_foreign']] = true;
        }
        $deleted = [];
        foreach ($uidsByTable as $table => $uids) {
            $deleteField = $GLOBALS['TCA'][$table]['ctrl']['delete'] ?? '';
            if ($deleteField === '') {
                continue;
            }
            foreach (array_chunk(array_keys($uids), self::CHUNK) as $chunk) {
                $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
                $queryBuilder->getRestrictions()->removeAll();
                $rows = $queryBuilder
                    ->select('uid')
                    ->from($table)
                    ->where(
                        $queryBuilder->expr()->in('uid', $queryBuilder->createNamedParameter($chunk, Connection::PARAM_INT_ARRAY)),
                        $queryBuilder->expr()->eq($deleteField, 1)
                    )
                    ->executeQuery()
                    ->fetchFirstColumn();
                foreach ($rows as $uid) {
                    $deleted[$table][(int)$uid] = true;
                }
            }
        }
        return $deleted;
    }

    /**
     * @return array{site: string, title: string, deleted: bool, hidden: bool}
     */
    protected function getPage(int $pid): array
    {
        if (isset($this->pageCache[$pid])) {
            return $this->pageCache[$pid];
        }
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('pages');
        $queryBuilder->getRestrictions()->removeAll();
        $row = $queryBuilder
            ->select('title', 'deleted', 'hidden')
            ->from('pages')
            ->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($pid, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchAssociative();

        try {
            $site = $this->siteFinder->getSiteByPageId($pid)->getIdentifier();
        } catch (\Throwable) {
            $site = '';
        }

        return $this->pageCache[$pid] = [
            'site' => $site,
            'title' => (string)($row['title'] ?? ''),
            'deleted' => $row === false || (bool)$row['deleted'],
            'hidden' => (bool)($row['hidden'] ?? false),
        ];
    }

    /**
     * "/kunden/feuerwehr/bilder/a.jpg" => ['kunden', 'feuerwehr']
     */
    protected function getTenantFolder(string $identifier): array
    {
        $parts = explode('/', ltrim($identifier, '/'));
        return [$parts[0], $parts[1] ?? ''];
    }

    /**
     * @param string[] $siteIdentifiers
     * @return string[]
     */
    protected function guessSites(string $folder, array $siteIdentifiers): array
    {
        $normFolder = $this->normalize($folder);
        $wordFolder = $this->firstWord($folder);
        if ($normFolder === '') {
            return [];
        }
        $sites = [];
        foreach ($siteIdentifiers as $identifier) {
            $normSite = $this->normalize($identifier);
            if ($normSite === $normFolder
                || str_starts_with($normSite, $normFolder)
                || str_starts_with($normFolder, $normSite)
                || ($wordFolder !== '' && $wordFolder === $this->firstWord($identifier))
            ) {
                $sites[] = $identifier;
            }
        }
        sort($sites);
        return $sites;
    }

    protected function normalize(string $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($name));
    }

    protected function firstWord(string $name): string
    {
        return explode(' ', trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($name))))[0];
    }

    /**
     * extConf tenantMap: "kunden/Ablage=gemeindewerke, garlet=garletconsulting|gemeindewerke, fonts="
     * An empty site list marks a folder as shared (not checked).
     *
     * @return array<string, string[]>
     */
    protected function getTenantMap(): array
    {
        try {
            $conf = (string)($this->extensionConfiguration->get('sysinfo', 'tenantMap') ?? '');
        } catch (\Throwable) {
            $conf = '';
        }
        $map = [];
        foreach (GeneralUtility::trimExplode(',', $conf, true) as $entry) {
            [$folder, $sites] = array_pad(GeneralUtility::trimExplode('=', $entry), 2, '');
            if ($folder === '') {
                continue;
            }
            $map[strtolower(trim($folder, '/'))] = GeneralUtility::trimExplode('|', $sites, true);
        }
        return $map;
    }
}
