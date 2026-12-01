<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Util;

/**
 * Dados de regiões (image_multi_points / map_drag) por vezes ficam em colunas com nome errado na BD.
 * Copia o primeiro valor útil para coordenada_correta.
 */
final class CoordenadaCorretaMerge
{
    public static function coordRawHasValue(mixed $v): bool
    {
        if ($v === null) {
            return false;
        }
        if (is_string($v)) {
            $t = trim($v);

            return $t !== '' && strtolower($t) !== 'null';
        }
        if (is_array($v)) {
            return $v !== [];
        }

        return true;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function mergeIntoCoordenadaCorreta(array $row): array
    {
        if (self::coordRawHasValue($row['coordenada_correta'] ?? null)) {
            return $row;
        }
        $aliases = [
            'coordenadas_corretas',
            'coordenadas_carretas',
            'cordenadas_corretas',
            'cordenadas_carretas',
            'cordenada_correta',
            'cordenas_corretas',
            'coordenada_corretas',
        ];
        foreach ($aliases as $k) {
            if (!array_key_exists($k, $row)) {
                continue;
            }
            if (self::coordRawHasValue($row[$k])) {
                $row['coordenada_correta'] = $row[$k];
                break;
            }
        }

        return $row;
    }
}
