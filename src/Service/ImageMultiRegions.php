<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Service;

/**
 * Regiões de clique (polígonos normalizados 0–1) para exercícios image_multi_points.
 * Formato em BD: [{"polygon":[{"x":0.1,"y":0.2},...]}, ...] com ≥3 vértices por polígono.
 * Legado [{x,y},...] é convertido para um quadrado em torno do ponto.
 *
 * Nota: este ficheiro existe em `src/` para ser carregado pelo autoload PSR-4
 * definido em `composer.json` (MiniPassageiros\Api\ → src/).
 */
final class ImageMultiRegions
{
    public const LEGACY_HALF = 0.04;

    /**
     * @param array<string, mixed> $v
     * @return array{x: float, y: float}|null
     */
    public static function normalizeVertex(array $v): ?array
    {
        $x = $v['x'] ?? $v['X'] ?? null;
        $y = $v['y'] ?? $v['Y'] ?? null;
        if (!is_numeric($x) || !is_numeric($y)) {
            return null;
        }
        $x = (float) $x;
        $y = (float) $y;
        if ($x > 2.0 || $y > 2.0) {
            $x /= 745.0;
            $y /= 329.0;
        }

        return [
            'x' => max(0.0, min(1.0, $x)),
            'y' => max(0.0, min(1.0, $y)),
        ];
    }

    /**
     * @return list<array{x: float, y: float}>
     */
    public static function legacyPointToPolygon(float $x, float $y, float $half = self::LEGACY_HALF): array
    {
        $cx = max(0.0, min(1.0, $x));
        $cy = max(0.0, min(1.0, $y));

        return [
            ['x' => max(0.0, $cx - $half), 'y' => max(0.0, $cy - $half)],
            ['x' => min(1.0, $cx + $half), 'y' => max(0.0, $cy - $half)],
            ['x' => min(1.0, $cx + $half), 'y' => min(1.0, $cy + $half)],
            ['x' => max(0.0, $cx - $half), 'y' => min(1.0, $cy + $half)],
        ];
    }

    /**
     * @return list<list<array{x: float, y: float}>>
     */
    public static function regionsFromCoordenadaCorreta(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return [];
        }

        // Um único ponto ou uma região com polígono vêm como objeto associativo (não lista).
        if (
            !array_is_list($raw)
            && (
                self::vertexXYFromAssoc($raw) !== null
                || (isset($raw['polygon']) && is_array($raw['polygon']))
            )
        ) {
            $raw = [$raw];
        }

        $out = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (isset($item['polygon']) && is_array($item['polygon'])) {
                $poly = [];
                foreach ($item['polygon'] as $v) {
                    if (!is_array($v)) {
                        continue;
                    }
                    $nv = self::normalizeVertex($v);
                    if ($nv !== null) {
                        $poly[] = $nv;
                    }
                }
                if (count($poly) >= 3) {
                    $out[] = $poly;
                }
            } else {
                $nv = self::normalizeVertex($item);
                if ($nv !== null) {
                    $out[] = self::legacyPointToPolygon($nv['x'], $nv['y']);
                }
            }
        }

        return $out;
    }

    /**
     * Vértice com x/y ou X/Y (exportações JSON às vezes usam maiúsculas).
     *
     * @param array<string, mixed> $v
     * @return array{x: float, y: float}|null
     */
    public static function vertexXYFromAssoc(array $v): ?array
    {
        $x = $v['x'] ?? $v['X'] ?? null;
        $y = $v['y'] ?? $v['Y'] ?? null;
        if (!is_numeric($x) || !is_numeric($y)) {
            return null;
        }

        return ['x' => (float) $x, 'y' => (float) $y];
    }

    /**
     * Normaliza coordenada_correta (string JSON ou array da BD) para o formato enviado ao front (lista de regiões).
     *
     * @return list<array<string, mixed>>
     */
    public static function coordenadaCorretaListForClient(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $coord = is_array($decoded) ? $decoded : [];
        } elseif (is_array($raw)) {
            $coord = $raw;
        } else {
            return [];
        }
        if ($coord === []) {
            return [];
        }
        $single = self::vertexXYFromAssoc($coord);
        if ($single !== null && !array_is_list($coord)) {
            return [['x' => $single['x'], 'y' => $single['y']]];
        }
        if (isset($coord['polygon']) && is_array($coord['polygon']) && !array_is_list($coord)) {
            $coord = [$coord];
        }
        $out = [];
        foreach ($coord as $pt) {
            if (!is_array($pt)) {
                continue;
            }
            if (isset($pt['polygon']) && is_array($pt['polygon'])) {
                $poly = [];
                foreach ($pt['polygon'] as $v) {
                    if (!is_array($v)) {
                        continue;
                    }
                    $nv = self::vertexXYFromAssoc($v);
                    if ($nv !== null) {
                        $poly[] = $nv;
                    }
                }
                if (count($poly) >= 3) {
                    $out[] = ['polygon' => $poly];
                }
            } else {
                $pv = self::vertexXYFromAssoc($pt);
                if ($pv !== null) {
                    $out[] = ['x' => $pv['x'], 'y' => $pv['y']];
                }
            }
        }

        return $out;
    }

    /**
     * @param list<array{x: float, y: float}> $poly
     */
    public static function pointInPolygon(float $x, float $y, array $poly): bool
    {
        $n = count($poly);
        if ($n < 3) {
            return false;
        }
        $inside = false;
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            $xi = (float) ($poly[$i]['x'] ?? 0);
            $yi = (float) ($poly[$i]['y'] ?? 0);
            $xj = (float) ($poly[$j]['x'] ?? 0);
            $yj = (float) ($poly[$j]['y'] ?? 0);
            if ((($yi > $y) !== ($yj > $y))
                && ($x < ($xj - $xi) * ($y - $yi) / (($yj - $yi) ?: 1e-18) + $xi)) {
                $inside = !$inside;
            }
        }

        return $inside;
    }

    /**
     * @param array<string, mixed> $pt
     * @return array{x: float, y: float}
     */
    public static function normalizeUserPoint(array $pt): array
    {
        $x = (float) ($pt['x'] ?? 0);
        $y = (float) ($pt['y'] ?? 0);
        if ($x > 2.0 || $y > 2.0) {
            $x /= 745.0;
            $y /= 329.0;
        }
        return [
            'x' => max(0.0, min(1.0, $x)),
            'y' => max(0.0, min(1.0, $y)),
        ];
    }

    /**
     * @param list<array{x: float, y: float}> $poly
     * @param list<array<string, mixed>> $points
     */
    public static function matchUserPointsToRegions(array $points, array $regions): bool
    {
        $want = count($regions);
        if ($want === 0) {
            return false;
        }
        $user = [];
        foreach ($points as $pt) {
            if (!is_array($pt)) {
                continue;
            }
            $user[] = self::normalizeUserPoint($pt);
        }
        if (count($user) < $want) {
            return false;
        }
        // Cada região precisa de pelo menos um clique dentro.
        $ok = 0;
        foreach ($regions as $poly) {
            foreach ($user as $p) {
                if (self::pointInPolygon($p['x'], $p['y'], $poly)) {
                    $ok++;
                    break;
                }
            }
        }
        return $ok >= $want;
    }

    /**
     * @param list<array<string, mixed>> $coords
     * @return list<array<string, mixed>>
     */
    public static function sanitizeForStorage(array $coords): array
    {
        $regions = [];
        foreach ($coords as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (isset($item['polygon']) && is_array($item['polygon'])) {
                $poly = [];
                foreach ($item['polygon'] as $v) {
                    if (!is_array($v)) {
                        continue;
                    }
                    $nv = self::normalizeVertex($v);
                    if ($nv !== null) {
                        $poly[] = $nv;
                    }
                }
                if (count($poly) >= 3) {
                    $regions[] = ['polygon' => $poly];
                }
            } else {
                $nv = self::normalizeVertex($item);
                if ($nv !== null) {
                    $regions[] = ['polygon' => self::legacyPointToPolygon($nv['x'], $nv['y'])];
                }
            }
        }
        return $regions;
    }

    /**
     * Serializa o resultado de sanitizeForStorage para gravar em coordenada_correta.
     */
    public static function jsonEncodeCoordenadaForDb(array $stored): string
    {
        return json_encode($stored, JSON_UNESCAPED_UNICODE) ?: '[]';
    }

    /**
     * Valida o JSON (string) que vai para a BD.
     */
    public static function validateCoordenadaCorretaForDb(?string $json): ?string
    {
        if ($json === null || trim($json) === '') {
            return null;
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return 'Formato inválido';
        }
        $stored = self::sanitizeForStorage(array_values($decoded));
        if ($stored === []) {
            return null;
        }
        return null;
    }
}

