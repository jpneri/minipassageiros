<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Helpers;

use Doctrine\DBAL\Connection;

/**
 * Preferências persistidas em usuarios.preferencias_json (merge com defaults).
 */
final class PreferenciasUsuarioHelper
{
    /**
     * Defaults de notificações por papel (Jun 2026).
     *
     * Professor: vínculos e respostas in-app ligados por defeito (fluxo crítico).
     * Aluno/tutor/admin: atividades e resultados in-app on; e-mail sempre opt-in.
     * `mensagensProfessores.plataforma` para aluno é irrelevante na BD (in-app forçado).
     *
     * @return array<string, array{plataforma: bool, email: bool}>
     */
    private static function defaultsNotificacoes(string $papel): array
    {
        if ($papel === 'professor') {
            return [
                'mensagensProfessores' => ['plataforma' => true, 'email' => false],
                'atividadesPlataforma' => ['plataforma' => true, 'email' => false],
                'resultadosAtividades' => ['plataforma' => true, 'email' => false],
                'novidadesPlataforma' => ['plataforma' => true, 'email' => false],
            ];
        }

        return [
            'mensagensProfessores' => ['plataforma' => false, 'email' => false],
            'atividadesPlataforma' => ['plataforma' => true, 'email' => false],
            'resultadosAtividades' => ['plataforma' => true, 'email' => false],
            'novidadesPlataforma' => ['plataforma' => true, 'email' => false],
        ];
    }

    /**
     * Papel usado para escolher defaults de notificações (tutor ≈ aluno).
     */
    private static function papelParaDefaults(string $tipoUsuario): string
    {
        return $tipoUsuario === 'professor' ? 'professor' : 'aluno';
    }

    /**
     * Estrutura compacta guardada na base / devolvida em auth/me (campo preferencias).
     *
     * @return array<string, mixed>
     */
    public static function defaultsArmazenamento(string $tipoUsuario = 'aluno'): array
    {
        return [
            'notificacoes' => self::defaultsNotificacoes(self::papelParaDefaults($tipoUsuario)),
            'acessibilidade' => [
                'modoVisualizacao' => 'Claro',
                'tamanhoTexto' => 'Médio',
            ],
        ];
    }

    /**
     * Metadados de UI (títulos e bloqueios) alinhados a json/configuracoes.json.
     *
     * @return array<string, array{titulo: string, subtitulo: string, plataforma_bloqueada?: bool}>
     */
    private static function metaNotificacoes(string $papel = 'aluno'): array
    {
        if ($papel === 'professor') {
            return [
                'mensagensProfessores' => [
                    'titulo' => 'Alunos e vínculos',
                    'subtitulo' => 'Pedidos de conexão, convites e alterações de vínculo',
                ],
                'resultadosAtividades' => [
                    'titulo' => 'Respostas dos alunos',
                    'subtitulo' => 'Quando um aluno submete uma atividade atribuída por ti',
                ],
                'atividadesPlataforma' => [
                    'titulo' => 'Grupos e turmas',
                    'subtitulo' => 'Quando alunos concluem atividades em grupo',
                ],
                'novidadesPlataforma' => [
                    'titulo' => 'Novidades da Plataforma',
                    'subtitulo' => 'Atualizações e melhorias',
                ],
            ];
        }

        return [
            'mensagensProfessores' => [
                'titulo' => 'Mensagens de Professores',
                'subtitulo' => 'Comunicações importantes',
                'plataforma_bloqueada' => true,
            ],
            'atividadesPlataforma' => [
                'titulo' => 'Atividades da Plataforma',
                'subtitulo' => 'Novos jogos e atividades',
            ],
            'resultadosAtividades' => [
                'titulo' => 'Resultados de Atividades',
                'subtitulo' => 'Relatórios e pontuações',
            ],
            'novidadesPlataforma' => [
                'titulo' => 'Novidades da Plataforma',
                'subtitulo' => 'Atualizações e melhorias',
            ],
        ];
    }

    /**
     * Ordem de exibição no card de notificações (alinhada ao centro de notificações).
     *
     * @return list<string>
     */
    private static function ordemChavesNotificacoes(string $papel): array
    {
        if ($papel === 'professor') {
            return [
                'mensagensProfessores',
                'resultadosAtividades',
                'atividadesPlataforma',
                'novidadesPlataforma',
            ];
        }

        return [
            'mensagensProfessores',
            'atividadesPlataforma',
            'resultadosAtividades',
            'novidadesPlataforma',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodificar(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }
        $d = json_decode($json, true);

        return is_array($d) ? $d : [];
    }

    /**
     * @param array<string, mixed> $armazenado
     * @return array<string, mixed>
     */
    public static function mergeArmazenadoComPadrao(array $armazenado, string $tipoUsuario = 'aluno'): array
    {
        return array_replace_recursive(self::defaultsArmazenamento($tipoUsuario), $armazenado);
    }

    /**
     * Formato esperado pelo Twig de configuracoes (notificacoes.*.plataforma.habilitado, etc.).
     *
     * @param array<string, mixed> $prefsMerged mergeArmazenadoComPadrao()
     * @param string               $papel     tipo_usuario do utilizador (ex.: professor, aluno)
     * @return array{notificacoes: array<string, mixed>, acessibilidade: array<string, mixed>}
     */
    public static function paraExibicao(array $prefsMerged, string $papel = 'aluno'): array
    {
        $meta = self::metaNotificacoes($papel);
        $notifIn = $prefsMerged['notificacoes'] ?? [];
        $notificacoes = [];
        foreach (self::ordemChavesNotificacoes($papel) as $key) {
            if (!isset($meta[$key])) {
                continue;
            }
            $block = $meta[$key];
            $u = isset($notifIn[$key]) && is_array($notifIn[$key]) ? $notifIn[$key] : [];
            $platBloq = !empty($block['plataforma_bloqueada']);
            $platUser = !empty($u['plataforma']);
            $notificacoes[$key] = [
                'titulo' => $block['titulo'],
                'subtitulo' => $block['subtitulo'],
                'plataforma' => [
                    // Jun 2026 — quando o canal Plataforma é bloqueado (aluno:
                    // mensagens de professores), o backend cria SEMPRE a
                    // notificação in-app (ver podeNotificarPlataformaPorTipo).
                    // Forçamos `habilitado:true` no checkbox para reflectir essa
                    // realidade. Professores podem desligar vínculos in-app.
                    'habilitado' => $platBloq ? true : $platUser,
                    'desabilitado' => $platBloq,
                ],
                'email' => [
                    'habilitado' => !empty($u['email']),
                ],
            ];
        }

        $acc = $prefsMerged['acessibilidade'] ?? [];
        $defaults = self::defaultsArmazenamento();
        $modo = $acc['modoVisualizacao'] ?? $defaults['acessibilidade']['modoVisualizacao'];
        $tam = $acc['tamanhoTexto'] ?? $defaults['acessibilidade']['tamanhoTexto'];

        return [
            'notificacoes' => $notificacoes,
            'acessibilidade' => [
                'modoVisualizacao' => [
                    'opcoes' => ['Claro', 'Escuro', 'Auto'],
                    'ativo' => $modo,
                ],
                'tamanhoTexto' => [
                    'opcoes' => ['Pequeno', 'Médio', 'Grande'],
                    'ativo' => $tam,
                ],
            ],
        ];
    }

    /**
     * Extrai apenas chaves permitidas do pedido PATCH.
     *
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    public static function sanitizarPatch(array $in, string $tipoUsuario = 'aluno'): array
    {
        $defaults = self::defaultsArmazenamento($tipoUsuario);
        $out = [];

        if (isset($in['notificacoes']) && is_array($in['notificacoes'])) {
            $out['notificacoes'] = [];
            foreach ($defaults['notificacoes'] as $k => $_) {
                if (!isset($in['notificacoes'][$k]) || !is_array($in['notificacoes'][$k])) {
                    continue;
                }
                $row = $in['notificacoes'][$k];
                $out['notificacoes'][$k] = [
                    'plataforma' => !empty($row['plataforma']),
                    'email' => !empty($row['email']),
                ];
            }
            if (isset($out['notificacoes']['mensagensProfessores']) && $tipoUsuario !== 'professor') {
                $out['notificacoes']['mensagensProfessores']['plataforma'] = false;
            }
        }

        if (isset($in['acessibilidade']) && is_array($in['acessibilidade'])) {
            $out['acessibilidade'] = [];
            $modo = $in['acessibilidade']['modoVisualizacao'] ?? null;
            $tam = $in['acessibilidade']['tamanhoTexto'] ?? null;
            if (in_array($modo, ['Claro', 'Escuro', 'Auto'], true)) {
                $out['acessibilidade']['modoVisualizacao'] = $modo;
            }
            if (in_array($tam, ['Pequeno', 'Médio', 'Grande'], true)) {
                $out['acessibilidade']['tamanhoTexto'] = $tam;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $current mergeArmazenadoComPadrao(decodificar(...))
     * @param array<string, mixed> $patch sanitizarPatch
     * @return array<string, mixed>
     */
    public static function aplicarPatch(array $current, array $patch, string $tipoUsuario = 'aluno'): array
    {
        $base = $current;
        if (isset($patch['notificacoes']) && is_array($patch['notificacoes'])) {
            foreach ($patch['notificacoes'] as $k => $v) {
                if (!isset($base['notificacoes'][$k]) || !is_array($v)) {
                    continue;
                }
                $base['notificacoes'][$k] = array_merge($base['notificacoes'][$k], $v);
            }
            if (isset($base['notificacoes']['mensagensProfessores']) && $tipoUsuario !== 'professor') {
                $base['notificacoes']['mensagensProfessores']['plataforma'] = false;
            }
        }
        if (isset($patch['acessibilidade']) && is_array($patch['acessibilidade'])) {
            $base['acessibilidade'] = array_merge($base['acessibilidade'], $patch['acessibilidade']);
        }

        return $base;
    }

    /**
     * Mapeamento tipo_notificacao → chave em notificacoes.* (preferências).
     *
     * @return array<string, string>
     */
    public static function mapaTipoNotificacaoParaCategoria(): array
    {
        return [
            'novo_pedido_vinculo' => 'mensagensProfessores',
            'vinculo_aceito' => 'mensagensProfessores',
            'vinculo_removido' => 'mensagensProfessores',
            // Jun 2026 — antes destes 3 tipos estavam fora do mapa e por isso
            // escapavam a `podeNotificarPlataforma/EmailParaDestino()` (que
            // retornam `true` por defeito). Resultado: o user desligava
            // "Mensagens de Professores → E-mail" e continuava a receber
            // convites/recusas por email. Agora caem na mesma categoria que
            // `novo_pedido_vinculo` / `vinculo_aceito` / `vinculo_removido`.
            'vinculo_recusado' => 'mensagensProfessores',
            'convite_professor_aluno' => 'mensagensProfessores',
            'convite_aluno_professor' => 'mensagensProfessores',
            'recomendacao_atividade' => 'mensagensProfessores',
            'nova_atividade_individual' => 'atividadesPlataforma',
            'nova_atividade_grupo' => 'atividadesPlataforma',
            'novas_atividades_ano_letivo' => 'atividadesPlataforma',
            'lembrete_atividade' => 'atividadesPlataforma',
            // Jun 2026 — Fase Q3 do plano "Rascunho real end-to-end": notificacao
            // disparada quando um professor passa para rascunho uma atividade que o
            // aluno ja tinha comecado. Partilha a mesma categoria de preferencias
            // que `lembrete_atividade` porque ambas dizem respeito ao estado das
            // atividades atribuidas (silenciar uma silencia a outra).
            'atividade_pausada' => 'atividadesPlataforma',
            'grupo_atividade_concluida' => 'atividadesPlataforma',
            'atividade_respondida' => 'resultadosAtividades',
            'resultado_atividade' => 'resultadosAtividades',
            'novidade_sistema' => 'novidadesPlataforma',
        ];
    }

    public static function tipoNotificacaoParaCategoria(string $tipoNotificacao): ?string
    {
        $map = self::mapaTipoNotificacaoParaCategoria();

        return $map[$tipoNotificacao] ?? null;
    }

    /**
     * Se o utilizador deve receber notificação in-app (linha em `notificacoes`) para este tipo.
     *
     * Alunos: mensagens de professores / vínculos in-app são sempre activas (toggle
     * bloqueado na UI). Professores: respeitam a preferência em `mensagensProfessores`.
     */
    public static function podeNotificarPlataformaPorTipo(
        string $tipoNotificacao,
        string $preferenciasJson,
        string $tipoDestinatario = 'aluno'
    ): bool {
        $chave = self::tipoNotificacaoParaCategoria($tipoNotificacao);
        if ($chave === null) {
            return true;
        }
        if ($chave === 'mensagensProfessores' && $tipoDestinatario === 'aluno') {
            return true;
        }

        $raw = self::decodificar($preferenciasJson !== '' ? $preferenciasJson : null);
        $prefs = self::mergeArmazenadoComPadrao($raw, $tipoDestinatario);

        return !empty($prefs['notificacoes'][$chave]['plataforma']);
    }

    public static function podeNotificarEmailPorTipo(
        string $tipoNotificacao,
        string $preferenciasJson,
        string $tipoDestinatario = 'aluno'
    ): bool {
        $chave = self::tipoNotificacaoParaCategoria($tipoNotificacao);
        if ($chave === null) {
            return true;
        }

        $raw = self::decodificar($preferenciasJson !== '' ? $preferenciasJson : null);
        $prefs = self::mergeArmazenadoComPadrao($raw, $tipoDestinatario);

        return !empty($prefs['notificacoes'][$chave]['email']);
    }

    /**
     * Devolve o JSON de preferências a usar para decisões de **notificações**
     * (canal plataforma OU email) relativas ao destinatário {@code $destinatarioId}.
     *
     * Regra Fase 2 (Jun 2026): para aluno-criança (`usuarios.tutor_id IS NOT NULL`),
     * todas as preferências da secção `notificacoes` pertencem ao tutor — quer
     * sejam de canal plataforma (sino in-app) ou email. Quem decide "quero ser
     * notificado sobre X" é o tutor, porque é ele que gere a conta e a
     * comunicação dos filhos. Para utilizadores sem `tutor_id` (professor,
     * tutor-raiz, aluno-adulto), devolve as preferências do próprio.
     *
     * A acessibilidade (cor, fonte, dark mode) NÃO é afectada por esta
     * indirecção — continua a ser lida da linha do próprio em
     * {@see vistaConsolidadaAlunoTutor()}.
     *
     * Devolve string vazia se utilizador não existe; nesse caso quem chamar
     * deve tratar como "sem preferência definida" (=> defaults aplicáveis).
     */
    public static function preferenciasParaUsuario(Connection $db, int $destinatarioId): string
    {
        if ($destinatarioId <= 0) {
            return '';
        }
        $row = $db->fetchAssociative(
            'SELECT tutor_id, COALESCE(preferencias_json, "") AS preferencias_json
             FROM usuarios WHERE id = ? LIMIT 1',
            [$destinatarioId]
        );
        if ($row === false) {
            return '';
        }
        $tutorId = isset($row['tutor_id']) ? (int) $row['tutor_id'] : 0;
        if ($tutorId > 0) {
            $tutorPrefs = $db->fetchOne(
                'SELECT COALESCE(preferencias_json, "") FROM usuarios WHERE id = ? LIMIT 1',
                [$tutorId]
            );
            return (string) ($tutorPrefs ?? '');
        }
        return (string) ($row['preferencias_json'] ?? '');
    }

    /**
     * @deprecated Jun 2026: use {@see preferenciasParaUsuario()} — a regra é a
     * mesma para email e plataforma (notificações partilhadas pelo tutor).
     * Mantido como wrapper para compatibilidade.
     */
    public static function preferenciasEmailParaUsuario(Connection $db, int $destinatarioId): string
    {
        return self::preferenciasParaUsuario($db, $destinatarioId);
    }

    /**
     * Atalho: indica se devemos enviar email do tipo {@code $tipoNotificacao}
     * para o destinatário {@code $destinatarioId}, respeitando a indirecção
     * aluno-criança → tutor descrita em {@see preferenciasParaUsuario()}.
     *
     * Usar este método **em todos** os pontos onde se decide enviar email
     * por preferência de utilizador. Substitui o padrão antigo:
     *   $prefs = SELECT preferencias_json FROM usuarios WHERE id=...
     *   podeNotificarEmailPorTipo($tipo, $prefs)
     * que ignorava a indirecção e produzia bounces para emails sintéticos.
     */
    public static function podeNotificarEmailParaDestino(Connection $db, int $destinatarioId, string $tipoNotificacao): bool
    {
        $json = self::preferenciasParaUsuario($db, $destinatarioId);
        $tipoDest = self::tipoUsuarioPorId($db, $destinatarioId);

        return self::podeNotificarEmailPorTipo($tipoNotificacao, $json, $tipoDest);
    }

    /**
     * Atalho: indica se devemos criar a notificação in-app (sino) do tipo
     * {@code $tipoNotificacao} para o destinatário {@code $destinatarioId},
     * respeitando a indirecção aluno-criança → tutor descrita em
     * {@see preferenciasParaUsuario()}. Por simetria com email — o tutor é
     * quem decide se quer/não quer ser notificado sobre cada categoria.
     *
     * Usar este método **em todos** os pontos onde se decide criar uma linha
     * em `notificacoes` por preferência de utilizador. Substitui o padrão:
     *   $prefs = SELECT preferencias_json FROM usuarios WHERE id=...
     *   podeNotificarPlataformaPorTipo($tipo, $prefs)
     * que ignorava a indirecção e por isso o filho via uma preferência
     * "fantasma" (a dele) que nunca era usada por mais nada.
     */
    public static function podeNotificarPlataformaParaDestino(Connection $db, int $destinatarioId, string $tipoNotificacao): bool
    {
        $json = self::preferenciasParaUsuario($db, $destinatarioId);
        $tipoDest = self::tipoUsuarioPorId($db, $destinatarioId);

        return self::podeNotificarPlataformaPorTipo($tipoNotificacao, $json, $tipoDest);
    }

    private static function tipoUsuarioPorId(Connection $db, int $userId): string
    {
        if ($userId <= 0) {
            return 'aluno';
        }
        $tipo = $db->fetchOne('SELECT tipo_usuario FROM usuarios WHERE id = ? LIMIT 1', [$userId]);

        return is_string($tipo) && $tipo !== '' ? $tipo : 'aluno';
    }

    /**
     * Fase 2 — S3.T3: separa um patch sanitizado em dois sub-patches,
     * um para o ALUNO (in-app + acessibilidade) e outro para o TUTOR
     * (canal email das notificações apenas).
     *
     * Justificação: cada perfil-criança tem o seu próprio tema, tamanho de
     * texto e sino in-app — guardados na sua linha de `usuarios`. Mas o
     * canal email é uma decisão global do tutor (a caixa de email é dele)
     * — guardada na linha do tutor para que activar/desactivar um tipo de
     * email enquanto está num filho afecte todos os filhos.
     *
     * @param array<string, mixed> $patch resultado de sanitizarPatch()
     * @return array{aluno: array<string, mixed>, tutor: array<string, mixed>}
     */
    public static function dividirPatchAlunoTutor(array $patch): array
    {
        $aluno = [];
        $tutor = [];

        if (isset($patch['acessibilidade']) && is_array($patch['acessibilidade'])) {
            $aluno['acessibilidade'] = $patch['acessibilidade'];
        }

        // Jun 2026: TODA a secção `notificacoes` (plataforma + email) é guardada
        // na linha do tutor. Alteração face à S3.T3 original que mantinha
        // `plataforma` no filho: percebemos que a decisão "quero ser
        // notificado sobre X" é de gestão (do tutor), não da experiência
        // individual de cada filho. Acessibilidade (cor/fonte/dark) continua
        // por filho, porque essa sim é experiência visual individual.
        if (isset($patch['notificacoes']) && is_array($patch['notificacoes'])) {
            foreach ($patch['notificacoes'] as $k => $row) {
                if (!is_array($row)) {
                    continue;
                }
                if (array_key_exists('plataforma', $row)) {
                    $tutor['notificacoes'][$k]['plataforma'] = (bool) $row['plataforma'];
                }
                if (array_key_exists('email', $row)) {
                    $tutor['notificacoes'][$k]['email'] = (bool) $row['email'];
                }
            }
        }

        return ['aluno' => $aluno, 'tutor' => $tutor];
    }

    /**
     * Fase 2 — devolve uma vista "consolidada" das preferências do ponto de
     * vista de um aluno-criança actualmente activo.
     *
     * Regra Jun 2026:
     *  - acessibilidade → da linha do aluno (experiência individual)
     *  - notificacoes (plataforma + email) → da linha do tutor (gestão)
     *
     * É isto que o GET /auth/me e o PATCH /me/preferencias devolvem em
     * `data.preferencias`, para que a UI mostre exactamente o que está em
     * vigor para esta sessão sem precisar de saber das mecânicas internas.
     *
     * @return array<string, mixed>
     */
    public static function vistaConsolidadaAlunoTutor(Connection $db, int $alunoId): array
    {
        if ($alunoId <= 0) {
            return self::mergeArmazenadoComPadrao([]);
        }
        $row = $db->fetchAssociative(
            'SELECT tutor_id, tipo_usuario, COALESCE(preferencias_json, "") AS preferencias_json
             FROM usuarios WHERE id = ? LIMIT 1',
            [$alunoId]
        );
        if ($row === false) {
            return self::mergeArmazenadoComPadrao([]);
        }
        $tipoUsuario = (string) ($row['tipo_usuario'] ?? 'aluno');
        $alunoPrefs = self::mergeArmazenadoComPadrao(
            self::decodificar(is_string($row['preferencias_json']) ? $row['preferencias_json'] : null),
            $tipoUsuario
        );
        $tutorId = (int) ($row['tutor_id'] ?? 0);
        if ($tutorId <= 0) {
            return $alunoPrefs;
        }
        $tutorRow = $db->fetchAssociative(
            'SELECT tipo_usuario, COALESCE(preferencias_json, "") AS preferencias_json
             FROM usuarios WHERE id = ? LIMIT 1',
            [$tutorId]
        );
        $tipoTutor = is_array($tutorRow) ? (string) ($tutorRow['tipo_usuario'] ?? 'tutor') : 'tutor';
        $tutorPrefsRaw = is_array($tutorRow) ? (string) ($tutorRow['preferencias_json'] ?? '') : '';
        $tutorPrefs = self::mergeArmazenadoComPadrao(
            self::decodificar($tutorPrefsRaw !== '' ? $tutorPrefsRaw : null),
            $tipoTutor
        );

        // Substitui TODA a secção `notificacoes` pela do tutor — plataforma e
        // email passam ambas a vir de lá. Acessibilidade fica intocada.
        if (isset($tutorPrefs['notificacoes']) && is_array($tutorPrefs['notificacoes'])) {
            $alunoPrefs['notificacoes'] = $tutorPrefs['notificacoes'];
        }
        return $alunoPrefs;
    }
}
