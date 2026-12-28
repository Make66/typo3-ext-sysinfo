<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Service;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Index\Indexer;
use TYPO3\CMS\Core\Resource\MimeTypeDetector;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Type\File\FileInfo;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Finds and repairs sys_file records whose mime_type does not match the file extension,
 * as reported by the FAL consistency check of the reports module.
 */
final class MimeTypeService
{
    public const COMMAND = 'sysinfo:fal:mimetype';

    public const ACTION_REINDEX = 'reindex';
    public const ACTION_CONVERT = 'convert';
    public const ACTION_REVIEW = 'review';
    public const ACTION_MISSING = 'missing';

    /**
     * Types libmagic (finfo) reports for harmless files, by file extension, and the type TYPO3 expects.
     * ext_localconf.php adds them to $GLOBALS['TYPO3_CONF_VARS']['SYS']['FileInfo']['mimeTypeCompatibility'].
     */
    public const COMPATIBILITY = [
        'application/octet-stream' => ['woff' => 'font/woff', 'woff2' => 'font/woff2'],
        'application/pdf' => ['ai' => 'application/postscript'],
        'application/x-rar' => ['rar' => 'application/vnd.rar'],
        'text/troff' => ['css' => 'text/css'],
        'text/x-asm' => ['css' => 'text/css', 'less' => 'text/less', 'sass' => 'text/x-sass', 'scss' => 'text/x-scss'],
        'video/3gpp' => ['mp4' => 'video/mp4'],
        'video/mp4' => ['mov' => 'video/quicktime'],
    ];

    /** Image types GD can read */
    private const CONVERTIBLE_FROM = ['image/gif', 'image/jpeg', 'image/png', 'image/webp'];

    /** File extension => format the content is converted to */
    private const CONVERT_TO = ['gif' => 'gif', 'ico' => 'ico', 'jpe' => 'jpeg', 'jpeg' => 'jpeg', 'jpg' => 'jpeg', 'png' => 'png', 'webp' => 'webp'];

    private const ICO_MAX_SIZE = 256;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly MimeTypeDetector $mimeTypeDetector,
        private readonly ResourceFactory $resourceFactory,
    ) {}

    /**
     * Inconsistent files, each with what can be done about it.
     *
     * @return list<array{uid: int, path: string, stored: string, detected: string, expected: string, action: string}>
     */
    public function check(string $identifierPrefix = ''): array
    {
        $result = [];
        foreach ($this->findInconsistent($identifierPrefix) as $row) {
            $expected = $this->mimeTypeDetector->getMimeTypesForFileExtension($row['extension']);
            $item = [
                'uid' => (int)$row['uid'],
                'path' => $row['storage'] . ':' . $row['identifier'],
                'stored' => (string)$row['mime_type'],
                'detected' => '',
                'expected' => implode(', ', $expected),
                'action' => self::ACTION_MISSING,
            ];
            $file = $this->getFile($item['uid']);
            if ($file !== null) {
                $item['detected'] = $this->detectMimeType($file);
                $item['action'] = $this->getAction($item['detected'], $expected, $row['extension']);
            }
            $result[] = $item;
        }
        return $result;
    }

    /**
     * Re-indexes the file, or converts its content to the format of its extension first.
     * The action is determined again; one that is not in $allowedActions is not applied.
     *
     * @param list<string> $allowedActions
     * @return string the mime type stored afterwards
     */
    public function fix(int $uid, array $allowedActions): string
    {
        $file = $this->getFile($uid);
        if ($file === null) {
            throw new \RuntimeException('File not found', 1766050001);
        }
        // the file may have changed since the check, e.g. a duplicate sys_file record of a converted file
        $detected = $this->detectMimeType($file);
        $action = $this->getAction(
            $detected,
            $this->mimeTypeDetector->getMimeTypesForFileExtension($file->getExtension()),
            $file->getExtension()
        );
        if (!in_array($action, $allowedActions, true)) {
            throw new \RuntimeException('Action "' . $action . '" is not allowed', 1766050002);
        }
        if ($action === self::ACTION_CONVERT) {
            $convertedFile = $this->convertImage($file, $detected);
            try {
                $file->getStorage()->replaceFile($file, $convertedFile);
            } finally {
                if (is_file($convertedFile)) {
                    unlink($convertedFile);
                }
            }
        } elseif ($action === self::ACTION_REINDEX) {
            GeneralUtility::makeInstance(Indexer::class, $file->getStorage())->updateIndexEntry($file);
        } else {
            throw new \RuntimeException('Action "' . $action . '" cannot be applied', 1766050005);
        }
        return (string)$this->getFile($uid)?->getMimeType();
    }

    /**
     * @return list<array{uid: int, storage: int, identifier: string, extension: string, mime_type: string}>
     */
    private function findInconsistent(string $identifierPrefix): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_file');
        $queryBuilder->getRestrictions()->removeAll();
        $pairs = $queryBuilder
            ->select('extension', 'mime_type')
            ->from('sys_file')
            ->where(
                $queryBuilder->expr()->eq('missing', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
                $queryBuilder->expr()->gt('size', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
            )
            ->groupBy('extension', 'mime_type')
            ->executeQuery()
            ->fetchAllAssociative();

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_file');
        $queryBuilder->getRestrictions()->removeAll();
        $conditions = [];
        foreach ($pairs as $pair) {
            $expected = $this->mimeTypeDetector->getMimeTypesForFileExtension((string)$pair['extension']);
            if ($expected === [] || in_array($pair['mime_type'], $expected, true)) {
                continue;
            }
            $conditions[] = $queryBuilder->expr()->and(
                $queryBuilder->expr()->eq('extension', $queryBuilder->createNamedParameter($pair['extension'])),
                $queryBuilder->expr()->eq('mime_type', $queryBuilder->createNamedParameter($pair['mime_type'])),
            );
        }
        if ($conditions === []) {
            return [];
        }

        $queryBuilder
            ->select('uid', 'storage', 'identifier', 'extension', 'mime_type')
            ->from('sys_file')
            ->where(
                $queryBuilder->expr()->eq('missing', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
                $queryBuilder->expr()->gt('size', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
                $queryBuilder->expr()->or(...$conditions),
            )
            ->orderBy('storage')
            ->addOrderBy('identifier');
        if ($identifierPrefix !== '') {
            $queryBuilder->andWhere($queryBuilder->expr()->like(
                'identifier',
                $queryBuilder->createNamedParameter($queryBuilder->escapeLikeWildcards($identifierPrefix) . '%')
            ));
        }
        return $queryBuilder->executeQuery()->fetchAllAssociative();
    }

    private function getFile(int $uid): ?File
    {
        try {
            $file = $this->resourceFactory->getFileObject($uid);
        } catch (\Exception) {
            return null;
        }
        return $file->getStorage()->isOnline() && $file->exists() ? $file : null;
    }

    /**
     * The type TYPO3 detects now, with all mime type guessers (incl. mimeTypeCompatibility).
     */
    private function detectMimeType(File $file): string
    {
        $fileInfo = GeneralUtility::makeInstance(FileInfo::class, $file->getForLocalProcessing(false));
        return (string)$fileInfo->getMimeType($file->getName());
    }

    private function getAction(string $detected, array $expected, string $extension): string
    {
        if ($detected !== '' && in_array($detected, $expected, true)) {
            return self::ACTION_REINDEX;
        }
        if (in_array($detected, self::CONVERTIBLE_FROM, true) && isset(self::CONVERT_TO[strtolower($extension)])) {
            return self::ACTION_CONVERT;
        }
        return self::ACTION_REVIEW;
    }

    /**
     * Writes the image content in the format its file extension promises (GD, no shell).
     *
     * @return string path of the converted temporary file
     */
    private function convertImage(File $file, string $sourceMimeType): string
    {
        $format = self::CONVERT_TO[strtolower($file->getExtension())] ?? null;
        $image = @imagecreatefromstring((string)file_get_contents($file->getForLocalProcessing(false)));
        if ($format === null || $image === false) {
            throw new \RuntimeException('GD cannot convert this image', 1766050003);
        }
        $target = GeneralUtility::tempnam('sysinfo_', '.' . $file->getExtension());
        if ($sourceMimeType !== 'image/jpeg') {
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }
        $written = match ($format) {
            'gif' => imagegif($image, $target),
            'ico' => file_put_contents($target, $this->createIco($image)) !== false,
            'jpeg' => imagejpeg($this->flatten($image), $target, 90),
            'png' => imagepng($image, $target, 9),
            'webp' => imagewebp($image, $target, 90),
        };
        if (!$written) {
            throw new \RuntimeException('Writing the converted image failed', 1766050004);
        }
        return $target;
    }

    /** JPEG has no alpha channel: put the image on white */
    private function flatten(\GdImage $image): \GdImage
    {
        $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($flat, 0, 0, (int)imagecolorallocate($flat, 255, 255, 255));
        imagealphablending($flat, true);
        imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
        return $flat;
    }

    /** ICO file holding one PNG image, supported by all current browsers */
    private function createIco(\GdImage $image): string
    {
        $width = imagesx($image);
        $height = imagesy($image);
        if ($width > self::ICO_MAX_SIZE || $height > self::ICO_MAX_SIZE) {
            $scale = self::ICO_MAX_SIZE / max($width, $height);
            $width = max(1, (int)round($width * $scale));
            $height = max(1, (int)round($height * $scale));
            $image = imagescale($image, $width, $height);
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }
        ob_start();
        imagepng($image);
        $png = (string)ob_get_clean();
        return pack('vvv', 0, 1, 1)
            . pack('CCCCvvVV', $width % 256, $height % 256, 0, 0, 1, 32, strlen($png), 22)
            . $png;
    }
}
