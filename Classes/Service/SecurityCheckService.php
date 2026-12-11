<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Service;

use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

final class SecurityCheckService
{
    private const SUSPICIOUS_PATTERN = '/error_reporting\(0\)|\beval\(|gzinflate\(|str_rot13\(/i';

    private const HACK_FILES = [
        'index.php', 'auto_seo.php', 'cache.php', 'system_log.php', 'xmlrpc.php',
        'wp-blog-header.php', 'wp-config-sample.php', 'wp-links-opml.php', 'wp-login.php', 'wp-settings.php',
        'wp-trackback.php', 'wp-activate.php', 'wp-comments-post.php', 'wp-cron.php', 'wp-load.php',
        'wp-mail.php', 'wp-signup.php', 'edit-form-advanced.php', 'link-parse-opml.php', 'ms-sites.php',
        'options-writing.php', 'themes.php', 'admin-ajax.php', 'edit-form-comment.php', 'link.php',
        'ms-themes.php', 'plugin-editor.php', 'admin-footer.php', 'edit-link-form.php', 'load-scripts.php',
        'ms-upgrade-network.php', 'admin-functions.php', 'edit.php', 'load-styles.php', 'ms-users.php',
        'plugins.php', 'admin-header.php', 'edit-tag-form.php', 'media-new.php', 'my-sites.php',
        'post-new.php', 'admin.php', 'edit-tags.php', 'media.php', 'nav-menus.php', 'post.php',
        'admin-post.php', 'export.php', 'media-upload.php', 'network.php', 'press-this.php', 'upload.php',
        'async-upload.php', 'menu-header.php', 'options-discussion.php', 'privacy.php', 'user-edit.php',
        'menu.php', 'options-general.php', 'profile.php', 'user-new.php', 'moderation.php', 'options-head.php',
        'revision.php', 'users.php', 'custom-background.php', 'ms-admin.php', 'options-media.php',
        'setup-config.php', 'widgets.php', 'custom-header.php', 'ms-delete-site.php', 'options-permalink.php',
        'term.php', 'customize.php', 'link-add.php', 'ms-edit.php', 'options.php', 'edit-comments.php',
        'link-manager.php', 'ms-options.php', 'options-reading.php',
    ];

    public function __construct(
        private readonly Sha1Service $sha1Service,
    ) {}

    public function check(bool $isAdmin): array
    {
        $publicPath = Environment::getPublicPath();
        $trustedHostsPattern = (string)($GLOBALS['TYPO3_CONF_VARS']['SYS']['trustedHostsPattern'] ?? '');
        $phpErrorsLog = $publicPath . '/php_errors.log';

        $webrootPhps = [];
        foreach (glob($publicPath . '/*.php') ?: [] as $file) {
            if (basename($file) !== 'index.php') {
                $webrootPhps[] = $this->stat($file);
            }
        }

        $typo3confPhps = [];
        foreach ($this->findPhpFiles($publicPath . '/typo3conf') as $file) {
            if (in_array(basename($file), self::HACK_FILES, true)) {
                $typo3confPhps[] = $this->stat($file);
            }
        }

        return [
            'trustedHostsPattern' => $trustedHostsPattern,
            'trustedHostsPatternDisabled' => $this->matchesAnyHost($trustedHostsPattern),
            'trustedHostsPatternIsDefault' => $trustedHostsPattern === 'SERVER_NAME',
            'indexPhp' => $this->stat($publicPath . '/index.php'),
            'indexPhpUnchanged' => $this->sha1Service->isIndexPhpUnchanged(),
            'isIndexSymlink' => is_link($publicPath . '/index.php'),
            'phpErrors' => is_file($phpErrorsLog) ? $this->stat($phpErrorsLog) : null,
            'webrootPhps' => $webrootPhps,
            'typo3tempPhps' => array_map($this->stat(...), $this->findPhpFiles($publicPath . '/typo3temp')),
            'hasTypo3conf' => is_dir($publicPath . '/typo3conf'),
            'typo3confPhps' => $typo3confPhps,
            'suspiciousPhps' => $this->findSuspiciousCode($publicPath),
            'isSystemReports' => $isAdmin && ExtensionManagementUtility::isLoaded('reports'),
        ];
    }

    private function matchesAnyHost(string $pattern): bool
    {
        if ($pattern === '' || $pattern === 'SERVER_NAME') {
            return false;
        }
        return (bool)@preg_match('/^' . $pattern . '$/i', 'sysinfo-check.invalid');
    }

    /**
     * Absolute path of an existing file below the public path, null for anything else.
     */
    public function resolvePublicFile(string $file): ?string
    {
        $publicPath = realpath(Environment::getPublicPath());
        $realFile = $file === '' ? false : realpath($file);
        if ($publicPath === false || $realFile === false || !is_file($realFile)) {
            return null;
        }
        return str_starts_with($realFile, $publicPath . '/') ? $realFile : null;
    }

    /**
     * @return list<string>
     */
    private function findPhpFiles(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
            \RecursiveIteratorIterator::CATCH_GET_CHILD
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);
        return $files;
    }

    /**
     * @return list<array{file: array, lnr: int, code: string}>
     */
    private function findSuspiciousCode(string $directory): array
    {
        $result = [];
        foreach ($this->findPhpFiles($directory) as $file) {
            $lines = @file($file);
            if ($lines === false) {
                continue;
            }
            foreach ($lines as $index => $line) {
                if (preg_match(self::SUSPICIOUS_PATTERN, $line)) {
                    $result[] = [
                        'file' => $this->stat($file),
                        'lnr' => $index + 1,
                        'code' => mb_substr(trim($line), 0, 200),
                    ];
                }
            }
        }
        return $result;
    }

    /**
     * @return array{file: string, short: string, stat: array{ow_gr: string, mode: string, size: int, ctime: int, mtime: int}|null}
     */
    private function stat(string $file): array
    {
        clearstatcache(true, $file);
        $stat = @stat($file);
        $short = substr($file, strlen(Environment::getPublicPath()));
        if ($stat === false) {
            return ['file' => $file, 'short' => $short, 'stat' => null];
        }
        return [
            'file' => $file,
            'short' => $short,
            'stat' => [
                'ow_gr' => $this->posixName('user', $stat['uid']) . ':' . $this->posixName('group', $stat['gid']),
                'mode' => substr(decoct($stat['mode']), -3),
                'size' => $stat['size'],
                'ctime' => $stat['ctime'],
                'mtime' => $stat['mtime'],
            ],
        ];
    }

    private function posixName(string $type, int $id): string
    {
        $info = match ($type) {
            'user' => function_exists('posix_getpwuid') ? posix_getpwuid($id) : false,
            default => function_exists('posix_getgrgid') ? posix_getgrgid($id) : false,
        };
        return is_array($info) ? (string)$info['name'] : (string)$id;
    }
}
