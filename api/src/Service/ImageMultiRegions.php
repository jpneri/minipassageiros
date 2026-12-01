<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Service;

/**
 * Regiões de clique (polígonos normalizados 0–1) para exercícios image_multi_points.
 * Formato em BD: [{"polygon":[{"x":0.1,"y":0.2},...]}, ...] com ≥3 vértices por polígono.
 * Legado [{x,y},...] é convertido para um quadrado em torno do ponto.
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

        return ['x' => max(0.0, min(1.0, $x)), 'y' => max(0.0, min(1.0, $y))];
    }

    /**
     * @param list<array<string, mixed>> $userPoints
     * @param list<list<array{x: float, y: float}>> $regions
     */
    public static function matchUserPointsToRegions(array $userPoints, array $regions): bool
    {
        $regions = array_values($regions);
        $n = count($regions);
        if ($n === 0) {
            return count($userPoints) === 0;
        }
        if (count($userPoints) !== $n) {
            return false;
        }
        $normalizedUsers = [];
        foreach ($userPoints as $pt) {
            if (!is_array($pt)) {
                return false;
            }
            $normalizedUsers[] = self::normalizeUserPoint($pt);
        }
        $used = [];
        foreach ($regions as $region) {
            $found = false;
            foreach ($normalizedUsers as $j => $u) {
                if (isset($used[$j])) {
                    continue;
                }
                if (self::pointInPolygon($u['x'], $u['y'], $region)) {
                    $used[$j] = true;
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                return false;
            }
        }

        return count($used) === count($normalizedUsers);
    }

    /**
     * Normaliza payload vindo do CRM/API para gravar sempre com polígonos.
     *
     * @param list<array<string, mixed>> $coords
     * @return list<array{polygon: list<array{x: float, y: float}>}>
     */
    public static function sanitizeForStorage(array $coords): array
    {
        $stored = [];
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
                    $stored[] = ['polygon' => $poly];
                }
            } elseif (isset($item['x'], $item['y'])) {
                $nv = self::normalizeVertex($item);
                if ($nv !== null) {
                    $stored[] = ['polygon' => self::legacyPointToPolygon($nv['x'], $nv['y'])];
                }
            }
        }

        return $stored;
    }

    /**
     * Serializa o resultado de sanitizeForStorage para gravar em coordenada_correta.
     * Devolve null se não houver regiões ou se json_encode falhar (UTF-8 inválido, etc.).
     *
     * @param list<array<string, mixed>> $stored
     */
    public static function jsonEncodeCoordenadaForDb(array $stored): ?string
    {
        if (count($stored) === 0) {
            return null;
        }
        $enc = json_encode($stored, JSON_UNESCAPED_UNICODE);
        if ($enc === false) {
            return null;
        }

        return $enc;
    }

    /**
     * Valida string já preparada para a coluna coordenada_correta (JSON obrigatório se não vazia).
     *
     * @return string|null Mensagem de erro, ou null se OK / vazio
     */
    public static function validateCoordenadaCorretaForDb(?string $json): ?string
    {
        if ($json === null || $json === '') {
            return null;
        }
        json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return 'coordenada_correta não contém JSON válido (dados corrompidos ou truncagem antiga em TEXT; regrave o exercício).';
        }

        return null;
    }
}
