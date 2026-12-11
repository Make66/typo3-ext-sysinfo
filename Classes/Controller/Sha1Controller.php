<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Controller;

use Psr\Http\Message\ResponseInterface;
use Taketool\Sysinfo\Service\ModuleService;
use Taketool\Sysinfo\Service\Sha1Service;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;

#[AsController]
final class Sha1Controller extends ActionController
{
    private ModuleTemplate $moduleTemplate;

    public function __construct(
        private readonly ModuleService $moduleService,
        private readonly Sha1Service $sha1Service,
    ) {}

    protected function initializeAction(): void
    {
        $this->moduleTemplate = $this->moduleService->createModuleTemplate($this->request, $this->uriBuilder, $this->getFlashMessageQueue());
    }

    public function shaOneAction(): ResponseInterface
    {
        $this->moduleTemplate->assignMultiple([
            'fileTypes' => Sha1Service::FILE_TYPES,
            'packages' => array_keys($this->sha1Service->getCorePackages()),
        ]);
        return $this->moduleTemplate->renderResponse('Sha1/ShaOne');
    }

    public function shaOneCheckAction(string $fileType = 'php'): ResponseInterface
    {
        $fileType = in_array($fileType, Sha1Service::FILE_TYPES, true) ? $fileType : 'php';
        $this->moduleTemplate->assignMultiple(array_merge(
            ['fileType' => $fileType],
            $this->sha1Service->compare($fileType)
        ));
        return $this->moduleTemplate->renderResponse('Sha1/ShaOneCheck');
    }
}
