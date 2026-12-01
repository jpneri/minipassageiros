<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Helpers;

use MiniPassageiros\Api\Config\App;

/**
 * URLs assinadas para GET /crm/anexos/arquivo/{id} (imagens em HTML sem header Authorization).
 */
final class AnexoSignedUrlHelper
{
    public const TTL_CONTENT = 7 * 24 * 3600; // 7 dias — conteúdo publicado
    public const TTL_PREVIEW = 3600; // 1 hora — edição / upload recente

    public static function sign(int $anexoId, ?int $ttlSeconds = null): string
    {
        $ttl = $ttlSeconds ?? self::TTL_CONTENT;
        $exp = time() + max(60, $ttl);
        $sig = self::computeSignature($anexoId, $exp);

        return 'exp=' . $exp . '&sig=' . rawurlencode($sig);
    }

    public static function buildUrl(int $anexoId, ?int $ttlSeconds = null): string
    {
        $base = self::apiBaseV1();
        $qs = self::sign($anexoId, $ttlSeconds);

        return $base . '/crm/anexos/arquivo/' . $anexoId . '?' . $qs;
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

        $expected = self::computeSignature($anexoId, $expInt);

        return hash_equals($expected, $sig);
    }

    /**
     * Reescreve URLs de anexo no HTML para incluir assinatura.
     */
    public static function signAnexoUrlsInHtml(?string $html, ?int $ttlSeconds = null): ?string
    {
        if ($html === null || trim($html) === '') {
            return $html;
        }

        return (string) preg_replace_callback(
            '#((?:https?://[^"\'\s]+)?/api/v1/crm/anexos/arquivo/(\d+))(?:\?[^"\'\s]*)?#iu',
            static function (array $m) use ($ttlSeconds): string {
                $id = (int) $m[2];
                if ($id <= 0) {
                    return $m[0];
                }
                $prefix = preg_match('#^https?://#i', $m[1]) ? $m[1] : '/api/v1/crm/anexos/arquivo/' . $id;
                if (preg_match('#^https?://#i', $m[1])) {
                    $parsed = parse_url($m[1]);
                    $scheme = $parsed['scheme'] ?? 'https';
                    $host = $parsed['host'] ?? '';
                    $port = isset($parsed['port']) ? ':' . (int) $parsed['port'] : '';
                    $prefix = $scheme . '://' . $host . $port . '/api/v1/crm/anexos/arquivo/' . $id;
                } else {
                    $prefix = '/api/v1/crm/anexos/arquivo/' . $id;
                }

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
        $payload = $anexoId . '|' . $exp;

        return hash_hmac('sha256', $payload, $secret);
    }

    private static function apiBaseV1(): string
    {
        if (function_exists('mp_api_public_base_v1')) {
            return mp_api_public_base_v1();
        }
        $raw = trim((string) (getenv('API_BASE_URL') ?: ($_ENV['API_BASE_URL'] ?? '')));
        $raw = rtrim($raw, '/');
        if ($raw === '') {
            $cfg = App::getConfig();
            $appUrl = rtrim((string) ($cfg['app']['url'] ?? ''), '/');

            return ($appUrl !== '' ? $appUrl : '') . '/api/v1';
        }
        if (preg_match('#/api/v1$#i', $raw)) {
            return $raw;
        }

        return $raw . '/api/v1';
    }
}
