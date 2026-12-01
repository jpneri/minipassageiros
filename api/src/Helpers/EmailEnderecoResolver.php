<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Helpers;

use Doctrine\DBAL\Connection;

/**
 * Resolve "para que endereço SMTP devo entregar um email destinado a este utilizador".
 *
 * Contexto (Fase 2 do modelo Tutor + perfis de criança):
 *   - Alunos-criança têm `usuarios.email` sintético `aluno-XXXXXX@minipassageiros.local`
 *     (domínio reservado mDNS — não roteável). Tentar entregar nesse endereço
 *     falha sempre (NXDOMAIN) e enche os logs/SMTP com bounces.
 *   - O canal de email destes alunos é o **tutor** — ele é o adulto responsável,
 *     a única pessoa que pode tomar acção sobre o que acontece com o filho.
 *
 * Esta classe centraliza essa indirecção. Todos os serviços de email devem
 * pedir aqui o endereço, em vez de ler `usuarios.email` directamente.
 *
 * Regra:
 *   - Se o utilizador tem `tutor_id IS NOT NULL` (= aluno-criança da Fase 2),
 *     devolve `usuarios.email` do tutor + flag a indicar que foi redireccionado
 *     + dados do filho (nome, id) para o template usar no assunto/badge.
 *   - Caso contrário, devolve o próprio `usuarios.email` sem indirecção.
 *
 * Cache:
 *   - Por instância da classe (= 1 cache por request graças à reutilização da
 *     conexão DBAL). Evita N+1 quando se envia em lote (ex.: broadcast de
 *     novidade_sistema para 50 utilizadores).
 */
final class EmailEnderecoResolver
{
    private Connection $db;

    /**
     * Cache: usuarios.id => array{email,nome,filho_nome,filho_id}|null
     * (null = não encontrado, valor = resultado válido).
     *
     * @var array<int, array<string, mixed>|null>
     */
    private array $cache = [];

    public function __construct(Connection $db)
    {
        $this->db = $db;
    }

    /**
     * Devolve o endereço para envio + metadados de contexto.
     *
     * Estrutura devolvida:
     *   [
     *     'email'         => string,        // endereço SMTP onde entregar
     *     'nome'          => string,        // nome humano para "Olá X" do template
     *     'redirecionado' => bool,          // true quando é aluno-criança com tutor
     *     'filho_id'      => int|null,      // só se redirecionado: usuarios.id do filho
     *     'filho_nome'    => string|null,   // só se redirecionado: nome para prefixar [Mateus]
     *   ]
     *
     * @return array<string, mixed>|null  null se utilizador não existe ou sem email
     */
    public function paraEnvio(int $usuarioId): ?array
    {
        if ($usuarioId <= 0) {
            return null;
        }
        if (array_key_exists($usuarioId, $this->cache)) {
            return $this->cache[$usuarioId];
        }

        $usuario = $this->db->fetchAssociative(
            'SELECT id, nome_completo, email, tipo_usuario, tutor_id
             FROM usuarios WHERE id = ? LIMIT 1',
            [$usuarioId]
        );
        if ($usuario === false) {
            return $this->cache[$usuarioId] = null;
        }

        $tutorId = isset($usuario['tutor_id']) ? (int) $usuario['tutor_id'] : 0;

        // Caso 1: utilizador "normal" (tutor, professor, admin, aluno legado
        // sem tutor_id) — usar o próprio email.
        if ($tutorId <= 0) {
            $emailProprio = trim((string) ($usuario['email'] ?? ''));
            if ($emailProprio === '') {
                return $this->cache[$usuarioId] = null;
            }
            return $this->cache[$usuarioId] = [
                'email' => $emailProprio,
                'nome' => (string) ($usuario['nome_completo'] ?? ''),
                'redirecionado' => false,
                'filho_id' => null,
                'filho_nome' => null,
            ];
        }

        // Caso 2: aluno-criança — usar email do tutor + sinalizar redirecionamento.
        $tutor = $this->db->fetchAssociative(
            'SELECT id, nome_completo, email FROM usuarios WHERE id = ? LIMIT 1',
            [$tutorId]
        );
        if ($tutor === false || trim((string) ($tutor['email'] ?? '')) === '') {
            // Tutor apagado / sem email — não há canal viável. Devolve null
            // para o serviço de envio registar "erro" e seguir em frente.
            return $this->cache[$usuarioId] = null;
        }

        return $this->cache[$usuarioId] = [
            'email' => (string) $tutor['email'],
            'nome' => (string) $tutor['nome_completo'],
            'redirecionado' => true,
            'filho_id' => (int) $usuario['id'],
            'filho_nome' => (string) ($usuario['nome_completo'] ?? ''),
        ];
    }

    /**
     * Variante simplificada quando só precisas do endereço (sem metadados).
     * Útil para logs/auditoria. Devolve string vazia se nada resolvível.
     */
    public function emailParaEnvio(int $usuarioId): string
    {
        $r = $this->paraEnvio($usuarioId);
        return $r === null ? '' : (string) $r['email'];
    }
}
