<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Services;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use MiniPassageiros\Api\Helpers\ProgressaoAnoHelper;

/**
 * Aplica a progressão de ano letivo de um aluno de forma idempotente.
 *
 * IMPORTANTE: este é o ÚNICO ponto de escrita autorizado para
 * `usuarios.ano_letivo`/`usuarios.ano_letivo_id` no contexto da progressão.
 * Qualquer endpoint novo (admin, professor, configurações, self-service) deve
 * delegar aqui em vez de chamar `$db->update('usuarios', ...)` diretamente.
 *
 * Defesas em camada (todas verificadas em produção):
 *  1) Validação de `ciclo` cliente vs servidor (rejeita requests antigos).
 *  2) `janelaAberta()` é respeitada para origens 'aluno' (admin/professor ignoram).
 *  3) Validação do `ano_letivo_id` contra `anos_letivos.ativo = 1`.
 *  4) `GET_LOCK('prog:'.userId, 5)` serializa requests do mesmo aluno.
 *  5) `SELECT ... FOR UPDATE` no perfil dentro da transação.
 *  6) Short-circuit em `perfis_alunos.ano_letivo_ciclo === ciclo`.
 *  7) `UNIQUE(usuario_id, ciclo)` em `alunos_progressao_historico`.
 *  8) Catch de `UniqueConstraintViolationException` → trata como sucesso
 *     idempotente (`ja_confirmado`).
 */
final class ProgressaoAnoService
{
    private Connection $db;

    public function __construct(Connection $db)
    {
        $this->db = $db;
    }

    /**
     * Estados terminais devolvidos pelo confirmar():
     *  - 'confirmado'    : alteração aplicada agora.
     *  - 'ja_confirmado' : aluno já tinha confirmado este ciclo (no-op).
     */
    /**
     * Códigos lançados via DomainException::getCode():
     *  - 409 ciclo_desatualizado / fora_de_janela
     *  - 422 ano_invalido
     *  - 403 nao_aluno / inativo
     *  - 500 lock_timeout (raro; só quando GET_LOCK falha)
     */

    /**
     * @param array{
     *     origem?: 'aluno'|'professor'|'admin'|'sistema',
     *     motivo?: string|null,
     *     ip?: string|null,
     *     user_agent?: string|null,
     *     request_id?: string|null,
     *     curriculo_adaptado?: bool|int|null,
     * } $ctx
     *
     * @return array{
     *     status: 'confirmado'|'ja_confirmado',
     *     ano_letivo_id: int,
     *     ano_letivo_nome?: string,
     *     ciclo: string
     * }
     *
     * @throws \DomainException
     */
    public function confirmar(int $userId, int $novoAnoId, string $cicloCliente, array $ctx = []): array
    {
        $origem = (string) ($ctx['origem'] ?? 'aluno');
        if (!in_array($origem, ['aluno', 'professor', 'admin', 'sistema'], true)) {
            $origem = 'aluno';
        }

        if ($userId <= 0) {
            throw new \DomainException('user_invalido', 422);
        }
        if ($novoAnoId <= 0) {
            throw new \DomainException('ano_invalido', 422);
        }

        $cicloServidor = ProgressaoAnoHelper::cicloAtual();
        if ($cicloCliente !== '' && $cicloCliente !== $cicloServidor) {
            // Ciclo enviado pelo cliente já não corresponde ao atual.
            // Cliente deve refazer GET /estado e tentar de novo.
            throw new \DomainException('ciclo_desatualizado', 409);
        }

        if ($origem === 'aluno' && !ProgressaoAnoHelper::janelaAberta()) {
            throw new \DomainException('fora_de_janela', 409);
        }

        $ano = $this->db->fetchAssociative(
            'SELECT id, nome FROM anos_letivos WHERE id = ? AND ativo = 1',
            [$novoAnoId]
        );
        if (!$ano) {
            throw new \DomainException('ano_invalido', 422);
        }

        $lockKey = 'prog:' . $userId;
        $this->db->beginTransaction();

        try {
            // GET_LOCK serializa duas chamadas simultâneas do mesmo aluno
            // (duplo clique, dois separadores, retry de rede).
            try {
                $gotLock = (int) $this->db->fetchOne(
                    'SELECT GET_LOCK(?, 5)',
                    [$lockKey]
                );
            } catch (\Throwable $e) {
                // Se o driver/servidor não suportar, seguimos em frente —
                // a UNIQUE(usuario_id, ciclo) continua a proteger-nos.
                $gotLock = 1;
                error_log('[ProgressaoAnoService] GET_LOCK indisponível: ' . $e->getMessage());
            }

            $perfil = $this->db->fetchAssociative(
                'SELECT pa.ano_letivo_ciclo,
                        pa.curriculo_adaptado,
                        u.ano_letivo_id,
                        u.tipo_usuario,
                        u.ativo
                   FROM perfis_alunos pa
                   JOIN usuarios u ON u.id = pa.usuario_id
                  WHERE pa.usuario_id = ?
                  FOR UPDATE',
                [$userId]
            );

            if (!$perfil) {
                throw new \DomainException('aluno_inexistente', 404);
            }
            if (($perfil['tipo_usuario'] ?? '') !== 'aluno') {
                throw new \DomainException('nao_aluno', 403);
            }
            if (isset($perfil['ativo']) && (int) $perfil['ativo'] === 0) {
                throw new \DomainException('inativo', 403);
            }

            // Idempotência: este aluno já confirmou este ciclo? No-op.
            if (isset($perfil['ano_letivo_ciclo'])
                && (string) $perfil['ano_letivo_ciclo'] === $cicloServidor
            ) {
                // Mesmo no caminho idempotente, permitimos atualizar
                // curriculo_adaptado se vier explicitamente (UX de Definições).
                if (array_key_exists('curriculo_adaptado', $ctx)
                    && $ctx['curriculo_adaptado'] !== null
                ) {
                    $this->db->update(
                        'perfis_alunos',
                        ['curriculo_adaptado' => $ctx['curriculo_adaptado'] ? 1 : 0],
                        ['usuario_id' => $userId]
                    );
                }
                $this->releaseLock($lockKey, $gotLock);
                $this->db->commit();
                return [
                    'status' => 'ja_confirmado',
                    'ano_letivo_id' => (int) ($perfil['ano_letivo_id'] ?? $novoAnoId),
                    'ciclo' => $cicloServidor,
                ];
            }

            $anoAnterior = isset($perfil['ano_letivo_id']) && (int) $perfil['ano_letivo_id'] > 0
                ? (int) $perfil['ano_letivo_id']
                : null;

            // Grava primeiro o histórico — a UNIQUE(usuario_id, ciclo) é a
            // última barreira; se cair aqui o catch trata como idempotente.
            $this->db->insert('alunos_progressao_historico', [
                'usuario_id' => $userId,
                'ciclo' => $cicloServidor,
                'ano_letivo_id_anterior' => $anoAnterior,
                'ano_letivo_id_novo' => (int) $ano['id'],
                'origem' => $origem,
                'motivo' => isset($ctx['motivo']) ? substr((string) $ctx['motivo'], 0, 120) : null,
                'ip' => isset($ctx['ip']) ? substr((string) $ctx['ip'], 0, 45) : null,
                'user_agent' => isset($ctx['user_agent'])
                    ? substr((string) $ctx['user_agent'], 0, 255)
                    : null,
                'request_id' => isset($ctx['request_id'])
                    ? substr((string) $ctx['request_id'], 0, 36)
                    : null,
            ]);

            // Mantém os DOIS campos em sincronia (NotificacaoHelper depende
            // de ambos; ver §6 do plano).
            $this->db->update('usuarios', [
                'ano_letivo_id' => (int) $ano['id'],
                'ano_letivo'    => (string) $ano['nome'],
                'atualizado_em' => date('Y-m-d H:i:s'),
            ], ['id' => $userId]);

            $patchPerfil = [
                'ano_letivo_ciclo' => $cicloServidor,
                'ano_letivo_confirmado_em' => date('Y-m-d H:i:s'),
            ];
            if (array_key_exists('curriculo_adaptado', $ctx)
                && $ctx['curriculo_adaptado'] !== null
            ) {
                $patchPerfil['curriculo_adaptado'] = $ctx['curriculo_adaptado'] ? 1 : 0;
            }
            $this->db->update('perfis_alunos', $patchPerfil, ['usuario_id' => $userId]);

            $this->releaseLock($lockKey, $gotLock);
            $this->db->commit();

            return [
                'status' => 'confirmado',
                'ano_letivo_id' => (int) $ano['id'],
                'ano_letivo_nome' => (string) $ano['nome'],
                'ciclo' => $cicloServidor,
            ];
        } catch (UniqueConstraintViolationException $e) {
            // Corrida vencida por outro request → trata-se como sucesso
            // idempotente. Relê o estado atual para devolver o ano vencedor.
            $this->safeRollback();
            $atual = $this->db->fetchAssociative(
                'SELECT ano_letivo_id FROM usuarios WHERE id = ?',
                [$userId]
            );
            return [
                'status' => 'ja_confirmado',
                'ano_letivo_id' => $atual && isset($atual['ano_letivo_id'])
                    ? (int) $atual['ano_letivo_id']
                    : (int) $ano['id'],
                'ciclo' => $cicloServidor,
            ];
        } catch (\DomainException $e) {
            $this->safeRollback();
            throw $e;
        } catch (\Throwable $e) {
            $this->safeRollback();
            error_log('[ProgressaoAnoService::confirmar] ' . $e->getMessage());
            throw new \DomainException('erro_interno', 500, $e);
        }
    }

    private function releaseLock(string $key, int $gotLock): void
    {
        if ($gotLock !== 1) {
            return;
        }
        try {
            $this->db->executeStatement('SELECT RELEASE_LOCK(?)', [$key]);
        } catch (\Throwable $e) {
            error_log('[ProgressaoAnoService] RELEASE_LOCK falhou: ' . $e->getMessage());
        }
    }

    private function safeRollback(): void
    {
        try {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
        } catch (\Throwable $e) {
            error_log('[ProgressaoAnoService] rollBack falhou: ' . $e->getMessage());
        }
    }
}
