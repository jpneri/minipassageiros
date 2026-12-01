<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Helpers;

use MiniPassageiros\Api\Config\App;

final class AnexoSignedUrlHelper
{
    public const TTL_CONTENT = 7 * 24 * 3600;
    public const TTL_PREVIEW = 3600;

    public static function sign(int $anexoId, ?int $ttlSeconds = null): string
    {
        $ttl = $ttlSeconds ?? self::TTL_CONTENT;
        $exp = time() + max(60, $ttl);
        $sig = self::computeSignature($anexoId, $exp);

        return 'exp=' . $exp . '&sig=' . rawurlencode($sig);
    }

    public static function buildUrl(int $anexoId, ?int $ttlSeconds = null): string
    {
        return self::apiBaseV1() . '/crm/anexos/arquivo/' . $anexoId . '?' . self::sign($anexoId, $ttlSeconds);
    }

    public static function verify(int $anexoId, string $exp, string $sig): bool
    {
        $expInt = (int) $exp;
        if ($anexoId <= 0 || $expInt <= 0 || $sig === '') {
            return false;
        }
        if ($expInt < time()) {
            return false;
        }

        return hash_equals(self::computeSignature($anexoId, $expInt), $sig);
    }

    public static function signAnexoUrlsInHtml(?string $html, ?int $ttlSeconds = null): ?string
    {
        if ($html === null || trim($html) === '') {
            return $html;
        }

        return (string) preg_replace_callback(
            '#(?:(https?://[^"\'\s]+)?)(/api/v1/crm/anexos/arquivo/(\d+))(?:\?[^"\'\s>]*)?#iu',
            static function (array $m) use ($ttlSeconds): string {
                $id = (int) $m[3];
                if ($id <= 0) {
                    return $m[0];
                }
                $origin = trim((string) ($m[1] ?? ''));
                $path = '/api/v1/crm/anexos/arquivo/' . $id;
                $prefix = $origin !== '' ? rtrim($origin, '/') . $path : $path;

                return $prefix . '?' . self::sign($id, $ttlSeconds);
            },
            $html
        );
    }

    private static function computeSignature(int $anexoId, int $exp): string
    {
        $secret = (string) (App::getConfig()['jwt']['secret'] ?? '');
        if ($secret === '') {
            return '';
        }

        return hash_hmac('sha256', $anexoId . '|' . $exp, $secret);
    }

    private static function apiBaseV1(): string
    {
        if (function_exists('mp_api_public_base_v1')) {
            return mp_api_public_base_v1();
        }
        $cfg = App::getConfig();
        $appUrl = rtrim((string) ($cfg['app']['url'] ?? ''), '/');

        return $appUrl . '/api/v1';
    }
}
