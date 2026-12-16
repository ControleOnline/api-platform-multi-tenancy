<?php

namespace ControleOnline\EventListener;

use ControleOnline\Exception\TenantNotFoundException;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\DomainService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;

class DatabaseSwitchListener
{
    public function __construct(
        private DatabaseSwitchService $databaseSwitchService,
        private DomainService $domainService
    ) {}

    public function onKernelRequest(RequestEvent $event)
    {
        if (!$_ENV['MULTI_TENANCY']) {
            return;
        }

        // The error controller sub-request already runs on the database chosen by the main request.
        if (!$event->isMainRequest() || $event->getRequest()->isMethod('OPTIONS')) {
            return;
        }

        if ($this->shouldLetControllerSwitchDatabase($event)) {
            return;
        }

        try {
            $this->databaseSwitchService->switchDatabaseByDomain(
                $this->domainService->getDomain()
            );
        } catch (TenantNotFoundException) {
            // Unknown host (bots, typos, domains not registered yet): a plain 404, not a 500 (api-platform-multi-tenancy#42).
            $event->setResponse(new JsonResponse(['error' => 'Tenant not found.'], 404));
        }
    }

    private function shouldLetControllerSwitchDatabase(RequestEvent $event): bool
    {
        return preg_match(
            '#^(?:/oauth/mercadolivre/return|/oauth/linkedin/return|/[^/]+/oauth/mercadolivre/notifications)$#',
            $event->getRequest()->getPathInfo()
        ) === 1;
    }
}
