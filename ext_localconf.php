<?php

declare(strict_types=1);

use Taketool\Sysinfo\Service\MimeTypeService;

defined('TYPO3') || die();

// See Documentation/01_Architecture.md, "Mime type clean-up"
foreach (MimeTypeService::COMPATIBILITY as $detectedMimeType => $map) {
    foreach ($map as $fileExtension => $mimeType) {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['FileInfo']['mimeTypeCompatibility'][$detectedMimeType][$fileExtension] ??= $mimeType;
    }
}
