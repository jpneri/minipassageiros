<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Helpers;

use Doctrine\DBAL\Connection;

/**
 * Catálogo «Refinar» de disciplinas do professor: professor_aluno + perfis_professores.
 * Alinhado a GET /vinculos/alunos (evita divergência com GET /grupos e outras UIs).
 */
final class ProfessorRefinarDisciplinasHelper
{
    /**
     * @return list<array{id: int, nome: string, cor: string}>
     */
    public static function fetchRefinarDisciplinas(Connection $db, int $userId): array
    {
        /** @var array<int, true> $discIds */
        $discIds = [];
        try {
            $paMat = $db->fetchAllAssociative(
                'SELECT DISTINCT pa.id_materia FROM professor_aluno pa
                 WHERE pa.id_professor = ? AND pa.status = ?',
                [$userId, 'connected']
            );
            foreach ($paMat as $pm) {
                $mid = (int) ($pm['id_materia'] ?? 0);
                if ($mid >= 0) {
                    $discIds[$mid] = true;
                }
            }
        } catch (\Throwable $e) {
        }

        try {
            $ppDiscRows = $db->fetchAllAssociative(
                'SELECT disciplinas_ensinadas FROM perfis_professores WHERE usuario_id = ?',
                [$userId]
            );
            $nomeCandidates = [];
            foreach ($ppDiscRows as $ppRow) {
                if (!\array_key_exists('disciplinas_ensinadas', $ppRow)) {
                    continue;
                }
                $cell = $ppRow['disciplinas_ensinadas'];
                if ($cell === null || $cell === '') {
                    continue;
                }
                if (\is_int($cell) || \is_float($cell)) {
                    $mid = (int) $cell;
                    if ($mid >= 0) {
                        $discIds[$mid] = true;
                    }
                    continue;
                }
                $s = \trim((string) $cell);
                if ($s === '') {
                    continue;
                }
                if (\preg_match('/^\d+$/', $s)) {
                    $discIds[(int) $s] = true;
                    continue;
                }
                $first = $s[0] ?? '';
                $decoded = ($first === '[' || $first === '{') ? \json_decode($s, true) : null;
                if (\is_array($decoded)) {
                    $walker = static function ($v) use (&$walker, &$discIds, &$nomeCandidates): void {
                        if (\is_array($v)) {
                            foreach ($v as $x) {
                                $walker($x);
                            }
                        } elseif (\is_numeric($v)) {
                            $id = (int) $v;
                            if ($id >= 0) {
                                $discIds[$id] = true;
                            }
                        } elseif (\is_string($v)) {
                            $t = \trim($v);
                            if ($t === '') {
                                return;
                            }
                            if (\ctype_digit($t)) {
                                $discIds[(int) $t] = true;
                            } else {
                                $nomeCandidates[$t] = true;
                            }
                        }
                    };
                    $walker($decoded);
                } else {
                    foreach (\preg_split('/\s*[,;]\s*/', $s) as $p) {
                        $p = \trim((string) $p);
                        if ($p === '') {
                            continue;
                        }
                        if (\ctype_digit($p)) {
                            $discIds[(int) $p] = true;
                        } else {
                            $nomeCandidates[$p] = true;
                        }
                    }
                }
            }
            foreach (\array_keys($nomeCandidates) as $nome) {
                try {
                    $hit = $db->fetchAssociative(
                        'SELECT id FROM disciplinas WHERE TRIM(nome) = ? LIMIT 1',
                        [$nome]
                    );
                    if (!$hit) {
                        $hit = $db->fetchAssociative(
                            'SELECT id FROM disciplinas WHERE LOWER(TRIM(nome)) = LOWER(TRIM(?)) LIMIT 1',
                            [$nome]
                        );
                    }
                    // Aceita disciplina_id = 0 (ex.: "Português"), mas rejeita NULL/vazio.
                    if ($hit && array_key_exists('id', $hit) && is_numeric($hit['id'])) {
                        $hid = (int) $hit['id'];
                        if ($hid >= 0) {
                            $discIds[$hid] = true;
                        }
                    }
                } catch (\Throwable $e) {
                }
            }
        } catch (\Throwable $e) {
        }

        $refinarDisciplinas = [];
        if ($discIds === []) {
            return $refinarDisciplinas;
        }
        $parts = [];
        foreach (array_keys($discIds) as $kid) {
            $parts[] = (string) (int) $kid;
        }
        $idsList = implode(',', $parts);
        try {
            $drows = $db->fetchAllAssociative(
                "SELECT id, nome, IFNULL(cor, '#94a3b8') AS cor FROM disciplinas WHERE id IN ($idsList) ORDER BY nome ASC"
            );
            foreach ($drows as $dr) {
                $refinarDisciplinas[] = [
                    'id' => (int) ($dr['id'] ?? 0),
                    'nome' => (string) ($dr['nome'] ?? ''),
                    'cor' => (string) ($dr['cor'] ?? '#64748b'),
                ];
            }
        } catch (\Throwable $e) {
            return [];
        }

        return $refinarDisciplinas;
    }
}
