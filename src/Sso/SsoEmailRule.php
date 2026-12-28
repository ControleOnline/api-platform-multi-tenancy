<?php

namespace ControleOnline\Sso;

/**
 * Same e-mail rule as api-auth (App\Sso\EmailRule) and the Postgres function sso_email_is_valid:
 * every central login is a lower-case e-mail without spaces. Duplicated here on purpose (separate repos).
 */
final class SsoEmailRule
{
    public const TECHNICAL_DOMAIN = 'usuarios.controleonline.com';
    public const REGEX = '^[a-z0-9]([a-z0-9._%+-]*[a-z0-9])?@[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$';

    public static function isValid(?string $email): bool
    {
        return $email !== null
            && strlen($email) <= 254
            && strpos($email, '..') === false
            && strpos($email, '@') <= 64
            && preg_match('/' . self::REGEX . '/', $email) === 1;
    }

    public static function normalize(?string $value): ?string
    {
        $value = strtolower(trim((string) $value));

        return self::isValid($value) ? $value : null;
    }

    /** `<login>.<tenantId>@usuarios.controleonline.com`; `$suffix` (the legacy user id) dedupes collisions. */
    public static function technical(string $login, string $tenantId, ?string $suffix = null): string
    {
        $slug = self::slug($login);
        $slug = $slug === '' ? 'usuario' : $slug;
        $tail = '.' . (self::slug($tenantId) ?: 'tenant');
        if ($suffix !== null && $suffix !== '') {
            $slug .= '-' . self::slug($suffix);
        }
        $slug = rtrim(substr($slug, 0, 64 - strlen($tail)), '.-_');

        return $slug . $tail . '@' . self::TECHNICAL_DOMAIN;
    }

    private static function slug(string $value): string
    {
        $value = strtolower(trim($value));
        $ascii = function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) : false;
        $value = $ascii !== false && $ascii !== '' ? $ascii : $value;
        $value = preg_replace('/[^a-z0-9._-]+/', '-', $value) ?? '';
        $value = preg_replace('/([._-])[._-]+/', '$1', $value) ?? '';

        return trim($value, '.-_');
    }
}
