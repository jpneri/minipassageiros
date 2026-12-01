<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Helpers;

use Doctrine\DBAL\Connection;

class NotificacaoHelper
{
    /** Máximo de atividades por notificação (agrupamento). Acima disso abre nova notificação. */
    private const LIMITE_ATIVIDADES_POR_NOTIFICACAO = 3;

    /** Janela em horas para considerar notificação "recente" e fazer merge (evitar reagrupar tarefa de semana passada). */
    private const JANELA_RECENTE_HORAS = 48;

    /** Percentagem mínima (0–100) para tom positivo sem «Parabéns». */
    private const RESULTADO_PCT_BOM = 50;

    /** Percentagem mínima (0–100) para «Parabéns» na lista e no detalhe. */
    private const RESULTADO_PCT_PARABENS = 75;
    /**
     * Configurações de categorias e tipos de notificação
     */
    private const CONFIG_CATEGORIAS = [
        'atividades' => [
            'icon_color' => '#F97316',
            'icon_class' => 'icon-activity',
            'tag_class' => 'tag-activity',
            'tipos' => [
                'nova' => [
                    'icon_class' => 'icon-new',
                    'tag_class' => 'tag-new',
                ],
                'resultado' => [
                    'icon_class' => 'icon-result',
                    'tag_class' => 'tag-result',
                ],
                'atividade_respondida' => [
                    'icon_class' => 'icon-result',
                    'tag_class' => 'tag-result',
                ],
                'grupo_concluido' => [
                    'icon_class' => 'icon-grupo-concluido',
                    'tag_class' => 'tag-grupo-concluido',
                    'icon_color' => '#22C55E',
                ],
            ]
        ],
        'professores' => [
            'icon_color' => '#3B82F6',
            'icon_class' => 'icon-activity',
            'tag_class' => 'tag-activity',
            'tipos' => [
                'recomendacao' => [
                    'icon_class' => 'icon-activity',
                    'tag_class' => 'tag-activity',
                ],
                'pedido' => [
                    'icon_class' => 'icon-activity',
                    'tag_class' => 'tag-conn',
                ],
                'aceite' => [
                    'icon_class' => 'icon-activity',
                    'tag_class' => 'tag-conn',
                ],
                'desfeito' => [
                    'icon_class' => 'icon-activity',
                    'tag_class' => 'tag-conn',
                ],
            ]
        ],
        'sistema' => [
            'icon_color' => '#A855F7',
            'icon_class' => 'icon-update',
            'tag_class' => 'tag-update',
            'tipos' => [
                'atualizacao' => [
                    'icon_class' => 'icon-update',
                    'tag_class' => 'tag-update',
                ],
            ]
        ],
    ];

    /**
     * Cor do ícone (lista/detalhe) por variante visual — subtipos dentro da família «atividades» e respostas.
     *
     * @var array<string, string>
     */
    private const VARIANT_ICON_COLOR = [
        'nova_individual' => '#EA580C',
        'nova_grupo' => '#0D9488',
        'nova_lote_ano' => '#D97706',
        'atividade_respondida' => '#F97316',
        'lembrete' => '#F97316',
    ];

    /**
     * Público permitido por tipo_notificacao.
     *
     * Valores:
     * - aluno: destinatário tem de ser aluno
     * - professor: destinatário tem de ser professor
     * - geral: ambos (ex.: vínculo aceite, novidades do sistema)
     *
     * @var array<string, 'aluno'|'professor'|'geral'>
     */
    private const PUBLICO_POR_TIPO = [
        'novo_pedido_vinculo' => 'geral',
        'vinculo_aceito' => 'geral',
        'vinculo_removido' => 'geral',
        'vinculo_recusado' => 'aluno',
        'convite_professor_aluno' => 'professor',
        'convite_aluno_professor' => 'aluno',
        'nova_atividade_individual' => 'aluno',
        'nova_atividade_grupo' => 'aluno',
        'lembrete_atividade' => 'aluno',
        // Jun 2026 — Fase Q3 do plano "Rascunho real end-to-end": notificacao
        // disparada quando uma atividade que o aluno ja tinha comecado e marcada
        // como rascunho pelo professor.
        'atividade_pausada' => 'aluno',
        'atividade_respondida' => 'professor',
        'grupo_atividade_concluida' => 'professor',
        'recomendacao_atividade' => 'aluno',
        'resultado_atividade' => 'aluno',
        'novidade_sistema' => 'geral',
        'novas_atividades_ano_letivo' => 'aluno',
        // Tipos auxiliares / testes internos (não mapear para UI por defeito).
        'teste_email' => 'geral',
    ];

    public static function visualVariantPorTipoNotificacao(string $tipoNotificacao): ?string
    {
        static $map = [
            'nova_atividade_individual' => 'nova_individual',
            'nova_atividade_grupo' => 'nova_grupo',
            'novas_atividades_ano_letivo' => 'nova_lote_ano',
            'atividade_respondida' => 'atividade_respondida',
            'lembrete_atividade' => 'lembrete',
            // Jun 2026 — Fase Q3: in-app reusa o variant 'lembrete' (mesmo
            // visual do sino) para nao introduzir nova UI; o texto e que muda.
            'atividade_pausada' => 'lembrete',
        ];

        return $map[$tipoNotificacao] ?? null;
    }

    /**
     * Retorna o público permitido (aluno/professor/geral) ou null se não reconhecido.
     */
    public static function publicoPermitidoPorTipo(string $tipoNotificacao): ?string
    {
        $tipo = strtolower(trim($tipoNotificacao));
        return self::PUBLICO_POR_TIPO[$tipo] ?? null;
    }

    /**
     * Valida se o destinatário pode receber um tipo_notificacao.
     * Em caso de erro (tipo desconhecido ou destinatário não existe), retorna false.
     */
    public static function destinatarioPodeReceberTipo(Connection $db, int $destinatarioId, string $tipoNotificacao): bool
    {
        if ($destinatarioId <= 0) {
            return false;
        }
        $publico = self::publicoPermitidoPorTipo($tipoNotificacao);
        if ($publico === null) {
            return false;
        }
        if ($publico === 'geral') {
            return true;
        }
        try {
            $tipoUsuario = $db->fetchOne('SELECT tipo_usuario FROM usuarios WHERE id = ? LIMIT 1', [$destinatarioId]);
        } catch (\Throwable $e) {
            return false;
        }
        $tu = is_string($tipoUsuario) ? strtolower(trim($tipoUsuario)) : '';
        if ($publico === 'aluno') {
            return $tu === 'aluno';
        }
        if ($publico === 'professor') {
            return $tu === 'professor';
        }
        return false;
    }

    /**
     * Insere na tabela `notificacoes` com validação de público.
     *
     * @param array<string, mixed> $data Mesmo formato de $db->insert('notificacoes', ...)
     */
    public static function inserirNotificacaoValidada(Connection $db, array $data): bool
    {
        $destinatarioId = isset($data['destinatario_id']) ? (int) $data['destinatario_id'] : 0;
        $tipo = isset($data['tipo_notificacao']) ? (string) $data['tipo_notificacao'] : '';
        if ($destinatarioId <= 0 || $tipo === '') {
            return false;
        }
        if (!self::destinatarioPodeReceberTipo($db, $destinatarioId, $tipo)) {
            return false;
        }
        try {
            $db->insert('notificacoes', $data);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Remove uma atividade do payload (dados_extra.atividades) das notificações de nova atividade.
     * Se não restar nenhuma atividade no agrupamento, arquiva a notificação (arquivada_em = NOW()).
     * Se restar uma ou mais, atualiza dados_extra e mensagem (mantém a notificação ativa).
     *
     * @param int|null $grupoId Quando fornecido, só altera notificações desse grupo (nova_atividade_grupo).
     */
    public static function removerAtividadePayloadNovaAtividade(Connection $db, int $destinatarioId, int $atividadeId, ?int $grupoId = null): void
    {
        if ($destinatarioId <= 0 || $atividadeId <= 0) {
            return;
        }

        $tipos = $grupoId !== null && $grupoId > 0
            ? ['nova_atividade_grupo']
            : ['nova_atividade_individual', 'nova_atividade_grupo'];

        foreach ($tipos as $tipo) {
            try {
                $rows = $db->fetchAllAssociative(
                    'SELECT id, dados_extra, arquivada_em
                     FROM notificacoes
                     WHERE destinatario_id = ?
                       AND tipo_notificacao = ?
                       AND dados_extra IS NOT NULL AND dados_extra != \'\'',
                    [$destinatarioId, $tipo]
                );
            } catch (\Throwable $e) {
                $rows = [];
            }

            foreach ($rows as $row) {
                $nid = (int) ($row['id'] ?? 0);
                if ($nid <= 0) {
                    continue;
                }
                $raw = $row['dados_extra'] ?? '';
                if ($raw === '' || $raw === null) {
                    continue;
                }
                $extra = is_string($raw) ? json_decode($raw, true) : $raw;
                if (!is_array($extra)) {
                    continue;
                }

                if ($grupoId !== null && $grupoId > 0) {
                    $gid = (int) ($extra['grupo_id'] ?? 0);
                    if ($gid !== (int) $grupoId) {
                        continue;
                    }
                }

                $atividades = $extra['atividades'] ?? null;
                if (!is_array($atividades) || $atividades === []) {
                    continue;
                }

                $filtradas = [];
                $removeu = false;
                foreach ($atividades as $a) {
                    if (!is_array($a)) {
                        continue;
                    }
                    $aid = isset($a['id']) ? (int) $a['id'] : 0;
                    if ($aid === $atividadeId) {
                        $removeu = true;
                        continue;
                    }
                    $filtradas[] = $a;
                }
                if (!$removeu) {
                    continue;
                }

                if ($filtradas === []) {
                    try {
                        $db->update('notificacoes', [
                            'arquivada_em' => date('Y-m-d H:i:s'),
                            'lida' => 1,
                        ], ['id' => $nid]);
                    } catch (\Throwable $e) {
                    }
                    continue;
                }

                $extra['atividades'] = $filtradas;
                $qtd = count($filtradas);
                $msg = $tipo === 'nova_atividade_grupo'
                    ? ($qtd === 1 ? 'Nova atividade atribuída ao grupo.' : 'Novas atividades atribuídas ao grupo.')
                    : ($qtd === 1 ? 'Nova atividade atribuída.' : 'Novas atividades atribuídas.');

                $firstActId = isset($filtradas[0]['id']) ? (int) $filtradas[0]['id'] : 0;
                $newEntidadeId = 0;
                if ($firstActId > 0) {
                    if ($tipo === 'nova_atividade_grupo') {
                        $gidRow = (int) ($extra['grupo_id'] ?? 0);
                        if ($gidRow > 0) {
                            $newEntidadeId = (int) ($db->fetchOne(
                                'SELECT id FROM atividades_atribuidas WHERE grupo_id = ? AND atividade_id = ? ORDER BY id DESC LIMIT 1',
                                [$gidRow, $firstActId]
                            ) ?? 0);
                        }
                    } else {
                        $newEntidadeId = (int) ($db->fetchOne(
                            'SELECT id FROM atividades_atribuidas WHERE aluno_id = ? AND atividade_id = ? AND (grupo_id IS NULL OR grupo_id = 0) ORDER BY id DESC LIMIT 1',
                            [$destinatarioId, $firstActId]
                        ) ?? 0);
                    }
                }

                $update = [
                    'dados_extra' => json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'mensagem' => $msg,
                ];
                if ($newEntidadeId > 0) {
                    $update['entidade_tipo'] = 'atribuicao';
                    $update['entidade_id'] = $newEntidadeId;
                    $update['link_relacionado'] = '/atribuicoes/' . $newEntidadeId;
                }
                try {
                    $db->update('notificacoes', $update, ['id' => $nid]);
                } catch (\Throwable $e) {
                }
            }
        }
    }

    /**
     * Carrega notificações da lista
     */
    public static function carregarLista(string $jsonPath, bool $destinatarioEhProfessor = false): array
    {
        if (!file_exists($jsonPath)) {
            return ['total' => 0, 'nao_lidas' => 0, 'notificacoes' => []];
        }

        $json = file_get_contents($jsonPath);
        $data = json_decode($json, true);

        if (!$data) {
            return ['total' => 0, 'nao_lidas' => 0, 'notificacoes' => []];
        }

        // Processa cada notificação adicionando informações de estilo
        foreach ($data['notificacoes'] as &$notificacao) {
            $notificacao = self::processarNotificacaoLista($notificacao, $destinatarioEhProfessor);
        }

        return $data;
    }

    /**
     * Carrega detalhes de uma notificação específica
     */
    public static function carregarDetalhes(string $jsonPath, int $id, bool $destinatarioEhProfessor = false): ?array
    {
        if (!file_exists($jsonPath)) {
            return null;
        }

        $json = file_get_contents($jsonPath);
        $data = json_decode($json, true);

        if (!$data || !isset($data[(string)$id])) {
            return null;
        }

        $detalhes = $data[(string)$id];
        return self::processarNotificacaoDetalhes($detalhes, $destinatarioEhProfessor);
    }

    /**
     * Processa uma notificação da lista adicionando estilos e classes
     *
     * @param bool $destinatarioEhProfessor Quando true, conexões (pedido/aceite/desfeito) usam ícone de utilizador; no aluno mantém-se o ícone de recomendação.
     */
    private static function processarNotificacaoLista(array $notificacao, bool $destinatarioEhProfessor = false): array
    {
        $categoria = $notificacao['categoria'] ?? 'sistema';
        $tipo = $notificacao['tipo'] ?? 'atualizacao';

        $config = self::CONFIG_CATEGORIAS[$categoria] ?? self::CONFIG_CATEGORIAS['sistema'];
        $tipoConfig = $config['tipos'][$tipo] ?? [];

        $notificacao['icon_color'] = $tipoConfig['icon_color'] ?? $config['icon_color'];
        $notificacao['icon_class'] = $tipoConfig['icon_class'] ?? $config['icon_class'];
        $notificacao['tag_class'] = $tipoConfig['tag_class'] ?? $config['tag_class'];
        $notificacao['tem_dot'] = !($notificacao['lida'] ?? false);

        $vv = isset($notificacao['visual_variant']) ? trim((string) $notificacao['visual_variant']) : '';
        if ($vv !== '' && isset(self::VARIANT_ICON_COLOR[$vv])) {
            $notificacao['icon_color'] = self::VARIANT_ICON_COLOR[$vv];
            $notificacao['visual_variant'] = $vv;
        } else {
            unset($notificacao['visual_variant']);
        }

        return self::normalizarIconeAtividadeAlunoComoNovaIndividual(
            self::aplicarIconeConexaoPorPerfil($notificacao, $destinatarioEhProfessor),
            $destinatarioEhProfessor
        );
    }

    /**
     * Processa detalhes de uma notificação
     *
     * @param bool $destinatarioEhProfessor Igual a processarNotificacaoLista
     */
    public static function processarNotificacaoDetalhes(array $detalhes, bool $destinatarioEhProfessor = false): array
    {
        $categoria = $detalhes['categoria'] ?? 'sistema';
        $tipo = $detalhes['tipo'] ?? 'atualizacao';

        $config = self::CONFIG_CATEGORIAS[$categoria] ?? self::CONFIG_CATEGORIAS['sistema'];
        $tipoConfig = $config['tipos'][$tipo] ?? [];

        $detalhes['icon_color'] = $tipoConfig['icon_color'] ?? $config['icon_color'];
        $detalhes['icon_class'] = $tipoConfig['icon_class'] ?? $config['icon_class'];
        $detalhes['tag_class'] = $tipoConfig['tag_class'] ?? $config['tag_class'];

        $vvD = isset($detalhes['visual_variant']) ? trim((string) $detalhes['visual_variant']) : '';
        if ($vvD !== '' && isset(self::VARIANT_ICON_COLOR[$vvD])) {
            $detalhes['icon_color'] = self::VARIANT_ICON_COLOR[$vvD];
            $detalhes['visual_variant'] = $vvD;
        } else {
            unset($detalhes['visual_variant']);
        }

        return self::normalizarIconeAtividadeAlunoComoNovaIndividual(
            self::aplicarIconeConexaoPorPerfil($detalhes, $destinatarioEhProfessor),
            $destinatarioEhProfessor
        );
    }

    /**
     * No painel do aluno, todas as notificações da categoria «atividades» usam o mesmo laranja do ícone de resultado (#F97316).
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function normalizarIconeAtividadeAlunoComoNovaIndividual(array $item, bool $destinatarioEhProfessor): array
    {
        if ($destinatarioEhProfessor) {
            return $item;
        }
        if ((string) ($item['categoria'] ?? '') !== 'atividades') {
            return $item;
        }
        $item['icon_color'] = self::CONFIG_CATEGORIAS['atividades']['icon_color'] ?? '#F97316';

        return $item;
    }

    /**
     * No painel do professor, notificações de conexão voltam ao ícone de utilizador; no aluno mantém-se o de recomendação.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function aplicarIconeConexaoPorPerfil(array $item, bool $destinatarioEhProfessor): array
    {
        $cat = (string) ($item['categoria'] ?? '');
        $tipo = (string) ($item['tipo'] ?? '');
        if ($cat !== 'professores' || !in_array($tipo, ['pedido', 'aceite', 'desfeito'], true)) {
            return $item;
        }
        $item['icon_class'] = $destinatarioEhProfessor ? 'icon-aluno' : 'icon-activity';

        return $item;
    }

    /**
     * Obtém o SVG do ícone baseado na categoria e tipo
     *
     * @param bool $vistaProfessor Quando true, conexões na categoria professores usam o SVG de utilizador (consistente com aplicarIconeConexaoPorPerfil).
     */
    public static function obterIconeSvg(string $categoria, string $tipo, bool $vistaProfessor = false): string
    {
        $svgProfUsuarioConn = '<svg width="26" height="25" viewBox="0 0 26 25" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M22.3733 19.424C23.1435 19.1425 23.8085 18.631 24.2783 17.959C24.7482 17.2869 25.0001 16.4867 25 15.6667V5C25 3.93913 24.5786 2.92172 23.8284 2.17157C23.0783 1.42143 22.0609 1 21 1H5C3.93913 1 2.92172 1.42143 2.17157 2.17157C1.42143 2.92172 1 3.93913 1 5V15.6667C1 17.4227 2.13333 18.9147 3.70667 19.4533M7.66667 23.6667C7.66667 22.9594 7.94762 22.2811 8.44772 21.781C8.94781 21.281 9.62609 21 10.3333 21H15.6667C16.3739 21 17.0522 21.281 17.5523 21.781C18.0524 22.2811 18.3333 22.9594 18.3333 23.6667M10.3333 14.3333C10.3333 15.0406 10.6143 15.7189 11.1144 16.219C11.6145 16.719 12.2928 17 13 17C13.7072 17 14.3855 16.719 14.8856 16.219C15.3857 15.7189 15.6667 15.0406 15.6667 14.3333C15.6667 13.6261 15.3857 12.9478 14.8856 12.4477C14.3855 11.9476 13.7072 11.6667 13 11.6667C12.2928 11.6667 11.6145 11.9476 11.1144 12.4477C10.6143 12.9478 10.3333 13.6261 10.3333 14.3333Z" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';

        if ($vistaProfessor && $categoria === 'professores' && in_array($tipo, ['pedido', 'aceite', 'desfeito'], true)) {
            return $svgProfUsuarioConn;
        }

        /** Mesmo ícone que «Recomendação de atividade»: no aluno, conexão partilha este SVG. */
        $svgProfRecomendacaoConn = '<svg width="18" height="20" viewBox="0 0 18 20" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M4.5 4.75C4.5 3.78477 5.30719 3 6.3 3H16.2C17.1928 3 18 3.78477 18 4.75V12.625C18 13.5902 17.1928 14.375 16.2 14.375H9.4725C9.14062 13.6777 8.63156 13.0762 7.99875 12.625H10.8V11.75C10.8 11.266 11.2022 10.875 11.7 10.875H13.5C13.9978 10.875 14.4 11.266 14.4 11.75V12.625H16.2V4.75H6.3V6.09258C5.77125 5.79453 5.15531 5.625 4.5 5.625V4.75ZM4.5 6.5C4.85457 6.5 5.20567 6.5679 5.53325 6.69982C5.86082 6.83173 6.15847 7.02509 6.40919 7.26884C6.65991 7.5126 6.85879 7.80198 6.99447 8.12046C7.13016 8.43894 7.2 8.78028 7.2 9.125C7.2 9.46972 7.13016 9.81106 6.99447 10.1295C6.85879 10.448 6.65991 10.7374 6.40919 10.9812C6.15847 11.2249 5.86082 11.4183 5.53325 11.5502C5.20567 11.6821 4.85457 11.75 4.5 11.75C4.14543 11.75 3.79433 11.6821 3.46675 11.5502C3.13918 11.4183 2.84153 11.2249 2.59081 10.9812C2.34009 10.7374 2.14121 10.448 2.00553 10.1295C1.86984 9.81106 1.8 9.46972 1.8 9.125C1.8 8.78028 1.86984 8.43894 2.00553 8.12046C2.14121 7.80198 2.34009 7.5126 2.59081 7.26884C2.84153 7.02509 3.13918 6.83173 3.46675 6.69982C3.79433 6.5679 4.14543 6.5 4.5 6.5ZM3.74906 12.625H5.24813C7.32094 12.625 9 14.2574 9 16.2699C9 16.6719 8.66531 17 8.24906 17H0.750938C0.334688 17 0 16.6746 0 16.2699C0 14.2574 1.67906 12.625 3.74906 12.625Z" fill="white"/></svg>';

        $icones = [
            'professores' => [
                'recomendacao' => $svgProfRecomendacaoConn,
                'pedido' => $svgProfRecomendacaoConn,
                'aceite' => $svgProfRecomendacaoConn,
                'desfeito' => $svgProfRecomendacaoConn,
            ],
            'atividades' => [
                'nova' => '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M13.5 6.5L17.5 10.5M19 16L17 19H21L19 22M4 20.0001H8L18.5 9.50006C18.7626 9.23741 18.971 8.92561 19.1131 8.58245C19.2553 8.23929 19.3284 7.87149 19.3284 7.50006C19.3284 7.12862 19.2553 6.76083 19.1131 6.41767C18.971 6.07451 18.7626 5.7627 18.5 5.50006C18.2374 5.23741 17.9256 5.02907 17.5824 4.88693C17.2392 4.74479 16.8714 4.67163 16.5 4.67163C16.1286 4.67163 15.7608 4.74479 15.4176 4.88693C15.0744 5.02907 14.7626 5.23741 14.5 5.50006L4 16.0001V20.0001Z" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
                'lembrete' => '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M15 17H19L18 16V11C18 7.68629 15.3137 5 12 5C8.68629 5 6 7.68629 6 11V16L5 17H9M15 17H9M15 17V18C15 19.6569 13.6569 21 12 21C10.3431 21 9 19.6569 9 18V17" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
                'resultado' => '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M12 19C10.6318 18.21 9.07983 17.7942 7.5 17.7942C5.92017 17.7942 4.36817 18.21 3 19V5.99996C4.36817 5.21005 5.92017 4.79419 7.5 4.79419C9.07983 4.79419 10.6318 5.21005 12 5.99996M12 19C13.3682 18.21 14.9202 17.7942 16.5 17.7942C18.0798 17.7942 19.6318 18.21 21 19V5.99996C19.6318 5.21005 18.0798 4.79419 16.5 4.79419C14.9202 4.79419 13.3682 5.21005 12 5.99996M12 19V5.99996" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
                'atividade_respondida' => '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M12 19C10.6318 18.21 9.07983 17.7942 7.5 17.7942C5.92017 17.7942 4.36817 18.21 3 19V5.99996C4.36817 5.21005 5.92017 4.79419 7.5 4.79419C9.07983 4.79419 10.6318 5.21005 12 5.99996M12 19C13.3682 18.21 14.9202 17.7942 16.5 17.7942C18.0798 17.7942 19.6318 18.21 21 19V5.99996C19.6318 5.21005 18.0798 4.79419 16.5 4.79419C14.9202 4.79419 13.3682 5.21005 12 5.99996M12 19V5.99996" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
                'grupo_concluido' => '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M3 21V19C3 17.9391 3.42143 16.9217 4.17157 16.1716C4.92172 15.4214 5.93913 15 7 15H11C12.0609 15 13.0783 15.4214 13.8284 16.1716C14.5786 16.9217 15 17.9391 15 19V21M16 3.13C16.8604 3.35031 17.623 3.85071 18.1676 4.55232C18.7122 5.25392 19.0078 6.11683 19.0078 7.005C19.0078 7.89318 18.7122 8.75608 18.1676 9.45769C17.623 10.1593 16.8604 10.6597 16 10.88M21 21V19C20.9949 18.1172 20.6979 17.2608 20.1553 16.5644C19.6126 15.868 18.8548 15.3707 18 15.15M5 7C5 8.06087 5.42143 9.07828 6.17157 9.82843C6.92172 10.5786 7.93913 11 9 11C10.0609 11 11.0783 10.5786 11.8284 9.82843C12.5786 9.07828 13 8.06087 13 7C13 5.93913 12.5786 4.92172 11.8284 4.17157C11.0783 3.42143 10.0609 3 9 3C7.93913 3 6.92172 3.42143 6.17157 4.17157C5.42143 4.92172 5 5.93913 5 7Z" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
            ],
            'sistema' => [
                'atualizacao' => '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M5 12L10 17L20 7" stroke="white" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/></svg>',
            ],
        ];

        return $icones[$categoria][$tipo] ?? $icones['sistema']['atualizacao'];
    }

    /**
     * Mapeamento de tipo_notificacao (BD/API) para categoria e tipo de exibição
     */
    private const MAPEAMENTO_TIPO = [
        'novo_pedido_vinculo' => ['categoria' => 'professores', 'tipo' => 'pedido', 'titulo' => 'Pedido de conexão', 'tag' => 'Pedido de Conexão', 'tipo_detalhe' => 'Pedido de Conexão'],
        'vinculo_aceito' => ['categoria' => 'professores', 'tipo' => 'aceite', 'titulo' => 'Nova conexão', 'tag' => 'Nova conexão', 'tipo_detalhe' => 'Nova conexão'],
        'vinculo_removido' => ['categoria' => 'professores', 'tipo' => 'desfeito', 'titulo' => 'Conexão desfeita', 'tag' => 'Conexão Desfeita', 'tipo_detalhe' => 'Conexão Desfeita'],
        'vinculo_recusado' => ['categoria' => 'professores', 'tipo' => 'aceite', 'titulo' => 'Conexão recusada', 'tag' => 'Conexão Recusada', 'tipo_detalhe' => 'Conexão Recusada'],
        'convite_professor_aluno' => ['categoria' => 'professores', 'tipo' => 'pedido', 'titulo' => 'Convite de conexão', 'tag' => 'Convite', 'tipo_detalhe' => 'Convite de Conexão'],
        'convite_aluno_professor' => ['categoria' => 'professores', 'tipo' => 'pedido', 'titulo' => 'Convite de conexão', 'tag' => 'Convite', 'tipo_detalhe' => 'Convite de Conexão'],
        'nova_atividade_individual' => ['categoria' => 'atividades', 'tipo' => 'nova', 'titulo' => 'Nova atividade atribuída', 'tag' => 'Nova Atividade', 'tipo_detalhe' => 'Nova Atividade'],
        'nova_atividade_grupo' => ['categoria' => 'atividades', 'tipo' => 'nova', 'titulo' => 'Nova atividade atribuída ao grupo', 'tag' => 'Nova Atividade', 'tipo_detalhe' => 'Nova Atividade'],
        'lembrete_atividade' => ['categoria' => 'atividades', 'tipo' => 'lembrete', 'titulo' => 'Lembrete de atividade', 'tag' => 'Lembrete', 'tipo_detalhe' => 'Lembrete de Atividade'],
        // Jun 2026 — Fase Q3 do plano "Rascunho real end-to-end".
        'atividade_pausada' => ['categoria' => 'atividades', 'tipo' => 'lembrete', 'titulo' => 'Atividade pausada', 'tag' => 'Pausada', 'tipo_detalhe' => 'Atividade Pausada'],
        'atividade_respondida' => ['categoria' => 'atividades', 'tipo' => 'atividade_respondida', 'titulo' => 'Resultado de Atividade', 'tag' => 'Resultado de Atividade', 'tipo_detalhe' => 'Resultado de Atividade'],
        'grupo_atividade_concluida' => ['categoria' => 'atividades', 'tipo' => 'grupo_concluido', 'titulo' => 'Atividades concluídas no grupo', 'tag' => 'Atividades Concluídas no Grupo', 'tipo_detalhe' => 'Atividades Concluídas no Grupo'],
        'recomendacao_atividade' => ['categoria' => 'professores', 'tipo' => 'recomendacao', 'titulo' => 'Recomendação de atividade', 'tag' => 'Recomendação de Atividade', 'tipo_detalhe' => 'Recomendação de Atividade'],
        'resultado_atividade' => ['categoria' => 'atividades', 'tipo' => 'resultado', 'titulo' => 'Resultado da atividade', 'tag' => 'Resultado de Atividade', 'tipo_detalhe' => 'Resultado de Atividade'],
        'novidade_sistema' => ['categoria' => 'sistema', 'tipo' => 'atualizacao', 'titulo' => 'Novidade da aplicação', 'tag' => 'Novidade da Aplicação', 'tipo_detalhe' => 'Novidade da Aplicação'],
        'novas_atividades_ano_letivo' => ['categoria' => 'atividades', 'tipo' => 'nova', 'titulo' => 'Novas atividades disponíveis', 'tag' => 'Nova Atividade', 'tipo_detalhe' => 'Novas atividades disponíveis'],
    ];

    /**
     * Converte uma linha da tabela notificacoes para o formato da lista (categoria, tipo, titulo, descricao, tempo, tag, lida).
     */
    public static function linhaParaLista(array $row, bool $destinatarioEhProfessor = false): array
    {
        $tipoNotif = $row['tipo_notificacao'] ?? '';
        $map = self::MAPEAMENTO_TIPO[$tipoNotif] ?? ['categoria' => 'sistema', 'tipo' => 'atualizacao', 'titulo' => 'Notificação', 'tag' => 'Sistema', 'tipo_detalhe' => 'Notificação'];
        $mensagem = $row['mensagem'] ?? '';
        $criadoEm = $row['criado_em'] ?? 'now';
        $lida = (bool) ($row['lida'] ?? false);
        $id = (int) ($row['id'] ?? 0);

        $titulo = $map['titulo'];
        if ($tipoNotif === 'novas_atividades_ano_letivo' && isset($row['dados_extra']) && $row['dados_extra'] !== '' && $row['dados_extra'] !== null) {
            $extra = is_string($row['dados_extra']) ? json_decode($row['dados_extra'], true) : $row['dados_extra'];
            if (is_array($extra)) {
                $qtdTit = count($extra['atividades'] ?? []);
                $anoIdTit = (int) ($extra['ano_letivo_id'] ?? 0);
                $labelAno = self::anoLetivoLabelCurriculo((string) ($extra['ano_letivo_nome'] ?? ''), $anoIdTit);
                if ($qtdTit === 1) {
                    $titulo = 'Nova atividade do ' . $labelAno . ' disponível';
                } else {
                    $titulo = 'Novas atividades do ' . $labelAno . ' disponíveis';
                }
            }
        }
        if (in_array($tipoNotif, ['nova_atividade_individual', 'nova_atividade_grupo'], true) && isset($row['dados_extra']) && $row['dados_extra'] !== '' && $row['dados_extra'] !== null) {
            $extra = is_string($row['dados_extra']) ? json_decode($row['dados_extra'], true) : $row['dados_extra'];
            if (is_array($extra)) {
                $atividades = $extra['atividades'] ?? [];
                if (!is_array($atividades) && !empty($extra['atividade_titulo'])) {
                    $atividades = [[
                        'id' => (int) ($extra['atividade_id'] ?? 0),
                        'titulo' => (string) ($extra['atividade_titulo'] ?? 'Atividade'),
                        'disciplina' => (string) ($extra['disciplina'] ?? ''),
                        'descricao' => (string) ($extra['descricao'] ?? ''),
                    ]];
                }
                if (is_array($atividades) && $atividades !== []) {
                    $qtd = count($atividades);
                    $grupoNome = trim((string) ($extra['grupo_nome'] ?? ''));
                    $disc = trim((string) (($atividades[0]['disciplina'] ?? '') ?: ($extra['disciplina'] ?? '')));
                    if ($tipoNotif === 'nova_atividade_grupo' && $grupoNome !== '') {
                        if ($qtd === 1) {
                            $titulo = $disc !== ''
                                ? ('Nova atividade de ' . $disc . ' no grupo ' . $grupoNome)
                                : ('Nova atividade no grupo ' . $grupoNome);
                        } else {
                            $titulo = $disc !== ''
                                ? ('Novas atividades de ' . $disc . ' no grupo ' . $grupoNome)
                                : ('Novas atividades no grupo ' . $grupoNome);
                        }
                    } else {
                        if ($qtd === 1) {
                            $titulo = $disc !== ''
                                ? ('Nova atividade de ' . $disc)
                                : 'Nova atividade atribuída';
                        } else {
                            $titulo = $disc !== ''
                                ? ('Novas atividades de ' . $disc)
                                : 'Novas atividades atribuídas';
                        }
                    }
                }
            }
        }

        $notificacao = [
            'id' => $id,
            'categoria' => $map['categoria'],
            'tipo' => $map['tipo'],
            'titulo' => $titulo,
            'descricao' => $mensagem,
            'tempo' => self::formatarTempoRelativo($criadoEm, true),
            'tag' => $map['tag'],
            'lida' => $lida,
        ];

        if ($tipoNotif === 'novidade_sistema' && isset($row['dados_extra']) && $row['dados_extra'] !== '' && $row['dados_extra'] !== null) {
            $extraNov = is_string($row['dados_extra']) ? json_decode($row['dados_extra'], true) : $row['dados_extra'];
            if (is_array($extraNov)) {
                $normNov = self::parseDadosExtraNovidadeSistema($extraNov);
                $tituloLista = trim((string) ($extraNov['titulo_lista'] ?? ''));
                if ($tituloLista === '') {
                    $t = $normNov['funcionalidade']['titulo'] ?? '';
                    $tituloLista = $t !== '' ? 'Nova funcionalidade: ' . $t : $titulo;
                }
                $notificacao['titulo'] = $tituloLista;
                $descLista = trim((string) ($extraNov['descricao_lista'] ?? ''));
                if ($descLista === '') {
                    $descLista = (string) ($normNov['funcionalidade']['descricao'] ?? '');
                    if (strlen($descLista) > 140) {
                        $descLista = substr($descLista, 0, 137) . '...';
                    }
                }
                if ($descLista !== '') {
                    $notificacao['descricao'] = $descLista;
                }
            }
        }

        if ($tipoNotif === 'resultado_atividade') {
            $extra = null;
            if (isset($row['dados_extra']) && $row['dados_extra'] !== '' && $row['dados_extra'] !== null) {
                $extra = is_string($row['dados_extra']) ? json_decode($row['dados_extra'], true) : $row['dados_extra'];
                if (!is_array($extra)) {
                    $extra = null;
                }
            }
            $nome = is_array($extra) ? trim((string) ($extra['atividade_titulo'] ?? '')) : '';
            $pontos = null;
            $totalPts = null;
            $percentagemPts = null;
            if (is_array($extra) && isset($extra['resultado']) && is_array($extra['resultado'])) {
                $r = $extra['resultado'];
                if (isset($r['pontuacao'])) {
                    $pontos = (int) $r['pontuacao'];
                }
                if (isset($r['total'])) {
                    $totalPts = (int) $r['total'];
                }
                if (isset($r['percentagem'])) {
                    $percentagemPts = (int) $r['percentagem'];
                }
            }
            $parsed = self::parseResultadoAtividadeMensagem((string) $mensagem);
            if ($nome === '' && $parsed !== null) {
                $nome = $parsed['nome'];
            }
            if ($pontos === null && $parsed !== null) {
                $pontos = $parsed['pontos'];
            }
            if ($nome !== '') {
                $notificacao['titulo'] = 'Resultado da atividade "' . $nome . '"';
            }
            if ($pontos !== null) {
                $notificacao['descricao'] = self::descricaoListaResultadoAtividade($pontos, $totalPts, $percentagemPts);
            }
        }

        $vvBd = self::visualVariantPorTipoNotificacao($tipoNotif);
        if ($vvBd !== null) {
            $notificacao['visual_variant'] = $vvBd;
        }

        return self::processarNotificacaoLista($notificacao, $destinatarioEhProfessor);
    }

    /**
     * Converte uma linha da tabela notificacoes para o formato de detalhes (para o painel e para todosDetalhes).
     */
    public static function linhaParaDetalhes(array $row, bool $destinatarioEhProfessor = false): array
    {
        $tipoNotif = $row['tipo_notificacao'] ?? '';
        $map = self::MAPEAMENTO_TIPO[$tipoNotif] ?? ['categoria' => 'sistema', 'tipo' => 'atualizacao', 'titulo' => 'Notificação', 'tag' => 'Sistema', 'tipo_detalhe' => 'Notificação'];
        $mensagem = $row['mensagem'] ?? '';
        $mensagemPersonalizada = isset($row['mensagem_personalizada']) && trim((string) $row['mensagem_personalizada']) !== ''
            ? trim((string) $row['mensagem_personalizada'])
            : null;
        $link = $row['link_relacionado'] ?? '';
        if ($link === '/vinculos') {
            $link = '/dash/professores';
        } elseif ($link === '/atribuicoes') {
            $link = '/dash/atividades';
        } elseif ($link === '' && $tipoNotif !== 'novidade_sistema') {
            $link = '/dash/notificacoes';
        }
        $criadoEm = $row['criado_em'] ?? 'now';

        $isPedidoOuAceite = in_array($tipoNotif, ['novo_pedido_vinculo', 'vinculo_aceito'], true);
        $textoPrincipal = $mensagemPersonalizada ?? $mensagem;
        $detalhes = [
            'id' => (int) ($row['id'] ?? 0),
            'categoria' => $map['categoria'],
            'tipo' => $map['tipo'],
            'tipo_detalhe' => $map['tipo_detalhe'],
            'remetente' => $map['categoria'] === 'professores' ? 'Professor' : 'Sistema',
            'tempo' => self::formatarTempoRelativo($criadoEm, false),
            'intro' => $isPedidoOuAceite ? '' : $mensagem,
            // Campo genérico legado (UI antiga). Preferir campos específicos por tipo quando existirem.
            'mensagem' => $textoPrincipal,
        ];
        // Botão: só incluir quando existir destino (URL). Em novidade_sistema o botão é definido via dados_extra (dinâmico).
        if (is_string($link)) {
            $link = trim($link);
        }
        if ($link !== '' && $tipoNotif !== 'novidade_sistema') {
            $detalhes['botao'] = [
                'texto' => $map['categoria'] === 'professores' ? 'Ver professores' : 'Ver Detalhes',
                'link' => $link,
                'icon' => $map['categoria'] === 'professores' ? 'user' : 'list',
            ];
        }

        // Convites (com ações): expor dois botões (Aceitar / Recusar) e evitar o botão genérico.
        if (in_array($tipoNotif, ['convite_professor_aluno', 'convite_aluno_professor'], true)) {
            $extra = null;
            if (isset($row['dados_extra']) && $row['dados_extra'] !== '' && $row['dados_extra'] !== null) {
                $extra = is_string($row['dados_extra']) ? json_decode($row['dados_extra'], true) : $row['dados_extra'];
                if (!is_array($extra)) {
                    $extra = null;
                }
            }
            $token = is_array($extra) ? trim((string) ($extra['token'] ?? '')) : '';
            // IMPORTANT: Nunca apontar o browser diretamente para a API (401 sem Bearer).
            // Usar rotas do dashboard que chamam a API com token de sessão e redirecionam de volta.
            $aceitar = '';
            $recusar = '';
            if ($token !== '') {
                if ($tipoNotif === 'convite_professor_aluno') {
                    $aceitar = '/dash/notificacoes/convites/professor/aceitar?token=' . urlencode($token);
                    $recusar = '/dash/notificacoes/convites/professor/recusar?token=' . urlencode($token);
                } else {
                    $aceitar = '/dash/notificacoes/convites/aluno/aceitar?token=' . urlencode($token);
                    $recusar = '/dash/notificacoes/convites/aluno/recusar?token=' . urlencode($token);
                }
            }

            if ($aceitar !== '' && $recusar !== '') {
                $detalhes['acoes'] = [
                    ['texto' => 'Aceitar', 'link' => $aceitar, 'icon' => 'check', 'variant' => 'primary'],
                    ['texto' => 'Recusar', 'link' => $recusar, 'icon' => 'xmark', 'variant' => 'secondary'],
                ];
                unset($detalhes['botao']);
            }
        }
        // Campos específicos por tipo (para evitar rótulos genéricos como "Informação" com texto sem contexto).
        // Mantemos "mensagem" para compatibilidade; a UI deve preferir estes campos.
        if ($tipoNotif === 'recomendacao_atividade') {
            $detalhes['mensagem_professor'] = $textoPrincipal;
        } elseif ($tipoNotif === 'novidade_sistema') {
            $detalhes['como_comecar'] = $textoPrincipal;
        } elseif ($tipoNotif === 'resultado_atividade') {
            $detalhes['feedback_texto'] = $textoPrincipal;
        } elseif ($tipoNotif === 'atividade_respondida') {
            $detalhes['informacao'] = $textoPrincipal;
        } elseif ($mensagemPersonalizada !== null) {
            // Pedido/aceite e outros: quando houver texto humano, também expor como mensagem do remetente.
            $detalhes['mensagem_professor'] = $mensagemPersonalizada;
        }
        $vvDet = self::visualVariantPorTipoNotificacao($tipoNotif);
        if ($vvDet !== null) {
            $detalhes['visual_variant'] = $vvDet;
        }

        return self::processarNotificacaoDetalhes($detalhes, $destinatarioEhProfessor);
    }

    /**
     * Remove prefixos de tratamento no início (Prof., Professor, Profª, etc.) para evitar duplicação ao prefixar «Prof. ».
     */
    public static function nomeSemTituloProfessor(string $nome): string
    {
        $s = trim($nome);
        for ($i = 0; $i < 12; $i++) {
            $antes = $s;
            // «Professora» antes de «Professor» (evita deixar «a» se só existisse professora — ordem por prefixo mais longo).
            $s = preg_replace('/^professora\.?\s+/iu', '', $s) ?? $s;
            $s = preg_replace('/^professor\.?\s+/iu', '', $s) ?? $s;
            $s = preg_replace('/^profa\.?\s+/iu', '', $s) ?? $s;
            $s = preg_replace('/^prof\.ª\s*/iu', '', $s) ?? $s;
            $s = preg_replace('/^profª\s*/iu', '', $s) ?? $s;
            $s = preg_replace('/^prof\.\s*/iu', '', $s) ?? $s;
            $s = preg_replace('/^prof\s+/iu', '', $s) ?? $s;
            if ($s === $antes) {
                break;
            }
        }

        return trim($s);
    }

    /**
     * Nome do remetente no painel: «Prof. » + nome sem títulos duplicados (apenas se for professor).
     *
     * @param array{nome_completo?: string, tipo_usuario?: string}|null $remetente
     */
    public static function rotuloRemetenteProfessorPainel(?array $remetente): string
    {
        if ($remetente === null) {
            return '';
        }
        $nc = trim((string) ($remetente['nome_completo'] ?? ''));
        if ($nc === '') {
            return '';
        }
        $tipo = strtolower(trim((string) ($remetente['tipo_usuario'] ?? '')));
        if ($tipo === 'professor') {
            $limpo = self::nomeSemTituloProfessor($nc);

            return $limpo !== '' ? ('Prof. ' . $limpo) : '';
        }

        return $nc;
    }

    /**
     * Rótulo de ano letivo para e-mails (ex.: «5º ano»), alinhado ao currículo.
     *
     * Mantém-se como wrapper de {@see anoLetivoLabelCurriculo()} para que
     * tenhamos um único ponto de mudança caso emails passem a precisar de
     * casing diferente do resto do portal (ex.: tom mais formal).
     */
    public static function labelAnoLetivoParaEmail(string $nomeRaw, int $anoLetivoId): string
    {
        return self::anoLetivoLabelCurriculo($nomeRaw, $anoLetivoId);
    }

    /**
     * Formata data para texto relativo.
     * Com `$compacto` (pré-visualização na lista): «3 min atrás», «3h atrás», «2d atrás», «1 sem. atrás».
     * Sem compacto (painel de detalhe): «3 minutos atrás», «3 horas atrás», «2 dias atrás», «1 semana atrás».
     * Usa diferença em segundos para menos de 24 h e o fuso de `date.timezone`.
     *
     * @param bool $compacto true = lista; false = detalhe (sem abreviaturas de unidade)
     */
    public static function formatarTempoRelativo(string $dataStr, bool $compacto = true): string
    {
        $tzId = @date_default_timezone_get();
        $tzId = $tzId !== '' && $tzId !== false ? $tzId : 'UTC';
        $tz = new \DateTimeZone($tzId);
        try {
            $data = new \DateTimeImmutable($dataStr, $tz);
        } catch (\Exception $e) {
            return 'Agora';
        }
        $agora = new \DateTimeImmutable('now', $tz);
        // Se a data estiver no futuro (ex.: relógio / TZ), não mostrar «atrás».
        if ($data > $agora) {
            return 'Agora';
        }
        $segundos = $agora->getTimestamp() - $data->getTimestamp();
        if ($segundos < 60) {
            return 'Agora';
        }
        if ($segundos < 3600) {
            $minutos = (int) floor($segundos / 60);
            if ($compacto) {
                return $minutos === 1 ? '1 min atrás' : $minutos . ' min atrás';
            }

            return $minutos === 1 ? '1 minuto atrás' : $minutos . ' minutos atrás';
        }
        if ($segundos < 86400) {
            $horas = (int) floor($segundos / 3600);
            if ($compacto) {
                return $horas === 1 ? '1h atrás' : $horas . 'h atrás';
            }

            return $horas === 1 ? '1 hora atrás' : $horas . ' horas atrás';
        }
        $diff = $agora->diff($data);
        $dias = (int) $diff->days;
        if ($dias === 1) {
            return 'Ontem';
        }
        if ($dias < 7) {
            if ($compacto) {
                return $dias . 'd atrás';
            }

            return $dias . ' dias atrás';
        }
        if ($dias < 30) {
            $semanas = (int) floor($dias / 7);
            if ($compacto) {
                return $semanas === 1 ? '1 sem. atrás' : $semanas . ' sem. atrás';
            }

            return $semanas === 1 ? '1 semana atrás' : $semanas . ' semanas atrás';
        }

        return $data->format('d/m/Y');
    }

    /**
     * Devolve um label canónico "Nº ano" a partir do nome bruto vindo
     * da BD (ex.: "5a", "5.º ano", "5º Ano"). Quando o nome não for
     * reconhecível, faz fallback pelo id (1–12). Quando nem isso
     * existe, devolve o nome cru ou "ano letivo".
     */
    private static function anoLetivoLabelCurriculo(string $nomeRaw, int $anoLetivoId): string
    {
        $s = trim($nomeRaw);
        if ($s !== '' && preg_match('/^(\d{1,2})/', $s, $m)) {
            $n = (int) $m[1];
            if ($n >= 1 && $n <= 12) {
                return $n . 'º ano';
            }
        }
        if ($anoLetivoId >= 1 && $anoLetivoId <= 12) {
            return $anoLetivoId . 'º ano';
        }

        return $s !== '' ? $s : 'ano letivo';
    }

    private static function sufixoComplementoCurriculo(int $qtdAtividades, string $anoLabel): string
    {
        if ($qtdAtividades === 1) {
            return ' — Esta atividade foi especialmente selecionada para complementar o teu currículo do ' . $anoLabel . '.';
        }

        return ' — Estas atividades foram especialmente selecionadas para complementar o teu currículo do ' . $anoLabel . '.';
    }

    /**
     * Texto completo da notificação (lista/detalhe) para novas atividades por ano letivo.
     */
    public static function mensagemNovasAtividadesAnoLetivo(int $qtd, string $nomeAnoRaw, int $anoLetivoId): string
    {
        $qtd = max(1, $qtd);
        $anoLabel = self::anoLetivoLabelCurriculo($nomeAnoRaw, $anoLetivoId);
        $suf = self::sufixoComplementoCurriculo($qtd, $anoLabel);
        if ($qtd === 1) {
            return 'Nova atividade disponível para o teu ano letivo.' . $suf;
        }

        return $qtd . ' novas atividades foram adicionadas ao teu ano letivo.' . $suf;
    }

    /** Texto da caixa superior (sem o complemento de currículo). */
    public static function introBaseNovasAtividadesAnoLetivo(int $qtd): string
    {
        $qtd = max(1, $qtd);
        if ($qtd === 1) {
            return 'Foi adicionada uma nova atividade ao teu ano letivo.';
        }

        return 'Foram adicionadas ' . $qtd . ' novas atividades ao teu ano letivo.';
    }

    /** Intro quando já não há atividades «disponíveis» neste aviso (só histórico concluído/excluído). */
    public static function introSomenteHistoricoNovasAtividadesAnoLetivo(): string
    {
        return 'Resumo das atividades associadas a este aviso (concluídas ou indisponíveis).';
    }

    /** Complemento de currículo quando não há novas pendentes no aviso. */
    public static function textoComplementoCurriculoSemNovasPendentes(string $nomeAnoRaw, int $anoLetivoId): string
    {
        $anoLabel = self::anoLetivoLabelCurriculo($nomeAnoRaw, $anoLetivoId);

        return 'Referem-se ao teu percurso no currículo do ' . $anoLabel . '.';
    }

    /** Mensagem da lista/detalhe quando só resta histórico neste aviso. */
    public static function mensagemSomenteHistoricoNovasAtividadesAnoLetivo(string $nomeAnoRaw, int $anoLetivoId): string
    {
        $anoLabel = self::anoLetivoLabelCurriculo($nomeAnoRaw, $anoLetivoId);

        return 'Atividades do ' . $anoLabel . ' — estado atual (sem novas por tratar neste aviso).';
    }

    /**
     * Remove a atividade concluída do JSON de todas as notificações «novas_atividades_ano_letivo» do aluno,
     * atualiza a mensagem ou apaga a linha se o payload ficar vazio.
     */
    public static function removerAtividadeConcluidaPayloadNovasAtividadesAnoLetivo(Connection $db, int $alunoId, int $atividadeId): void
    {
        if ($alunoId <= 0 || $atividadeId <= 0) {
            return;
        }

        $rows = $db->fetchAllAssociative(
            'SELECT id, dados_extra FROM notificacoes
             WHERE tipo_notificacao = ? AND destinatario_id = ? AND dados_extra IS NOT NULL AND dados_extra != \'\'',
            ['novas_atividades_ano_letivo', $alunoId]
        );

        foreach ($rows as $row) {
            $raw = $row['dados_extra'] ?? '';
            if ($raw === '' || $raw === null) {
                continue;
            }
            $extra = is_string($raw) ? json_decode($raw, true) : $raw;
            if (!is_array($extra) || empty($extra['atividades']) || !is_array($extra['atividades'])) {
                continue;
            }

            $filtradas = [];
            $removeu = false;
            foreach ($extra['atividades'] as $a) {
                $aid = isset($a['id']) ? (int) $a['id'] : 0;
                if ($aid === $atividadeId) {
                    $removeu = true;
                    continue;
                }
                $filtradas[] = $a;
            }

            if (!$removeu) {
                continue;
            }

            $nid = (int) ($row['id'] ?? 0);
            if ($nid <= 0) {
                continue;
            }

            if ($filtradas === []) {
                $db->delete('notificacoes', ['id' => $nid]);

                continue;
            }

            $extra['atividades'] = $filtradas;
            $count = count($filtradas);
            $anoNome = (string) ($extra['ano_letivo_nome'] ?? '');
            $anoId = (int) ($extra['ano_letivo_id'] ?? 0);
            $mensagem = self::mensagemNovasAtividadesAnoLetivo($count, $anoNome, $anoId);

            $db->update(
                'notificacoes',
                [
                    'dados_extra' => json_encode($extra, JSON_UNESCAPED_UNICODE),
                    'mensagem' => $mensagem,
                ],
                ['id' => $nid]
            );
        }
    }

    /**
     * Persiste só atividades com estado «ativa» no JSON desta notificação.
     * Concluídas e excluídas saem do pacote «novas atividades» (evita conteúdo incoerente).
     * Apaga a linha se não restar nenhuma atividade disponível.
     *
     * @param array $atividadesEnriquecidas saída do enriquecimento (chave «status»)
     * @param array $extra dados_extra decodificado
     *
     * @return bool true se a notificação foi removida
     */
    public static function persistirPayloadNovasApenasAtividadesAtivas(
        Connection $db,
        int $notificacaoId,
        int $alunoId,
        array $atividadesEnriquecidas,
        array $extra
    ): bool {
        if ($notificacaoId <= 0 || $alunoId <= 0) {
            return false;
        }

        $originalList = $extra['atividades'] ?? null;
        if (!is_array($originalList) || $originalList === []) {
            return false;
        }

        $idsManter = [];
        foreach ($atividadesEnriquecidas as $a) {
            if (!is_array($a)) {
                continue;
            }
            if (($a['status'] ?? '') !== 'ativa') {
                continue;
            }
            $i = isset($a['id']) ? (int) $a['id'] : 0;
            if ($i > 0) {
                $idsManter[$i] = true;
            }
        }

        $origIds = [];
        foreach ($originalList as $item) {
            if (!is_array($item)) {
                continue;
            }
            $i = isset($item['id']) ? (int) $item['id'] : 0;
            if ($i > 0) {
                $origIds[] = $i;
            }
        }
        sort($origIds);
        $manterIds = array_keys($idsManter);
        sort($manterIds);
        if ($origIds === $manterIds) {
            return false;
        }

        $novaLista = [];
        foreach ($originalList as $item) {
            if (!is_array($item)) {
                continue;
            }
            $i = isset($item['id']) ? (int) $item['id'] : 0;
            if ($i > 0 && isset($idsManter[$i])) {
                $novaLista[] = $item;
            }
        }

        if ($novaLista === []) {
            $db->delete('notificacoes', ['id' => $notificacaoId, 'destinatario_id' => $alunoId]);

            return true;
        }

        $extra['atividades'] = $novaLista;
        $count = count($novaLista);
        $anoNome = (string) ($extra['ano_letivo_nome'] ?? '');
        $anoId = (int) ($extra['ano_letivo_id'] ?? 0);
        $mensagem = self::mensagemNovasAtividadesAnoLetivo($count, $anoNome, $anoId);

        $db->update(
            'notificacoes',
            [
                'dados_extra' => json_encode($extra, JSON_UNESCAPED_UNICODE),
                'mensagem' => $mensagem,
            ],
            ['id' => $notificacaoId, 'destinatario_id' => $alunoId]
        );

        return false;
    }

    /**
     * Verdadeiro se o aluno já concluiu (progresso ou resposta) alguma atividade presente no payload.
     */
    private static function payloadContemAtividadeConcluidaParaAluno(Connection $db, int $alunoId, array $atividadesPayload): bool
    {
        if ($alunoId <= 0 || $atividadesPayload === []) {
            return false;
        }

        $ids = [];
        foreach ($atividadesPayload as $ap) {
            if (!is_array($ap)) {
                continue;
            }
            $id = isset($ap['id']) ? (int) $ap['id'] : 0;
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return false;
        }

        $idsSql = implode(',', array_map('intval', $ids));

        $c = (int) $db->fetchOne(
            "SELECT COUNT(*) FROM usuarios_atividades_progresso
             WHERE usuario_id = ? AND atividade_id IN ($idsSql) AND status IN ('concluido', 'aprovado')",
            [$alunoId]
        );
        if ($c > 0) {
            return true;
        }

        $c2 = (int) $db->fetchOne(
            "SELECT COUNT(*) FROM usuarios_atividades_respostas WHERE usuario_id = ? AND atividade_id IN ($idsSql)",
            [$alunoId]
        );

        return $c2 > 0;
    }

    /** Só o parágrafo para a caixa cinza «Informação» no detalhe. */
    public static function textoComplementoCurriculoSomente(int $qtd, string $nomeAnoRaw, int $anoLetivoId): string
    {
        $qtd = max(1, $qtd);
        $anoLabel = self::anoLetivoLabelCurriculo($nomeAnoRaw, $anoLetivoId);
        if ($qtd === 1) {
            return 'Esta atividade foi especialmente selecionada para complementar o teu currículo do ' . $anoLabel . '.';
        }

        return 'Estas atividades foram especialmente selecionadas para complementar o teu currículo do ' . $anoLabel . '.';
    }

    /**
     * Notifica alunos de um ano letivo sobre uma nova atividade (agrupamento: máx 3 por notificação, só notificações recentes).
     * Só aplicável ao tipo novas_atividades_ano_letivo. Atividade deve existir e não estar concluída pelo aluno.
     */
    public static function notificarNovaAtividadeAnoLetivo(Connection $db, int $atividadeId, int $anoLetivoId, ?array &$eventosEnvio = null): void
    {
        $eventos = [];
        try {
            $atividade = $db->fetchAssociative(
                'SELECT a.id, a.titulo, a.descricao, d.nome AS disciplina
                 FROM atividades a
                 LEFT JOIN disciplinas d ON a.disciplina_id = d.id
                 WHERE a.id = ?',
                [$atividadeId]
            );
            if (!$atividade || empty($atividade['titulo'])) {
                return;
            }

            $ano = $db->fetchAssociative('SELECT id, nome FROM anos_letivos WHERE id = ?', [$anoLetivoId]);
            if (!$ano) {
                return;
            }

            // Preferir usuarios.ano_letivo_id; senão texto legado ou prefixo numérico (ex.: "5a" → 5.º ano id 5).
            $alunos = $db->fetchAllAssociative(
                'SELECT u.id FROM usuarios u
                 WHERE u.tipo_usuario = ? AND (u.ativo = 1 OR u.ativo IS NULL)
                 AND (
                    (u.ano_letivo_id IS NOT NULL AND u.ano_letivo_id > 0 AND u.ano_letivo_id = ?)
                    OR (
                        (u.ano_letivo_id IS NULL OR u.ano_letivo_id = 0)
                        AND (
                            u.ano_letivo = (SELECT nome FROM anos_letivos WHERE id = ?)
                            OR u.ano_letivo = ?
                            OR (
                                SUBSTRING(TRIM(u.ano_letivo), 1, 1) REGEXP \'^[0-9]\'
                                AND CAST(
                                    IF(
                                        SUBSTRING(TRIM(u.ano_letivo), 1, 2) REGEXP \'^[0-9]{2}\',
                                        SUBSTRING(TRIM(u.ano_letivo), 1, 2),
                                        SUBSTRING(TRIM(u.ano_letivo), 1, 1)
                                    ) AS UNSIGNED
                                ) = ?
                            )
                        )
                    )
                 )',
                ['aluno', $anoLetivoId, $anoLetivoId, (string) $anoLetivoId, $anoLetivoId]
            );

            $novaAtividade = [
                'id' => (int) $atividade['id'],
                'titulo' => trim((string) $atividade['titulo']),
                'disciplina' => trim((string) ($atividade['disciplina'] ?? '—')),
                'descricao' => trim((string) ($atividade['descricao'] ?? '')),
            ];

            foreach ($alunos as $aluno) {
                $alunoId = (int) $aluno['id'];

                $concluida = $db->fetchOne(
                    'SELECT 1 FROM usuarios_atividades_progresso
                     WHERE usuario_id = ? AND atividade_id = ? AND status IN (?, ?)
                     LIMIT 1',
                    [$alunoId, $atividadeId, 'concluido', 'aprovado']
                );
                if ($concluida) {
                    continue;
                }
                $resposta = $db->fetchOne(
                    'SELECT 1 FROM usuarios_atividades_respostas WHERE usuario_id = ? AND atividade_id = ? LIMIT 1',
                    [$alunoId, $atividadeId]
                );
                if ($resposta) {
                    continue;
                }

                // Jun 2026: prefs de notificação (plataforma + email) são do tutor para alunos-criança.
                $platAno = PreferenciasUsuarioHelper::podeNotificarPlataformaParaDestino($db, (int) $alunoId, 'novas_atividades_ano_letivo');
                $mailAno = PreferenciasUsuarioHelper::podeNotificarEmailParaDestino($db, (int) $alunoId, 'novas_atividades_ano_letivo');
                if (!$platAno && !$mailAno) {
                    continue;
                }
                if (!$platAno && $mailAno) {
                    $payloadSint = [
                        'ano_letivo_id' => $anoLetivoId,
                        'ano_letivo_nome' => $ano['nome'],
                        'atividades' => [$novaAtividade],
                    ];
                    $eventos[] = [
                        'evento' => 'email_sintetico',
                        'destinatario_id' => $alunoId,
                        'row' => [
                            'tipo_notificacao' => 'novas_atividades_ano_letivo',
                            'mensagem' => self::mensagemNovasAtividadesAnoLetivo(1, (string) $ano['nome'], (int) $anoLetivoId),
                            'link_relacionado' => '/atribuicoes',
                            'dados_extra' => json_encode($payloadSint, JSON_UNESCAPED_UNICODE),
                        ],
                    ];
                    continue;
                }

                // INTERVAL com placeholder falha em vários drivers PDO/MySQL; horas vêm de constante (seguro).
                $janelaHoras = max(1, min(8760, (int) self::JANELA_RECENTE_HORAS));
                $anoLetivoIdInt = (int) $anoLetivoId;
                $recente = $db->fetchAssociative(
                    'SELECT id, dados_extra, mensagem FROM notificacoes
                     WHERE tipo_notificacao = ? AND destinatario_id = ?
                     AND criado_em >= DATE_SUB(NOW(), INTERVAL ' . $janelaHoras . ' HOUR)
                     AND dados_extra IS NOT NULL
                     AND CAST(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(dados_extra, \'$.ano_letivo_id\')), \'0\') AS UNSIGNED) = ?
                     ORDER BY criado_em DESC LIMIT 1',
                    ['novas_atividades_ano_letivo', $alunoId, $anoLetivoIdInt]
                );

                if ($recente && !empty($recente['dados_extra'])) {
                    $extra = is_string($recente['dados_extra']) ? json_decode($recente['dados_extra'], true) : $recente['dados_extra'];
                    $atividades = $extra['atividades'] ?? [];
                    $podeAgrupar = true;

                    // Regra: não misturar atividades novas com notificações que já tenham atividades excluídas.
                    if (!is_array($atividades)) {
                        $podeAgrupar = false;
                    } elseif (!empty($atividades)) {
                        $idsPayload = [];
                        foreach ($atividades as $atividadePayload) {
                            $idPayload = isset($atividadePayload['id']) ? (int) $atividadePayload['id'] : 0;
                            if ($idPayload > 0) {
                                $idsPayload[] = $idPayload;
                            }
                        }

                        if (count($idsPayload) !== count($atividades)) {
                            $podeAgrupar = false;
                        } elseif (!empty($idsPayload)) {
                            $idsPayload = array_values(array_unique($idsPayload));
                            $idsSql = implode(',', array_map('intval', $idsPayload));
                            $totalExistentes = (int) $db->fetchOne(
                                'SELECT COUNT(*) FROM atividades WHERE id IN (' . $idsSql . ')'
                            );
                            if ($totalExistentes !== count($idsPayload)) {
                                $podeAgrupar = false;
                            }
                        }
                    }

                    // Não juntar novas atividades a um aviso que já contenha alguma concluída por este aluno.
                    if ($podeAgrupar && !empty($atividades) && self::payloadContemAtividadeConcluidaParaAluno($db, $alunoId, $atividades)) {
                        $podeAgrupar = false;
                    }

                    if ($podeAgrupar && count($atividades) < self::LIMITE_ATIVIDADES_POR_NOTIFICACAO) {
                        $atividades[] = $novaAtividade;
                        $extra['atividades'] = $atividades;
                        $count = count($atividades);
                        $mensagem = self::mensagemNovasAtividadesAnoLetivo($count, (string) $ano['nome'], (int) $anoLetivoId);
                        $db->update('notificacoes', [
                            'dados_extra' => json_encode($extra),
                            'mensagem' => $mensagem,
                            'criado_em' => date('Y-m-d H:i:s'),
                            'lida' => 0,
                        ], ['id' => $recente['id']]);
                        $eventos[] = [
                            'notificacao_id' => (int) $recente['id'],
                            'destinatario_id' => $alunoId,
                            'evento' => 'atualizada',
                        ];
                        continue;
                    }
                }

                $payload = [
                    'ano_letivo_id' => $anoLetivoId,
                    'ano_letivo_nome' => $ano['nome'],
                    'atividades' => [$novaAtividade],
                ];
                $okIns = self::inserirNotificacaoValidada($db, [
                    'destinatario_id' => $alunoId,
                    'tipo_notificacao' => 'novas_atividades_ano_letivo',
                    'mensagem' => self::mensagemNovasAtividadesAnoLetivo(1, (string) $ano['nome'], (int) $anoLetivoId),
                    'link_relacionado' => '/atribuicoes',
                    'dados_extra' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                    'lida' => 0,
                ]);
                if ($okIns) {
                    $eventos[] = [
                        'notificacao_id' => (int) $db->lastInsertId(),
                        'destinatario_id' => $alunoId,
                        'evento' => 'criada',
                    ];
                }
            }
        } catch (\Throwable $e) {
            error_log(
                '[NotificacaoHelper::notificarNovaAtividadeAnoLetivo] '
                . $e->getMessage()
                . ' @ ' . $e->getFile() . ':' . $e->getLine()
            );
        }
        if ($eventosEnvio !== null) {
            $eventosEnvio = $eventos;
        }
    }

    /**
     * Texto legível para o painel de notificações (alinhado ao cálculo por data no NotificacoesController).
     */
    public static function formatarTempoGastoSegundos(int $segundos): string
    {
        if ($segundos <= 0) {
            return '—';
        }
        if ($segundos < 60) {
            return $segundos === 1 ? '1 segundo' : $segundos . ' segundos';
        }
        $minutos = (int) floor($segundos / 60);
        if ($minutos < 60) {
            return $minutos === 1 ? '1 minuto' : $minutos . ' minutos';
        }
        $horas = (int) floor($minutos / 60);
        // Evita strings enormes («99999 horas»); a partir de ~42 dias usa dias.
        if ($horas > 999) {
            $dias = (int) floor($segundos / 86400);
            if ($dias > 9999) {
                return 'Mais de 9999 dias';
            }

            return $dias === 1 ? '1 dia' : $dias . ' dias';
        }

        return $horas === 1 ? '1 hora' : $horas . ' horas';
    }

    /**
     * Limite da atividade em minutos (CRM), para exibir ao lado do tempo gasto.
     */
    public static function formatarMinutosLimiteAtividade(int $minutos): string
    {
        if ($minutos <= 0) {
            return '';
        }
        if ($minutos === 1) {
            return '1 minuto';
        }
        if ($minutos > 99999) {
            return 'Limite muito longo';
        }

        return $minutos . ' minutos';
    }

    /**
     * Tempo gasto e limite lado a lado (ex.: «7 minutos / 20 minutos»).
     */
    public static function formatarTempoGastoVersusLimite(int $gastoSegundos, int $limiteMinutos): string
    {
        if ($limiteMinutos <= 0) {
            return self::formatarTempoGastoSegundos($gastoSegundos);
        }
        $parteGasto = self::formatarTempoGastoSegundos($gastoSegundos);
        $parteLimite = self::formatarMinutosLimiteAtividade($limiteMinutos);

        return $parteGasto . ' / ' . $parteLimite;
    }

    /**
     * URL do dashboard para detalhes da atividade: /dash/atividades/detalhes/{disciplinaId}/{atividadeId}.
     * entidade_tipo atividade → entidade_id = atividades.id; atribuicao → entidade_id = atividades_atribuidas.id.
     */
    public static function linkDashDetalhesAtividadeResultado(Connection $db, ?string $entidadeTipo, ?int $entidadeId): ?string
    {
        $entidadeTipo = $entidadeTipo ?? '';
        $entidadeId = $entidadeId ?? 0;
        if ($entidadeId <= 0) {
            return null;
        }
        try {
            if ($entidadeTipo === 'atividade') {
                $r = $db->fetchAssociative(
                    'SELECT a.id AS atividade_id, a.disciplina_id FROM atividades a WHERE a.id = ?',
                    [$entidadeId]
                );
            } elseif ($entidadeTipo === 'atribuicao') {
                $r = $db->fetchAssociative(
                    'SELECT a.id AS atividade_id, a.disciplina_id
                     FROM atividades_atribuidas aa
                     INNER JOIN atividades a ON a.id = aa.atividade_id
                     WHERE aa.id = ?',
                    [$entidadeId]
                );
            } else {
                return null;
            }
            if ($r === false) {
                return null;
            }
            $discId = (int) ($r['disciplina_id'] ?? 0);
            $atvId = (int) ($r['atividade_id'] ?? 0);
            if ($discId <= 0 || $atvId <= 0) {
                return null;
            }

            return '/dash/atividades/detalhes/' . $discId . '/' . $atvId;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Extrai nome da atividade e pontos da mensagem padrão «Resultado da atividade «X»: N pontos».
     *
     * @return array{nome: string, pontos: int}|null
     */
    public static function parseResultadoAtividadeMensagem(string $mensagem): ?array
    {
        if (preg_match('/Resultado da atividade «(.+?)»:\s*(\d+)\s*pontos/u', $mensagem, $m)) {
            return ['nome' => trim($m[1]), 'pontos' => (int) $m[2]];
        }

        return null;
    }

    /**
     * Converte nota persistida para escala 0–100 (registos legados com valor ≤10 eram escala 0–10).
     */
    public static function normalizarNotaArmazenadaParaEscala100(mixed $nota): float
    {
        if ($nota === null || $nota === '') {
            return 0.0;
        }
        if (!is_numeric($nota)) {
            return 0.0;
        }
        $n = (float) $nota;
        if ($n <= 0) {
            return 0.0;
        }
        if ($n <= 10.0) {
            return min(100.0, round($n * 10, 1));
        }

        return min(100.0, round($n, 1));
    }

    /**
     * Percentagem 0–100 para classificar o tom da notificação (usa % de acertos em dados_extra, ou pontos/total, ou escala 0–100).
     */
    public static function percentagemResultadoAtividade(int $pontos, ?int $total, ?int $percentagem): int
    {
        if ($percentagem !== null && $percentagem >= 0) {
            return min(100, max(0, $percentagem));
        }
        if ($total !== null && $total > 0) {
            return (int) round(min(max(0, $pontos), $total) / $total * 100);
        }

        return min(100, max(0, $pontos));
    }

    /** Texto da lista (pré-visualização) conforme a percentagem. */
    public static function descricaoListaResultadoAtividade(int $pontos, ?int $total, ?int $percentagem): string
    {
        $pct = self::percentagemResultadoAtividade($pontos, $total, $percentagem);
        if ($pct < self::RESULTADO_PCT_BOM) {
            return sprintf(
                'Obtiveste %d pontos na atividade. Cada tentativa ajuda-te a aprender — continua a praticar.',
                $pontos
            );
        }
        if ($pct < self::RESULTADO_PCT_PARABENS) {
            return sprintf('Muito bem! Obtiveste %d pontos na atividade.', $pontos);
        }

        return sprintf('Parabéns! Obtiveste %d pontos na atividade.', $pontos);
    }

    /** Título do bloco de mensagem no detalhe (substitui «Parabéns!» fixo). */
    public static function tituloBlocoFeedbackResultado(int $percentagem): string
    {
        if ($percentagem < self::RESULTADO_PCT_BOM) {
            return 'O teu resultado';
        }
        if ($percentagem < self::RESULTADO_PCT_PARABENS) {
            return 'Muito bem!';
        }

        return 'Parabéns!';
    }

    /** Intro do detalhe (caixa superior) conforme a percentagem. */
    public static function introResultadoAtividade(string $nomeAtividade, int $percentagem): string
    {
        $nomeAtividade = trim($nomeAtividade);
        $nomeEsc = str_replace('"', "'", $nomeAtividade);
        if ($percentagem < self::RESULTADO_PCT_BOM) {
            return $nomeAtividade !== ''
                ? sprintf('Concluíste a atividade "%s".', $nomeEsc)
                : 'Concluíste a atividade.';
        }
        if ($percentagem < self::RESULTADO_PCT_PARABENS) {
            return $nomeAtividade !== ''
                ? sprintf('Muito bem! Concluíste a atividade "%s".', $nomeEsc)
                : 'Muito bem! Concluíste a atividade.';
        }

        return $nomeAtividade !== ''
            ? sprintf('Parabéns! Concluíste com sucesso a atividade "%s".', $nomeEsc)
            : 'Parabéns! Concluíste com sucesso a atividade.';
    }

    public static function feedbackParaResultadoAtividade(int $percentagem, string $nomeAtividade): string
    {
        $nomeAtividade = trim($nomeAtividade);
        if ($percentagem >= self::RESULTADO_PCT_PARABENS) {
            return $nomeAtividade !== ''
                ? sprintf('Excelente trabalho! Demonstraste um bom domínio sobre "%s". Continua assim!', $nomeAtividade)
                : 'Excelente trabalho! Continua assim!';
        }
        if ($percentagem >= self::RESULTADO_PCT_BOM) {
            return $nomeAtividade !== ''
                ? sprintf('Bom trabalho! Podes voltar a "%s" quando quiseres consolidar o que aprendeste.', $nomeAtividade)
                : 'Bom trabalho! Continua a praticar para melhorar ainda mais.';
        }

        return $nomeAtividade !== ''
            ? sprintf('Continua a praticar "%s" — o essencial é percorreres o conteúdo com calma.', $nomeAtividade)
            : 'Continua a praticar — o essencial é percorreres o conteúdo com calma.';
    }

    /**
     * Normaliza dados_extra de novidade_sistema (formato igual ao de json/notificacoes-detalhes.json — id 3).
     * Aceita chaves no topo ou aninhadas em "funcionalidade".
     * O botão só é devolvido se existir URL: botao.link, link_destino ou link_relacionado (no JSON).
     *
     * @return array{funcionalidade: array{titulo: string, descricao: string, beneficios: array<int, string>}, intro: string, botao: array<string, string>|null, remetente: string}
     */
    public static function parseDadosExtraNovidadeSistema(array $extra): array
    {
        $titulo = '';
        $descricao = '';
        $beneficios = [];
        if (isset($extra['funcionalidade']) && is_array($extra['funcionalidade'])) {
            $f = $extra['funcionalidade'];
            $titulo = trim((string) ($f['titulo'] ?? ''));
            $descricao = trim((string) ($f['descricao'] ?? ''));
            $beneficios = is_array($f['beneficios'] ?? null) ? $f['beneficios'] : [];
        }
        if ($titulo === '') {
            $titulo = trim((string) ($extra['titulo'] ?? ''));
        }
        if ($descricao === '') {
            $descricao = trim((string) ($extra['descricao'] ?? ''));
        }
        if ($beneficios === []) {
            $beneficios = is_array($extra['beneficios'] ?? null) ? $extra['beneficios'] : [];
        }
        $funcionalidade = [
            'titulo' => $titulo,
            'descricao' => $descricao,
            'beneficios' => array_values(array_filter(array_map(static fn ($b) => trim((string) $b), $beneficios))),
        ];
        $intro = trim((string) ($extra['intro'] ?? ''));
        if ($intro === '') {
            $intro = 'Temos o prazer de anunciar uma nova funcionalidade que vai melhorar a tua experiência de aprendizagem!';
        }
        $linkBotao = '';
        if (isset($extra['botao']['link'])) {
            $linkBotao = trim((string) $extra['botao']['link']);
        }
        if ($linkBotao === '') {
            $linkBotao = trim((string) ($extra['link_destino'] ?? ''));
        }
        if ($linkBotao === '') {
            $linkBotao = trim((string) ($extra['link_relacionado'] ?? ''));
        }
        $botao = null;
        if ($linkBotao !== '') {
            $texto = isset($extra['botao']['texto']) ? trim((string) $extra['botao']['texto']) : '';
            if ($texto === '') {
                $texto = 'Explorar Funcionalidade';
            }
            $icon = isset($extra['botao']['icon']) ? trim((string) $extra['botao']['icon']) : '';
            if ($icon === '') {
                $icon = 'rocket';
            }
            $botao = [
                'link' => $linkBotao,
                'texto' => $texto,
                'icon' => $icon,
            ];
        }
        $remetente = trim((string) ($extra['remetente'] ?? ''));
        if ($remetente === '') {
            $remetente = 'Equipa Mini Passageiros';
        }

        return [
            'funcionalidade' => $funcionalidade,
            'intro' => $intro,
            'botao' => $botao,
            'remetente' => $remetente,
        ];
    }

    /**
     * Cria notificações tipo novidade_sistema para vários utilizadores (gatilho administrativo / API).
     * Payload alinhado a json/notificacoes-detalhes.json (funcionalidade + mensagem «Como começar»).
     *
     * Campos obrigatórios: titulo, descricao, mensagem (parágrafo «Como começar»).
     * Opcionais: intro, beneficios[], titulo_lista, descricao_lista, remetente, link_destino ou link_relacionado ou botao.link (se nenhum, sem botão),
     * botao{texto,link,icon}, publico: alunos|professores|todos, destinatario_ids[] (se definido, ignora publico).
     *
     * @return int Número de notificações inseridas
     */
    public static function broadcastNovidadeSistema(Connection $db, array $payload, ?array &$eventosEnvio = null): int
    {
        $titulo = trim((string) ($payload['titulo'] ?? ''));
        $descricao = trim((string) ($payload['descricao'] ?? ''));
        if ($titulo === '' || $descricao === '') {
            throw new \InvalidArgumentException('Campos "titulo" e "descricao" são obrigatórios.');
        }
        $mensagem = trim((string) ($payload['mensagem'] ?? ''));
        if ($mensagem === '') {
            throw new \InvalidArgumentException('Campo "mensagem" (texto «Como começar») é obrigatório.');
        }
        $beneficios = $payload['beneficios'] ?? [];
        if (!is_array($beneficios)) {
            $beneficios = [];
        }
        $dadosExtra = [
            'intro' => trim((string) ($payload['intro'] ?? '')),
            'titulo' => $titulo,
            'descricao' => $descricao,
            'beneficios' => array_values(array_filter(array_map(static fn ($b) => trim((string) $b), $beneficios))),
            'titulo_lista' => trim((string) ($payload['titulo_lista'] ?? '')),
            'descricao_lista' => trim((string) ($payload['descricao_lista'] ?? '')),
            'remetente' => trim((string) ($payload['remetente'] ?? '')),
        ];
        $linkDestino = trim((string) ($payload['link_destino'] ?? ''));
        if ($linkDestino === '') {
            $linkDestino = trim((string) ($payload['link_relacionado'] ?? ''));
        }
        if ($linkDestino === '' && isset($payload['botao']['link'])) {
            $linkDestino = trim((string) $payload['botao']['link']);
        }
        if ($linkDestino !== '') {
            $dadosExtra['link_destino'] = $linkDestino;
            $txtBtn = isset($payload['botao']['texto']) ? trim((string) $payload['botao']['texto']) : '';
            $iconBtn = isset($payload['botao']['icon']) ? trim((string) $payload['botao']['icon']) : '';
            $dadosExtra['botao'] = [
                'texto' => $txtBtn !== '' ? $txtBtn : 'Explorar Funcionalidade',
                'link' => $linkDestino,
                'icon' => $iconBtn !== '' ? $iconBtn : 'rocket',
            ];
        }
        $linkRel = $linkDestino !== '' ? $linkDestino : null;
        $jsonExtra = json_encode($dadosExtra, JSON_UNESCAPED_UNICODE);
        if ($jsonExtra === false) {
            throw new \RuntimeException('Falha ao serializar dados_extra.');
        }

        $ids = [];
        if (!empty($payload['destinatario_ids']) && is_array($payload['destinatario_ids'])) {
            foreach ($payload['destinatario_ids'] as $id) {
                $id = (int) $id;
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
            $ids = array_values(array_unique($ids));
        } else {
            $publico = $payload['publico'] ?? 'alunos';
            $publico = is_string($publico) ? $publico : 'alunos';
            if ($publico === 'todos') {
                $ids = $db->fetchFirstColumn('SELECT id FROM usuarios');
            } elseif ($publico === 'professores') {
                $ids = $db->fetchFirstColumn("SELECT id FROM usuarios WHERE tipo_usuario = 'professor'");
            } else {
                $ids = $db->fetchFirstColumn("SELECT id FROM usuarios WHERE tipo_usuario = 'aluno'");
            }
        }
        if ($ids === []) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $prefRows = $db->fetchAllAssociative(
            'SELECT id, tutor_id, COALESCE(preferencias_json, "") AS pj
             FROM usuarios WHERE id IN (' . $placeholders . ')',
            $ids
        );
        $prefsMap = [];
        $tutorPorUid = [];
        foreach ($prefRows as $pr) {
            $uidPr = (int) $pr['id'];
            $prefsMap[$uidPr] = (string) $pr['pj'];
            $tutorPorUid[$uidPr] = isset($pr['tutor_id']) ? (int) $pr['tutor_id'] : 0;
        }

        $inseridos = 0;
        $eventos = [];

        // Fase 2 — S1.T5: dedup de e-mail por tutor.
        //
        // Um broadcast de `novidade_sistema` que atinja N alunos-criança do
        // mesmo tutor não deve gerar N e-mails idênticos para a caixa do
        // tutor. A notificação in-app continua por aluno (cada filho vê
        // a sua), mas a parte de e-mail é deduplicada: enviamos 1 e-mail
        // por endereço-tutor distinto. O `destinatario_id` do evento
        // `email_sintetico` aponta para o **tutor directamente** — assim
        // o EmailEnderecoResolver não redirecciona (campo `tutor_id` do
        // tutor é NULL) e o template não monta o badge "Sobre <filho>"
        // (faz sentido — uma novidade global do sistema não é específica
        // de nenhum filho).
        $tutoresEmailJaProgramados = [];

        foreach ($ids as $uid) {
            $uid = (int) $uid;
            $pj = $prefsMap[$uid] ?? '';
            $tutorIdUid = $tutorPorUid[$uid] ?? 0;

            // Jun 2026: prefs de notificação (plataforma + email) são do tutor para alunos-criança.
            $platNv = PreferenciasUsuarioHelper::podeNotificarPlataformaParaDestino($db, $uid, 'novidade_sistema');
            $mailNv = PreferenciasUsuarioHelper::podeNotificarEmailParaDestino($db, $uid, 'novidade_sistema');
            if (!$platNv && !$mailNv) {
                continue;
            }
            if ($platNv) {
                $rowInsert = [
                    'destinatario_id' => $uid,
                    'tipo_notificacao' => 'novidade_sistema',
                    'mensagem' => $mensagem,
                    'dados_extra' => $jsonExtra,
                    'lida' => false,
                    'entidade_tipo' => 'sistema',
                ];
                if ($linkRel !== null) {
                    $rowInsert['link_relacionado'] = $linkRel;
                }
                $okIns = self::inserirNotificacaoValidada($db, $rowInsert);
                if ($okIns) {
                    $eventos[] = [
                        'notificacao_id' => (int) $db->lastInsertId(),
                        'destinatario_id' => $uid,
                        'evento' => 'criada',
                    ];
                    $inseridos++;
                }
            }
            if (!$platNv && $mailNv) {
                // Resolução do "owner" do canal e-mail:
                //   - aluno-criança → tutor_id
                //   - restantes      → o próprio uid
                $emailOwnerId = $tutorIdUid > 0 ? $tutorIdUid : $uid;
                if (isset($tutoresEmailJaProgramados[$emailOwnerId])) {
                    // Já há um email_sintetico programado para este destino —
                    // pulamos este uid para não duplicar.
                    continue;
                }
                $tutoresEmailJaProgramados[$emailOwnerId] = true;

                $rowSynth = [
                    'tipo_notificacao' => 'novidade_sistema',
                    'mensagem' => $mensagem,
                    'dados_extra' => $jsonExtra,
                    'entidade_tipo' => 'sistema',
                ];
                if ($linkRel !== null) {
                    $rowSynth['link_relacionado'] = $linkRel;
                }
                $eventos[] = [
                    'evento' => 'email_sintetico',
                    'destinatario_id' => $emailOwnerId,
                    'row' => $rowSynth,
                ];
            }
        }
        if ($eventosEnvio !== null) {
            $eventosEnvio = $eventos;
        }

        return $inseridos;
    }

    /**
     * @return array{exibicao: string, contexto: string}
     */
    public static function formatarTituloExibicaoLembreteAtividade(string $bruto): array
    {
        $t = trim($bruto);
        if ($t === '') {
            return ['exibicao' => 'Atividade pendente', 'contexto' => ''];
        }
        $t = preg_replace('/^\s*\[[^\]]+\]\s*/u', '', $t) ?? $t;
        $t = trim($t);
        $partes = [];
        foreach ([' — ', ' – ', ' - '] as $sep) {
            if (str_contains($t, $sep)) {
                $partes = array_map('trim', explode($sep, $t));

                break;
            }
        }
        if ($partes === []) {
            $partes = [$t];
        }
        $partes = array_values(array_filter($partes, static fn (string $p): bool => $p !== ''));
        if (count($partes) >= 2) {
            $exibicao = $partes[0];
            $contexto = implode(' · ', array_slice($partes, 1));
        } else {
            $exibicao = $partes[0] ?? $t;
            $contexto = '';
        }
        $max = 64;
        if (mb_strlen($exibicao) > $max) {
            $exibicao = mb_substr($exibicao, 0, $max - 1) . '…';
        }
        if ($contexto !== '' && mb_strlen($contexto) > 120) {
            $contexto = mb_substr($contexto, 0, 119) . '…';
        }

        return ['exibicao' => $exibicao, 'contexto' => $contexto];
    }

    public static function mostrarDisciplinaEmailLembrete(string $disciplina, string $tituloBruto, string $exibicao, string $contexto): bool
    {
        $d = trim($disciplina);
        if ($d === '') {
            return false;
        }
        $dl = mb_strtolower($d);
        $bundle = mb_strtolower($tituloBruto . ' ' . $exibicao . ' ' . $contexto);

        return mb_strpos($bundle, $dl) === false;
    }
}

