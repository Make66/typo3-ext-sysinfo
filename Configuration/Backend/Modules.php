<?php

use Taketool\Sysinfo\Controller\Mod1Controller;
use Taketool\Sysinfo\Controller\Sha1Controller;

return [
    'tools_sysinfo' => [
        'parent' => 'system',
        'position' => ['top'],
        'access' => 'admin',
        'workspaces' => 'live',
        'path' => '/module/tools/sysinfo',
        'labels' => 'LLL:EXT:sysinfo/Resources/Private/Language/locallang_mod1.xlf',
        'extensionName' => 'Sysinfo',
        'iconIdentifier' => 'mod1',
        'controllerActions' => [
            Mod1Controller::class => [
                'index',
                'user',
                'flexform',
                'deprecation', 'deprecationHide', 'deprecationClearHide', 'deprecationDelete',
                'fileCheck',
                'tenantCheck',
                'syslog', 'syslogDelete',
                'securityCheck', 'viewFile', 'deleteFile',
                'plugins',
                'rootTemplates', 'allTemplates',
                'checkDomains',
            ],
            Sha1Controller::class => ['shaOne', 'shaOneCheck'],
        ],
    ],
];
