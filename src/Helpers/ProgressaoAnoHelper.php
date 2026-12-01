<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Helpers;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Connection;

/**
 * Regras puras de progressão automática de ano letivo do aluno.
 *
 * Toda a leitura/decisão "deve perguntar?" passa por aqui. A escrita (mudar
 * efetivamente o ano) vive em {@see \MiniPassageiros\Api\Services\ProgressaoAnoService}
 * para concentrar transação, lock e idempotência num único lugar.
 */
final class ProgressaoAnoHelper
{
    /** Mês a partir do qual começa o novo ciclo letivo (Portugal). */
    public const MES_INICIO_CICLO = 9;

    /** Dia inicial do mês onde a janela abre. */
    public const DIA_INICIO_CICLO = 1;

    /**
     * Duração da janela em dias após o início. 61 cobre todo setembro + outubro.
     */
    public const JANELA_DIAS = 61;

    /**
     * Devolve o ciclo letivo a que pertence uma data, no formato AAAA/AAAA.
     *
     * Regra de corte: a partir de 1 de setembro pertence ao ciclo
     * AAAA/(AAAA+1); antes pertence a (AAAA-1)/AAAA.
     */
    public static function cicloAtual(?DateTimeInterface $hoje = null): string
    {
        $hoje = $hoje ?? new DateTimeImmutable();
        $ano = (int) $hoje->format('Y');
        $mes = (int) $hoje->format('n');

        if ($mes >= self::MES_INICIO_CICLO) {
            return $ano . '/' . ($ano + 1);
        }

        return ($ano - 1) . '/' . $ano;
    }

    /**
     * Verifica se a "janela de pergunta" (1 set → fim de outubro) está aberta.
     *
     * Fora da janela o aluno não é confrontado com o modal, mesmo que ainda
     * não tenha confirmado este ciclo (o modal volta a aparecer no próximo
     * ciclo letivo). Origens admin/professor ignoram esta verificação.
     */
    public static function janelaAberta(?DateTimeInterface $hoje = null): bool
    {
        $hoje = $hoje ?? new DateTimeImmutable();
        $fim = self::fimDaJanela($hoje);
        if ($fim === null) {
            return false;
        }

        $inicio = $fim->modify('-' . self::JANELA_DIAS . ' days');

        return $hoje >= $inicio && $hoje < $fim;
    }

    /**
     * Devolve a data/hora de fim da janela atual ({@code null} se ainda nem
     * começou — antes de setembro).
     *
     * Usado pelo cliente para limitar o adiamento ("Lembrar amanhã") de
     * forma a que nunca empurre a confirmação para depois do fim da janela.
     */
    public static function fimDaJanela(?DateTimeInterface $hoje = null): ?DateTimeImmutable
    {
        $hoje = $hoje ?? new DateTimeImmutable();
        $ano = (int) $hoje->format('Y');
        $mes = (int) $hoje->format('n');

        // Antes de setembro: a janela deste ano ainda não começou; não
        // queremos cap nenhum porque o modal também não aparece.
        if ($mes < self::MES_INICIO_CICLO) {
            return null;
        }

        $inicio = (new DateTimeImmutable())->setDate(
            $ano,
            self::MES_INICIO_CICLO,
            self::DIA_INICIO_CICLO
        )->setTime(0, 0, 0);

        return $inicio->modify('+' . self::JANELA_DIAS . ' days');
    }

    /**
     * Sugere o próximo ano letivo a partir do atual.
     *
     * Estratégia: ordenação por id ASC entre anos_letivos ativos; pega no
     * primeiro id estritamente maior que o atual. Quando o aluno já está no
     * último ano disponível, devolve null (o modal mostra apenas as opções
     * "Continuo no mesmo ano" e "Estou noutro ano").
     *
     * @return array{id: int, nome: string}|null
     */
    public static function sugerirProximoAno(Connection $db, ?int $anoAtualId): ?array
    {
        try {
            if ($anoAtualId !== null && $anoAtualId > 0) {
                $row = $db->fetchAssociative(
                    'SELECT id, nome FROM anos_letivos
                      WHERE ativo = 1 AND id > ?
                      ORDER BY id ASC
                      LIMIT 1',
                    [$anoAtualId]
                );
                if ($row) {
                    return ['id' => (int) $row['id'], 'nome' => (string) $row['nome']];
                }
            } else {
                $row = $db->fetchAssociative(
                    'SELECT id, nome FROM anos_letivos
                      WHERE ativo = 1
                      ORDER BY id ASC
                      LIMIT 1'
                );
                if ($row) {
                    return ['id' => (int) $row['id'], 'nome' => (string) $row['nome']];
                }
            }
        } catch (\Throwable $e) {
            error_log('[ProgressaoAnoHelper::sugerirProximoAno] ' . $e->getMessage());
        }

        return null;
    }

    /**
     * Lista anos_letivos ativos ordenados (para popular o «Estou noutro ano»).
     *
     * @return list<array{id: int, nome: string}>
     */
    public static function listarAnosLetivosAtivos(Connection $db): array
    {
        try {
            $rows = $db->fetchAllAssociative(
                'SELECT id, nome FROM anos_letivos WHERE ativo = 1 ORDER BY id ASC'
            );
        } catch (\Throwable $e) {
            error_log('[ProgressaoAnoHelper::listarAnosLetivosAtivos] ' . $e->getMessage());
            return [];
        }

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id' => (int) ($r['id'] ?? 0),
                'nome' => (string) ($r['nome'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * Decide se o aluno deve ver o modal de progressão neste request.
     *
     * Devolve sempre um array com a fotografia atual — mesmo quando
     * `precisa = false` — para alimentar a página de Definições sem fazer
     * uma segunda query. Tolerante a colunas/tabelas inexistentes: se o
     * schema ainda não correu a migration, devolve `precisa = false` em
     * vez de quebrar a renderização da home.
     *
     * @return array{
     *     precisa: bool,
     *     ciclo: string,
     *     janela_aberta: bool,
     *     janela_fim_ms: int,
     *     ano_atual: array{id: int, nome: string}|null,
     *     sugestao: array{id: int, nome: string}|null,
     *     curriculo_adaptado: bool
     * }
     */
    public static function precisaConfirmar(
        Connection $db,
        int $userId,
        ?DateTimeInterface $hoje = null
    ): array {
        $hoje = $hoje ?? new DateTimeImmutable();
        $ciclo = self::cicloAtual($hoje);
        $janela = self::janelaAberta($hoje);
        $fimJanela = self::fimDaJanela($hoje);

        $base = [
            'precisa' => false,
            'ciclo' => $ciclo,
            'janela_aberta' => $janela,
            // Epoch em ms (UTC). 0 = não há fim conhecido (janela ainda não
            // começou neste ano civil); JS interpreta como "sem cap".
            'janela_fim_ms' => $fimJanela ? $fimJanela->getTimestamp() * 1000 : 0,
            'ano_atual' => null,
            'sugestao' => null,
            'curriculo_adaptado' => false,
        ];

        if ($userId <= 0) {
            return $base;
        }

        try {
            $row = $db->fetchAssociative(
                'SELECT u.id,
                        u.tipo_usuario,
                        u.ativo,
                        u.ano_letivo_id,
                        u.ano_letivo,
                        pa.ano_letivo_ciclo,
                        pa.curriculo_adaptado
                   FROM usuarios u
              LEFT JOIN perfis_alunos pa ON pa.usuario_id = u.id
                  WHERE u.id = ?
                  LIMIT 1',
                [$userId]
            );
        } catch (\Throwable $e) {
            error_log('[ProgressaoAnoHelper::precisaConfirmar] ' . $e->getMessage());
            return $base;
        }

        if (!$row || ($row['tipo_usuario'] ?? '') !== 'aluno') {
            return $base;
        }
        if (isset($row['ativo']) && (int) $row['ativo'] === 0) {
            return $base;
        }

        $anoAtual = null;
        $anoAtualId = isset($row['ano_letivo_id']) ? (int) $row['ano_letivo_id'] : 0;
        if ($anoAtualId > 0) {
            try {
                $al = $db->fetchAssociative(
                    'SELECT id, nome FROM anos_letivos WHERE id = ?',
                    [$anoAtualId]
                );
                if ($al) {
                    $anoAtual = [
                        'id' => (int) $al['id'],
                        'nome' => (string) $al['nome'],
                    ];
                }
            } catch (\Throwable $e) {
                error_log('[ProgressaoAnoHelper::precisaConfirmar:ano_atual] ' . $e->getMessage());
            }
        }
        // Fallback: usa o texto livre quando não há FK resolvida.
        if ($anoAtual === null && !empty($row['ano_letivo'])) {
            $anoAtual = [
                'id' => 0,
                'nome' => trim((string) $row['ano_letivo']),
            ];
        }

        $base['ano_atual'] = $anoAtual;
        $base['sugestao'] = self::sugerirProximoAno($db, $anoAtualId > 0 ? $anoAtualId : null);
        $base['curriculo_adaptado'] = !empty($row['curriculo_adaptado']);

        $jaConfirmado = isset($row['ano_letivo_ciclo'])
            && (string) $row['ano_letivo_ciclo'] === $ciclo;

        $base['precisa'] = $janela && !$jaConfirmado;

        return $base;
    }
}
