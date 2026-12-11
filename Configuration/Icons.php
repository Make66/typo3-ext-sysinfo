<?php

use TYPO3\CMS\Core\Imaging\IconProvider\SvgIconProvider;

return [
    'extension' => [
        'provider' => SvgIconProvider::class,
        'source' => 'EXT:sysinfo/Resources/Public/Icons/Extension.svg',
    ],
    'mod1' => [
        'provider' => SvgIconProvider::class,
        'source' => 'EXT:sysinfo/Resources/Public/Icons/user_mod_m1.svg',
    ],
];
