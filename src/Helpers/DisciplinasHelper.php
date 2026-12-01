<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Helpers;

use Doctrine\DBAL\Connection;
use Throwable;

/**
 * Helper unificado para a leitura das disciplinas associadas a uma (ou várias)
 * atividade(s).
 *
 * Fonte de verdade preferencial: a tabela N:N `atividades_disciplinas`. Para
 * compatibilidade com atividades antigas (criadas antes da introdução do N:N)
 * faz `UNION` com `atividades.disciplina_id` — assim atividades só com a coluna
 * legacy continuam a aparecer com pelo menos 1 disciplina.
 *
 * Resultado sempre ordenado alfabeticamente por `nome` ASC, reforçando que
 * nenhuma disciplina é "principal" sobre as outras.
 *
 * Esta classe nasceu no contexto do item 6 ("Atividade multi-disciplina —
 * remover conceito principal") para consolidar a lógica que estava espalhada
 * em vários controllers (ex.: `AtividadesController::listarDisciplinasIdsAtividade`,
 * SELECTs com `LEFT JOIN atividades_disciplinas` em `DisciplinasController`, etc.).
 */
final class DisciplinasHelper
{
    /**
     * Devolve as disciplinas vinculadas a uma atividade.
     *
     * @return list<array{id:int, nome:string, slug:string, cor:?string}>
     */
    public static function obterDisciplinasDaAtividade(Connection $db, int $atividadeId): array
    {
        if ($atividadeId <= 0) {
            return [];
        }

        try {
            $rows = $db->fetchAllAssociative(
                'SELECT d.id, d.nome, d.slug, d.cor
                 FROM disciplinas d
                 WHERE d.id IN (
                     SELECT disciplina_id FROM atividades_disciplinas WHERE atividade_id = :aid
                     UNION
                     SELECT disciplina_id FROM atividades WHERE id = :aid AND disciplina_id IS NOT NULL
                 )
                 ORDER BY d.nome ASC',
                ['aid' => $atividadeId]
            );
        } catch (Throwable $e) {
            error_log('[DisciplinasHelper] obterDisciplinasDaAtividade: ' . $e->getMessage());

            return [];
        }

        return self::normalizar($rows);
    }

    /**
     * Versão em lote — devolve um mapa `atividade_id => list<disciplina>` para
     * evitar N+1 em listagens. Idêntica ordenação alfabética por nome.
     *
     * @param list<int> $atividadeIds
     * @return array<int, list<array{id:int, nome:string, slug:string, cor:?string}>>
     */
    public static function obterDisciplinasPorAtividades(Connection $db, array $atividadeIds): array
    {
        $ids = [];
        foreach ($atividadeIds as $v) {
            $n = (int) $v;
            if ($n > 0) {
                $ids[$n] = true;
            }
        }
        if (empty($ids)) {
            return [];
        }
        $ids = array_keys($ids);

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $out = array_fill_keys($ids, []);

        try {
            $rows = $db->fetchAllAssociative(
                "SELECT x.atividade_id, d.id, d.nome, d.slug, d.cor
                 FROM (
                     SELECT atividade_id, disciplina_id FROM atividades_disciplinas WHERE atividade_id IN ($placeholders)
                     UNION
                     SELECT id AS atividade_id, disciplina_id FROM atividades WHERE id IN ($placeholders) AND disciplina_id IS NOT NULL
                 ) AS x
                 INNER JOIN disciplinas d ON d.id = x.disciplina_id
                 ORDER BY x.atividade_id ASC, d.nome ASC",
                array_merge($ids, $ids)
            );
        } catch (Throwable $e) {
            error_log('[DisciplinasHelper] obterDisciplinasPorAtividades: ' . $e->getMessage());

            return $out;
        }

        /* Deduplicação por (atividade_id, disciplina.id) — o UNION acima já dedup
           por par mas reforçamos no PHP em caso de driver não nivelar. */
        $seen = [];
        foreach ($rows as $r) {
            $aid = (int) ($r['atividade_id'] ?? 0);
            $did = (int) ($r['id'] ?? 0);
            if ($aid <= 0 || $did <= 0) {
                continue;
            }
            $key = $aid . ':' . $did;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $out[$aid][] = [
                'id'   => $did,
                'nome' => (string) ($r['nome'] ?? ''),
                'slug' => (string) ($r['slug'] ?? ''),
                'cor'  => isset($r['cor']) ? (string) $r['cor'] : null,
            ];
        }

        return $out;
    }

    /**
     * Apenas os IDs (cobre o caso de uso de `listarDisciplinasIdsAtividade`
     * sem repetir a query).
     *
     * @return list<int>
     */
    public static function obterDisciplinaIdsDaAtividade(Connection $db, int $atividadeId): array
    {
        $ids = [];
        foreach (self::obterDisciplinasDaAtividade($db, $atividadeId) as $d) {
            $n = (int) ($d['id'] ?? 0);
            if ($n > 0) {
                $ids[] = $n;
            }
        }

        return $ids;
    }

    /**
     * Normaliza/sanitiza o resultado bruto de `fetchAllAssociative` numa lista
     * tipada e previsível para o frontend.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array{id:int, nome:string, slug:string, cor:?string}>
     */
    private static function normalizar(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $id = (int) ($r['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $out[] = [
                'id'   => $id,
                'nome' => (string) ($r['nome'] ?? ''),
                'slug' => (string) ($r['slug'] ?? ''),
                'cor'  => isset($r['cor']) ? (string) $r['cor'] : null,
            ];
        }

        return $out;
    }
}
