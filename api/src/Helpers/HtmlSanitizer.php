<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Helpers;

use HTMLPurifier;
use HTMLPurifier_Config;

/**
 * Sanitização de conteudo_html (TinyMCE) na escrita.
 */
final class HtmlSanitizer
{
    private static ?HTMLPurifier $purifier = null;

    public static function sanitize(?string $html): ?string
    {
        if ($html === null) {
            return null;
        }
        $trimmed = trim($html);
        if ($trimmed === '') {
            return null;
        }

        $clean = self::instance()->purify($trimmed);

        return $clean === '' ? null : $clean;
    }

    private static function instance(): HTMLPurifier
    {
        if (self::$purifier !== null) {
            return self::$purifier;
        }

        $config = HTMLPurifier_Config::createDefault();
        $config->set('HTML.Doctype', 'HTML 4.01 Transitional');
        $config->set('Cache.SerializerPath', sys_get_temp_dir());
        $config->set('HTML.SafeIframe', true);
        $config->set('URI.SafeIframeRegexp', '%^https://(www\.)?youtube-nocookie\.com/embed/%');
        $config->set('HTML.Allowed', implode(',', [
            'p[class]', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'sub', 'sup',
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
            'ul', 'ol', 'li',
            'a[href|title|target|rel]',
            'img[src|alt|title|width|height|class]',
            'figure[class]', 'figcaption[class]',
            'blockquote', 'pre', 'code',
            'table[class]', 'thead', 'tbody', 'tr', 'th[class]', 'td[class]',
            'span[class]', 'div[class]',
            'iframe[src|width|height|frameborder|allow|allowfullscreen|title]',
        ]));

        self::$purifier = new HTMLPurifier($config);

        return self::$purifier;
    }
}
