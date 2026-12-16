<?php

namespace ControleOnline\Exception;

/** The request domain has no tenant registered (api-platform-multi-tenancy#42). */
class TenantNotFoundException extends \RuntimeException
{
    public function __construct(private readonly string $domain)
    {
        parent::__construct(sprintf('Tenant "%s" not found.', $domain));
    }

    public function getDomain(): string
    {
        return $this->domain;
    }
}
