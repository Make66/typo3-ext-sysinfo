<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Service;

use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class FlexformService
{
    private const SECTIONS = [
        'article' => ['textareas', 'textarea', 'image', 'images'],
        'galleryBox' => ['slides', 'slide', 'image', 'images'],
        'downloadBox' => ['downloads', 'download', 'file', 'files'],
        'linkBox' => ['links', 'link', 'target', 'files'],
    ];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly ExtensionConfiguration $extensionConfiguration,
    ) {}

    /**
     * @return array{ffPrefix: string, ffCTypes: list<string>, ffFields: list<string>}
     */
    public function getConfiguration(): array
    {
        try {
            $configuration = (array)$this->extensionConfiguration->get('sysinfo');
        } catch (\Throwable) {
            $configuration = [];
        }
        return [
            'ffPrefix' => trim((string)($configuration['ffPrefix'] ?? '')),
            'ffCTypes' => GeneralUtility::trimExplode(',', (string)($configuration['ffCTypes'] ?? ''), true),
            'ffFields' => GeneralUtility::trimExplode(',', (string)($configuration['ffFields'] ?? ''), true),
        ];
    }

    /**
     * @return list<array{uid: int, pid: int, hidden: bool, deleted: bool, header: string, hasFlexform: bool, ff: array}>
     */
    public function getFlexformValues(string $cType): array
    {
        $configuration = $this->getConfiguration();
        $fullCType = $configuration['ffPrefix'] === '' ? $cType : $configuration['ffPrefix'] . '_' . $cType;

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('tt_content');
        $queryBuilder->getRestrictions()->removeAll();
        $rows = $queryBuilder
            ->select('uid', 'pid', 'hidden', 'deleted', 'header', 'pi_flexform')
            ->from('tt_content')
            ->where($queryBuilder->expr()->eq('CType', $queryBuilder->createNamedParameter($fullCType)))
            ->executeQuery()
            ->fetchAllAssociative();

        $result = [];
        foreach ($rows as $row) {
            $flexform = empty($row['pi_flexform']) ? [] : GeneralUtility::xml2array((string)$row['pi_flexform']);
            $options = is_array($flexform) ? ($flexform['data']['options']['lDEF'] ?? []) : [];
            $result[] = [
                'uid' => (int)$row['uid'],
                'pid' => (int)$row['pid'],
                'hidden' => (bool)$row['hidden'],
                'deleted' => (bool)$row['deleted'],
                'header' => (string)$row['header'],
                'hasFlexform' => !empty($row['pi_flexform']),
                'ff' => $this->extractValues($cType, $options, $configuration['ffFields']),
            ];
        }
        return $result;
    }

    /**
     * @param list<string> $fields
     */
    private function extractValues(string $cType, array $options, array $fields): array
    {
        $values = [];
        if (isset(self::SECTIONS[$cType])) {
            [$index, $subIndex, $type, $target] = self::SECTIONS[$cType];
            foreach ((array)($options[$index]['el'] ?? []) as $key => $element) {
                $values[$target][$key] = $element[$subIndex]['el'][$type]['vDEF'] ?? '';
            }
        }
        foreach ($fields as $field) {
            if (isset($options[$field])) {
                $values[$field] = $options[$field]['vDEF'] ?? '';
            }
        }
        return $values;
    }
}
