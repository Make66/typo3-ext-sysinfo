<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Service;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;

final class DomainService
{
    public const STATUS_OK = 'ok';
    public const STATUS_WARNING = 'warning';
    public const STATUS_ERROR = 'error';

    /**
     * Check type => path below the site base; null for checks that are not about one file.
     */
    public const CHECKS = [
        'robots' => 'robots.txt',
        'sitemap' => 'sitemap.xml',
        'favicon' => 'favicon.ico',
        'appleTouchIcon' => 'apple-touch-icon.png',
        'securityTxt' => '.well-known/security.txt',
        'llmsTxt' => 'llms.txt',
        'notFound' => null,
        'legalPages' => null,
    ];

    private const LEGAL_PAGES = [
        'imprint' => '/impressum|imprint|legal[ _-]?notice/',
        'privacy' => '/datenschutz|privacy/',
        'accessibility' => '/barrierefrei|accessibility/',
    ];

    public function __construct(
        private readonly SiteFinder $siteFinder,
        private readonly RemoteFileService $remoteFileService,
        private readonly ModuleService $moduleService,
    ) {}

    /**
     * @return list<array{site: string, url: string, rootPageId: int}>
     */
    public function getSites(): array
    {
        $sites = [];
        foreach ($this->siteFinder->getAllSites(false) as $site) {
            $sites[] = [
                'site' => $site->getIdentifier(),
                'url' => $this->getBaseUrl($site),
                'rootPageId' => $site->getRootPageId(),
            ];
        }
        usort($sites, static fn(array $a, array $b): int => strnatcasecmp($a['site'], $b['site']));
        return $sites;
    }

    /**
     * @return array{status: string, message: string}|null null for an unknown site or check type
     */
    public function check(string $siteIdentifier, string $type): ?array
    {
        if (!array_key_exists($type, self::CHECKS)) {
            return null;
        }
        try {
            $site = $this->siteFinder->getSiteByIdentifier($siteIdentifier);
        } catch (SiteNotFoundException) {
            return null;
        }
        $baseUrl = $this->getBaseUrl($site);
        return match ($type) {
            'robots' => $this->checkRobots($baseUrl),
            'notFound' => $this->checkNotFound($site, $baseUrl),
            'legalPages' => $this->checkLegalPages($baseUrl),
            default => $this->checkFile($baseUrl . self::CHECKS[$type]),
        };
    }

    private function getBaseUrl(Site $site): string
    {
        return rtrim((string)$site->getBase(), '/') . '/';
    }

    /**
     * @return array{status: string, message: string}
     */
    private function checkFile(string $url, string $method = 'HEAD', ?ResponseInterface &$response = null): array
    {
        $response = $this->remoteFileService->request($url, $method);
        if ($response === null) {
            return $this->result(self::STATUS_ERROR, 'unreachable');
        }
        if ($response->getStatusCode() >= 400) {
            return $this->result(self::STATUS_ERROR, 'status', [$response->getStatusCode()]);
        }
        if (str_starts_with(strtolower($response->getHeaderLine('Content-Type')), 'text/html')) {
            return $this->result(self::STATUS_ERROR, 'html');
        }
        return $this->result(self::STATUS_OK, 'ok');
    }

    /**
     * @return array{status: string, message: string}
     */
    private function checkRobots(string $baseUrl): array
    {
        $result = $this->checkFile($baseUrl . 'robots.txt', 'GET', $response);
        if ($result['status'] !== self::STATUS_OK || $response === null) {
            return $result;
        }
        $agents = [];
        $previousWasAgent = false;
        $blocksAll = false;
        $hasSitemap = false;
        foreach (preg_split('/\R/', (string)$response->getBody()) ?: [] as $line) {
            $line = trim(preg_replace('/#.*/', '', $line) ?? '');
            if (!str_contains($line, ':')) {
                continue;
            }
            [$field, $value] = array_map('trim', explode(':', $line, 2));
            $field = strtolower($field);
            if ($field === 'user-agent') {
                $agents = $previousWasAgent ? [...$agents, $value] : [$value];
                $previousWasAgent = true;
                continue;
            }
            $previousWasAgent = false;
            if ($field === 'sitemap') {
                $hasSitemap = true;
            } elseif ($field === 'disallow' && $value === '/' && in_array('*', $agents, true)) {
                $blocksAll = true;
            }
        }
        if ($blocksAll) {
            return $this->result(self::STATUS_ERROR, 'robotsBlocksAll');
        }
        if (!$hasSitemap) {
            return $this->result(self::STATUS_WARNING, 'robotsNoSitemap');
        }
        return $result;
    }

    /**
     * @return array{status: string, message: string}
     */
    private function checkNotFound(Site $site, string $baseUrl): array
    {
        $url = $baseUrl . 'sysinfo-' . bin2hex(random_bytes(6));
        $response = $this->remoteFileService->request($url, 'GET', false);
        if ($response === null) {
            return $this->result(self::STATUS_ERROR, 'unreachable');
        }
        $status = $response->getStatusCode();
        if ($status >= 300 && $status < 400) {
            return $this->result(self::STATUS_ERROR, 'notFoundRedirect', [$status, $response->getHeaderLine('Location')]);
        }
        if ($status < 300) {
            return $this->result(self::STATUS_ERROR, 'softNotFound', [$status]);
        }
        if ($status !== 404 && $status !== 410) {
            return $this->result(self::STATUS_WARNING, 'status', [$status]);
        }
        foreach ($site->getConfiguration()['errorHandling'] ?? [] as $handler) {
            if (in_array((int)($handler['errorCode'] ?? -1), [404, 0], true)) {
                return $this->result(self::STATUS_OK, 'notFoundOk');
            }
        }
        return $this->result(self::STATUS_WARNING, 'notFoundNoHandler');
    }

    /**
     * @return array{status: string, message: string}
     */
    private function checkLegalPages(string $baseUrl): array
    {
        $response = $this->remoteFileService->request($baseUrl);
        if ($response === null) {
            return $this->result(self::STATUS_ERROR, 'unreachable');
        }
        if ($response->getStatusCode() >= 400) {
            return $this->result(self::STATUS_ERROR, 'status', [$response->getStatusCode()]);
        }
        $html = (string)$response->getBody();
        if ($html === '') {
            return $this->result(self::STATUS_ERROR, 'emptyBody');
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $missing = self::LEGAL_PAGES;
        foreach ($document->getElementsByTagName('a') as $link) {
            $haystack = mb_strtolower(implode(' ', [
                $link->textContent,
                $link->getAttribute('href'),
                $link->getAttribute('title'),
                $link->getAttribute('aria-label'),
            ]));
            foreach ($missing as $page => $pattern) {
                if (preg_match($pattern, $haystack)) {
                    unset($missing[$page]);
                }
            }
            if ($missing === []) {
                return $this->result(self::STATUS_OK, 'legalOk');
            }
        }
        $names = array_map(
            fn(string $page): string => $this->moduleService->translate('domains.legal.' . $page),
            array_keys($missing)
        );
        return $this->result(self::STATUS_ERROR, 'legalMissing', [implode(', ', $names)]);
    }

    /**
     * @param list<string|int> $arguments
     * @return array{status: string, message: string}
     */
    private function result(string $status, string $messageKey, array $arguments = []): array
    {
        return [
            'status' => $status,
            'message' => $this->moduleService->translate('domains.msg.' . $messageKey, $arguments),
        ];
    }
}
