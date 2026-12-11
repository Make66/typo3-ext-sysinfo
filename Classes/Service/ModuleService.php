<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Service;

use TYPO3\CMS\Backend\Template\Components\ComponentFactory;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Messaging\FlashMessageQueue;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Extbase\Mvc\RequestInterface;
use TYPO3\CMS\Extbase\Mvc\Web\Routing\UriBuilder;

final class ModuleService
{
    public const LL = 'LLL:EXT:sysinfo/Resources/Private/Language/locallang.xlf:';

    private const BUTTONS = [
        'index' => ['Mod1', 'actions-house'],
        'user' => ['Mod1', 'status-user-group-backend'],
        'flexform' => ['Mod1', 'actions-list'],
        'deprecation' => ['Mod1', 'actions-exclamation-triangle'],
        'fileCheck' => ['Mod1', 'install-scan-extensions'],
        'tenantCheck' => ['Mod1', 'apps-filetree-mount'],
        'syslog' => ['Mod1', 'actions-debug'],
        'securityCheck' => ['Mod1', 'module-security'],
        'shaOne' => ['Sha1', 'actions-extension'],
        'plugins' => ['Mod1', 'content-plugin'],
        'rootTemplates' => ['Mod1', 'actions-template'],
        'checkDomains' => ['Mod1', 'apps-pagetree-folder-root'],
    ];

    public function __construct(
        private readonly ComponentFactory $componentFactory,
        private readonly IconFactory $iconFactory,
        private readonly ModuleTemplateFactory $moduleTemplateFactory,
        private readonly PageRenderer $pageRenderer,
        private readonly Typo3Version $typo3Version,
    ) {}

    public function createModuleTemplate(RequestInterface $request, UriBuilder $uriBuilder, FlashMessageQueue $flashMessageQueue): ModuleTemplate
    {
        $moduleTemplate = $this->moduleTemplateFactory->create($request);
        $moduleTemplate->setTitle($this->translate('LLL:EXT:sysinfo/Resources/Private/Language/locallang_mod1.xlf:mlang_tabs_tab'));
        $moduleTemplate->setFlashMessageQueue($flashMessageQueue);
        $this->pageRenderer->addCssFile('EXT:sysinfo/Resources/Public/Css/Backend.css');

        foreach (self::BUTTONS as $action => [$controller, $icon]) {
            $moduleTemplate->addButtonToButtonBar(
                $this->componentFactory->createLinkButton()
                    ->setTitle($this->translate('button.' . $action))
                    ->setShowLabelText(true)
                    ->setHref($uriBuilder->reset()->uriFor($action, null, $controller))
                    ->setIcon($this->iconFactory->getIcon($icon, IconSize::SMALL))
            );
        }

        $moduleTemplate->assignMultiple([
            't3version' => $this->typo3Version->getVersion(),
            'publicPath' => Environment::getPublicPath(),
            'isComposerMode' => Environment::isComposerMode(),
            'memoryLimit' => ini_get('memory_limit'),
        ]);

        return $moduleTemplate;
    }

    public function translate(string $key, array $arguments = []): string
    {
        $label = $this->getLanguageService()->sL(str_starts_with($key, 'LLL:') ? $key : self::LL . $key);
        return $arguments === [] ? $label : vsprintf($label, $arguments);
    }

    private function getLanguageService(): LanguageService
    {
        return $GLOBALS['LANG'];
    }
}
