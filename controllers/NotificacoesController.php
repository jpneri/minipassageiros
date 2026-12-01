<?php

declare(strict_types=1);

namespace MiniPassageiros\Controllers;

use Doctrine\DBAL\Connection;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Twig\Environment;
use MiniPassageiros\Api\Helpers\NotificacaoHelper;
use MiniPassageiros\Api\Services\NotificationEmailService;

class NotificacoesController
{
    private Environment $twig;
    private Connection $db;
    private NotificationEmailService $notificationEmailService;

    public function __construct(Environment $twig, Connection $db)
    {
        $this->twig = $twig;
        $this->db = $db;
        $this->notificationEmailService = new NotificationEmailService($db, $twig);
    }

    private function getUserId(Request $request): ?int
    {
        $user = $request->getAttribute('user');
        if (!is_array($user) || empty($user['id'])) {
            return null;
        }
        return (int) $user['id'];
    }

    /**
     * Chama a API local (/api/v1/...) com Bearer token da sessão.
     *
     * @return array{httpCode:int, data:array<string,mixed>|null, raw:string}
     */
    private function chamarApiLocalComSessao(string $path): array
    {
        $token = isset($_SESSION['token']) ? (string) $_SESSION['token'] : '';
        if ($token === '') {
            return ['httpCode' => 401, 'data' => null, 'raw' => ''];
        }

        $baseUrl = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http')
            . '://' . ($_SERVER['HTTP_HOST'] ?? '');
        $apiUrl = rtrim($baseUrl, '/') . $path;

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'accept: application/json',
                'authorization: Bearer ' . $token,
            ],
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 7,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $raw = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $rawStr = is_string($raw) ? $raw : '';

        $data = null;
        if ($rawStr !== '') {
            $decoded = json_decode($rawStr, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $data = $decoded;
            }
        }

        return ['httpCode' => $httpCode, 'data' => $data, 'raw' => $rawStr];
    }

    private function redirectNotificacoesComStatus(Response $response, string $status, string $message): Response
    {
        $url = '/dash/notificacoes?status=' . urlencode($status) . '&message=' . urlencode($message);
        return $response->withHeader('Location', $url)->withStatus(302);
    }

    public function conviteProfessorAceitar(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $token = isset($q['token']) ? trim((string) $q['token']) : '';
        if ($token === '') {
            return $this->redirectNotificacoesComStatus($response, 'erro', 'Token ausente.');
        }
        $r = $this->chamarApiLocalComSessao('/api/v1/vinculos/convite-professor/aceitar?token=' . urlencode($token));
        $ok = $r['httpCode'] >= 200 && $r['httpCode'] < 300 && is_array($r['data']) && !empty($r['data']['success']);
        if ($ok) {
            return $this->redirectNotificacoesComStatus($response, 'sucesso', 'Convite aceito.');
        }
        $msg = is_array($r['data']) ? (string) ($r['data']['message'] ?? 'Falha ao aceitar convite.') : 'Falha ao aceitar convite.';
        return $this->redirectNotificacoesComStatus($response, 'erro', $msg);
    }

    public function conviteProfessorRecusar(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $token = isset($q['token']) ? trim((string) $q['token']) : '';
        if ($token === '') {
            return $this->redirectNotificacoesComStatus($response, 'erro', 'Token ausente.');
        }
        $r = $this->chamarApiLocalComSessao('/api/v1/vinculos/convite-professor/recusar?token=' . urlencode($token));
        $ok = $r['httpCode'] >= 200 && $r['httpCode'] < 300 && is_array($r['data']) && !empty($r['data']['success']);
        if ($ok) {
            return $this->redirectNotificacoesComStatus($response, 'sucesso', 'Convite recusado.');
        }
        $msg = is_array($r['data']) ? (string) ($r['data']['message'] ?? 'Falha ao recusar convite.') : 'Falha ao recusar convite.';
        return $this->redirectNotificacoesComStatus($response, 'erro', $msg);
    }

    public function conviteAlunoAceitar(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $token = isset($q['token']) ? trim((string) $q['token']) : '';
        if ($token === '') {
            return $this->redirectNotificacoesComStatus($response, 'erro', 'Token ausente.');
        }
        $r = $this->chamarApiLocalComSessao('/api/v1/atribuicoes/convite-aluno/aceitar?token=' . urlencode($token));
        $ok = $r['httpCode'] >= 200 && $r['httpCode'] < 300 && is_array($r['data']) && !empty($r['data']['success']);
        if ($ok) {
            return $this->redirectNotificacoesComStatus($response, 'sucesso', 'Convite aceito.');
        }
        $msg = is_array($r['data']) ? (string) ($r['data']['message'] ?? 'Falha ao aceitar convite.') : 'Falha ao aceitar convite.';
        return $this->redirectNotificacoesComStatus($response, 'erro', $msg);
    }

    public function conviteAlunoRecusar(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $token = isset($q['token']) ? trim((string) $q['token']) : '';
        if ($token === '') {
            return $this->redirectNotificacoesComStatus($response, 'erro', 'Token ausente.');
        }
        $r = $this->chamarApiLocalComSessao('/api/v1/atribuicoes/convite-aluno/recusar?token=' . urlencode($token));
        $ok = $r['httpCode'] >= 200 && $r['httpCode'] < 300 && is_array($r['data']) && !empty($r['data']['success']);
        if ($ok) {
            return $this->redirectNotificacoesComStatus($response, 'sucesso', 'Convite recusado.');
        }
        $msg = is_array($r['data']) ? (string) ($r['data']['message'] ?? 'Falha ao recusar convite.') : 'Falha ao recusar convite.';
        return $this->redirectNotificacoesComStatus($response, 'erro', $msg);
    }

    private function isTableNotFound(\Throwable $e): bool
    {
        $code = (int) $e->getCode();
        return $code === 1146 || str_contains((string) $e->getMessage(), "doesn't exist");
    }

    /**
     * Segundos gastos na resposta (coluna explícita ou diferença de datas). Null se não for possível calcular.
     */
    private function tempoGastoSegundosParaRespostaAtribuicao(array $respostaRow, ?string $dataInicioAtribuicao): ?int
    {
        $segCol = isset($respostaRow['tempo_gasto_segundos']) ? (int) $respostaRow['tempo_gasto_segundos'] : 0;
        if ($segCol > 0) {
            return $segCol;
        }
        if ($dataInicioAtribuicao === null || $dataInicioAtribuicao === '') {
            return null;
        }
        $fimStr = '';
        if (!empty($respostaRow['data_conclusao'])) {
            $fimStr = (string) $respostaRow['data_conclusao'];
        } elseif (!empty($respostaRow['resposta_criada_em'])) {
            $fimStr = (string) $respostaRow['resposta_criada_em'];
        } elseif (!empty($respostaRow['resposta_atualizada_em'])) {
            $fimStr = (string) $respostaRow['resposta_atualizada_em'];
        }
        if ($fimStr === '') {
            return null;
        }
        try {
            $ini = new \DateTimeImmutable($dataInicioAtribuicao);
            $fim = new \DateTimeImmutable($fimStr);
            $secs = $fim->getTimestamp() - $ini->getTimestamp();

            return $secs > 0 ? $secs : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function resolverAtividadeIdParaTempo(?string $entidadeTipo, ?int $entidadeId, ?array $extra): int
    {
        $tipo = $entidadeTipo !== null ? strtolower(trim($entidadeTipo)) : '';
        if ($tipo === 'atividade' && $entidadeId !== null && $entidadeId > 0) {
            return $entidadeId;
        }
        if ($tipo === 'atribuicao' && $entidadeId !== null && $entidadeId > 0) {
            try {
                $aid = $this->db->fetchOne('SELECT atividade_id FROM atividades_atribuidas WHERE id = ?', [$entidadeId]);
                if ($aid !== false && $aid !== null) {
                    return (int) $aid;
                }
            } catch (\Throwable $e) {
            }
        }
        if ($extra !== null && isset($extra['atividade_id']) && (int) $extra['atividade_id'] > 0) {
            return (int) $extra['atividade_id'];
        }

        return 0;
    }

    /**
     * @return array{usar: bool, minutos: int}
     */
    private function buscarConfigTemporizadorAtividade(int $atividadeId): array
    {
        if ($atividadeId <= 0) {
            return ['usar' => false, 'minutos' => 0];
        }
        try {
            $row = $this->db->fetchAssociative(
                'SELECT usar_tempo_limite, tempo_limite_minutos FROM atividades WHERE id = ?',
                [$atividadeId]
            );
            if ($row === false) {
                return ['usar' => false, 'minutos' => 0];
            }
            $usar = isset($row['usar_tempo_limite']) && (int) $row['usar_tempo_limite'] === 1;
            $min = isset($row['tempo_limite_minutos']) && $row['tempo_limite_minutos'] !== null && $row['tempo_limite_minutos'] !== ''
                ? max(0, (int) $row['tempo_limite_minutos'])
                : 0;

            return ['usar' => $usar, 'minutos' => $min];
        } catch (\Throwable $e) {
            return ['usar' => false, 'minutos' => 0];
        }
    }

    /**
     * CRM: sem temporizador → «—»; com limite → «gasto / limite» e rótulo no painel.
     *
     * @param array<string, mixed> $detalhes
     * @param array<string, mixed>|null $extra
     */
    private function aplicarExibicaoTempoResultadoNotificacao(
        array &$detalhes,
        ?string $entidadeTipo,
        ?int $entidadeId,
        ?array $extra,
        ?int $segundosGasto
    ): void {
        if (!isset($detalhes['resultado']) || !is_array($detalhes['resultado'])) {
            return;
        }
        $aid = $this->resolverAtividadeIdParaTempo($entidadeTipo, $entidadeId, $extra);
        $cfg = $this->buscarConfigTemporizadorAtividade($aid);
        if (!$cfg['usar']) {
            $detalhes['resultado']['tempoGasto'] = '—';
            unset($detalhes['resultado']['tempoLabel']);

            return;
        }
        $lim = $cfg['minutos'];
        $seg = $segundosGasto;
        if ($seg === null && $extra !== null && isset($extra['resultado']['tempoGastoSegundos']) && is_numeric($extra['resultado']['tempoGastoSegundos'])) {
            $seg = max(0, (int) $extra['resultado']['tempoGastoSegundos']);
        }
        if ($lim > 0) {
            $detalhes['resultado']['tempoLabel'] = 'Tempo (gasto / limite)';
            if ($seg !== null) {
                $detalhes['resultado']['tempoGasto'] = NotificacaoHelper::formatarTempoGastoVersusLimite(max(0, $seg), $lim);
            } else {
                $limTxt = NotificacaoHelper::formatarMinutosLimiteAtividade($lim);
                $detalhes['resultado']['tempoGasto'] = '— / ' . $limTxt;
            }
        } else {
            unset($detalhes['resultado']['tempoLabel']);
            if ($seg !== null && $seg > 0) {
                $detalhes['resultado']['tempoGasto'] = NotificacaoHelper::formatarTempoGastoSegundos($seg);
            } else {
                $detalhes['resultado']['tempoGasto'] = '—';
            }
        }
    }

    /**
     * Busca dados do remetente (usuário) para enriquecer notificações de vínculo.
     * Retorna nome_completo, tipo_usuario, disciplina_nome, escola_nome ou null se não encontrar.
     */
    private function buscarRemetenteParaNotificacao(int $usuarioId): ?array
    {
        try {
            $row = $this->db->fetchAssociative(
                'SELECT u.id, u.nome_completo, u.tipo_usuario,
                        e.nome AS escola_nome, d.nome AS disciplina_nome
                 FROM usuarios u
                 LEFT JOIN perfis_professores pp ON u.id = pp.usuario_id
                 LEFT JOIN disciplinas d ON pp.disciplinas_ensinadas = d.id
                 LEFT JOIN escolas e ON u.escola_id = e.id
                 WHERE u.id = ?',
                [$usuarioId]
            );
            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Enriquecer atividades do payload de notificacao com estado visual.
     * Estado pode ser: ativa, concluida, excluida.
     */
    private function enriquecerStatusAtividadesNotificacao(array $atividades, int $userId): array
    {
        if (empty($atividades)) {
            return $atividades;
        }

        $ids = [];
        foreach ($atividades as $atividade) {
            $id = isset($atividade['id']) ? (int) $atividade['id'] : 0;
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        $ids = array_values(array_unique($ids));

        $existentes = [];
        $concluidas = [];
        if (!empty($ids)) {
            $idsSql = implode(',', array_map('intval', $ids));
            $rowsExistentes = $this->db->fetchAllAssociative('SELECT id FROM atividades WHERE id IN (' . $idsSql . ')');
            foreach ($rowsExistentes as $rowExistente) {
                $existentes[(int) ($rowExistente['id'] ?? 0)] = true;
            }

            $rowsConcluidas = $this->db->fetchAllAssociative(
                'SELECT atividade_id
                 FROM usuarios_atividades_progresso
                 WHERE usuario_id = ? AND atividade_id IN (' . $idsSql . ') AND status IN (?, ?)',
                [$userId, 'concluido', 'aprovado']
            );
            foreach ($rowsConcluidas as $rowConcluida) {
                $concluidas[(int) ($rowConcluida['atividade_id'] ?? 0)] = true;
            }

            $rowsRespostas = $this->db->fetchAllAssociative(
                'SELECT atividade_id
                 FROM usuarios_atividades_respostas
                 WHERE usuario_id = ? AND atividade_id IN (' . $idsSql . ')',
                [$userId]
            );
            foreach ($rowsRespostas as $rowResposta) {
                $concluidas[(int) ($rowResposta['atividade_id'] ?? 0)] = true;
            }
        }

        $resultado = [];
        foreach ($atividades as $atividade) {
            $id = isset($atividade['id']) ? (int) $atividade['id'] : 0;
            $status = 'ativa';

            if ($id <= 0 || !isset($existentes[$id])) {
                $status = 'excluida';
            } elseif (isset($concluidas[$id])) {
                $status = 'concluida';
            }

            $resultado[] = array_merge($atividade, [
                'status' => $status,
                'status_label' => $status === 'excluida'
                    ? 'Excluida'
                    : ($status === 'concluida' ? 'Concluida' : 'Disponivel'),
                'status_class' => 'activity-status-tag--' . $status,
            ]);
        }

        return $resultado;
    }

    private function extrairIdAtribuicaoDeLinkRelacionado(?string $link): ?int
    {
        if ($link === null) {
            return null;
        }
        $link = trim($link);
        if ($link === '') {
            return null;
        }
        if (preg_match('#/atribuicoes/(\d+)(?:/|$)#', $link, $m)) {
            $id = (int) $m[1];

            return $id > 0 ? $id : null;
        }

        return null;
    }

    /**
     * @return array{atividades: list<array<string, mixed>>, grupo_nome: string}|null
     */
    private function carregarPayloadNovaAtividadePorAtribuicao(int $atribuicaoId, int $destinatarioUsuarioId): ?array
    {
        try {
            $r = $this->db->fetchAssociative(
                'SELECT a.id AS atividade_id, a.titulo, a.descricao, d.nome AS disciplina_nome,
                        g.nome AS grupo_nome
                 FROM atividades_atribuidas aa
                 INNER JOIN atividades a ON a.id = aa.atividade_id
                 LEFT JOIN disciplinas d ON d.id = a.disciplina_id
                 LEFT JOIN grupos g ON g.id = aa.grupo_id
                 WHERE aa.id = ?
                   AND (
                     aa.aluno_id = ?
                     OR EXISTS (
                       SELECT 1 FROM grupo_alunos ga
                       WHERE ga.grupo_id = aa.grupo_id AND ga.aluno_id = ?
                     )
                   )
                 LIMIT 1',
                [$atribuicaoId, $destinatarioUsuarioId, $destinatarioUsuarioId]
            );
        } catch (\Throwable $e) {
            return null;
        }
        if ($r === false || !is_array($r)) {
            return null;
        }
        $aid = (int) ($r['atividade_id'] ?? 0);
        if ($aid <= 0) {
            return null;
        }
        $tit = trim((string) ($r['titulo'] ?? ''));

        return [
            'grupo_nome' => trim((string) ($r['grupo_nome'] ?? '')),
            'atividades' => [[
                'id' => $aid,
                'titulo' => $tit !== '' ? $tit : 'Atividade',
                'disciplina' => trim((string) ($r['disciplina_nome'] ?? '')),
                'descricao' => trim((string) ($r['descricao'] ?? '')),
            ]],
        ];
    }

    private function introDetalheNovaAtividadeAluno(string $tipoNotif, int $qtdAtividades, string $disciplina, string $grupoNome): string
    {
        if ($tipoNotif === 'nova_atividade_grupo' && $grupoNome !== '') {
            if ($qtdAtividades === 1) {
                return $disciplina !== ''
                    ? sprintf('Nova atividade de «%s» atribuída ao grupo «%s».', $disciplina, $grupoNome)
                    : sprintf('Nova atividade atribuída ao grupo «%s».', $grupoNome);
            }

            return $disciplina !== ''
                ? sprintf('Novas atividades de «%s» atribuídas ao grupo «%s».', $disciplina, $grupoNome)
                : sprintf('Novas atividades atribuídas ao grupo «%s».', $grupoNome);
        }
        if ($qtdAtividades === 1) {
            return $disciplina !== ''
                ? sprintf('Tens uma nova atividade de «%s» atribuída.', $disciplina)
                : 'Tens uma nova atividade atribuída.';
        }

        return $disciplina !== ''
            ? sprintf('Tens novas atividades de «%s» atribuídas.', $disciplina)
            : 'Tens novas atividades atribuídas.';
    }

    public function index(Request $request, Response $response): Response
    {
        $userId = $this->getUserId($request);
        if ($userId === null) {
            $response->getBody()->write('Acesso não autorizado.');
            return $response->withStatus(403)->withHeader('Content-Type', 'text/html; charset=utf-8');
        }

        $queryParams = $request->getQueryParams();
        $debugJsonId = isset($queryParams['id']) ? (int) $queryParams['id'] : 0;

        $user = $request->getAttribute('user');
        $isProfessor = is_array($user) && (($user['tipo_usuario'] ?? '') === 'professor');

        // Fase 2 — flag "este aluno tem um tutor responsável". Quando true, alguns
        // detalhes da UI (ex.: convites, vínculos) ganham uma linha extra a
        // explicar que o email também foi para o tutor — evita confusão do tipo
        // "porque é que recebi notificação na app mas não vi email a entrar".
        $ehAlunoCrianca = false;
        try {
            $rowTutor = $this->db->fetchAssociative(
                'SELECT tutor_id FROM usuarios WHERE id = ? LIMIT 1',
                [(int) $userId]
            );
            $ehAlunoCrianca = is_array($rowTutor) && (int) ($rowTutor['tutor_id'] ?? 0) > 0;
        } catch (\Throwable $e) {
            $ehAlunoCrianca = false;
        }

        $filtroNotificacoesAtivo = isset($queryParams['filtro']) ? (string) $queryParams['filtro'] : 'todas';
        $allowedFiltros = $isProfessor
            ? ['todas', 'atividades', 'alunos', 'grupos', 'sistema', 'arquivadas']
            : ['todas', 'atividades', 'professores', 'sistema'];
        if (!in_array($filtroNotificacoesAtivo, $allowedFiltros, true)) {
            $filtroNotificacoesAtivo = 'todas';
        }

        // Modo debug: ?id=123456 — renderiza a partir dos JSON (lista + detalhes) para facilitar ajuda
        if ($debugJsonId === 123456) {
            $jsonDir = dirname(__DIR__) . '/json';
            // Dataset separado por perfil (aluno/professor), mantendo tipos gerais em ambos.
            $listaPath = $isProfessor
                ? ($jsonDir . '/notificacoes-lista.professor.json')
                : ($jsonDir . '/notificacoes-lista.aluno.json');
            $detalhesPath = $isProfessor
                ? ($jsonDir . '/notificacoes-detalhes.professor.json')
                : ($jsonDir . '/notificacoes-detalhes.aluno.json');

            // Fallback para os JSON antigos se os novos não existirem (compatibilidade).
            if (!file_exists($listaPath)) {
                $listaPath = $jsonDir . '/notificacoes-lista.json';
            }
            if (!file_exists($detalhesPath)) {
                $detalhesPath = $jsonDir . '/notificacoes-detalhes.json';
            }

            $listaNotificacoes = NotificacaoHelper::carregarLista($listaPath, $isProfessor);
            if (!empty($listaNotificacoes['notificacoes'])) {
                foreach ($listaNotificacoes['notificacoes'] as &$n) {
                    $cat = (string) ($n['categoria'] ?? 'sistema');
                    if ($isProfessor) {
                        // Modo debug JSON: respeitar painel_filtro se já vier no JSON e manter a lógica de separadores do professor.
                        $pfJson = isset($n['painel_filtro']) ? strtolower(trim((string) $n['painel_filtro'])) : '';
                        if ($pfJson !== '') {
                            $n['painel_filtro'] = $pfJson;
                        } else {
                            $tipoUi = strtolower(trim((string) ($n['tipo'] ?? '')));
                            if ($cat === 'professores') {
                                $n['painel_filtro'] = 'alunos';
                            } elseif ($tipoUi === 'grupo_concluido') {
                                $n['painel_filtro'] = 'grupos';
                            } else {
                                $n['painel_filtro'] = $cat;
                            }
                        }
                    } else {
                        $n['painel_filtro'] = $cat;
                    }
                }
                unset($n);
            }
            $todosDetalhes = [];
            if (file_exists($detalhesPath)) {
                $detalhesRaw = json_decode((string) file_get_contents($detalhesPath), true);
                if (is_array($detalhesRaw)) {
                    foreach ($detalhesRaw as $id => $detalhes) {
                        if (is_array($detalhes)) {
                            $todosDetalhes[(string) $id] = NotificacaoHelper::processarNotificacaoDetalhes($detalhes, $isProfessor);
                        }
                    }
                }
            }

            $sel = isset($queryParams['sel']) ? (int) $queryParams['sel'] : 0;
            $notificacaoSelecionadaId = null;
            if ($sel > 0 && isset($todosDetalhes[(string) $sel])) {
                $notificacaoSelecionadaId = $sel;
            } elseif (!empty($listaNotificacoes['notificacoes'])) {
                foreach ($listaNotificacoes['notificacoes'] as $n) {
                    $nid = (int) ($n['id'] ?? 0);
                    if ($nid > 0 && isset($todosDetalhes[(string) $nid])) {
                        $notificacaoSelecionadaId = $nid;
                        break;
                    }
                }
            }
            if ($notificacaoSelecionadaId === null && isset($todosDetalhes['2'])) {
                $notificacaoSelecionadaId = 2;
            }
            $detalhesNotificacao = null;
            if ($notificacaoSelecionadaId !== null && isset($todosDetalhes[(string) $notificacaoSelecionadaId])) {
                $detalhesNotificacao = $todosDetalhes[(string) $notificacaoSelecionadaId];
            }

            $html = $this->twig->render('notificacoes/index.html.twig', [
                'activeMenu' => 'notificacoes',
                'listaNotificacoes' => $listaNotificacoes,
                'detalhesNotificacao' => $detalhesNotificacao,
                'notificacaoSelecionadaId' => $notificacaoSelecionadaId,
                'todosDetalhes' => $todosDetalhes,
                'filtroNotificacoesAtivo' => $filtroNotificacoesAtivo,
                'debugJson' => true,
                'esProfessorNotificacoes' => $isProfessor,
            ]);

            $response->getBody()->write($html);
            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        }

        $rows = [];
        try {
            $rows = $this->db->fetchAllAssociative(
                'SELECT * FROM notificacoes 
                 WHERE destinatario_id = ? 
                 ORDER BY lida ASC, criado_em DESC',
                [$userId]
            );
        } catch (\Throwable $e) {
            if ($this->isTableNotFound($e)) {
                $rows = [];
            } else {
                throw $e;
            }
        }

        $this->sanearTodosNovasAtividadesPayloadNaBase((int) $userId);

        try {
            $rows = $this->db->fetchAllAssociative(
                'SELECT * FROM notificacoes 
                 WHERE destinatario_id = ? 
                 ORDER BY lida ASC, criado_em DESC',
                [$userId]
            );
        } catch (\Throwable $e) {
            if ($this->isTableNotFound($e)) {
                $rows = [];
            } else {
                throw $e;
            }
        }

        $atribIdsParaGrupo = [];
        foreach ($rows as $row) {
            if (($row['tipo_notificacao'] ?? '') === 'atividade_respondida'
                && ($row['entidade_tipo'] ?? '') === 'atribuicao'
                && !empty($row['entidade_id'])) {
                $atribIdsParaGrupo[(int) $row['entidade_id']] = true;
            }
        }
        $grupoIdPorAtribuicaoId = $this->buscarGrupoIdPorAtribuicaoIds($atribIdsParaGrupo);

        $remetentesCache = [];
        $notificacoes = [];
        $naoLidas = 0;
        foreach ($rows as $row) {
            $notif = NotificacaoHelper::linhaParaLista($row, $isProfessor);
            $tipoNotif = $row['tipo_notificacao'] ?? '';
            $remetenteId = isset($row['remetente_id']) ? (int) $row['remetente_id'] : 0;
            if (in_array($tipoNotif, ['novo_pedido_vinculo', 'vinculo_aceito', 'vinculo_removido', 'vinculo_recusado'], true) && $remetenteId > 0) {
                if (!isset($remetentesCache[$remetenteId])) {
                    $remetentesCache[$remetenteId] = $this->buscarRemetenteParaNotificacao($remetenteId);
                }
                $remetente = $remetentesCache[$remetenteId];
                if ($remetente !== null) {
                    // Títulos na lista devem seguir o padrão “frase” do layout (sem prefixo “Prof.”).
                    $tituloRemetente = (string) ($remetente['nome_completo'] ?? '');
                    $tituloRemetente = trim($tituloRemetente) !== '' ? trim($tituloRemetente) : '—';
                    if ($tipoNotif === 'novo_pedido_vinculo') {
                        $notif['titulo'] = $tituloRemetente . ' solicita conexão';
                    } elseif ($tipoNotif === 'vinculo_aceito') {
                        $notif['titulo'] = 'Nova ligação com ' . $tituloRemetente;
                    } elseif ($tipoNotif === 'vinculo_recusado') {
                        $notif['titulo'] = $tituloRemetente . ' recusou a conexão';
                    } else {
                        $notif['titulo'] = $tituloRemetente . ' desfez a conexão contigo';
                    }
                }
            }
            if ($tipoNotif === 'atividade_respondida'
                && $remetenteId > 0
                && ($row['entidade_tipo'] ?? '') === 'atribuicao'
                && !empty($row['entidade_id'])) {
                $remetente = $this->buscarRemetenteParaNotificacao($remetenteId);
                if ($remetente !== null) {
                    $nomeAluno = trim((string) ($remetente['nome_completo'] ?? ''));
                    $atribuicaoId = (int) $row['entidade_id'];
                    $tituloAtv = '';
                    try {
                        $r = $this->db->fetchOne(
                            'SELECT a.titulo
                             FROM atividades_atribuidas aa
                             INNER JOIN atividades a ON a.id = aa.atividade_id
                             WHERE aa.id = ?',
                            [$atribuicaoId]
                        );
                        $tituloAtv = $r !== false && $r !== null ? trim((string) $r) : '';
                    } catch (\Throwable $e) {
                        $tituloAtv = '';
                    }
                    if ($nomeAluno !== '') {
                        $notif['titulo'] = $tituloAtv !== ''
                            ? sprintf('%s concluiu a atividade "%s"', $nomeAluno, $tituloAtv)
                            : sprintf('%s concluiu uma atividade', $nomeAluno);
                    }
                }
            }
            $arquivada = false;
            if (isset($row['arquivada_em']) && $row['arquivada_em'] !== null && $row['arquivada_em'] !== '') {
                $arquivada = true;
            }
            $notif['arquivada'] = $arquivada;
            $entidadeTipoStr = isset($row['entidade_tipo']) && is_string($row['entidade_tipo']) ? $row['entidade_tipo'] : null;
            $entidadeIdInt = isset($row['entidade_id']) ? (int) $row['entidade_id'] : 0;
            $notif['painel_filtro'] = $this->chaveSeparadorListaNotificacao(
                $isProfessor,
                (string) $tipoNotif,
                (string) ($notif['categoria'] ?? 'sistema'),
                $entidadeTipoStr,
                $entidadeIdInt,
                $grupoIdPorAtribuicaoId
            );
            $notificacoes[] = $notif;
            if (!$arquivada && empty($row['lida'])) {
                $naoLidas++;
            }
        }

        $listaNotificacoes = [
            'total' => count($notificacoes),
            'nao_lidas' => $naoLidas,
            'notificacoes' => $notificacoes,
        ];

        $queryParams = $request->getQueryParams();
        $notificacaoSelecionadaId = isset($queryParams['id']) ? (int) $queryParams['id'] : null;

        if ($notificacaoSelecionadaId === null && !empty($notificacoes)) {
            foreach ($notificacoes as $notif) {
                if (!empty($notif['tem_dot'])) {
                    $notificacaoSelecionadaId = (int) $notif['id'];
                    break;
                }
            }
            if ($notificacaoSelecionadaId === null) {
                $notificacaoSelecionadaId = (int) $notificacoes[0]['id'];
            }
        }

        $detalhesNotificacao = null;
        $todosDetalhes = [];
        foreach ($rows as $row) {
            $detalhes = NotificacaoHelper::linhaParaDetalhes($row, $isProfessor);
            $tipoNotif = $row['tipo_notificacao'] ?? '';
            $remetenteId = isset($row['remetente_id']) ? (int) $row['remetente_id'] : null;
            $entidadeTipo = $row['entidade_tipo'] ?? null;
            $entidadeId = isset($row['entidade_id']) ? (int) $row['entidade_id'] : null;

            if (in_array($tipoNotif, ['novo_pedido_vinculo', 'vinculo_aceito', 'vinculo_removido', 'vinculo_recusado'], true)) {
                $remetente = ($remetenteId > 0) ? $this->buscarRemetenteParaNotificacao($remetenteId) : null;
                if ($remetente !== null) {
                    $tituloRemetente = NotificacaoHelper::rotuloRemetenteProfessorPainel($remetente);
                    $detalhes['remetente'] = $tituloRemetente;
                    $disciplina = $remetente['disciplina_nome'] ?? '';
                    $escola = $remetente['escola_nome'] ?? '';

                    if ($tipoNotif === 'novo_pedido_vinculo') {
                        $detalhes['intro'] = sprintf(
                            'O %s, professor de %s, quer conectar-se contigo para te ajudar no teu percurso de aprendizagem.',
                            $tituloRemetente,
                            $disciplina ?: 'várias disciplinas'
                        );
                    } elseif ($tipoNotif === 'vinculo_aceito') {
                        $detalhes['intro'] = sprintf(
                            'O %s aceitou o teu pedido de conexão! Agora podes receber recomendações e orientação dele.',
                            $tituloRemetente
                        );
                    } elseif ($tipoNotif === 'vinculo_recusado') {
                        $detalhes['intro'] = sprintf(
                            'O %s recusou o teu pedido de conexão. Se precisares, podes tentar novamente mais tarde.',
                            $tituloRemetente
                        );
                    } else {
                        $detalhes['intro'] = sprintf(
                            'O %s desfez a conexão contigo.',
                            $tituloRemetente
                        );
                    }

                    if ($remetente['tipo_usuario'] === 'professor') {
                        $detalhes['professor'] = [
                            'nome' => $tituloRemetente,
                            'disciplina' => $disciplina ?: '—',
                            'escola' => $escola ?: '—',
                            'descricao' => trim((string) ($remetente['descricao'] ?? '')),
                        ];
                        // Conexões: no professor, CTA leva para lista de alunos; no aluno, para lista de professores.
                        if ($isProfessor) {
                            $detalhes['botao']['texto'] = 'Ver alunos';
                            $detalhes['botao']['link'] = '/dash/meus-alunos';
                            $detalhes['botao']['icon'] = 'users';
                        } else {
                            $detalhes['botao']['texto'] = 'Ver professores';
                            $detalhes['botao']['link'] = '/dash/professores';
                            $detalhes['botao']['icon'] = 'user';
                        }
                    }
                } else {
                    if ($tipoNotif === 'novo_pedido_vinculo') {
                        $detalhes['intro'] = 'Um professor quer conectar-se contigo para te ajudar no teu percurso de aprendizagem.';
                    } elseif ($tipoNotif === 'vinculo_aceito') {
                        $detalhes['intro'] = 'Um professor aceitou o teu pedido de conexão! Agora podes receber recomendações e orientação.';
                    } elseif ($tipoNotif === 'vinculo_recusado') {
                        $detalhes['intro'] = 'Um professor recusou o teu pedido de conexão.';
                    } else {
                        $detalhes['intro'] = 'Uma conexão foi desfeita.';
                    }
                }
                if (in_array($tipoNotif, ['vinculo_removido', 'vinculo_recusado'], true)) {
                    if ($isProfessor) {
                        $detalhes['botao']['texto'] = 'Ver alunos';
                        $detalhes['botao']['link'] = '/dash/meus-alunos';
                        $detalhes['botao']['icon'] = 'users';
                    } else {
                        $detalhes['botao']['texto'] = 'Ver professores';
                        $detalhes['botao']['link'] = '/dash/professores';
                        $detalhes['botao']['icon'] = 'user';
                    }
                }
            }

            if (in_array($tipoNotif, ['convite_professor_aluno', 'convite_aluno_professor'], true)) {
                $remetente = ($remetenteId > 0) ? $this->buscarRemetenteParaNotificacao($remetenteId) : null;
                if ($remetente !== null) {
                    $tituloRemetente = NotificacaoHelper::rotuloRemetenteProfessorPainel($remetente);
                    $detalhes['remetente'] = $tituloRemetente;
                }

                $extraRaw = $row['dados_extra'] ?? null;
                $extra = null;
                if ($extraRaw !== null && $extraRaw !== '') {
                    $decoded = is_string($extraRaw) ? json_decode($extraRaw, true) : $extraRaw;
                    $extra = is_array($decoded) ? $decoded : null;
                }
                $materiaId = $extra !== null ? (int) ($extra['materia_id'] ?? 0) : 0;
                $disciplinaNome = '';
                $disciplinaCor = null;
                $disciplinaCorBackground = null;
                $disciplinaCorBorda = null;
                if ($materiaId > 0) {
                    try {
                        $dRow = $this->db->fetchAssociative(
                            'SELECT nome, cor, cor_borda, cor_background FROM disciplinas WHERE id = ? LIMIT 1',
                            [$materiaId]
                        );
                        if ($dRow !== false && is_array($dRow)) {
                            $disciplinaNome = trim((string) ($dRow['nome'] ?? ''));
                            $c = trim((string) ($dRow['cor'] ?? ''));
                            if ($c !== '') {
                                $disciplinaCor = $c;
                            }
                            $cb = trim((string) ($dRow['cor_background'] ?? ''));
                            if ($cb !== '') {
                                $disciplinaCorBackground = $cb;
                            }
                            $cbd = trim((string) ($dRow['cor_borda'] ?? ''));
                            if ($cbd !== '') {
                                $disciplinaCorBorda = $cbd;
                            }
                        }
                    } catch (\Throwable $e) {
                        $disciplinaNome = '';
                    }
                }
                $labelDisc = $disciplinaNome !== '' ? $disciplinaNome : 'essa disciplina';
                $detalhes['disciplina_nome'] = $disciplinaNome !== '' ? $disciplinaNome : null;
                if ($disciplinaCor !== null) {
                    $detalhes['disciplina_cor'] = $disciplinaCor;
                }
                if ($disciplinaCorBackground !== null) {
                    $detalhes['disciplina_cor_background'] = $disciplinaCorBackground;
                }
                if ($disciplinaCorBorda !== null) {
                    $detalhes['disciplina_cor_borda'] = $disciplinaCorBorda;
                }
                $decisao = $extra !== null ? strtolower(trim((string) ($extra['decisao'] ?? ''))) : '';
                if (in_array($decisao, ['aceito', 'recusado'], true)) {
                    $detalhes['convite_decisao'] = $decisao;
                    $detalhes['convite_decidido_em'] = $extra !== null ? (string) ($extra['decidido_em'] ?? '') : '';
                }

                if ($tipoNotif === 'convite_professor_aluno') {
                    $nome = isset($tituloRemetente) && trim($tituloRemetente) !== '' ? trim($tituloRemetente) : 'Um aluno';
                    $detalhes['intro'] = sprintf(
                        '%s quer conectar-se contigo em %s. Aceite para criar a conexão ou recuse para ignorar este convite.',
                        $nome,
                        $labelDisc
                    );
                } else {
                    $nome = isset($tituloRemetente) && trim($tituloRemetente) !== '' ? trim($tituloRemetente) : 'Um professor';
                    $detalhes['intro'] = sprintf(
                        '%s quer conectar-se contigo em %s. Aceite para criar a conexão ou recuse para ignorar este convite.',
                        $nome,
                        $labelDisc
                    );
                }

                $detalhes['convite_contexto'] = [
                    'Ao aceitar: a conexão é criada para ' . $labelDisc . '.',
                    'Ao recusar: nada muda e este convite é arquivado.',
                ];
                // Fase 2 — se o destinatário é um aluno-criança, o tutor também
                // recebeu este convite por email. Mencionamos para evitar
                // confusão (aluno pode achar que está "sozinho" a decidir).
                if ($ehAlunoCrianca) {
                    $detalhes['convite_contexto'][] = 'O teu tutor responsável também recebeu este convite por email.';
                }

                // Texto curto na caixa “mensagem” (compatibilidade com UI/email), sem substituir as ações.
                $detalhes['mensagem'] = $detalhes['mensagem'] ?? 'Recebeu um convite de ligação.';
            }

            if ($tipoNotif === 'grupo_atividade_concluida') {
                $detalhes['botao']['texto'] = 'Ver grupo';
                $detalhes['botao']['link'] = '/dash/meus-grupos';
                $detalhes['botao']['icon'] = 'users';
                $extraRaw = $row['dados_extra'] ?? null;
                $extra = null;
                if ($extraRaw !== null && $extraRaw !== '') {
                    $decoded = is_string($extraRaw) ? json_decode($extraRaw, true) : $extraRaw;
                    $extra = is_array($decoded) ? $decoded : null;
                }
                $grupoNome = $extra !== null ? trim((string) ($extra['grupo_nome'] ?? '')) : '';
                $grupoId = $extra !== null ? (int) ($extra['grupo_id'] ?? 0) : 0;
                if ($grupoId > 0) {
                    $detalhes['botao']['link'] = '/dash/meus-grupos/' . $grupoId;
                }
                $atividades = [];
                if ($extra !== null && isset($extra['atividades']) && is_array($extra['atividades'])) {
                    foreach ($extra['atividades'] as $a) {
                        if (!is_array($a)) {
                            continue;
                        }
                        $tit = trim((string) ($a['titulo'] ?? ''));
                        if ($tit === '') {
                            continue;
                        }
                        $atividades[] = [
                            'titulo' => $tit,
                            'disciplina' => trim((string) ($a['disciplina'] ?? '')),
                            'descricao' => trim((string) ($a['descricao'] ?? '')),
                            'status' => 'concluida',
                        ];
                    }
                } else {
                    $atvTitulo = $extra !== null ? trim((string) ($extra['atividade_titulo'] ?? '')) : '';
                    if ($atvTitulo !== '') {
                        $atividades[] = ['titulo' => $atvTitulo, 'disciplina' => '', 'descricao' => '', 'status' => 'concluida'];
                    }
                }

                $qtd = count($atividades);
                $detalhes['intro'] = $grupoNome !== ''
                    ? ($qtd > 1
                        ? sprintf('Todos os alunos do grupo "%s" concluíram %d atividades.', $grupoNome, $qtd)
                        : sprintf('Todos os alunos do grupo "%s" concluíram a atividade.', $grupoNome))
                    : ($qtd > 1 ? sprintf('Todos os alunos concluíram %d atividades do grupo.', $qtd) : 'Todos os alunos concluíram a atividade do grupo.');

                if ($qtd > 0) {
                    $detalhes['atividades'] = $atividades;
                    $detalhes['estado_atividades'] = [
                        'concluidas' => $qtd,
                        'ativas' => 0,
                        'excluidas' => 0,
                    ];
                }

                // Texto curto para a caixa cinza (se quiser mostrar abaixo da lista).
                $detalhes['mensagem'] = 'Abre para veres o resumo das respostas do grupo.';
            }

            if (in_array($tipoNotif, ['nova_atividade_individual', 'nova_atividade_grupo'], true) && $remetenteId > 0) {
                $remetente = $this->buscarRemetenteParaNotificacao($remetenteId);
                if ($remetente !== null) {
                    $tituloRemetente = NotificacaoHelper::rotuloRemetenteProfessorPainel($remetente);
                    $detalhes['remetente'] = $tituloRemetente;
                    $detalhes['intro'] = sprintf('O %s atribuiu-te uma nova atividade.', $tituloRemetente);
                    $detalhes['botao']['texto'] = 'Ver Atividades';
                    $detalhes['botao']['link'] = '/dash/atividades';
                    $detalhes['botao']['icon'] = 'list';
                }
            }

            if ($tipoNotif === 'lembrete_atividade') {
                // Lembrete manual: detalhe deve ser compacto, com remetente correto e CTA direto.
                if ($remetenteId !== null && $remetenteId > 0) {
                    $remetente = $this->buscarRemetenteParaNotificacao($remetenteId);
                    if ($remetente !== null) {
                        $tituloRemetente = NotificacaoHelper::rotuloRemetenteProfessorPainel($remetente);
                        $detalhes['remetente'] = $tituloRemetente;
                        $detalhes['intro'] = sprintf('%s enviou-te um lembrete para concluíres uma atividade pendente.', $tituloRemetente);
                    } else {
                        $detalhes['intro'] = 'Recebeste um lembrete para concluíres uma atividade pendente.';
                    }
                } else {
                    $detalhes['intro'] = 'Recebeste um lembrete para concluíres uma atividade pendente.';
                }

                // Evitar duplicação: manter a mensagem (quando existir) apenas no bloco de "mensagem".
                if (isset($detalhes['mensagem']) && is_string($detalhes['mensagem'])) {
                    $detalhes['mensagem'] = trim($detalhes['mensagem']);
                }

                $detalhes['botao']['texto'] = 'Ver atividades';
                $detalhes['botao']['link'] = '/dash/atividades';
                $detalhes['botao']['icon'] = 'list';
                $detalhes['visual_variant'] = 'lembrete';

                $tituloAtividadeLe = '';
                $disciplinaNomeLe = '';
                if ($entidadeTipo === 'atribuicao' && $entidadeId !== null && $entidadeId > 0) {
                    try {
                        $aaLe = $this->db->fetchAssociative(
                            'SELECT a.titulo, d.nome AS disciplina_nome
                             FROM atividades_atribuidas aa
                             INNER JOIN atividades a ON a.id = aa.atividade_id
                             LEFT JOIN disciplinas d ON d.id = a.disciplina_id
                             WHERE aa.id = ?',
                            [$entidadeId]
                        );
                        if ($aaLe !== false && is_array($aaLe)) {
                            $tituloAtividadeLe = trim((string) ($aaLe['titulo'] ?? ''));
                            $disciplinaNomeLe = trim((string) ($aaLe['disciplina_nome'] ?? ''));
                        }
                    } catch (\Throwable $e) {
                    }
                }
                $fmtLe = NotificacaoHelper::formatarTituloExibicaoLembreteAtividade($tituloAtividadeLe);
                $detalhes['lembrete_atividade'] = [
                    'titulo' => $tituloAtividadeLe !== '' ? $tituloAtividadeLe : 'Atividade pendente',
                    'titulo_exibicao' => $fmtLe['exibicao'],
                    'contexto' => $fmtLe['contexto'],
                    'disciplina' => $disciplinaNomeLe,
                    'mostrar_disciplina' => NotificacaoHelper::mostrarDisciplinaEmailLembrete(
                        $disciplinaNomeLe,
                        $tituloAtividadeLe,
                        $fmtLe['exibicao'],
                        $fmtLe['contexto']
                    ),
                ];
            }

            if ($tipoNotif === 'atividade_respondida' && $remetenteId > 0) {
                $remetente = $this->buscarRemetenteParaNotificacao($remetenteId);
                if ($remetente !== null) {
                    $detalhes['remetente'] = $remetente['nome_completo'];
                    $nomeAluno = (string) $remetente['nome_completo'];
                    $tituloAtv = '';
                    if ($entidadeTipo === 'atribuicao' && $entidadeId > 0) {
                        $atividadeId = 0;
                        $dataInicioAtrib = null;
                        try {
                            $aaInfo = $this->db->fetchAssociative(
                                'SELECT a.id AS atividade_id, a.titulo, aa.created_at
                                 FROM atividades_atribuidas aa
                                 INNER JOIN atividades a ON a.id = aa.atividade_id
                                 WHERE aa.id = ?',
                                [$entidadeId]
                            );
                            if ($aaInfo !== false && is_array($aaInfo)) {
                                $tituloAtv = !empty($aaInfo['titulo']) ? trim((string) $aaInfo['titulo']) : '';
                                $atividadeId = (int) ($aaInfo['atividade_id'] ?? 0);
                                $dataInicioAtrib = !empty($aaInfo['created_at']) ? (string) $aaInfo['created_at'] : null;
                            } else {
                                $tituloAtv = '';
                            }
                        } catch (\Throwable $e) {
                            $tituloAtv = '';
                        }

                        // Métricas do resultado (quando existirem) — reaproveita o layout do "Resultado" do aluno.
                        if ($atividadeId > 0) {
                            try {
                                $uar = $this->db->fetchAssociative(
                                    'SELECT uar.nota AS pontuacao_obtida, uar.data_envio AS data_conclusao,
                                            uar.total_questoes, uar.corretas
                                     FROM usuarios_atividades_respostas uar
                                     WHERE uar.usuario_id = ? AND uar.atividade_id = ?
                                     ORDER BY uar.data_envio DESC
                                     LIMIT 1',
                                    [$remetenteId, $atividadeId]
                                );
                                if ($uar !== false && is_array($uar)) {
                                    $pontuacaoRaw = $uar['pontuacao_obtida'] ?? 0;
                                    $pontuacao = (int) round(NotificacaoHelper::normalizarNotaArmazenadaParaEscala100($pontuacaoRaw));
                                    $total = 100;
                                    $totQ = isset($uar['total_questoes']) ? (int) $uar['total_questoes'] : 0;
                                    $corQ = isset($uar['corretas']) ? (int) $uar['corretas'] : 0;
                                    $percentagem = $totQ > 0
                                        ? (int) round(min(100, max(0, ($corQ / $totQ) * 100)))
                                        : ($total > 0 ? (int) round(min(max(0, $pontuacao), $total) / $total * 100) : 0);

                                    $seg = $this->tempoGastoSegundosParaRespostaAtribuicao(
                                        [
                                            'data_conclusao' => $uar['data_conclusao'] ?? null,
                                            'resposta_criada_em' => $uar['data_conclusao'] ?? null,
                                            'resposta_atualizada_em' => $uar['data_conclusao'] ?? null,
                                            'tempo_gasto_segundos' => null,
                                        ],
                                        $dataInicioAtrib !== null && $dataInicioAtrib !== '' ? $dataInicioAtrib : null
                                    );

                                    $detalhes['resultado'] = [
                                        'pontuacao' => $pontuacao,
                                        'total' => $total,
                                        'percentagem' => $percentagem,
                                        // Só mostrar "Questões corretas" se houver total de questões.
                                        'questoesCorretas' => $totQ > 0 ? max(0, $corQ) : 0,
                                        'questoesTotal' => $totQ > 0 ? max(1, $totQ) : 0,
                                        'tempoLabel' => 'Tempo desde atribuição',
                                        'tempoGasto' => $seg !== null ? NotificacaoHelper::formatarTempoGastoSegundos($seg) : '—',
                                    ];
                                }
                            } catch (\Throwable $e) {
                                // Sem métricas: manter apenas o layout base (intro + resumo + CTA).
                            }
                        }
                    }
                    $detalhes['intro'] = $tituloAtv !== ''
                        ? sprintf('%s concluiu a atividade "%s".', $nomeAluno, $tituloAtv)
                        : sprintf('%s concluiu uma atividade.', $nomeAluno);
                    $detalhes['botao']['texto'] = 'Ver Respostas';
                    $detalhes['botao']['link'] = '/dash/atividades';
                }
            }

            if ($tipoNotif === 'recomendacao_atividade' && $remetenteId > 0) {
                $remetente = $this->buscarRemetenteParaNotificacao($remetenteId);
                if ($remetente !== null) {
                    $tituloRemetente = NotificacaoHelper::rotuloRemetenteProfessorPainel($remetente);
                    $detalhes['remetente'] = $tituloRemetente;
                    $detalhes['intro'] = sprintf('O %s recomendou-te uma atividade.', $tituloRemetente);
                    $detalhes['botao']['texto'] = 'Ver Atividade';
                    $detalhes['botao']['link'] = '/dash/atividades';
                    $detalhes['botao']['icon'] = 'play';
                    if ($entidadeId > 0) {
                        $atividadeRow = $this->db->fetchAssociative('SELECT id, titulo FROM atividades WHERE id = ?', [$entidadeId]);
                        if ($atividadeRow) {
                            $detalhes['atividade'] = [
                                'titulo' => $atividadeRow['titulo'],
                                'atividadeId' => (int) $atividadeRow['id'],
                            ];
                        }
                    }
                }
            }

            if ($tipoNotif === 'resultado_atividade') {
                $detalhes['botao']['texto'] = 'Ver Detalhes';
                $detalhes['botao']['link'] = '/dash/atividades';
                $detalhes['botao']['icon'] = 'chart-line';
                $mensagemRow = (string) ($row['mensagem'] ?? '');
                $extraRaw = $row['dados_extra'] ?? null;
                $extra = null;
                if ($extraRaw !== null && $extraRaw !== '') {
                    $decoded = is_string($extraRaw) ? json_decode($extraRaw, true) : $extraRaw;
                    $extra = is_array($decoded) ? $decoded : null;
                }
                $nomeAtividade = $extra !== null ? trim((string) ($extra['atividade_titulo'] ?? '')) : '';
                $feedbackCustom = $extra !== null ? trim((string) ($extra['mensagem_feedback'] ?? '')) : '';
                $parsedMsg = NotificacaoHelper::parseResultadoAtividadeMensagem($mensagemRow);
                if ($nomeAtividade === '' && $parsedMsg !== null) {
                    $nomeAtividade = $parsedMsg['nome'];
                }
                $pontosParsed = $parsedMsg['pontos'] ?? null;
                $respostaRowAtribuicao = false;
                $dataInicioAtribStrParaTimer = '';

                if ($extra !== null && isset($extra['resultado']) && is_array($extra['resultado'])) {
                    $r = $extra['resultado'];
                    $pontExtra = (int) round(NotificacaoHelper::normalizarNotaArmazenadaParaEscala100($r['pontuacao'] ?? 0));
                    $detalhes['resultado'] = [
                        'pontuacao' => $pontExtra,
                        'total' => (int) ($r['total'] ?? 100),
                        'percentagem' => (int) ($r['percentagem'] ?? $pontExtra),
                        'questoesCorretas' => (int) ($r['questoesCorretas'] ?? 0),
                        'questoesTotal' => (int) ($r['questoesTotal'] ?? 1),
                        'tempoGasto' => (string) ($r['tempoGasto'] ?? '—'),
                    ];
                }

                if ($entidadeTipo === 'atribuicao' && $entidadeId > 0) {
                    $destinatarioId = (int) ($row['destinatario_id'] ?? 0);
                    $respostaRow = false;
                    // Esquema novo: a tabela `respostas_atividades` foi substituída por
                    // `usuarios_atividades_respostas` (resumo) + `usuarios_atividades_progresso`
                    // (tempo gasto). O JOIN parte da atribuição para descobrir a atividade,
                    // e então cruza com a resposta do aluno. Mapeamento de colunas:
                    //   pontuacao_obtida  ← uar.nota
                    //   data_conclusao    ← uar.data_envio
                    //   resposta_criada_em/atualizada_em ← uar.created_at (não há updated_at)
                    //   tempo_gasto_segundos ← uap.tempo_total_segundos (LEFT JOIN; pode ser NULL)
                    try {
                        $respostaRow = $this->db->fetchAssociative(
                            'SELECT uar.nota AS pontuacao_obtida,
                                    uar.data_envio AS data_conclusao,
                                    uar.created_at AS resposta_criada_em,
                                    uar.created_at AS resposta_atualizada_em,
                                    uap.tempo_total_segundos AS tempo_gasto_segundos
                             FROM atividades_atribuidas aa
                             INNER JOIN usuarios_atividades_respostas uar
                                 ON uar.atividade_id = aa.atividade_id AND uar.usuario_id = ?
                             LEFT JOIN usuarios_atividades_progresso uap
                                 ON uap.atividade_id = aa.atividade_id AND uap.usuario_id = uar.usuario_id
                             WHERE aa.id = ?
                             LIMIT 1',
                            [$destinatarioId, $entidadeId]
                        );
                    } catch (\Throwable $e) {
                        // Fallback sem usuarios_atividades_progresso (instalações antigas onde
                        // a tabela ainda não exista ou esteja vazia): devolve só o essencial.
                        $respostaRow = $this->db->fetchAssociative(
                            'SELECT uar.nota AS pontuacao_obtida,
                                    uar.data_envio AS data_conclusao,
                                    uar.created_at AS resposta_criada_em
                             FROM atividades_atribuidas aa
                             INNER JOIN usuarios_atividades_respostas uar
                                 ON uar.atividade_id = aa.atividade_id AND uar.usuario_id = ?
                             WHERE aa.id = ?
                             LIMIT 1',
                            [$destinatarioId, $entidadeId]
                        );
                    }
                    $tituloAtrib = '';
                    try {
                        $aaRow = $this->db->fetchAssociative(
                            'SELECT a.titulo FROM atividades_atribuidas aa INNER JOIN atividades a ON a.id = aa.atividade_id WHERE aa.id = ?',
                            [$entidadeId]
                        );
                        if ($aaRow !== false && !empty($aaRow['titulo'])) {
                            $tituloAtrib = trim((string) $aaRow['titulo']);
                        }
                    } catch (\Throwable $e) {
                        $tituloAtrib = '';
                    }
                    if ($tituloAtrib !== '' && $nomeAtividade === '') {
                        $nomeAtividade = $tituloAtrib;
                    }
                    if ($respostaRow !== false) {
                        $pontuacao = (int) round(NotificacaoHelper::normalizarNotaArmazenadaParaEscala100($respostaRow['pontuacao_obtida'] ?? 0));
                        $total = 100;
                        $percentagem = $total > 0 ? (int) round(min($pontuacao, $total) / $total * 100) : 0;
                        $dataInicioAtrib = $this->db->fetchOne('SELECT created_at FROM atividades_atribuidas WHERE id = ?', [$entidadeId]);
                        $dataInicioStr = $dataInicioAtrib !== false && $dataInicioAtrib !== null ? (string) $dataInicioAtrib : '';
                        $respostaRowAtribuicao = $respostaRow;
                        $dataInicioAtribStrParaTimer = $dataInicioStr;
                        $detalhes['resultado'] = [
                            'pontuacao' => $pontuacao,
                            'total' => $total,
                            'percentagem' => $percentagem,
                            'questoesCorretas' => $pontuacao,
                            'questoesTotal' => $total,
                            'tempoGasto' => '—',
                        ];
                    }
                } elseif (!isset($detalhes['resultado']) && $entidadeTipo === 'atividade' && $pontosParsed !== null) {
                    $total = 100;
                    $p = (int) min($total, max(0, round(NotificacaoHelper::normalizarNotaArmazenadaParaEscala100($pontosParsed))));
                    $detalhes['resultado'] = [
                        'pontuacao' => $p,
                        'total' => $total,
                        'percentagem' => $p,
                        'questoesCorretas' => $p,
                        'questoesTotal' => $total,
                        'tempoGasto' => '—',
                    ];
                }

                $segundosGastoResultado = null;
                if ($respostaRowAtribuicao !== false && is_array($respostaRowAtribuicao)) {
                    $segundosGastoResultado = $this->tempoGastoSegundosParaRespostaAtribuicao(
                        $respostaRowAtribuicao,
                        $dataInicioAtribStrParaTimer !== '' ? $dataInicioAtribStrParaTimer : null
                    );
                }
                if (
                    $segundosGastoResultado === null
                    && $extra !== null
                    && isset($extra['resultado']['tempoGastoSegundos'])
                    && is_numeric($extra['resultado']['tempoGastoSegundos'])
                ) {
                    $segundosGastoResultado = max(0, (int) $extra['resultado']['tempoGastoSegundos']);
                }
                $entIdParaTimer = $entidadeId !== null && $entidadeId > 0 ? $entidadeId : null;
                $this->aplicarExibicaoTempoResultadoNotificacao(
                    $detalhes,
                    $entidadeTipo !== null ? (string) $entidadeTipo : null,
                    $entIdParaTimer,
                    $extra,
                    $segundosGastoResultado
                );

                if (isset($detalhes['resultado']['pontuacao'], $detalhes['resultado']['total'])) {
                    $pctFeedback = NotificacaoHelper::percentagemResultadoAtividade(
                        (int) $detalhes['resultado']['pontuacao'],
                        (int) $detalhes['resultado']['total'],
                        isset($detalhes['resultado']['percentagem']) ? (int) $detalhes['resultado']['percentagem'] : null
                    );
                } else {
                    $pctFeedback = NotificacaoHelper::percentagemResultadoAtividade(
                        (int) ($pontosParsed ?? 0),
                        null,
                        null
                    );
                }
                $detalhes['intro'] = NotificacaoHelper::introResultadoAtividade($nomeAtividade, $pctFeedback);
                $detalhes['titulo_feedback_resultado'] = NotificacaoHelper::tituloBlocoFeedbackResultado($pctFeedback);
                $detalhes['mensagem'] = $feedbackCustom !== ''
                    ? $feedbackCustom
                    : NotificacaoHelper::feedbackParaResultadoAtividade($pctFeedback, $nomeAtividade);
                $linkDetalhesAtv = NotificacaoHelper::linkDashDetalhesAtividadeResultado(
                    $this->db,
                    $entidadeTipo !== null && $entidadeTipo !== '' ? (string) $entidadeTipo : null,
                    $entidadeId !== null && $entidadeId > 0 ? $entidadeId : null
                );
                if ($linkDetalhesAtv !== null) {
                    $detalhes['botao']['link'] = $linkDetalhesAtv;
                }
            }

            if ($tipoNotif === 'novidade_sistema' && isset($row['dados_extra']) && $row['dados_extra'] !== '' && $row['dados_extra'] !== null) {
                $extra = is_string($row['dados_extra']) ? json_decode($row['dados_extra'], true) : $row['dados_extra'];
                if (is_array($extra) && !empty($extra)) {
                    $lrRow = trim((string) ($row['link_relacionado'] ?? ''));
                    if ($lrRow !== ''
                        && trim((string) ($extra['link_destino'] ?? '')) === ''
                        && trim((string) ($extra['link_relacionado'] ?? '')) === ''
                        && (!isset($extra['botao']['link']) || trim((string) $extra['botao']['link']) === '')
                    ) {
                        $extra['link_relacionado'] = $lrRow;
                    }
                    $normNov = NotificacaoHelper::parseDadosExtraNovidadeSistema($extra);
                    $detalhes['funcionalidade'] = $normNov['funcionalidade'];
                    $detalhes['intro'] = $normNov['intro'];
                    $detalhes['remetente'] = $normNov['remetente'];
                    if ($normNov['botao'] !== null) {
                        $botaoBase = (isset($detalhes['botao']) && is_array($detalhes['botao'])) ? $detalhes['botao'] : [];
                        $detalhes['botao'] = array_merge($botaoBase, $normNov['botao']);
                    } else {
                        unset($detalhes['botao']);
                    }
                }
            }

            if ($tipoNotif === 'novas_atividades_ano_letivo' && isset($row['dados_extra']) && $row['dados_extra'] !== '' && $row['dados_extra'] !== null) {
                $extra = is_string($row['dados_extra']) ? json_decode($row['dados_extra'], true) : $row['dados_extra'];
                if (is_array($extra)) {
                    $detalhes['atividades'] = $this->enriquecerStatusAtividadesNotificacao($extra['atividades'] ?? [], $userId);
                    $nomeAno = (string) ($extra['ano_letivo_nome'] ?? '');
                    $anoId = (int) ($extra['ano_letivo_id'] ?? 0);
                    $detalhes['estado_atividades'] = [
                        'excluidas' => count(array_filter($detalhes['atividades'], static fn(array $a): bool => ($a['status'] ?? '') === 'excluida')),
                        'concluidas' => count(array_filter($detalhes['atividades'], static fn(array $a): bool => ($a['status'] ?? '') === 'concluida')),
                        'ativas' => count(array_filter($detalhes['atividades'], static fn(array $a): bool => ($a['status'] ?? '') === 'ativa')),
                    ];
                    $qtdNovas = (int) $detalhes['estado_atividades']['ativas'];
                    if ($qtdNovas > 0) {
                        $detalhes['intro'] = NotificacaoHelper::introBaseNovasAtividadesAnoLetivo($qtdNovas);
                        $detalhes['informacao_curriculo'] = NotificacaoHelper::textoComplementoCurriculoSomente($qtdNovas, $nomeAno, $anoId);
                        $detalhes['mensagem'] = NotificacaoHelper::mensagemNovasAtividadesAnoLetivo($qtdNovas, $nomeAno, $anoId);
                    } else {
                        $detalhes['intro'] = NotificacaoHelper::introSomenteHistoricoNovasAtividadesAnoLetivo();
                        $detalhes['informacao_curriculo'] = NotificacaoHelper::textoComplementoCurriculoSemNovasPendentes($nomeAno, $anoId);
                        $detalhes['mensagem'] = NotificacaoHelper::mensagemSomenteHistoricoNovasAtividadesAnoLetivo($nomeAno, $anoId);
                    }
                    $detalhes['botao']['texto'] = 'Ver Atividades';
                    $detalhes['botao']['link'] = '/dash/atividades#section-ano-letivo';
                    $detalhes['botao']['icon'] = 'list';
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
                        $detalhes['atividades'] = $this->enriquecerStatusAtividadesNotificacao($atividades, $userId);
                        $grupoNome = trim((string) ($extra['grupo_nome'] ?? ''));
                        $disc = '';
                        try {
                            $disc = trim((string) (($atividades[0]['disciplina'] ?? '') ?: ($extra['disciplina'] ?? '')));
                        } catch (\Throwable $e) {
                            $disc = trim((string) ($extra['disciplina'] ?? ''));
                        }
                        $grupoNomeExtra = ($tipoNotif === 'nova_atividade_grupo' && $grupoNome !== '')
                            ? $grupoNome
                            : '';
                        $detalhes['intro'] = $this->introDetalheNovaAtividadeAluno(
                            $tipoNotif,
                            count($atividades),
                            $disc,
                            $grupoNomeExtra
                        );
                        $detalhes['botao']['texto'] = 'Ver atividades';
                        $detalhes['botao']['link'] = '/dash/atividades';
                        $detalhes['botao']['icon'] = 'list';
                    }
                }
            }

            if (in_array($tipoNotif, ['nova_atividade_individual', 'nova_atividade_grupo'], true)) {
                $temAtividadesPainel = isset($detalhes['atividades']) && is_array($detalhes['atividades']) && $detalhes['atividades'] !== [];
                if (!$temAtividadesPainel) {
                    $atribIdResolve = null;
                    if (($row['entidade_tipo'] ?? '') === 'atribuicao' && isset($row['entidade_id']) && (int) $row['entidade_id'] > 0) {
                        $atribIdResolve = (int) $row['entidade_id'];
                    }
                    if ($atribIdResolve === null || $atribIdResolve <= 0) {
                        $atribIdResolve = $this->extrairIdAtribuicaoDeLinkRelacionado(isset($row['link_relacionado']) ? (string) $row['link_relacionado'] : null);
                    }
                    if ($atribIdResolve !== null && $atribIdResolve > 0) {
                        $payloadResgate = $this->carregarPayloadNovaAtividadePorAtribuicao($atribIdResolve, (int) $userId);
                        if ($payloadResgate !== null && $payloadResgate['atividades'] !== []) {
                            $ativResgate = $payloadResgate['atividades'];
                            $detalhes['atividades'] = $this->enriquecerStatusAtividadesNotificacao($ativResgate, $userId);
                            $grupoNomeResgate = (string) ($payloadResgate['grupo_nome'] ?? '');
                            $discResgate = trim((string) (($ativResgate[0]['disciplina'] ?? '')));
                            $detalhes['intro'] = $this->introDetalheNovaAtividadeAluno(
                                $tipoNotif,
                                count($ativResgate),
                                $discResgate,
                                $tipoNotif === 'nova_atividade_grupo' ? $grupoNomeResgate : ''
                            );
                            $detalhes['botao']['texto'] = 'Ver atividades';
                            $detalhes['botao']['link'] = '/dash/atividades';
                            $detalhes['botao']['icon'] = 'list';
                        }
                    }
                }
            }

            $todosDetalhes[(string) $detalhes['id']] = $detalhes;
            if ($notificacaoSelecionadaId !== null && (int) $row['id'] === $notificacaoSelecionadaId) {
                $detalhesNotificacao = $detalhes;
            }
        }

        $html = $this->twig->render('notificacoes/index.html.twig', [
            'activeMenu' => 'notificacoes',
            'listaNotificacoes' => $listaNotificacoes,
            'detalhesNotificacao' => $detalhesNotificacao,
            'notificacaoSelecionadaId' => $notificacaoSelecionadaId,
            'todosDetalhes' => $todosDetalhes,
            'filtroNotificacoesAtivo' => $filtroNotificacoesAtivo,
            'esProfessorNotificacoes' => $isProfessor,
        ]);

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function marcarComoLida(Request $request, Response $response): Response
    {
        $userId = $this->getUserId($request);
        if ($userId === null) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Não autorizado']));
            return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
        }

        $queryParams = $request->getQueryParams();
        $notificacaoId = isset($queryParams['id']) ? (int) $queryParams['id'] : 0;
        if ($notificacaoId <= 0) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'ID da notificação não fornecido',
            ]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        try {
            $affected = $this->db->executeStatement(
                'UPDATE notificacoes SET lida = 1 WHERE id = ? AND destinatario_id = ? AND (lida IS NULL OR lida = 0)',
                [$notificacaoId, $userId]
            );

            if ($affected === 0) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => 'Notificação não encontrada ou já lida',
                ]));
                return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
            }

            $naoLidas = (int) $this->db->fetchOne(
                'SELECT COUNT(*) FROM notificacoes WHERE destinatario_id = ? AND (lida IS NULL OR lida = 0) AND arquivada_em IS NULL',
                [$userId]
            );
        } catch (\Throwable $e) {
            if ($this->isTableNotFound($e)) {
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Notificação marcada como lida',
                    'nao_lidas' => 0,
                ]));
                return $response->withHeader('Content-Type', 'application/json');
            }
            throw $e;
        }

        $response->getBody()->write(json_encode([
            'success' => true,
            'message' => 'Notificação marcada como lida',
            'nao_lidas' => $naoLidas,
        ]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    public function arquivar(Request $request, Response $response): Response
    {
        $userId = $this->getUserId($request);
        if ($userId === null) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Não autorizado']));
            return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
        }

        $queryParams = $request->getQueryParams();
        $notificacaoId = isset($queryParams['id']) ? (int) $queryParams['id'] : 0;
        if ($notificacaoId <= 0) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'ID da notificação não fornecido',
            ]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        try {
            $affected = $this->db->executeStatement(
                'UPDATE notificacoes SET arquivada_em = NOW(), lida = 1 WHERE id = ? AND destinatario_id = ? AND arquivada_em IS NULL',
                [$notificacaoId, $userId]
            );
            if ($affected === 0) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => 'Notificação não encontrada ou já arquivada',
                ]));
                return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
            }

            $naoLidas = (int) $this->db->fetchOne(
                'SELECT COUNT(*) FROM notificacoes WHERE destinatario_id = ? AND (lida IS NULL OR lida = 0) AND arquivada_em IS NULL',
                [$userId]
            );

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => 'Notificação arquivada',
                'nao_lidas' => $naoLidas,
            ]));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            if ($this->isTableNotFound($e)) {
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Notificação arquivada',
                    'nao_lidas' => 0,
                ]));
                return $response->withHeader('Content-Type', 'application/json');
            }
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Erro ao arquivar notificação',
            ]));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }
    }

    public function desarquivar(Request $request, Response $response): Response
    {
        $userId = $this->getUserId($request);
        if ($userId === null) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Não autorizado']));
            return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
        }

        $queryParams = $request->getQueryParams();
        $notificacaoId = isset($queryParams['id']) ? (int) $queryParams['id'] : 0;
        if ($notificacaoId <= 0) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'ID da notificação não fornecido',
            ]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        try {
            $affected = $this->db->executeStatement(
                'UPDATE notificacoes SET arquivada_em = NULL WHERE id = ? AND destinatario_id = ? AND arquivada_em IS NOT NULL',
                [$notificacaoId, $userId]
            );
            if ($affected === 0) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => 'Notificação não encontrada ou não arquivada',
                ]));
                return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
            }
            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => 'Notificação restaurada',
            ]));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Erro ao restaurar notificação',
            ]));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }
    }

    public function marcarTodasComoLidas(Request $request, Response $response): Response
    {
        $userId = $this->getUserId($request);
        if ($userId === null) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Não autorizado']));
            return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
        }

        try {
            $this->db->executeStatement(
                'UPDATE notificacoes SET lida = 1 WHERE destinatario_id = ? AND (lida IS NULL OR lida = 0) AND arquivada_em IS NULL',
                [$userId]
            );
        } catch (\Throwable $e) {
            if ($this->isTableNotFound($e)) {
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Todas as notificações foram marcadas como lidas',
                    'nao_lidas' => 0,
                ]));
                return $response->withHeader('Content-Type', 'application/json');
            }
            throw $e;
        }

        $response->getBody()->write(json_encode([
            'success' => true,
            'message' => 'Todas as notificações foram marcadas como lidas',
            'nao_lidas' => 0,
        ]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Disparo manual de e-mail para uma notificação específica do usuário autenticado.
     * Não cria gatilho automático; é apenas operação explícita.
     */
    public function enviarEmailManual(Request $request, Response $response): Response
    {
        $userId = $this->getUserId($request);
        if ($userId === null) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Não autorizado']));
            return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
        }

        $queryParams = $request->getQueryParams();
        $body = $request->getParsedBody();
        $notificacaoId = isset($queryParams['id']) ? (int) $queryParams['id'] : 0;
        if ($notificacaoId <= 0 && is_array($body) && isset($body['id'])) {
            $notificacaoId = (int) $body['id'];
        }
        if ($notificacaoId <= 0) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'ID da notificação é obrigatório.',
            ]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        $resultado = $this->notificationEmailService->enviarNotificacaoParaUsuario($notificacaoId, $userId);
        $statusCode = ($resultado['ok'] ?? false) ? 200 : (($resultado['status'] ?? '') === 'ignorado' ? 200 : 422);

        $response->getBody()->write(json_encode([
            'success' => (bool) ($resultado['ok'] ?? false),
            'status' => $resultado['status'] ?? 'erro',
            'message' => $resultado['mensagem'] ?? 'Falha ao enviar e-mail.',
        ]));
        return $response->withStatus($statusCode)->withHeader('Content-Type', 'application/json');
    }

    /**
     * Rota temporária para disparar e-mail de teste ao abrir no navegador.
     * URL da página: /dash/notificacoes/teste-email-crk
     * URL de disparo: /dash/notificacoes/teste-email-crk/enviar
     */
    public function paginaTesteEmailCrk(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $resultado = null;
        if (!empty($query['status'])) {
            $resultado = [
                'status' => (string) $query['status'],
                'message' => (string) ($query['message'] ?? ''),
                'tipo' => (string) ($query['tipo'] ?? ''),
            ];
        }

        $secaoRaw = strtolower(trim((string) ($query['secao'] ?? 'geral')));
        $secaoAtiva = in_array($secaoRaw, ['geral', 'aluno', 'professor'], true) ? $secaoRaw : 'geral';

        $tiposGeral = [
            ['id' => 'novidade_sistema', 'label' => 'Novidade do sistema', 'emailDesignCompleto' => true],
        ];
        $tiposAluno = [
            ['id' => 'resultado_atividade', 'label' => 'Resultado da atividade', 'emailDesignCompleto' => true],
            ['id' => 'novas_atividades_ano_letivo', 'label' => 'Novas atividades (ano letivo)', 'emailDesignCompleto' => true],
            ['id' => 'nova_atividade_individual', 'label' => 'Nova atividade (individual)', 'emailDesignCompleto' => true],
            ['id' => 'nova_atividade_grupo', 'label' => 'Nova atividade (grupo)', 'emailDesignCompleto' => true],
            ['id' => 'lembrete_atividade', 'label' => 'Lembrete de atividade', 'emailDesignCompleto' => true],
            ['id' => 'recomendacao_atividade', 'label' => 'Recomendação de atividade', 'emailDesignCompleto' => true],
            ['id' => 'novo_pedido_vinculo', 'label' => 'Conexão — novo pedido (e-mail como aluno)', 'emailDesignCompleto' => true, 'email_audience' => 'aluno'],
            ['id' => 'vinculo_aceito', 'label' => 'Conexão — vínculo aceite (e-mail como aluno)', 'emailDesignCompleto' => true, 'email_audience' => 'aluno'],
            ['id' => 'vinculo_removido', 'label' => 'Conexão — vínculo removido (e-mail como aluno)', 'emailDesignCompleto' => true, 'email_audience' => 'aluno'],
        ];
        $tiposProfessor = [
            ['id' => 'novo_pedido_vinculo', 'label' => 'Conexão — novo pedido (e-mail como professor)', 'emailDesignCompleto' => true, 'email_audience' => 'professor'],
            ['id' => 'vinculo_aceito', 'label' => 'Conexão — vínculo aceite (e-mail como professor)', 'emailDesignCompleto' => true, 'email_audience' => 'professor'],
            ['id' => 'vinculo_removido', 'label' => 'Conexão — vínculo removido (e-mail como professor)', 'emailDesignCompleto' => true, 'email_audience' => 'professor'],
            ['id' => 'atividade_respondida', 'label' => 'Atividade respondida (aluno)', 'emailDesignCompleto' => true],
            ['id' => 'grupo_atividade_concluida', 'label' => 'Grupo concluiu atividade', 'emailDesignCompleto' => true],
        ];

        $emailDestinoFixo = 'crkautza@gmail.com';

        $html = $this->twig->render('notificacoes/teste-email-crk.html.twig', [
            'activeMenu' => 'notificacoes',
            'emailDestinoFixo' => $emailDestinoFixo,
            'urlDisparo' => '/dash/notificacoes/teste-email-crk/enviar',
            'tiposGeral' => $tiposGeral,
            'tiposAluno' => $tiposAluno,
            'tiposProfessor' => $tiposProfessor,
            'resultado' => $resultado,
            'secaoAtiva' => $secaoAtiva,
        ]);

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function testeEmailCrk(Request $request, Response $response): Response
    {
        try {
            $params = $request->getQueryParams();
            $tipo = (string) (($params['tipo'] ?? 'resultado_atividade'));
            $secaoRaw = strtolower(trim((string) ($params['secao'] ?? 'geral')));
            $secaoRedirect = in_array($secaoRaw, ['geral', 'aluno', 'professor'], true) ? $secaoRaw : 'geral';
            $emailAudienceRaw = strtolower(trim((string) ($params['email_audience'] ?? '')));
            $emailAudience = in_array($emailAudienceRaw, ['aluno', 'professor'], true) ? $emailAudienceRaw : '';
            $tiposVinculoTeste = ['novo_pedido_vinculo', 'vinculo_aceito', 'vinculo_removido'];
            $tiposPermitidos = [
                'resultado_atividade',
                'novas_atividades_ano_letivo',
                'novidade_sistema',
                'novo_pedido_vinculo',
                'vinculo_aceito',
                'vinculo_removido',
                'recomendacao_atividade',
                'nova_atividade_individual',
                'nova_atividade_grupo',
                'lembrete_atividade',
                'atividade_respondida',
                'grupo_atividade_concluida',
            ];
            if (!in_array($tipo, $tiposPermitidos, true)) {
                $tipo = 'resultado_atividade';
            }

            $emailDestinoFixo = 'crkautza@gmail.com';
            $usuarioOpt = $this->db->fetchAssociative(
                'SELECT nome_completo FROM usuarios WHERE email = ? LIMIT 1',
                [$emailDestinoFixo]
            );
            $nomeDestinatarioExibicao = ($usuarioOpt !== false && trim((string) ($usuarioOpt['nome_completo'] ?? '')) !== '')
                ? trim((string) $usuarioOpt['nome_completo'])
                : 'Destinatário de teste';

            $agora = date('Y-m-d H:i:s');
            $mensagem = 'Teste de envio de e-mail executado em ' . $agora;
            $linkRelacionado = '/dash/notificacoes';
            $dadosExtra = [
                'remetente_nome' => 'Sistema Mini Passageiros',
                'tempo_relativo' => 'agora',
            ];

            switch ($tipo) {
                case 'resultado_atividade':
                    $mensagem = 'Voce obteve 86/100 na atividade "Operacoes Basicas".';
                    $dadosExtra = [
                        'atividade_titulo' => 'Operacoes Basicas',
                        'resultado' => [
                            'pontuacao' => 86,
                            'total' => 100,
                            'percentagem' => 86,
                            'questoesCorretas' => 17,
                            'questoesTotal' => 20,
                            'tempoGasto' => '08m 12s',
                        ],
                    ];
                    break;
                case 'novas_atividades_ano_letivo':
                    $mensagem = 'Foram disponibilizadas novas atividades para o teu ano letivo.';
                    $linkRelacionado = '/dash/atividades#section-ano-letivo';
                    $dadosExtra = [
                        'ano_letivo_id' => 1,
                        'ano_letivo_nome' => '8o ano',
                        'atividades' => [
                            ['id' => 99991, 'titulo' => 'Fracoes e Decimais', 'disciplina' => 'Matematica', 'descricao' => 'Resolver 10 exercicios.'],
                            ['id' => 99992, 'titulo' => 'Leitura e Interpretacao', 'disciplina' => 'Portugues', 'descricao' => 'Interpretar texto curto.'],
                        ],
                    ];
                    break;
                case 'novidade_sistema':
                    $mensagem = 'Esta funcionalidade está disponível agora mesmo! Explora a secção de Professores para começar.';
                    $linkRelacionado = '/dash/professores';
                    $dadosExtra = [
                        'funcionalidade' => [
                            'titulo' => 'Conexão com Tutor',
                            'descricao' => 'Agora podes conectar-te diretamente com professores para receber orientação personalizada e treinar os teus conhecimentos sobre segurança rodoviária.',
                            'beneficios' => [
                                'Recebe recomendações personalizadas de atividades',
                                'Conecta-te com professores especializados',
                                'Acompanha o teu progresso com orientação profissional',
                            ],
                        ],
                        'intro' => 'Temos o prazer de anunciar uma nova funcionalidade que vai melhorar a tua experiência de aprendizagem!',
                        'remetente' => 'Equipa Mini Passageiros',
                        'botao' => [
                            'texto' => 'Explorar Funcionalidade',
                            'link' => '/dash/professores',
                        ],
                    ];
                    break;
                case 'novo_pedido_vinculo':
                    $mensagem = 'Um professor enviou um pedido de vinculo.';
                    $linkRelacionado = '/dash/professores';
                    break;
                case 'vinculo_aceito':
                    $mensagem = 'O professor aceitou o teu pedido de vinculo.';
                    $linkRelacionado = '/dash/professores';
                    break;
                case 'vinculo_removido':
                    $mensagem = 'Uma conexão foi desfeita';
                    $linkRelacionado = '/vinculos';
                    break;
                case 'recomendacao_atividade':
                    $mensagem = 'Recebeste uma recomendacao de atividade.';
                    $linkRelacionado = '/dash/atividades';
                    break;
                case 'nova_atividade_individual':
                    $mensagem = 'Nova atividade atribuída: Operações Básicas';
                    $linkRelacionado = '/atribuicoes/0';
                    $dadosExtra = [
                        'atividade_id' => 1,
                        'atividade_titulo' => 'Operações Básicas',
                        'disciplina' => 'Matemática',
                        'descricao' => 'Resolver exercícios de revisão.',
                        'atividades' => [
                            [
                                'id' => 1,
                                'titulo' => 'Operações Básicas',
                                'disciplina' => 'Matemática',
                                'descricao' => 'Resolver exercícios de revisão.',
                            ],
                        ],
                    ];
                    break;
                case 'nova_atividade_grupo':
                    $mensagem = 'Nova atividade atribuída ao grupo: Leitura em voz alta';
                    $linkRelacionado = '/atribuicoes/0';
                    $dadosExtra = [
                        'grupo_nome' => 'Turma A',
                        'atividades' => [
                            [
                                'id' => 2,
                                'titulo' => 'Leitura em voz alta',
                                'disciplina' => 'Português',
                                'descricao' => 'Prática de fluência.',
                            ],
                        ],
                    ];
                    break;
                case 'lembrete_atividade':
                    $mensagem = 'Lembrete: tens uma atividade pendente — Operações Básicas';
                    $linkRelacionado = '/atribuicoes';
                    break;
                case 'atividade_respondida':
                    $mensagem = 'Atividade respondida por um aluno';
                    $linkRelacionado = '/atribuicoes/0/respostas';
                    $dadosExtra = [
                        'resultado' => [
                            'pontuacao' => 85,
                            'total' => 100,
                            'percentagem' => 85,
                            'questoesCorretas' => 17,
                            'questoesTotal' => 20,
                            'tempoGasto' => '12 minutos',
                            'tempoLabel' => 'Tempo gasto',
                        ],
                    ];
                    break;
                case 'grupo_atividade_concluida':
                    $mensagem = 'Todos os alunos concluíram a atividade do grupo.';
                    $linkRelacionado = '/atribuicoes/0/respostas';
                    $dadosExtra = [
                        'grupo_id' => 1,
                        'grupo_nome' => 'Turma A',
                        'atividade_id' => 2,
                        'atividade_titulo' => 'Leitura em voz alta',
                        'total_alunos' => 4,
                        'atividades' => [
                            ['titulo' => 'Cruzamentos em equipa', 'disciplina' => 'Cidadania', 'descricao' => ''],
                            ['titulo' => 'Sinais e prioridades', 'disciplina' => 'Cidadania', 'descricao' => ''],
                            ['titulo' => 'Revisão em grupo', 'disciplina' => 'Cidadania', 'descricao' => ''],
                        ],
                    ];
                    break;
            }

            $atribuicaoIdTeste = null;
            try {
                $aid = $this->db->fetchOne('SELECT id FROM atividades_atribuidas ORDER BY id DESC LIMIT 1');
                if ($aid !== false && $aid !== null) {
                    $atribuicaoIdTeste = (int) $aid;
                }
            } catch (\Throwable $e) {
            }
            if ($atribuicaoIdTeste !== null && $atribuicaoIdTeste > 0) {
                if (in_array($tipo, ['nova_atividade_individual', 'nova_atividade_grupo'], true)) {
                    $linkRelacionado = '/atribuicoes/' . $atribuicaoIdTeste;
                }
                if ($tipo === 'lembrete_atividade') {
                    $linkRelacionado = '/atribuicoes';
                }
                if (in_array($tipo, ['atividade_respondida', 'grupo_atividade_concluida'], true)) {
                    $linkRelacionado = '/atribuicoes/' . $atribuicaoIdTeste . '/respostas';
                }
            }

            $professorIdTeste = null;
            $alunoIdTeste = null;
            $entidadeIdRecomendacao = null;
            $tiposComRemetenteProfessor = [
                'recomendacao_atividade',
                'nova_atividade_individual',
                'nova_atividade_grupo',
                'lembrete_atividade',
            ];
            if (in_array($tipo, $tiposComRemetenteProfessor, true)) {
                try {
                    $pid = $this->db->fetchOne(
                        "SELECT u.id
                         FROM usuarios u
                         LEFT JOIN perfis_professores pp ON pp.usuario_id = u.id
                         LEFT JOIN disciplinas d ON d.id = pp.disciplinas_ensinadas
                         WHERE u.tipo_usuario = 'professor'
                         ORDER BY CASE WHEN d.nome IS NULL OR TRIM(d.nome) = '' THEN 1 ELSE 0 END ASC, u.id ASC
                         LIMIT 1"
                    );
                    if ($pid !== false && $pid !== null) {
                        $professorIdTeste = (int) $pid;
                    }
                } catch (\Throwable $e) {
                }
            }
            if (
                $tipo === 'atividade_respondida'
                || (in_array($tipo, $tiposVinculoTeste, true) && $emailAudience === 'professor')
            ) {
                try {
                    $alunoRow = $this->db->fetchOne(
                        "SELECT id FROM usuarios WHERE tipo_usuario = 'aluno' ORDER BY id ASC LIMIT 1"
                    );
                    if ($alunoRow !== false && $alunoRow !== null) {
                        $alunoIdTeste = (int) $alunoRow;
                    }
                } catch (\Throwable $e) {
                }
            }
            if (in_array($tipo, $tiposVinculoTeste, true) && $emailAudience !== 'professor') {
                try {
                    $pid = $this->db->fetchOne(
                        "SELECT u.id
                         FROM usuarios u
                         LEFT JOIN perfis_professores pp ON pp.usuario_id = u.id
                         LEFT JOIN disciplinas d ON d.id = pp.disciplinas_ensinadas
                         WHERE u.tipo_usuario = 'professor'
                         ORDER BY CASE WHEN d.nome IS NULL OR TRIM(d.nome) = '' THEN 1 ELSE 0 END ASC, u.id ASC
                         LIMIT 1"
                    );
                    if ($pid !== false && $pid !== null) {
                        $professorIdTeste = (int) $pid;
                    }
                } catch (\Throwable $e) {
                }
            }
            if ($tipo === 'recomendacao_atividade') {
                try {
                    $aid = $this->db->fetchOne('SELECT id FROM atividades LIMIT 1');
                    if ($aid !== false && $aid !== null) {
                        $entidadeIdRecomendacao = (int) $aid;
                    }
                } catch (\Throwable $e) {
                }
            }

            $rowLinha = [
                'tipo_notificacao' => $tipo,
                'mensagem' => $mensagem,
                'link_relacionado' => $linkRelacionado,
                'dados_extra' => json_encode($dadosExtra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'criado_em' => $agora,
            ];
            if ($tipo === 'atividade_respondida' && $alunoIdTeste !== null && $alunoIdTeste > 0) {
                $rowLinha['remetente_id'] = $alunoIdTeste;
            } elseif (in_array($tipo, $tiposVinculoTeste, true)) {
                if ($emailAudience === 'professor' && $alunoIdTeste !== null && $alunoIdTeste > 0) {
                    $rowLinha['remetente_id'] = $alunoIdTeste;
                } elseif ($professorIdTeste !== null && $professorIdTeste > 0) {
                    $rowLinha['remetente_id'] = $professorIdTeste;
                }
            } elseif (
                $professorIdTeste !== null && $professorIdTeste > 0
                && in_array($tipo, $tiposComRemetenteProfessor, true)
            ) {
                $rowLinha['remetente_id'] = $professorIdTeste;
            }
            if ($tipo === 'recomendacao_atividade' && $entidadeIdRecomendacao !== null && $entidadeIdRecomendacao > 0) {
                $rowLinha['entidade_tipo'] = 'atividade';
                $rowLinha['entidade_id'] = $entidadeIdRecomendacao;
            }
            if (
                $atribuicaoIdTeste !== null && $atribuicaoIdTeste > 0
                && in_array(
                    $tipo,
                    ['nova_atividade_individual', 'nova_atividade_grupo', 'lembrete_atividade', 'atividade_respondida', 'grupo_atividade_concluida'],
                    true
                )
            ) {
                $rowLinha['entidade_tipo'] = 'atribuicao';
                $rowLinha['entidade_id'] = $atribuicaoIdTeste;
            }
            if (in_array($tipo, $tiposVinculoTeste, true)) {
                try {
                    $vid = $this->db->fetchOne('SELECT id FROM vinculos_tutor_aprendiz ORDER BY id DESC LIMIT 1');
                    if ($vid !== false && $vid !== null) {
                        $rowLinha['entidade_tipo'] = 'vinculo';
                        $rowLinha['entidade_id'] = (int) $vid;
                    }
                } catch (\Throwable $e) {
                }
            }

            $resultado = $this->notificationEmailService->enviarEmailNotificacaoTestePainel(
                $emailDestinoFixo,
                $nomeDestinatarioExibicao,
                $rowLinha
            );
            $status = (string) ($resultado['status'] ?? 'erro');
            $msg = (string) ($resultado['mensagem'] ?? 'Falha ao enviar e-mail.');
            $redirectTeste = '/dash/notificacoes/teste-email-crk?status=' . urlencode($status)
                . '&tipo=' . urlencode($tipo)
                . '&message=' . urlencode($msg)
                . '&secao=' . urlencode($secaoRedirect);
            if ($emailAudience !== '') {
                $redirectTeste .= '&email_audience=' . urlencode($emailAudience);
            }

            return $response
                ->withHeader('Location', $redirectTeste)
                ->withStatus(302);
        } catch (\Throwable $e) {
            $paramsCatch = $request->getQueryParams();
            $secaoCatchRaw = strtolower(trim((string) ($paramsCatch['secao'] ?? 'geral')));
            $secaoCatch = in_array($secaoCatchRaw, ['geral', 'aluno', 'professor'], true) ? $secaoCatchRaw : 'geral';

            return $response
                ->withHeader(
                    'Location',
                    '/dash/notificacoes/teste-email-crk?status=erro&message=' . urlencode('Falha ao executar teste de e-mail: ' . $e->getMessage())
                    . '&secao=' . urlencode($secaoCatch)
                )
                ->withStatus(302);
        }
    }

    /**
     * Ao abrir o painel: remove do payload «novas_atividades_ano_letivo» tudo o que não está «ativa»
     * para este aluno (concluídas/excluídas deixam de partilhar o mesmo pacote que «novas»).
     */
    private function sanearTodosNovasAtividadesPayloadNaBase(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        try {
            $ids = $this->db->fetchFirstColumn(
                'SELECT id FROM notificacoes WHERE tipo_notificacao = ? AND destinatario_id = ?',
                ['novas_atividades_ano_letivo', $userId]
            );
        } catch (\Throwable $e) {
            if ($this->isTableNotFound($e)) {
                return;
            }
            throw $e;
        }

        foreach ($ids as $nid) {
            $nid = (int) $nid;
            if ($nid <= 0) {
                continue;
            }

            $row = $this->db->fetchAssociative(
                'SELECT id, dados_extra FROM notificacoes WHERE id = ? AND destinatario_id = ?',
                [$nid, $userId]
            );
            if ($row === false || empty($row['dados_extra'])) {
                continue;
            }

            $raw = $row['dados_extra'];
            $extra = is_string($raw) ? json_decode($raw, true) : $raw;
            if (!is_array($extra) || empty($extra['atividades']) || !is_array($extra['atividades'])) {
                continue;
            }

            $enriched = $this->enriquecerStatusAtividadesNotificacao($extra['atividades'], $userId);
            NotificacaoHelper::persistirPayloadNovasApenasAtividadesAtivas(
                $this->db,
                $nid,
                $userId,
                $enriched,
                $extra
            );
        }
    }

    /**
     * @param array<int, int|bool> $atribuicaoIds chaves são ids de atividades_atribuidas
     * @return array<int, int> id da atribuição => grupo_id (0 se atribuição individual)
     */
    private function buscarGrupoIdPorAtribuicaoIds(array $atribuicaoIds): array
    {
        if ($atribuicaoIds === []) {
            return [];
        }
        $ids = array_keys($atribuicaoIds);
        try {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $found = $this->db->fetchAllAssociative(
                "SELECT id, COALESCE(grupo_id, 0) AS grupo_id FROM atividades_atribuidas WHERE id IN ($placeholders)",
                $ids
            );
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($found as $r) {
            $out[(int) $r['id']] = (int) $r['grupo_id'];
        }

        return $out;
    }

    /**
     * Chave do separador na lista: no professor, «Alunos» / «Grupos» / «Atividades» / «Sistema»;
     * no aluno coincide com a categoria (atividades, professores, sistema).
     *
     * @param array<int, int> $grupoIdPorAtribuicaoId
     */
    private function chaveSeparadorListaNotificacao(
        bool $isProfessor,
        string $tipoNotif,
        string $categoria,
        ?string $entidadeTipo,
        int $entidadeId,
        array $grupoIdPorAtribuicaoId
    ): string {
        if (!$isProfessor) {
            return $categoria;
        }
        if ($categoria === 'sistema') {
            return 'sistema';
        }
        if ($categoria === 'professores') {
            return 'alunos';
        }
        if ($tipoNotif === 'atividade_respondida') {
            if ($entidadeTipo === 'atribuicao' && $entidadeId > 0) {
                $gid = $grupoIdPorAtribuicaoId[$entidadeId] ?? 0;

                return $gid > 0 ? 'grupos' : 'alunos';
            }

            return 'alunos';
        }

        if ($tipoNotif === 'grupo_atividade_concluida') {
            return 'grupos';
        }

        return 'atividades';
    }
}
