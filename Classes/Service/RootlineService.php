<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Service;

use TYPO3\CMS\Core\Exception\Page\PageNotFoundException;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\RootlineUtility;

final class RootlineService
{
    /** @var array<int, array{siteroot: string, rootline: string}|null> */
    private array $cache = [];

    /**
     * @return array{siteroot: string, rootline: string}|null
     */
    public function get(int $pid): ?array
    {
        if (array_key_exists($pid, $this->cache)) {
            return $this->cache[$pid];
        }
        try {
            $pages = GeneralUtility::makeInstance(RootlineUtility::class, $pid)->get();
        } catch (PageNotFoundException) {
            $pages = [];
        }
        if (!isset($pages[0])) {
            return $this->cache[$pid] = null;
        }
        $siteroot = (string)($pages[0]['title'] ?? '') ?: '-';
        unset($pages[0]);

        return $this->cache[$pid] = [
            'siteroot' => $siteroot,
            'rootline' => implode('/', array_reverse(array_column($pages, 'title'))),
        ];
    }
}
