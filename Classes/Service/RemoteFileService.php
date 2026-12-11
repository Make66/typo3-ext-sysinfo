<?php

declare(strict_types=1);

namespace Taketool\Sysinfo\Service;

use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Http\RequestFactory;

final class RemoteFileService
{
    public function __construct(
        private readonly RequestFactory $requestFactory,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Returns null when the host cannot be reached (DNS, TLS, timeout); HTTP error codes are returned as response.
     */
    public function request(string $url, string $method = 'GET', bool $allowRedirects = true): ?ResponseInterface
    {
        if (!preg_match('#^https?://#i', $url)) {
            return null;
        }
        try {
            $response = $this->send($url, $method, $allowRedirects);
            if ($method === 'HEAD' && in_array($response->getStatusCode(), [405, 501], true)) {
                $response = $this->send($url, 'GET', $allowRedirects);
            }
            return $response;
        } catch (\Throwable $e) {
            $this->logger->warning('Remote check failed', ['url' => $url, 'method' => $method, 'error' => $e->getMessage()]);
            return null;
        }
    }

    private function send(string $url, string $method, bool $allowRedirects): ResponseInterface
    {
        return $this->requestFactory->request($url, $method, [
            'timeout' => $method === 'HEAD' ? 5 : 10,
            'connect_timeout' => 5,
            'http_errors' => false,
            'allow_redirects' => $allowRedirects,
        ]);
    }
}
