<?php

use Taketool\Sysinfo\Controller\CurlController;

return [
    'sysinfo_curl' => [
        'path' => '/sysinfo/curl/checkDomains',
        'target' => CurlController::class . '::indexAction',
        'inheritAccessFromModule' => 'tools_sysinfo',
    ],
];
