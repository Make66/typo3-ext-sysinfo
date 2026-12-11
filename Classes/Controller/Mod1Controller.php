<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Controller;

use Psr\Http\Message\ResponseInterface;
use Taketool\Sysinfo\Service\ContentTypeService;
use Taketool\Sysinfo\Service\DeprecationService;
use Taketool\Sysinfo\Service\DomainService;
use Taketool\Sysinfo\Service\FileCheckService;
use Taketool\Sysinfo\Service\FlexformService;
use Taketool\Sysinfo\Service\ModuleService;
use Taketool\Sysinfo\Service\SecurityCheckService;
use Taketool\Sysinfo\Service\SyslogService;
use Taketool\Sysinfo\Service\TemplateService;
use Taketool\Sysinfo\Service\TenantCheckService;
use Taketool\Sysinfo\Service\UserService;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;

#[AsController]
final class Mod1Controller extends ActionController
{
    private ModuleTemplate $moduleTemplate;

    public function __construct(
        private readonly ContentTypeService $contentTypeService,
        private readonly DeprecationService $deprecationService,
        private readonly DomainService $domainService,
        private readonly FileCheckService $fileCheckService,
        private readonly FlexformService $flexformService,
        private readonly ModuleService $moduleService,
        private readonly PageRenderer $pageRenderer,
        private readonly SecurityCheckService $securityCheckService,
        private readonly SyslogService $syslogService,
        private readonly TemplateService $templateService,
        private readonly TenantCheckService $tenantCheckService,
        private readonly UserService $userService,
    ) {}

    protected function initializeAction(): void
    {
        $this->moduleTemplate = $this->moduleService->createModuleTemplate($this->request, $this->uriBuilder, $this->getFlashMessageQueue());
    }

    public function indexAction(): ResponseInterface
    {
        return $this->moduleTemplate->renderResponse('Mod1/Index');
    }

    public function userAction(): ResponseInterface
    {
        $this->moduleTemplate->assign('tree', $this->userService->getGroupTree());
        return $this->moduleTemplate->renderResponse('Mod1/User');
    }

    public function flexformAction(string $cType = ''): ResponseInterface
    {
        $this->moduleTemplate->assignMultiple([
            'extConf' => $this->flexformService->getConfiguration(),
            'ffData' => $cType === '' ? [] : $this->flexformService->getFlexformValues($cType),
            'cType' => $cType,
        ]);
        return $this->moduleTemplate->renderResponse('Mod1/Flexform');
    }

    public function deprecationAction(string $logFile = ''): ResponseInterface
    {
        $this->moduleTemplate->assign('data', $this->deprecationService->getLog($logFile));
        return $this->moduleTemplate->renderResponse('Mod1/Deprecation');
    }

    public function deprecationHideAction(string $key = '', string $logFile = ''): ResponseInterface
    {
        $this->deprecationService->hide($key);
        return $this->redirect('deprecation', null, null, ['logFile' => $logFile]);
    }

    public function deprecationClearHideAction(string $logFile = ''): ResponseInterface
    {
        $this->deprecationService->clearHides();
        return $this->redirect('deprecation', null, null, ['logFile' => $logFile]);
    }

    public function deprecationDeleteAction(string $logFile = ''): ResponseInterface
    {
        $deleted = $this->deprecationService->deleteLog($logFile);
        $this->addFlashMessage(
            $this->moduleService->translate($deleted ? 'deprecation.deleted' : 'deprecation.notDeleted', [$logFile]),
            $this->moduleService->translate('button.deprecation'),
            $deleted ? ContextualFeedbackSeverity::OK : ContextualFeedbackSeverity::ERROR
        );
        return $this->redirect('deprecation');
    }

    public function fileCheckAction(): ResponseInterface
    {
        $this->pageRenderer->loadJavaScriptModule('@typo3/backend/copy-to-clipboard.js');
        $this->moduleTemplate->assignMultiple($this->fileCheckService->check());
        return $this->moduleTemplate->renderResponse('Mod1/FileCheck');
    }

    public function tenantCheckAction(): ResponseInterface
    {
        $this->pageRenderer->loadJavaScriptModule('@taketool/sysinfo/tenantCheck.js');
        $this->moduleTemplate->assignMultiple($this->tenantCheckService->getReport(
            $this->moduleService->translate('LLL:EXT:sysinfo/Resources/Private/Language/locallang_tenantcheck.xlf:noSite')
        ));
        return $this->moduleTemplate->renderResponse('Mod1/TenantCheck');
    }

    public function syslogAction(int $logType = 2): ResponseInterface
    {
        $logType = in_array($logType, SyslogService::LOG_TYPES, true) ? $logType : 2;
        $this->moduleTemplate->assignMultiple(array_merge(
            ['logType' => $logType],
            $this->syslogService->getLog($logType)
        ));
        return $this->moduleTemplate->renderResponse('Mod1/Syslog');
    }

    public function syslogDeleteAction(int $logType = 2, string $uidList = ''): ResponseInterface
    {
        $cntDeleted = $uidList === 'all'
            ? $this->syslogService->deleteByLogType($logType)
            : $this->syslogService->deleteByUidList($uidList);
        $this->addFlashMessage(
            $this->moduleService->translate('syslog.deleted', [$cntDeleted]),
            'sys_log'
        );
        return $this->redirect('syslog', null, null, ['logType' => $logType]);
    }

    public function securityCheckAction(): ResponseInterface
    {
        $this->moduleTemplate->assignMultiple($this->securityCheckService->check($this->getBackendUser()->isAdmin()));
        return $this->moduleTemplate->renderResponse('Mod1/SecurityCheck');
    }

    public function viewFileAction(string $file = ''): ResponseInterface
    {
        $path = $this->securityCheckService->resolvePublicFile($file);
        $this->pageRenderer->loadJavaScriptModule('@typo3/backend/modal.js');
        $this->moduleTemplate->assignMultiple([
            'file' => $path ?? $file,
            'isAllowed' => $path !== null,
            'content' => $path === null ? '' : (string)file_get_contents($path),
        ]);
        return $this->moduleTemplate->renderResponse('Mod1/ViewFile');
    }

    public function deleteFileAction(string $file = ''): ResponseInterface
    {
        $path = $this->securityCheckService->resolvePublicFile($file);
        $deleted = $path !== null && @unlink($path);
        $this->addFlashMessage(
            $this->moduleService->translate($deleted ? 'file.deleted' : 'file.notDeleted', [$file]),
            $this->moduleService->translate('button.securityCheck'),
            $deleted ? ContextualFeedbackSeverity::OK : ContextualFeedbackSeverity::ERROR
        );
        return $this->redirect('securityCheck');
    }

    public function pluginsAction(string $type = ''): ResponseInterface
    {
        $this->moduleTemplate->assignMultiple($type === ''
            ? ['type' => '', 'contentTypes' => $this->contentTypeService->getContentTypes()]
            : ['type' => $type, 'usages' => $this->contentTypeService->getUsages($type)]);
        return $this->moduleTemplate->renderResponse('Mod1/Plugins');
    }

    public function rootTemplatesAction(): ResponseInterface
    {
        $this->moduleTemplate->assignMultiple([
            'rootOnly' => true,
            'templates' => $this->templateService->getTemplates(true),
        ]);
        return $this->moduleTemplate->renderResponse('Mod1/Templates');
    }

    public function allTemplatesAction(): ResponseInterface
    {
        $this->moduleTemplate->assignMultiple([
            'rootOnly' => false,
            'templates' => $this->templateService->getTemplates(false),
        ]);
        return $this->moduleTemplate->renderResponse('Mod1/Templates');
    }

    public function checkDomainsAction(): ResponseInterface
    {
        $sites = $this->domainService->getSites();
        $this->pageRenderer->loadJavaScriptModule('@taketool/sysinfo/checkSites.js');
        $this->moduleTemplate->assignMultiple([
            'sites' => $sites,
            'checks' => DomainService::CHECKS,
            'sitesJson' => json_encode($sites, JSON_THROW_ON_ERROR),
            'checksJson' => json_encode(DomainService::CHECKS, JSON_THROW_ON_ERROR),
        ]);
        return $this->moduleTemplate->renderResponse('Mod1/CheckDomains');
    }

    private function getBackendUser(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }
}
