<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Controller;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Taketool\Sysinfo\Service\DomainService;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Core\Http\JsonResponse;

#[AsController]
final class CurlController
{
    public function __construct(
        private readonly DomainService $domainService,
    ) {}

    public function indexAction(ServerRequestInterface $request): ResponseInterface
    {
        $params = $request->getQueryParams();
        $site = (string)($params['site'] ?? '');
        $type = (string)($params['type'] ?? '');
        $result = $this->domainService->check($site, $type);
        if ($result === null) {
            return new JsonResponse(['error' => 'Parameters site and type must name a known site and check'], 400);
        }
        return new JsonResponse(['result' => ['site' => $site, 'type' => $type] + $result]);
    }
}
