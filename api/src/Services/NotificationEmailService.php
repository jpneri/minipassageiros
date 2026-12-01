<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Services;

use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Config\App;
use MiniPassageiros\Api\Helpers\EmailEnderecoResolver;
use MiniPassageiros\Api\Helpers\NotificacaoHelper;
use MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper;
use PHPMailer\PHPMailer\Exception as PhpMailerException;
use PHPMailer\PHPMailer\PHPMailer;
use Twig\Environment;

final class NotificationEmailService
{
    private Connection $db;
    private Environment $twig;
    private ?EmailEnderecoResolver $resolver = null;

    public function __construct(Connection $db, Environment $twig)
    {
        $this->db = $db;
        $this->twig = $twig;
    }

    /**
     * Resolver lazy: 1 instância por serviço, partilhando cache entre chamadas.
     * Útil para envios em lote (broadcast de novidade_sistema, lembretes diários).
     */
    private function resolver(): EmailEnderecoResolver
    {
        if ($this->resolver === null) {
            $this->resolver = new EmailEnderecoResolver($this->db);
        }
        return $this->resolver;
    }

    /**
     * Carrega preferências de notificação a usar para um envio de email.
     *
     * Regra (Fase 2): se o destinatário é um aluno-criança (tutor_id IS NOT NULL),
     * as preferências de canal-email passam a ser as do **tutor** — é ele que
     * recebe efectivamente o email, logo é dele a decisão de opt-out.
     * Para os restantes (tutor directo, professor, admin, aluno legado), usa
     * as próprias.
     */
    private function carregarPreferenciasParaEmail(int $usuarioId): string
    {
        $row = $this->db->fetchAssociative(
            'SELECT tutor_id, preferencias_json FROM usuarios WHERE id = ? LIMIT 1',
            [$usuarioId]
        );
        if ($row === false) {
            return '';
        }
        $tutorId = isset($row['tutor_id']) ? (int) $row['tutor_id'] : 0;
        if ($tutorId > 0) {
            $tutorPrefs = $this->db->fetchOne(
                'SELECT preferencias_json FROM usuarios WHERE id = ? LIMIT 1',
                [$tutorId]
            );
            return (string) ($tutorPrefs ?: '');
        }
        return (string) ($row['preferencias_json'] ?? '');
    }

    public function enviarNotificacaoParaUsuario(int $notificacaoId, int $usuarioId): array
    {
        if ($notificacaoId <= 0 || $usuarioId <= 0) {
            return ['ok' => false, 'status' => 'erro', 'mensagem' => 'Parâmetros inválidos.'];
        }

        $row = $this->db->fetchAssociative(
            'SELECT * FROM notificacoes WHERE id = ? AND destinatario_id = ? LIMIT 1',
            [$notificacaoId, $usuarioId]
        );
        if ($row === false) {
            return ['ok' => false, 'status' => 'erro', 'mensagem' => 'Notificação não encontrada.'];
        }

        // Fase 2: usa o resolver para obter o endereço real (tutor, se este
        // utilizador for um aluno-criança). Evita tentar entregar em emails
        // sintéticos do tipo aluno-XXXXXX@minipassageiros.local.
        $envio = $this->resolver()->paraEnvio($usuarioId);
        if ($envio === null) {
            return ['ok' => false, 'status' => 'erro', 'mensagem' => 'Utilizador sem e-mail válido.'];
        }
        $emailDestino = (string) $envio['email'];
        $nomeDestinatario = (string) $envio['nome'];

        $tipo = (string) ($row['tipo_notificacao'] ?? '');
        $prefsParaEmail = $this->carregarPreferenciasParaEmail($usuarioId);
        if (!$this->podeEnviarPorPreferencia($tipo, $prefsParaEmail)) {
            $this->registrarLogEnvio((int) $row['id'], $usuarioId, $emailDestino, 'ignorado', 'Canal e-mail desativado nas preferências.');
            return ['ok' => false, 'status' => 'ignorado', 'mensagem' => 'E-mail desativado nas preferências do utilizador.'];
        }

        $detalhes = $this->buildDetalhesEmail($row);
        $contexto = $this->buildTemplateContext($row, $detalhes, $nomeDestinatario, $envio);

        try {
            $html = $this->twig->render('emails/notificacoes/base.html.twig', $contexto);
            $texto = $this->toPlainText($html);
            $assunto = (string) ($contexto['assunto'] ?? 'Nova notificação - Mini Passageiros');

            $assetsInline = isset($contexto['_inline_assets']) && is_array($contexto['_inline_assets'])
                ? $contexto['_inline_assets']
                : [];
            $resultadoEnvio = $this->enviarHtmlMail($emailDestino, $assunto, $html, $texto, $assetsInline);
            if (!$resultadoEnvio['ok']) {
                $this->registrarLogEnvio((int) $row['id'], $usuarioId, $emailDestino, 'erro', (string) $resultadoEnvio['mensagem']);
                return ['ok' => false, 'status' => 'erro', 'mensagem' => (string) $resultadoEnvio['mensagem']];
            }
        } catch (\Throwable $e) {
            $this->registrarLogEnvio((int) $row['id'], $usuarioId, $emailDestino, 'erro', 'Erro ao renderizar/enviar e-mail: ' . $e->getMessage());
            return ['ok' => false, 'status' => 'erro', 'mensagem' => 'Falha ao preparar envio de e-mail.'];
        }

        $this->registrarLogEnvio((int) $row['id'], $usuarioId, $emailDestino, 'enviado', null);

        return ['ok' => true, 'status' => 'enviado', 'mensagem' => 'E-mail enviado com sucesso.'];
    }

    /**
     * E-mail sem linha em `notificacoes` (ex.: plataforma desligada, e-mail ligado).
     *
     * @param array<string, mixed> $row Chaves como em `notificacoes`: tipo_notificacao, mensagem, link_relacionado, dados_extra, remetente_id, entidade_tipo, entidade_id
     * @return array{ok: bool, status: string, mensagem: string}
     */
    public function enviarEmailComLinhaSintetica(int $usuarioId, array $row): array
    {
        if ($usuarioId <= 0) {
            return ['ok' => false, 'status' => 'erro', 'mensagem' => 'Parâmetros inválidos.'];
        }
        $tipoLinha = (string) ($row['tipo_notificacao'] ?? '');
        if ($tipoLinha === '') {
            return ['ok' => false, 'status' => 'erro', 'mensagem' => 'tipo_notificacao em falta.'];
        }

        // Fase 2: resolver redirecciona aluno-criança para email do tutor.
        $envio = $this->resolver()->paraEnvio($usuarioId);
        if ($envio === null) {
            return ['ok' => false, 'status' => 'erro', 'mensagem' => 'Utilizador sem e-mail válido.'];
        }
        $emailDestino = (string) $envio['email'];
        $nomeDestinatario = (string) $envio['nome'];

        $prefs = $this->carregarPreferenciasParaEmail($usuarioId);
        if (!PreferenciasUsuarioHelper::podeNotificarEmailPorTipo($tipoLinha, $prefs)) {
            $this->registrarLogEnvio(0, $usuarioId, $emailDestino, 'ignorado', 'Canal e-mail desativado nas preferências (envio sintético).');
            return ['ok' => false, 'status' => 'ignorado', 'mensagem' => 'E-mail desativado nas preferências do utilizador.'];
        }

        $rowNorm = $row;
        if (isset($rowNorm['dados_extra']) && is_array($rowNorm['dados_extra'])) {
            $enc = json_encode($rowNorm['dados_extra'], JSON_UNESCAPED_UNICODE);
            $rowNorm['dados_extra'] = $enc !== false ? $enc : '';
        }

        $detalhes = $this->buildDetalhesEmail($rowNorm);
        $contexto = $this->buildTemplateContext($rowNorm, $detalhes, $nomeDestinatario, $envio);

        try {
            $html = $this->twig->render('emails/notificacoes/base.html.twig', $contexto);
            $texto = $this->toPlainText($html);
            $assunto = (string) ($contexto['assunto'] ?? 'Nova notificação - Mini Passageiros');

            $assetsInline = isset($contexto['_inline_assets']) && is_array($contexto['_inline_assets'])
                ? $contexto['_inline_assets']
                : [];
            $resultadoEnvio = $this->enviarHtmlMail($emailDestino, $assunto, $html, $texto, $assetsInline);
            if (!$resultadoEnvio['ok']) {
                $this->registrarLogEnvio(0, $usuarioId, $emailDestino, 'erro', (string) $resultadoEnvio['mensagem']);
                return ['ok' => false, 'status' => 'erro', 'mensagem' => (string) $resultadoEnvio['mensagem']];
            }
        } catch (\Throwable $e) {
            $this->registrarLogEnvio(0, $usuarioId, $emailDestino, 'erro', 'Erro ao renderizar/enviar e-mail: ' . $e->getMessage());
            return ['ok' => false, 'status' => 'erro', 'mensagem' => 'Falha ao preparar envio de e-mail.'];
        }

        $this->registrarLogEnvio(0, $usuarioId, $emailDestino, 'enviado', null);

        return ['ok' => true, 'status' => 'enviado', 'mensagem' => 'E-mail enviado com sucesso.'];
    }

    /**
     * E-mail transacional de recuperação de palavra-passe (ignora preferências de notificação).
     *
     * @return array{ok: bool, status: string, mensagem: string}
     */
    public function enviarRecuperacaoPalavraPasse(int $usuarioId, string $resetUrl): array
    {
        if ($usuarioId <= 0 || trim($resetUrl) === '') {
            return ['ok' => false, 'status' => 'erro', 'mensagem' => 'Parâmetros inválidos.'];
        }

        $destinatario = $this->db->fetchAssociative(
            'SELECT id, nome_completo, email FROM usuarios WHERE id = ? LIMIT 1',
            [$usuarioId]
        );
        if ($destinatario === false || empty($destinatario['email'])) {
            return ['ok' => false, 'status' => 'erro', 'mensagem' => 'Utilizador sem e-mail válido.'];
        }

        $config = App::getConfig();
        $logoUrl = trim((string) (getenv('MAIL_LOGO_URL') ?: ''));
        if ($logoUrl === '') {
            $appUrl = rtrim((string) ($config['app']['url'] ?? ''), '/');
            $logoUrl = ($appUrl !== '' ? $appUrl : MP_APP_URL) . '/assets/img/logo.svg';
        }

        $nome = trim((string) ($destinatario['nome_completo'] ?? ''));
        $primeiroNome = $nome !== '' ? explode(' ', $nome)[0] : '';

        $html = $this->twig->render('emails/password-reset.html.twig', [
            'assunto' => 'Redefinir a tua palavra-passe — Mini Passageiros',
            'preview_text' => 'Link para redefinir a tua palavra-passe no Mini Passageiros (válido 1 hora).',
            'logo_url' => $logoUrl,
            'reset_url' => $resetUrl,
            'nome_destinatario' => $primeiroNome,
        ]);
        $texto = $this->toPlainText($html);
        $assunto = 'Redefinir a tua palavra-passe — Mini Passageiros';

        $resultadoEnvio = $this->enviarHtmlMail((string) $destinatario['email'], $assunto, $html, $texto);
        if (!$resultadoEnvio['ok']) {
            $this->registrarLogEnvio(0, $usuarioId, (string) $destinatario['email'], 'erro', (string) $resultadoEnvio['mensagem']);

            return ['ok' => false, 'status' => 'erro', 'mensagem' => (string) $resultadoEnvio['mensagem']];
        }

        $this->registrarLogEnvio(0, $usuarioId, (string) $destinatario['email'], 'enviado', 'password_reset');

        return ['ok' => true, 'status' => 'enviado', 'mensagem' => 'E-mail enviado com sucesso.'];
    }

    /**
     * Notifica a equipa de suporte sobre um novo reporte.
     *
     * @param array<string, mixed> $reportRow
     * @param array<string, mixed> $contexto
     *
     * @return array{ok: bool, status: string, mensagem: string}
     */
    public function enviarReporteSuporteEquipa(array $reportRow, array $contexto): array
    {
        $destino = trim((string) (getenv('SUPPORT_EMAIL') ?: ($_ENV['SUPPORT_EMAIL'] ?? '')));
        if ($destino === '') {
            $destino = 'suporte@minipassageiros.pt';
        }

        $referencia = (string) ($reportRow['referencia'] ?? '');
        $assuntoReport = trim((string) ($reportRow['assunto'] ?? ''));
        $assunto = '[Suporte] ' . $referencia . ' — ' . $assuntoReport;

        $logoUrl = $this->resolveLogoUrl();
        $html = $this->twig->render('emails/support-report-staff.html.twig', [
            'assunto' => $assunto,
            'preview_text' => 'Novo reporte ' . $referencia . ' — ' . $assuntoReport,
            'logo_url' => $logoUrl,
            'report' => $reportRow,
            'contexto' => $contexto,
        ]);
        $texto = $this->toPlainText($html);

        $resultadoEnvio = $this->enviarHtmlMail($destino, $assunto, $html, $texto);
        $usuarioId = (int) ($reportRow['usuario_id'] ?? 0);
        if (!$resultadoEnvio['ok']) {
            $this->registrarLogEnvio(0, $usuarioId, $destino, 'erro', (string) $resultadoEnvio['mensagem']);

            return ['ok' => false, 'status' => 'erro', 'mensagem' => (string) $resultadoEnvio['mensagem']];
        }

        $this->registrarLogEnvio(0, $usuarioId, $destino, 'enviado', 'support_report_staff');

        return ['ok' => true, 'status' => 'enviado', 'mensagem' => 'E-mail enviado com sucesso.'];
    }

    /**
     * Confirma ao utilizador (ou tutor, se perfil-criança) que o reporte foi recebido.
     *
     * @return array{ok: bool, status: string, mensagem: string}
     */
    public function enviarConfirmacaoReporteUtilizador(int $usuarioId, string $referencia, string $assuntoReport, string $tipoLabel): array
    {
        if ($usuarioId <= 0 || trim($referencia) === '') {
            return ['ok' => false, 'status' => 'erro', 'mensagem' => 'Parâmetros inválidos.'];
        }

        $endereco = $this->resolver()->paraEnvio($usuarioId);
        if ($endereco === null || trim((string) ($endereco['email'] ?? '')) === '') {
            return ['ok' => false, 'status' => 'erro', 'mensagem' => 'Utilizador sem e-mail válido.'];
        }

        $nome = trim((string) ($endereco['nome'] ?? ''));
        $primeiroNome = $nome !== '' ? explode(' ', $nome)[0] : '';
        $logoUrl = $this->resolveLogoUrl();
        $assunto = 'Recebemos o teu reporte — ' . $referencia;

        $html = $this->twig->render('emails/support-report-confirmation.html.twig', [
            'assunto' => $assunto,
            'preview_text' => 'O teu reporte ' . $referencia . ' foi recebido pela equipa Mini Passageiros.',
            'logo_url' => $logoUrl,
            'nome_destinatario' => $primeiroNome,
            'referencia' => $referencia,
            'assunto_report' => $assuntoReport,
            'tipo_label' => $tipoLabel,
            'redirecionado' => !empty($endereco['redirecionado']),
            'filho_nome' => $endereco['filho_nome'] ?? null,
        ]);
        $texto = $this->toPlainText($html);

        $emailDestino = (string) $endereco['email'];
        $resultadoEnvio = $this->enviarHtmlMail($emailDestino, $assunto, $html, $texto);
        if (!$resultadoEnvio['ok']) {
            $this->registrarLogEnvio(0, $usuarioId, $emailDestino, 'erro', (string) $resultadoEnvio['mensagem']);

            return ['ok' => false, 'status' => 'erro', 'mensagem' => (string) $resultadoEnvio['mensagem']];
        }

        $this->registrarLogEnvio(0, $usuarioId, $emailDestino, 'enviado', 'support_report_confirmation');

        return ['ok' => true, 'status' => 'enviado', 'mensagem' => 'E-mail enviado com sucesso.'];
    }

    private function resolveLogoUrl(): string
    {
        $logoUrl = trim((string) (getenv('MAIL_LOGO_URL') ?: ''));
        if ($logoUrl !== '') {
            return $logoUrl;
        }

        $config = App::getConfig();
        $appUrl = rtrim((string) ($config['app']['url'] ?? ''), '/');

        return ($appUrl !== '' ? $appUrl : MP_APP_URL) . '/assets/img/logo.svg';
    }

    /**
     * Rota de teste do painel: envia HTML para um e-mail fixo sem exigir utilizador na BD e sem consultar preferências.
     *
     * @param array<string, mixed> $rowLinha Campos como em `notificacoes` (ex.: tipo_notificacao, mensagem, link_relacionado, dados_extra, remetente_id, entidade_tipo, entidade_id, criado_em).
     *
     * @return array{ok: bool, status: string, mensagem: string}
     */
    public function enviarEmailNotificacaoTestePainel(string $emailDestino, string $nomeDestinatarioExibicao, array $rowLinha): array
    {
        $emailDestino = trim($emailDestino);
        if ($emailDestino === '') {
            return ['ok' => false, 'status' => 'erro', 'mensagem' => 'E-mail de destino em falta.'];
        }
        $tipoLinha = (string) ($rowLinha['tipo_notificacao'] ?? '');
        if ($tipoLinha === '') {
            return ['ok' => false, 'status' => 'erro', 'mensagem' => 'tipo_notificacao em falta.'];
        }

        $rowNorm = $rowLinha;
        if (!isset($rowNorm['criado_em'])) {
            $rowNorm['criado_em'] = date('Y-m-d H:i:s');
        }
        if (isset($rowNorm['dados_extra']) && is_array($rowNorm['dados_extra'])) {
            $enc = json_encode($rowNorm['dados_extra'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $rowNorm['dados_extra'] = $enc !== false ? $enc : '';
        }

        try {
            $detalhes = $this->buildDetalhesEmail($rowNorm);
            $nome = trim($nomeDestinatarioExibicao) !== '' ? trim($nomeDestinatarioExibicao) : 'Destinatário de teste';
            $contexto = $this->buildTemplateContext($rowNorm, $detalhes, $nome);

            $html = $this->twig->render('emails/notificacoes/base.html.twig', $contexto);
            $texto = $this->toPlainText($html);
            $assunto = (string) ($contexto['assunto'] ?? 'Nova notificação - Mini Passageiros');

            $assetsInline = isset($contexto['_inline_assets']) && is_array($contexto['_inline_assets'])
                ? $contexto['_inline_assets']
                : [];
            $resultadoEnvio = $this->enviarHtmlMail($emailDestino, $assunto, $html, $texto, $assetsInline);
            if (!$resultadoEnvio['ok']) {
                $this->registrarLogEnvio(0, 0, $emailDestino, 'erro', (string) $resultadoEnvio['mensagem']);

                return ['ok' => false, 'status' => 'erro', 'mensagem' => (string) $resultadoEnvio['mensagem']];
            }

            $this->registrarLogEnvio(0, 0, $emailDestino, 'enviado', null);

            return ['ok' => true, 'status' => 'enviado', 'mensagem' => 'E-mail enviado com sucesso.'];
        } catch (\Throwable $e) {
            $this->registrarLogEnvio(0, 0, $emailDestino, 'erro', $e->getMessage());

            return ['ok' => false, 'status' => 'erro', 'mensagem' => 'Falha ao preparar envio de e-mail: ' . $e->getMessage()];
        }
    }

    private function buildDetalhesEmail(array $row): array
    {
        $tipo = (string) ($row['tipo_notificacao'] ?? '');
        $detalhes = NotificacaoHelper::linhaParaDetalhes($row);
        $extra = null;
        if (isset($row['dados_extra']) && $row['dados_extra'] !== '' && $row['dados_extra'] !== null) {
            $extra = is_string($row['dados_extra']) ? json_decode($row['dados_extra'], true) : $row['dados_extra'];
            if (!is_array($extra)) {
                $extra = null;
            }
        }

        if ($tipo === 'novidade_sistema' && is_array($extra)) {
            $normalizado = NotificacaoHelper::parseDadosExtraNovidadeSistema($extra);
            $detalhes['funcionalidade'] = $normalizado['funcionalidade'];
            $detalhes['intro'] = $normalizado['intro'];
            $detalhes['remetente'] = $normalizado['remetente'];
            if ($normalizado['botao'] !== null) {
                $detalhes['botao'] = array_merge($detalhes['botao'] ?? [], $normalizado['botao']);
            }
        }

        if (in_array($tipo, ['novo_pedido_vinculo', 'vinculo_aceito', 'vinculo_removido'], true)) {
            $remetenteId = isset($row['remetente_id']) ? (int) $row['remetente_id'] : 0;
            $remetente = $remetenteId > 0 ? $this->buscarRemetenteParaNotificacao($remetenteId) : null;
            if ($remetente !== null) {
                $nomeRemetente = trim((string) ($remetente['nome_completo'] ?? ''));
                $nomeRemetenteSemPrefixo = NotificacaoHelper::nomeSemTituloProfessor($nomeRemetente);
                $disciplina = trim((string) ($remetente['disciplina_nome'] ?? ''));
                $escola = trim((string) ($remetente['escola_nome'] ?? ''));

                if (($remetente['tipo_usuario'] ?? '') === 'aluno') {
                    $tituloAluno = $nomeRemetenteSemPrefixo;
                    $detalhes['remetente'] = $tituloAluno;
                    unset($detalhes['professor']);
                    if ($tipo === 'novo_pedido_vinculo') {
                        $detalhes['intro'] = sprintf(
                            '%s enviou um pedido de conexão contigo. Abre o portal para veres e responderes.',
                            $tituloAluno
                        );
                    } elseif ($tipo === 'vinculo_aceito') {
                        $detalhes['intro'] = sprintf(
                            '%s aceitou o teu pedido de conexão. A ligação com este aluno está ativa.',
                            $tituloAluno
                        );
                    } else {
                        $detalhes['intro'] = sprintf(
                            '%s desfez a conexão contigo.',
                            $tituloAluno
                        );
                    }
                    $detalhes['aluno'] = [
                        'nome' => $tituloAluno,
                        'escola' => $escola !== '' ? $escola : '—',
                        'descricao' => 'Aluno no Mini Passageiros.',
                    ];
                    $detalhes['botao']['texto'] = 'Ver alunos';
                    $detalhes['botao']['link'] = '/dash/meus-alunos';
                } else {
                    $tituloRemetente = ($remetente['tipo_usuario'] === 'professor' ? 'Prof. ' : '') . $nomeRemetenteSemPrefixo;
                    $detalhes['remetente'] = $tituloRemetente;
                    unset($detalhes['aluno']);

                    if ($tipo === 'novo_pedido_vinculo') {
                        $detalhes['intro'] = sprintf(
                            'O %s, professor de %s, quer conectar-se contigo para te ajudar no teu percurso de aprendizagem.',
                            $tituloRemetente,
                            $disciplina !== '' ? $disciplina : 'várias disciplinas'
                        );
                    } elseif ($tipo === 'vinculo_aceito') {
                        $detalhes['intro'] = sprintf(
                            'O %s aceitou o teu pedido de conexão! Agora podes receber recomendações e orientação dele.',
                            $tituloRemetente
                        );
                    } else {
                        $detalhes['intro'] = sprintf(
                            '%s desfez a conexão contigo.',
                            $tituloRemetente
                        );
                    }

                    if (($remetente['tipo_usuario'] ?? '') === 'professor') {
                        $descricaoProfessor = trim((string) ($remetente['descricao'] ?? ''));
                        if ($descricaoProfessor === '') {
                            $descricaoProfessor = $disciplina !== ''
                                ? sprintf('Professor especializado em %s.', mb_strtolower($disciplina, 'UTF-8'))
                                : 'Professor especializado em segurança rodoviária.';
                        }
                        $detalhes['professor'] = [
                            'nome' => $tituloRemetente,
                            'disciplina' => $disciplina !== '' ? $disciplina : '—',
                            'escola' => $escola !== '' ? $escola : '—',
                            'descricao' => $descricaoProfessor,
                        ];
                        $detalhes['botao']['texto'] = 'Ver professores';
                        $detalhes['botao']['link'] = '/dash/professores';
                    }
                }
            } else {
                unset($detalhes['professor'], $detalhes['aluno']);
                if ($tipo === 'novo_pedido_vinculo') {
                    $detalhes['intro'] = 'Um professor quer conectar-se contigo para te ajudar no teu percurso de aprendizagem.';
                } elseif ($tipo === 'vinculo_aceito') {
                    $detalhes['intro'] = 'Um professor aceitou o teu pedido de conexão! Agora podes receber recomendações e orientação.';
                } else {
                    $detalhes['intro'] = 'Uma conexão foi desfeita.';
                }
            }
        }

        if ($tipo === 'recomendacao_atividade') {
            $remetenteId = isset($row['remetente_id']) ? (int) $row['remetente_id'] : 0;
            $entidadeId = isset($row['entidade_id']) ? (int) $row['entidade_id'] : 0;
            $remetente = $remetenteId > 0 ? $this->buscarRemetenteParaNotificacao($remetenteId) : null;
            if ($remetente !== null) {
                $nomeRemetente = trim((string) ($remetente['nome_completo'] ?? ''));
                $nomeRemetenteSemPrefixo = NotificacaoHelper::nomeSemTituloProfessor($nomeRemetente);
                $tituloRemetente = ($remetente['tipo_usuario'] === 'professor' ? 'Prof. ' : '') . $nomeRemetenteSemPrefixo;
                $detalhes['remetente'] = $tituloRemetente;
                $detalhes['intro'] = 'Olá! Recomendo-te uma nova atividade que vai complementar os teus estudos sobre segurança rodoviária.';
                $detalhes['botao']['texto'] = 'Ver Atividade';
                $detalhes['botao']['link'] = '/dash/atividades';
                if ($entidadeId > 0) {
                    $atividadeRow = $this->db->fetchAssociative(
                        'SELECT a.id, a.titulo, a.descricao, a.tema, a.ano_letivo_id, d.nome AS disciplina_nome, al.nome AS ano_nome, p.nome_completo AS professor_nome
                         FROM atividades a
                         LEFT JOIN disciplinas d ON d.id = a.disciplina_id
                         LEFT JOIN anos_letivos al ON al.id = a.ano_letivo_id
                         LEFT JOIN usuarios p ON p.id = a.professor_id
                         WHERE a.id = ?',
                        [$entidadeId]
                    );
                    if ($atividadeRow !== false) {
                        $nomeProfessorAtv = NotificacaoHelper::nomeSemTituloProfessor(
                            trim((string) ($atividadeRow['professor_nome'] ?? ''))
                        );
                        $anoNomeRaw = trim((string) ($atividadeRow['ano_nome'] ?? ''));
                        $anoLetivoId = (int) ($atividadeRow['ano_letivo_id'] ?? 0);
                        $anoLabel = NotificacaoHelper::labelAnoLetivoParaEmail($anoNomeRaw, $anoLetivoId);
                        $detalhes['atividade'] = [
                            'titulo' => (string) ($atividadeRow['titulo'] ?? ''),
                            'atividadeId' => (int) ($atividadeRow['id'] ?? 0),
                            'descricao' => trim((string) ($atividadeRow['descricao'] ?? '')),
                            'categoria' => trim((string) ($atividadeRow['tema'] ?? '')),
                            'disciplina' => trim((string) ($atividadeRow['disciplina_nome'] ?? '')),
                            'ano' => $anoLabel,
                            'professor' => $nomeProfessorAtv !== '' ? 'Prof. ' . $nomeProfessorAtv : '',
                        ];
                    }
                }
            }
        }

        if ($tipo === 'resultado_atividade' && is_array($extra) && isset($extra['resultado']) && is_array($extra['resultado'])) {
            $r = $extra['resultado'];
            $detalhes['resultado'] = [
                'pontuacao' => (int) ($r['pontuacao'] ?? 0),
                'total' => (int) ($r['total'] ?? 100),
                'percentagem' => (int) ($r['percentagem'] ?? 0),
                'questoesCorretas' => (int) ($r['questoesCorretas'] ?? 0),
                'questoesTotal' => (int) ($r['questoesTotal'] ?? 0),
                'tempoGasto' => (string) ($r['tempoGasto'] ?? '—'),
            ];
            $pct = NotificacaoHelper::percentagemResultadoAtividade(
                (int) $detalhes['resultado']['pontuacao'],
                (int) $detalhes['resultado']['total'],
                (int) $detalhes['resultado']['percentagem']
            );
            $nomeAtividade = trim((string) ($extra['atividade_titulo'] ?? ''));
            $entidadeTipo = isset($row['entidade_tipo']) ? (string) $row['entidade_tipo'] : null;
            $entidadeId = isset($row['entidade_id']) ? (int) $row['entidade_id'] : null;
            $linkDetalhes = NotificacaoHelper::linkDashDetalhesAtividadeResultado(
                $this->db,
                $entidadeTipo !== null && $entidadeTipo !== '' ? $entidadeTipo : null,
                $entidadeId !== null && $entidadeId > 0 ? $entidadeId : null
            );
            if ($linkDetalhes !== null) {
                $detalhes['botao']['link'] = $linkDetalhes;
            } else {
                $detalhes['botao']['link'] = '/dash/atividades';
            }
            $detalhes['intro'] = NotificacaoHelper::introResultadoAtividade($nomeAtividade, $pct);
            $detalhes['titulo_feedback_resultado'] = NotificacaoHelper::tituloBlocoFeedbackResultado($pct);
            $detalhes['insight_curto'] = $this->insightResultadoAtividade(
                $pct,
                (int) $detalhes['resultado']['pontuacao'],
                (int) $detalhes['resultado']['total']
            );
            $detalhes['proximo_passo'] = $this->proximoPassoResultadoAtividade($pct, $nomeAtividade);
            $detalhes['botao']['texto'] = 'Ver resultado completo';
            if (!isset($extra['mensagem_feedback'])) {
                $detalhes['mensagem'] = NotificacaoHelper::feedbackParaResultadoAtividade($pct, $nomeAtividade);
            }
        }

        if ($tipo === 'novas_atividades_ano_letivo' && is_array($extra)) {
            $atividades = isset($extra['atividades']) && is_array($extra['atividades']) ? $extra['atividades'] : [];
            $nomeAno = (string) ($extra['ano_letivo_nome'] ?? '');
            $anoId = (int) ($extra['ano_letivo_id'] ?? 0);
            $qtd = count($atividades);
            $detalhes['atividades'] = $atividades;
            $detalhes['intro'] = NotificacaoHelper::introBaseNovasAtividadesAnoLetivo($qtd);
            $detalhes['informacao_curriculo'] = NotificacaoHelper::textoComplementoCurriculoSomente($qtd, $nomeAno, $anoId);
            $detalhes['mensagem'] = NotificacaoHelper::mensagemNovasAtividadesAnoLetivo($qtd, $nomeAno, $anoId);
            $detalhes['botao']['texto'] = 'Ver Atividades';
            $detalhes['botao']['link'] = '/dash/atividades#section-ano-letivo';
        }

        if (in_array($tipo, ['nova_atividade_individual', 'nova_atividade_grupo'], true) && is_array($extra)) {
            $atividades = [];
            if (isset($extra['atividades']) && is_array($extra['atividades'])) {
                $atividades = $extra['atividades'];
            } elseif (!empty($extra['atividade_titulo'])) {
                $atividades = [[
                    'id' => (int) ($extra['atividade_id'] ?? 0),
                    'titulo' => (string) ($extra['atividade_titulo'] ?? 'Atividade'),
                    'disciplina' => (string) ($extra['disciplina'] ?? ''),
                    'descricao' => (string) ($extra['descricao'] ?? ''),
                ]];
            }
            if ($atividades !== []) {
                $detalhes['atividades'] = $atividades;
                if ($tipo === 'nova_atividade_grupo' && !empty($extra['grupo_nome'])) {
                    $detalhes['intro'] = sprintf(
                        'Nova atividade atribuída ao grupo «%s».',
                        (string) $extra['grupo_nome']
                    );
                } else {
                    $detalhes['intro'] = count($atividades) === 1
                        ? 'Tens uma nova atividade atribuída.'
                        : 'Tens novas atividades atribuídas.';
                }
                $detalhes['botao']['texto'] = 'Ver atividades';
                $detalhes['botao']['link'] = '/dash/atividades';
            }
        }

        if ($tipo === 'lembrete_atividade' || $tipo === 'atividade_pausada') {
            // Jun 2026 — Fase Q3 do plano "Rascunho real end-to-end":
            // `atividade_pausada` reusa o mesmo pipeline visual de
            // `lembrete_atividade` (mesmo bloco no template base.html.twig).
            // So mudam os textos (`intro`/`tipo_detalhe`) e a referencia da
            // entidade — em `lembrete_atividade` e `atribuicao`, em
            // `atividade_pausada` e `atividade` (porque a notificacao e
            // disparada a partir do toggle de status no `PUT
            // /atividades/{id}/status`, nao a partir duma atribuicao
            // especifica).
            $ehPausada = ($tipo === 'atividade_pausada');
            $remetenteId = isset($row['remetente_id']) ? (int) $row['remetente_id'] : 0;
            $entidadeTipo = isset($row['entidade_tipo']) ? (string) $row['entidade_tipo'] : '';
            $entidadeId = isset($row['entidade_id']) ? (int) $row['entidade_id'] : 0;

            $tituloAtividade = '';
            $disciplinaNome = '';
            if (!$ehPausada && $entidadeTipo === 'atribuicao' && $entidadeId > 0) {
                try {
                    $aa = $this->db->fetchAssociative(
                        'SELECT a.titulo, d.nome AS disciplina_nome
                         FROM atividades_atribuidas aa
                         INNER JOIN atividades a ON a.id = aa.atividade_id
                         LEFT JOIN disciplinas d ON d.id = a.disciplina_id
                         WHERE aa.id = ?',
                        [$entidadeId]
                    );
                    if ($aa !== false && is_array($aa)) {
                        $tituloAtividade = trim((string) ($aa['titulo'] ?? ''));
                        $disciplinaNome = trim((string) ($aa['disciplina_nome'] ?? ''));
                    }
                } catch (\Throwable $e) {
                }
            } elseif ($ehPausada && $entidadeTipo === 'atividade' && $entidadeId > 0) {
                try {
                    $aaPausada = $this->db->fetchAssociative(
                        'SELECT a.titulo, d.nome AS disciplina_nome
                         FROM atividades a
                         LEFT JOIN disciplinas d ON d.id = a.disciplina_id
                         WHERE a.id = ?',
                        [$entidadeId]
                    );
                    if ($aaPausada !== false && is_array($aaPausada)) {
                        $tituloAtividade = trim((string) ($aaPausada['titulo'] ?? ''));
                        $disciplinaNome = trim((string) ($aaPausada['disciplina_nome'] ?? ''));
                    }
                } catch (\Throwable $e) {
                }
            }

            $remetente = $remetenteId > 0 ? $this->buscarRemetenteParaNotificacao($remetenteId) : null;
            if ($remetente !== null) {
                $nomeLimpo = NotificacaoHelper::nomeSemTituloProfessor(trim((string) ($remetente['nome_completo'] ?? '')));
                $tituloRem = (($remetente['tipo_usuario'] ?? '') === 'professor' ? 'Prof. ' : '') . $nomeLimpo;
                $detalhes['remetente'] = $tituloRem;
                if ($ehPausada) {
                    $detalhes['intro'] = sprintf(
                        '%s passou esta atividade para rascunho — está temporariamente indisponível.',
                        $tituloRem
                    );
                } else {
                    $detalhes['intro'] = sprintf(
                        '%s pediu para não deixares esta atividade por concluir.',
                        $tituloRem
                    );
                }
            } else {
                $detalhes['intro'] = $ehPausada
                    ? 'Esta atividade foi pausada pelo professor — fica disponível assim que for publicada de novo.'
                    : 'Tens uma atividade pendente — quando puderes, conclui-a no portal.';
            }

            if ($ehPausada) {
                $detalhes['tipo_detalhe'] = 'Atividade pausada';
            }

            $fmtTitulo = NotificacaoHelper::formatarTituloExibicaoLembreteAtividade($tituloAtividade);
            $detalhes['lembrete_atividade'] = [
                'titulo' => $tituloAtividade !== '' ? $tituloAtividade : ($ehPausada ? 'Atividade pausada' : 'Atividade pendente'),
                'titulo_exibicao' => $fmtTitulo['exibicao'],
                'contexto' => $fmtTitulo['contexto'],
                'disciplina' => $disciplinaNome,
                'mostrar_disciplina' => NotificacaoHelper::mostrarDisciplinaEmailLembrete(
                    $disciplinaNome,
                    $tituloAtividade,
                    $fmtTitulo['exibicao'],
                    $fmtTitulo['contexto']
                ),
            ];

            $detalhes['mensagem'] = '';
            $detalhes['botao']['texto'] = 'Ver atividades';
            $detalhes['botao']['link'] = '/dash/atividades';
        }

        if ($tipo === 'atividade_respondida') {
            $informacaoResumo = trim((string) ($detalhes['informacao'] ?? $detalhes['mensagem'] ?? ''));
            $remetenteId = isset($row['remetente_id']) ? (int) $row['remetente_id'] : 0;
            $entidadeTipo = isset($row['entidade_tipo']) ? (string) $row['entidade_tipo'] : '';
            $entidadeId = isset($row['entidade_id']) ? (int) $row['entidade_id'] : 0;

            if ($remetenteId > 0) {
                $remetente = $this->buscarRemetenteParaNotificacao($remetenteId);
                if ($remetente !== null) {
                    $nomeAluno = (string) ($remetente['nome_completo'] ?? '');
                    $detalhes['remetente'] = $nomeAluno;
                    $tituloAtv = '';
                    $atividadeId = 0;
                    $dataInicioAtrib = null;

                    if ($entidadeTipo === 'atribuicao' && $entidadeId > 0) {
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
                            }
                        } catch (\Throwable $e) {
                            $tituloAtv = '';
                        }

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
                                        'questoesCorretas' => $totQ > 0 ? max(0, $corQ) : 0,
                                        'questoesTotal' => $totQ > 0 ? max(1, $totQ) : 0,
                                        'tempoLabel' => 'Tempo desde atribuição',
                                        'tempoGasto' => $seg !== null ? NotificacaoHelper::formatarTempoGastoSegundos($seg) : '—',
                                    ];
                                }
                            } catch (\Throwable $e) {
                            }
                        }
                    }
                    $detalhes['intro'] = $tituloAtv !== ''
                        ? sprintf('%s concluiu a atividade "%s".', $nomeAluno, $tituloAtv)
                        : sprintf('%s concluiu uma atividade.', $nomeAluno);
                    $detalhes['botao']['texto'] = 'Ver Respostas';
                    $detalhes['botao']['link'] = '/dash/atividades';
                    $linkDash = NotificacaoHelper::linkDashDetalhesAtividadeResultado(
                        $this->db,
                        $entidadeTipo !== '' ? $entidadeTipo : null,
                        $entidadeId > 0 ? $entidadeId : null
                    );
                    if ($linkDash !== null) {
                        $detalhes['botao']['link'] = $linkDash;
                    }
                }
            }

            if ($extra !== null && isset($extra['resultado']) && is_array($extra['resultado']) && !isset($detalhes['resultado'])) {
                $r = $extra['resultado'];
                $detalhes['resultado'] = [
                    'pontuacao' => (int) ($r['pontuacao'] ?? 0),
                    'total' => (int) ($r['total'] ?? 100),
                    'percentagem' => (int) ($r['percentagem'] ?? 0),
                    'questoesCorretas' => (int) ($r['questoesCorretas'] ?? 0),
                    'questoesTotal' => (int) ($r['questoesTotal'] ?? 0),
                    'tempoGasto' => (string) ($r['tempoGasto'] ?? '—'),
                    'tempoLabel' => trim((string) ($r['tempoLabel'] ?? '')) !== ''
                        ? (string) $r['tempoLabel']
                        : 'Tempo gasto',
                ];
            }

            if ($informacaoResumo !== '') {
                $detalhes['informacao'] = $informacaoResumo;
            }
        }

        if ($tipo === 'grupo_atividade_concluida') {
            $detalhes['botao']['texto'] = '👥 Ver grupo';
            $detalhes['botao']['link'] = '/dash/meus-grupos';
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
            } else {
                unset($detalhes['atividades']);
            }
            $detalhes['mensagem'] = 'Abre para veres o resumo das respostas do grupo.';
            $detalhes['remetente'] = 'Sistema';
        }

        return $detalhes;
    }

    /**
     * Segundos gastos na resposta (coluna explícita ou diferença de datas). Null se não for possível calcular.
     * Espelha NotificacoesController::tempoGastoSegundosParaRespostaAtribuicao.
     *
     * @param array<string, mixed> $respostaRow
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

    /**
     * Mesma lógica que NotificacoesController::buscarRemetenteParaNotificacao (detalhe no painel).
     *
     * @return array<string, mixed>|null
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
     * @param array<string, mixed> $envioContexto Estrutura devolvida por
     *     EmailEnderecoResolver::paraEnvio() — quando 'redirecionado' é true
     *     o email é para o tutor; usamos `filho_nome`/`filho_id` para
     *     contextualizar assunto, badge e link mágico.
     */
    private function buildTemplateContext(array $row, array $detalhes, string $nomeDestinatario, array $envioContexto = []): array
    {
        $config = App::getConfig();
        $appUrl = rtrim((string) ($config['app']['url'] ?? ''), '/');
        $baseUrl = $appUrl !== '' ? $appUrl : MP_APP_URL;
        $logoUrl = trim((string) (getenv('MAIL_LOGO_URL') ?: ''));
        if ($logoUrl === '') {
            $logoUrl = MP_APP_URL . '/assets/img/logo.svg';
        }
        $assetBaseUrl = trim((string) (getenv('MAIL_ASSET_BASE_URL') ?: ''));
        if ($assetBaseUrl === '') {
            $assetBaseUrl = MP_APP_URL;
        }
        $assetBaseUrl = rtrim($assetBaseUrl, '/');
        $botaoLink = (string) ($detalhes['botao']['link'] ?? '/dash/notificacoes');
        if ($botaoLink === '' || $botaoLink[0] !== '/') {
            $botaoLink = '/dash/notificacoes';
        }

        $tipo = (string) ($row['tipo_notificacao'] ?? '');
        $tema = $this->temaPorTipo($tipo);
        $saudacao = $this->saudacaoPorHorario();
        $inlineAssets = $this->buildInlineAssetMap($tipo);

        $previewText = (string) ($detalhes['intro'] ?? $detalhes['mensagem'] ?? 'Recebeu uma nova notificação.');
        if (($tipo === 'lembrete_atividade' || $tipo === 'atividade_pausada') && isset($detalhes['lembrete_atividade']) && is_array($detalhes['lembrete_atividade'])) {
            $la = $detalhes['lembrete_atividade'];
            $disc = trim((string) ($la['disciplina'] ?? ''));
            $rem = trim((string) ($detalhes['remetente'] ?? ''));
            $mostrarD = (bool) ($la['mostrar_disciplina'] ?? false);
            $partes = [];
            if ($mostrarD && $disc !== '') {
                $partes[] = $disc;
            }
            $tex = trim((string) ($la['titulo_exibicao'] ?? ''));
            if ((!$mostrarD || $disc === '') && $tex !== '' && $tex !== 'Atividade pendente' && $tex !== 'Atividade pausada') {
                $partes[] = $tex;
            }
            if ($rem !== '') {
                $partes[] = $rem;
            }
            $previewText = $partes !== []
                ? implode(' · ', $partes)
                : (trim((string) ($detalhes['intro'] ?? '')) !== '' ? (string) $detalhes['intro'] : $previewText);
        }

        // Fase 2 — contextualização por filho.
        // Quando o destinatário real é o tutor (alunos-criança redireccionados),
        // o template precisa de mostrar a quem pertence o evento. Calculamos:
        //   - assunto prefixado com [Nome do filho]
        //   - aluno_contexto (passado ao template) para mostrar badge
        //   - botao_url usando link mágico /perfis/abrir/{id}?destino=...
        //     (entra automaticamente no perfil-criança certo)
        $redirecionado = (bool) ($envioContexto['redirecionado'] ?? false);
        $filhoNome = trim((string) ($envioContexto['filho_nome'] ?? ''));
        $filhoId = (int) ($envioContexto['filho_id'] ?? 0);

        $assunto = $this->assuntoPorContexto($tipo, $detalhes);
        if ($redirecionado && $filhoNome !== '') {
            // Pega só o primeiro nome para não rebentar a barra de assuntos.
            $primeiroNome = preg_split('/\s+/', $filhoNome)[0] ?? $filhoNome;
            $assunto = '[' . $primeiroNome . '] ' . $assunto;
        }

        $botaoUrl = $baseUrl . $botaoLink;
        if ($redirecionado && $filhoId > 0) {
            // Link mágico — o endpoint /perfis/abrir/{id} entra no perfil-criança
            // do filho certo e redirecciona depois para o `destino`.
            $botaoUrl = $baseUrl . '/perfis/abrir/' . $filhoId
                . '?destino=' . rawurlencode($botaoLink);
        }

        return [
            'assunto' => $assunto,
            'preview_text' => $previewText,
            'tipo_notificacao' => $tipo,
            'nome_destinatario' => trim($nomeDestinatario) !== '' ? trim($nomeDestinatario) : 'Aluno(a)',
            'saudacao_texto' => $saudacao['texto'],
            'saudacao_emoji' => $saudacao['emoji'],
            'logo_url' => $logoUrl,
            'icon_top_url' => 'cid:mp_icon_top',
            'icon_activity_url' => 'cid:mp_icon_activity',
            'icon_tag_url' => 'cid:mp_icon_tag',
            'app_url' => $baseUrl,
            'detalhes' => $detalhes,
            'tema' => $tema,
            'botao_url' => $botaoUrl,
            'botao_texto' => (string) ($detalhes['botao']['texto'] ?? 'Abrir notificações'),
            '_inline_assets' => $inlineAssets,
            'aluno_contexto' => $redirecionado
                ? ['nome' => $filhoNome, 'id' => $filhoId]
                : null,
        ];
    }

    private function assuntoPorContexto(string $tipo, array $detalhes): string
    {
        if ($tipo === 'lembrete_atividade' && isset($detalhes['lembrete_atividade']) && is_array($detalhes['lembrete_atividade'])) {
            $la = $detalhes['lembrete_atividade'];
            $t = trim((string) ($la['titulo_exibicao'] ?? $la['titulo'] ?? ''));

            return ($t !== '' && $t !== 'Atividade pendente'
                ? sprintf('Lembrete: %s', $t)
                : 'Lembrete de atividade') . ' - Mini Passageiros';
        }
        if ($tipo === 'atividade_pausada' && isset($detalhes['lembrete_atividade']) && is_array($detalhes['lembrete_atividade'])) {
            $la = $detalhes['lembrete_atividade'];
            $t = trim((string) ($la['titulo_exibicao'] ?? $la['titulo'] ?? ''));

            return ($t !== '' && $t !== 'Atividade pausada'
                ? sprintf('Atividade pausada: %s', $t)
                : 'Atividade pausada') . ' - Mini Passageiros';
        }
        if ($tipo === 'resultado_atividade' && isset($detalhes['resultado']) && is_array($detalhes['resultado'])) {
            $p = (int) ($detalhes['resultado']['pontuacao'] ?? 0);
            $t = (int) ($detalhes['resultado']['total'] ?? 100);
            $nome = trim((string) ($detalhes['atividade']['titulo'] ?? ''));
            $base = $nome !== ''
                ? sprintf('Resultado de "%s": %d/%d', $nome, $p, $t)
                : sprintf('Resultado da atividade: %d/%d', $p, $t);
            return $base . ' - Mini Passageiros';
        }
        return (string) ($detalhes['tipo_detalhe'] ?? 'Notificação') . ' - Mini Passageiros';
    }

    private function insightResultadoAtividade(int $percentagem, int $pontuacao, int $total): string
    {
        $placar = sprintf('%d/%d', max(0, $pontuacao), max(1, $total));
        if ($percentagem >= 75) {
            return 'Excelente progresso! Teu desempenho foi de ' . $placar . '.';
        }
        if ($percentagem >= 50) {
            return 'Ótimo avanço! Teu resultado foi de ' . $placar . '.';
        }
        return 'Boa evolução! Teu resultado atual foi de ' . $placar . '.';
    }

    private function proximoPassoResultadoAtividade(int $percentagem, string $nomeAtividade): string
    {
        $nomeAtividade = trim($nomeAtividade);
        $alvo = $nomeAtividade !== '' ? '"' . str_replace('"', "'", $nomeAtividade) . '"' : 'esta atividade';
        if ($percentagem >= 75) {
            return 'Próximo passo: mantém o ritmo e avança para o próximo desafio.';
        }
        if ($percentagem >= 50) {
            return 'Próximo passo: uma revisão rápida em ' . $alvo . ' pode elevar ainda mais tua segurança.';
        }
        return 'Próximo passo: revisita ' . $alvo . ' com calma e tenta novamente quando quiseres.';
    }

    /**
     * @return array{texto: string, emoji: string}
     */
    private function saudacaoPorHorario(): array
    {
        $hora = (int) date('G');
        if ($hora >= 5 && $hora < 12) {
            return ['texto' => 'Bom dia', 'emoji' => '☀️'];
        }
        if ($hora >= 12 && $hora < 18) {
            return ['texto' => 'Boa tarde', 'emoji' => '🌤️'];
        }
        return ['texto' => 'Boa noite', 'emoji' => '🌙'];
    }

    private function podeEnviarPorPreferencia(string $tipoNotificacao, string $preferenciasJson): bool
    {
        return PreferenciasUsuarioHelper::podeNotificarEmailPorTipo($tipoNotificacao, $preferenciasJson);
    }

    private function enviarHtmlMail(string $to, string $subject, string $html, string $text, array $inlineAssets = []): array
    {
        $from = getenv('MAIL_FROM') ?: 'nao-responder@minipassageiros.local';
        $fromName = getenv('MAIL_FROM_NAME') ?: 'Mini Passageiros';
        $smtpHost = (string) (getenv('MAIL_HOST') ?: '');
        $smtpPort = (int) (getenv('MAIL_PORT') ?: 587);
        $smtpUser = (string) (getenv('MAIL_USERNAME') ?: '');
        $smtpPass = (string) (getenv('MAIL_PASSWORD') ?: '');
        $smtpEncryption = strtolower((string) (getenv('MAIL_ENCRYPTION') ?: 'tls'));
        $smtpAuthRaw = strtolower((string) (getenv('MAIL_SMTP_AUTH') ?: 'true'));
        $smtpAuth = !in_array($smtpAuthRaw, ['0', 'false', 'off', 'no'], true);

        if ($smtpHost !== '') {
            if ($smtpAuth && ($smtpUser === '' || $smtpPass === '')) {
                return ['ok' => false, 'mensagem' => 'Config SMTP incompleta: defina MAIL_USERNAME e MAIL_PASSWORD.'];
            }
            if (!in_array($smtpEncryption, ['', 'ssl', 'tls'], true)) {
                return ['ok' => false, 'mensagem' => 'MAIL_ENCRYPTION inválido. Use: tls, ssl ou vazio.'];
            }
            try {
                $mail = new PHPMailer(true);
                $mail->CharSet = 'UTF-8';
                $langDir = dirname(__DIR__, 2) . '/vendor/phpmailer/phpmailer/language';
                if (is_dir($langDir)) {
                    $mail->setLanguage('pt', $langDir);
                }
                $mail->isSMTP();
                $mail->Host = $smtpHost;
                $mail->Port = $smtpPort > 0 ? $smtpPort : 587;
                $mail->Timeout = 20;
                $mail->SMTPAuth = $smtpAuth;
                if ($smtpAuth) {
                    $mail->Username = $smtpUser;
                    $mail->Password = $smtpPass;
                }
                if (in_array($smtpEncryption, ['ssl', 'tls'], true)) {
                    $mail->SMTPSecure = $smtpEncryption;
                }
                $mail->setFrom($from, $fromName);
                $mail->addAddress($to);
                foreach ($inlineAssets as $cid => $path) {
                    if (!is_string($cid) || !is_string($path) || $cid === '' || $path === '' || !is_file($path)) {
                        continue;
                    }
                    $mime = $this->mimeTypeFromPath($path);
                    $mail->addEmbeddedImage($path, $cid, basename($path), PHPMailer::ENCODING_BASE64, $mime);
                }
                $mail->Subject = $subject;
                $mail->isHTML(true);
                $mail->Body = $html;
                $mail->AltBody = $text;
                $mail->send();
                return ['ok' => true, 'mensagem' => 'ok'];
            } catch (PhpMailerException $e) {
                return ['ok' => false, 'mensagem' => 'Falha no transporte SMTP: ' . $e->getMessage()];
            }
        }

        $boundary = 'mp_' . md5((string) microtime(true));

        $headers = [];
        $headers[] = 'MIME-Version: 1.0';
        $headers[] = 'From: ' . sprintf('"%s" <%s>', addslashes($fromName), $from);
        $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';

        $body = '';
        $body .= '--' . $boundary . "\r\n";
        $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
        $body .= $text . "\r\n\r\n";
        $body .= '--' . $boundary . "\r\n";
        $body .= "Content-Type: text/html; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
        $body .= $html . "\r\n\r\n";
        $body .= '--' . $boundary . "--\r\n";

        $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, implode("\r\n", $headers));
        if (!$ok) {
            return ['ok' => false, 'mensagem' => 'Falha no transporte de e-mail (mail()).'];
        }
        return ['ok' => true, 'mensagem' => 'ok'];
    }

    private function mimeTypeFromPath(string $path): string
    {
        $ext = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        if ($ext === 'png') {
            return 'image/png';
        }
        if ($ext === 'jpg' || $ext === 'jpeg') {
            return 'image/jpeg';
        }
        if ($ext === 'gif') {
            return 'image/gif';
        }
        if ($ext === 'svg') {
            return 'image/svg+xml';
        }
        return 'application/octet-stream';
    }

    /**
     * @return array<string, string>
     */
    private function buildInlineAssetMap(string $tipoNotificacao): array
    {
        $root = dirname(__DIR__, 3);
        $topIcon = $root . '/assets/img/correto.svg';
        if (in_array($tipoNotificacao, ['nova_atividade_individual', 'nova_atividade_grupo', 'novas_atividades_ano_letivo', 'lembrete_atividade', 'atividade_pausada'], true)) {
            $topIcon = $root . '/assets/img/matematica-card-icon-top.svg';
        }

        return [
            'mp_icon_top' => $topIcon,
            'mp_icon_activity' => $root . '/assets/img/matematica-card-icon.svg',
            'mp_icon_tag' => $root . '/assets/img/seta.svg',
        ];
    }

    private function temaPorTipo(string $tipo): array
    {
        $temas = [
            'atividades' => [
                'cor_primaria' => '#F97316',
                'cor_caixa' => '#FFF7ED',
                'cor_borda' => '#FDBA74',
            ],
            'professores' => [
                'cor_primaria' => '#3B82F6',
                'cor_caixa' => '#EFF6FF',
                'cor_borda' => '#93C5FD',
            ],
            'sistema' => [
                'cor_primaria' => '#A855F7',
                'cor_caixa' => '#FAF5FF',
                'cor_borda' => '#D8B4FE',
            ],
        ];
        $categoria = 'sistema';
        if (in_array($tipo, ['novo_pedido_vinculo', 'vinculo_aceito', 'vinculo_removido', 'recomendacao_atividade'], true)) {
            $categoria = 'professores';
        } elseif (in_array($tipo, [
            'nova_atividade_individual',
            'nova_atividade_grupo',
            'novas_atividades_ano_letivo',
            'resultado_atividade',
            'lembrete_atividade',
            'atividade_pausada',
            'atividade_respondida',
            'grupo_atividade_concluida',
        ], true)) {
            $categoria = 'atividades';
        }
        return $temas[$categoria];
    }

    private function toPlainText(string $html): string
    {
        $txt = preg_replace('/<\s*br\s*\/?>/i', "\n", $html) ?? $html;
        $txt = strip_tags($txt);
        $txt = html_entity_decode($txt, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace("/\n{3,}/", "\n\n", $txt) ?? $txt);
    }

    private function registrarLogEnvio(int $notificacaoId, int $usuarioId, string $email, string $status, ?string $erro): void
    {
        try {
            $this->db->insert('notificacoes_email_envios', [
                'notificacao_id' => $notificacaoId,
                'destinatario_id' => $usuarioId,
                'email_destino' => $email,
                'status' => $status,
                'erro' => $erro,
                'enviado_em' => $status === 'enviado' ? date('Y-m-d H:i:s') : null,
            ]);
        } catch (\Throwable $e) {
        }
    }
}

