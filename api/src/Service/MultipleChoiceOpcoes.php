<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Service;

/**
 * Normaliza opções (múltipla escolha, correlacionar colunas, etc.) em exercicios_opcoes.
 */
final class MultipleChoiceOpcoes
{
    private const OPCOES_SELECT = 'letra, id_opcao, texto, tipo_opcao, imagem_url, coluna, ordem';

    public static function selectColumnsSql(): string
    {
        return self::OPCOES_SELECT;
    }

    /** @return array{texto: string, tipo_opcao: string, imagem_url: ?string}|null */
    public static function columnsForInsert(array $op): ?array
    {
        $img = trim((string) ($op['imagem_url'] ?? ''));
        $tipo = strtolower(trim((string) ($op['tipo_opcao'] ?? 'texto')));

        // URL presente → imagem (mesmo se tipo_opcao vier errado como "texto")
        if ($img !== '') {
            return [
                'tipo_opcao' => 'imagem',
                'texto' => trim((string) ($op['texto'] ?? '')),
                'imagem_url' => $img,
            ];
        }

        $texto = trim((string) ($op['texto'] ?? ''));
        if ($tipo === 'imagem') {
            if ($texto === '') {
                return null;
            }

            return [
                'tipo_opcao' => 'texto',
                'texto' => $texto,
                'imagem_url' => null,
            ];
        }

        if ($texto === '') {
            return null;
        }

        return [
            'tipo_opcao' => 'texto',
            'texto' => $texto,
            'imagem_url' => null,
        ];
    }

    /** @return array<string, mixed>|null */
    public static function mergeInsertRow(array $base, array $op): ?array
    {
        return self::mergeInsertRowCompat($base, $op, true);
    }

    /**
     * Grava opção em exercicios_opcoes.
     * Com colunas tipo_opcao/imagem_url: grava nativamente.
     * Sem migração: fallback JSON legado em `texto` (decodeFromDbLegacy lê no Aprender).
     *
     * @return array<string, mixed>|null
     */
    public static function mergeInsertRowCompat(array $base, array $op, bool $hasImageColumns): ?array
    {
        $cols = self::columnsForInsert($op);
        if ($cols === null) {
            return null;
        }

        if ($hasImageColumns) {
            return array_merge($base, $cols);
        }

        if ($cols['tipo_opcao'] === 'imagem') {
            return array_merge($base, [
                'texto' => json_encode([
                    'mp_mc' => 'imagem',
                    'imagem_url' => $cols['imagem_url'],
                    'legenda' => $cols['texto'],
                ], JSON_UNESCAPED_UNICODE),
            ]);
        }

        return array_merge($base, ['texto' => $cols['texto']]);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{tipo_opcao: string, texto: string, imagem_url: ?string, letra?: string}
     */
    public static function decodeRow(array $row, ?string $letra = null): array
    {
        $letra = $letra ?? (!empty($row['letra']) ? (string) $row['letra'] : null);
        $tipoCol = strtolower(trim((string) ($row['tipo_opcao'] ?? 'texto')));
        $imgCol = trim((string) ($row['imagem_url'] ?? ''));

        if ($imgCol !== '') {
            $out = [
                'tipo_opcao' => 'imagem',
                'texto' => trim((string) ($row['texto'] ?? '')),
                'imagem_url' => $imgCol,
            ];
            if ($letra !== null && $letra !== '') {
                $out['letra'] = strtoupper($letra);
            }

            return $out;
        }

        return self::decodeFromDbLegacy((string) ($row['texto'] ?? ''), $letra);
    }

    /** @return array{tipo_opcao: string, texto: string, imagem_url: ?string, letra?: string} */
    public static function decodeFromDb(string $texto, ?string $letra = null): array
    {
        return self::decodeFromDbLegacy($texto, $letra);
    }

    /** @return array{tipo_opcao: string, texto: string, imagem_url: ?string, letra?: string} */
    private static function decodeFromDbLegacy(string $texto, ?string $letra = null): array
    {
        $raw = trim($texto);
        if ($raw !== '' && $raw[0] === '{') {
            $j = json_decode($raw, true);
            if (is_array($j) && ($j['mp_mc'] ?? '') === 'imagem' && trim((string) ($j['imagem_url'] ?? '')) !== '') {
                $out = [
                    'tipo_opcao' => 'imagem',
                    'texto' => trim((string) ($j['legenda'] ?? '')),
                    'imagem_url' => trim((string) $j['imagem_url']),
                ];
                if ($letra !== null && $letra !== '') {
                    $out['letra'] = strtoupper($letra);
                }

                return $out;
            }
        }

        $out = [
            'tipo_opcao' => 'texto',
            'texto' => $raw,
            'imagem_url' => null,
        ];
        if ($letra !== null && $letra !== '') {
            $out['letra'] = strtoupper($letra);
        }

        return $out;
    }

    public static function isFilled(array $op): bool
    {
        return self::columnsForInsert($op) !== null;
    }
}
