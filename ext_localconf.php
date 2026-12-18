<?php
defined('TYPO3') || die();

(static function () {

    // with T3v12.3 - Feature: #100232 - Load additional stylesheets in TYPO3 backend
    $GLOBALS['TYPO3_CONF_VARS']['BE']['stylesheets']['sysinfo'] = 'EXT:sysinfo/Resources/Public/Css/Backend.css';

    // mime types finfo reports for harmless files (fonts, SCSS, ...), used by the FAL consistency check
    // and `sysinfo:fal:mimetype`; settings in config/system/ take precedence
    foreach (\Taketool\Sysinfo\Service\MimeTypeService::COMPATIBILITY as $detectedMimeType => $map) {
        foreach ($map as $fileExtension => $mimeType) {
            $GLOBALS['TYPO3_CONF_VARS']['SYS']['FileInfo']['mimeTypeCompatibility'][$detectedMimeType][$fileExtension] ??= $mimeType;
        }
    }

})();
