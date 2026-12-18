<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'Template, extension and security info',
    'description' => 'Provides a backend module for showing which templates included where, which extensions actually used as well as a couple of security and performance checks. This supports TYPO3 maintenance, migration and security',
    'category' => 'module',
    'author' => 'Martin Keller',
    'author_email' => 'martin.keller@taketool.de',
    'state' => 'stable',
    'version' => '5.1.0',
    'constraints' => [
        'depends' => [
            'typo3' => '14.0.0-14.3.99',
            'belog' => '14.0.0-14.3.99',
        ],
        'conflicts' => [],
        'suggests' => [],
    ],
];
