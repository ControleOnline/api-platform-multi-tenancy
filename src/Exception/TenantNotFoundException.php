<?php

namespace ControleOnline\Exception;

/**
 * The request domain has no tenant registered (api-platform-multi-tenancy#42).
 * No constructor of its own: classes under src/ are scanned as services, and a required scalar argument breaks
 * the container (api-platform-multi-tenancy#46).
 */
class TenantNotFoundException extends \RuntimeException
{
    public static function forDomain(string $domain): self
    {
        return new self(sprintf('Tenant "%s" not found.', $domain));
    }
}
