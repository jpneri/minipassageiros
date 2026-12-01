/** Alinhado a NotificacaoHelper::tituloBlocoFeedbackResultado (50% / 75%). */
function tituloFeedbackResultadoNotificacao(percentagem) {
    const p = Math.max(0, Math.min(100, Number(percentagem) || 0));
    if (p < 50) {
        return 'O teu resultado';
    }
    if (p < 75) {
        return 'Muito bem!';
    }
    return 'Parabéns!';
}

/** Alinhado a NotificacaoHelper::VARIANT_ICON_COLOR */
const NOTIF_VARIANT_ICON_COLOR = {
    nova_individual: '#EA580C',
    nova_grupo: '#0D9488',
    nova_lote_ano: '#D97706',
    atividade_respondida: '#059669',
    lembrete: '#F97316',
};

/** Alinhado a CONFIG_CATEGORIAS.atividades.icon_color — fundo do ícone no painel aluno para toda a categoria atividades */
const NOTIF_ATIVIDADES_ICON_BG_ALUNO = '#F97316';

const NOTIF_VISUAL_VARIANTS = new Set(Object.keys(NOTIF_VARIANT_ICON_COLOR));

function sanitizarVisualVariant(vv) {
    const s = vv == null ? '' : String(vv).trim();
    return NOTIF_VISUAL_VARIANTS.has(s) ? s : '';
}

/** Devolve texto para mostrar ou null se deva omitir (evita "undefined" na UI). */
function textoExibivel(valor) {
    if (valor === undefined || valor === null) {
        return null;
    }
    const s = String(valor).trim();
    if (s === '' || s === 'undefined' || s === 'null') {
        return null;
    }
    return s;
}

/** Cores hex da BD (#RRGGBB) para estilos inline seguros em badges de disciplina. */
function corHexNotificacaoSegura(valor) {
    const s = String(valor ?? '').trim();
    return /^#[0-9A-Fa-f]{6}$/.test(s) ? s : '';
}

function estiloBadgeDisciplinaConvite(detalhes) {
    if (!detalhes || typeof detalhes !== 'object') {
        return '';
    }
    const fg = corHexNotificacaoSegura(detalhes.disciplina_cor);
    const bg = corHexNotificacaoSegura(detalhes.disciplina_cor_background);
    const bd = corHexNotificacaoSegura(detalhes.disciplina_cor_borda);
    let s = '';
    if (fg) {
        s += `--mp-tag-materia-cor: ${fg}; color: ${fg};`;
    }
    if (bg) {
        s += `--mp-tag-materia-bg: ${bg}; background-color: ${bg};`;
    }
    if (bd) {
        s += `border-color: ${bd};`;
    }
    return s;
}

function juntarComSeparador(partes, sep) {
    const ok = partes.filter(Boolean);
    return ok.length ? ok.join(sep) : '';
}

function htmlNotifVariantPills(vv) {
    const v = sanitizarVisualVariant(vv);
    if (!v) {
        return '';
    }
    const map = {
        nova_individual: { c: 'individual', t: 'Para ti' },
        nova_grupo: { c: 'grupo', t: 'Grupo' },
        nova_lote_ano: { c: 'lote', t: 'Ano letivo' },
        lembrete: { c: 'lembrete', t: 'Lembrete' },
    };
    const m = map[v];
    if (!m) {
        return '';
    }
    return `<div class="notif-variant-pills" aria-hidden="true"><span class="notif-variant-pill notif-variant-pill--${m.c}">${m.t}</span></div>`;
}

/** Igual a NotificacaoHelper::obterIconeSvg — família «nova» e «respondida» no detalhe reconstruído em JS */
const SVG_ICONE_DETALHE_NOVA = '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display: block; margin: 0 auto;"><path d="M13.5 6.5L17.5 10.5M19 16L17 19H21L19 22M4 20.0001H8L18.5 9.50006C18.7626 9.23741 18.971 8.92561 19.1131 8.58245C19.2553 8.23929 19.3284 7.87149 19.3284 7.50006C19.3284 7.12862 19.2553 6.76083 19.1131 6.41767C18.971 6.07451 18.7626 5.7627 18.5 5.50006C18.2374 5.23741 17.9256 5.02907 17.5824 4.88693C17.2392 4.74479 16.8714 4.67163 16.5 4.67163C16.1286 4.67163 15.7608 4.74479 15.4176 4.88693C15.0744 5.02907 14.7626 5.23741 14.5 5.50006L4 16.0001V20.0001Z" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';

const SVG_ICONE_DETALHE_RESPONDIDA = '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display: block; margin: 0 auto;"><path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2M9 5a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2M9 5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2m-6 9 2 2 4-4" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';

const SVG_ICONE_DETALHE_LEMBRETE = '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display: block; margin: 0 auto;"><path d="M15 17H19L18 16V11C18 7.68629 15.3137 5 12 5C8.68629 5 6 7.68629 6 11V16L5 17H9M15 17H9M15 17V18C15 19.6569 13.6569 21 12 21C10.3431 21 9 19.6569 9 18V17" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';

function attrStyleIconBg(cor) {
    const c = cor == null ? '' : String(cor).trim();
    return c !== '' ? ` style="background-color: ${c};"` : '';
}

// Dados fixos das notificações (7–9 novas primeiro; 6→1 na ordem do debug antigo)
const notificacoesData = [
    {
        id: 7,
        categoria: 'atividades',
        tipo: 'nova',
        titulo: 'Nova atividade só para ti',
        descricao: 'A Prof. atribuiu-te «Sinais de prioridade» — abre para começares.',
        tempo: 'Há 45 minutos',
        tag: 'Nova Atividade',
        tagClass: 'tag-new',
        iconClass: 'icon-new',
        iconColor: '#F97316',
        temDot: true,
        detalhes: {
            tipo_detalhe: 'Nova Atividade',
            tipo: 'Nova Atividade',
            remetente: 'Prof. Carla Mendes',
            tempo: 'Há 45 minutos',
            intro: 'A Prof. Carla Mendes atribuiu-te uma nova atividade individual.',
            visual_variant: 'nova_individual',
            icon_color: '#F97316',
            atividades: [
                {
                    titulo: 'Sinais de prioridade',
                    disciplina: 'Cidadania',
                    descricao: 'Identifica cedência de passagem e ordem correta em cruzamentos sem semáforo.',
                },
            ],
            mensagem: 'Tens a tarefa só na tua conta — abre Atividades quando quiseres começar.',
            botaoTexto: 'Ver Atividades',
            botaoLink: '/dash/atividades',
            botaoIcon: 'list',
        },
    },
    {
        id: 8,
        categoria: 'atividades',
        tipo: 'nova',
        visual_variant: 'nova_grupo',
        titulo: 'Nova atividade ao teu grupo',
        descricao: 'O teu grupo recebeu uma nova tarefa de Cidadania — vê em Atividades.',
        tempo: 'Há 20 minutos',
        tag: 'Nova Atividade',
        tagClass: 'tag-new',
        iconClass: 'icon-new',
        iconColor: '#F97316',
        temDot: true,
        detalhes: {
            tipo_detalhe: 'Nova Atividade',
            tipo: 'Nova Atividade',
            remetente: 'Prof. Carla Mendes',
            tempo: 'Há 20 minutos',
            intro: 'O teu grupo recebeu uma nova atividade de Cidadania.',
            visual_variant: 'nova_grupo',
            icon_color: '#F97316',
            atividades: [
                {
                    titulo: 'Cruzamentos em equipa',
                    disciplina: 'Cidadania',
                    descricao: 'Em grupo, elaborai um pequeno guia de boas práticas para peões em cruzamentos.',
                },
            ],
            mensagem: 'Coordenai a leitura do enunciado e a entrega — todos os membros veem o mesmo aviso.',
            botaoTexto: 'Ver Atividades',
            botaoLink: '/dash/atividades',
            botaoIcon: 'list',
        },
    },
    {
        id: 9,
        categoria: 'atividades',
        tipo: 'atividade_respondida',
        titulo: 'Pedro Oliveira respondeu à atividade',
        descricao: 'Um aluno concluiu e enviou resposta — revisão disponível na atribuição.',
        tempo: 'Agora mesmo',
        tag: 'Resposta',
        tagClass: 'tag-activity',
        iconClass: 'icon-respondida',
        iconColor: '#059669',
        temDot: true,
        detalhes: {
            tipo_detalhe: 'Atividade Respondida',
            tipo: 'Atividade Respondida',
            remetente: 'Pedro Oliveira',
            tempo: 'Agora mesmo',
            intro: 'O aluno Pedro Oliveira respondeu à atividade «Cruzamentos seguros».',
            visual_variant: 'atividade_respondida',
            icon_color: '#059669',
            mensagem: 'A resposta está registada na atribuição. Podes rever o envio e as pontuações quando quiseres.',
            botaoTexto: 'Ver Respostas',
            botaoLink: '/dash/atividades',
            botaoIcon: 'clipboard-list',
        },
    },
    {
        id: 6,
        categoria: 'professores',
        tipo: 'aceite',
        titulo: 'Nova ligação com Maria Costa',
        descricao: 'A Prof. aceitou o teu pedido de conexão! Agora podes receber recomendações e orientação dela.',
        tempo: 'Há 3 dias',
        tag: 'Nova conexão',
        tagClass: 'tag-conn',
        iconClass: 'icon-activity',
        iconColor: '#3B82F6',
        temDot: false,
        detalhes: {
            tipo: 'Nova conexão',
            remetente: 'Prof. Maria Costa',
            tempo: 'Há 3 dias',
            intro: 'A Prof. Maria Costa aceitou o teu pedido de conexão! Agora podes receber recomendações e orientação dela.',
            professor: {
                nome: 'Prof. Maria Costa',
                disciplina: 'Matemática',
                escola: 'Escola Básica Central',
                descricao: 'Professora dedicada ao ensino de matemática aplicada à segurança rodoviária.'
            },
            mensagem: '"Fico feliz em poder ajudar-te! Vou acompanhar o teu progresso e recomendar atividades que vão fortalecer os teus conhecimentos."',
            botaoTexto: 'Ver alunos',
            botaoLink: '/dash/meus-alunos',
            botaoIcon: 'users'
        }
    },
    {
        id: 5,
        categoria: 'professores',
        tipo: 'pedido',
        titulo: 'João Santos solicita conexão',
        descricao: 'O Prof. de Geografia quer conectar-se contigo para te ajudar no teu percurso de aprendizagem.',
        tempo: 'Há 2 dias',
        tag: 'Pedido de Conexão',
        tagClass: 'tag-conn',
        iconClass: 'icon-activity',
        iconColor: '#3B82F6',
        temDot: false,
        detalhes: {
            tipo: 'Pedido de Conexão',
            remetente: 'Prof. João Santos',
            tempo: 'Há 2 dias',
            intro: 'O Prof. João Santos, professor de Geografia, quer conectar-se contigo para te ajudar no teu percurso de aprendizagem.',
            professor: {
                nome: 'Prof. João Santos',
                disciplina: 'Geografia',
                escola: 'Escola Básica Central',
                descricao: 'Professor especializado em geografia e segurança rodoviária, com mais de 10 anos de experiência.'
            },
            mensagem: '"Gostaria de te ajudar a melhorar os teus conhecimentos sobre geografia e segurança rodoviária. Posso recomendar atividades personalizadas e acompanhar o teu progresso!"',
            botaoTexto: 'Ver alunos',
            botaoLink: '/dash/meus-alunos',
            botaoIcon: 'users'
        }
    },
    {
        id: 4,
        categoria: 'atividades',
        tipo: 'nova',
        visual_variant: 'nova_lote_ano',
        titulo: 'Novas atividades do 4º ano disponíveis',
        descricao: '3 novas atividades foram adicionadas ao teu ano letivo. — Estas atividades foram especialmente selecionadas para complementar o teu currículo.',
        tempo: 'Ontem',
        tag: 'Nova Atividade',
        tagClass: 'tag-new',
        iconClass: 'icon-new',
        iconColor: '#F97316',
        temDot: true,
        detalhes: {
            tipo_detalhe: 'Novas atividades do ano letivo',
            tipo: 'Nova Atividade',
            remetente: 'Sistema',
            tempo: 'Ontem',
            visual_variant: 'nova_lote_ano',
            icon_color: '#F97316',
            intro: 'Foram adicionadas novas atividades ao teu ano letivo!',
            atividades: [
                {
                    titulo: 'Regras de Trânsito Básicas',
                    disciplina: 'Cidadania',
                    descricao: 'Aprende as regras fundamentais de trânsito para peões.'
                },
                {
                    titulo: 'Sinais de Trânsito',
                    disciplina: 'Cidadania',
                    descricao: 'Identifica e compreende os principais sinais de trânsito.'
                },
                {
                    titulo: 'Segurança no Transporte',
                    disciplina: 'Cidadania',
                    descricao: 'Conhece as medidas de segurança ao utilizar transportes públicos.'
                }
            ],
            mensagem: 'Estas atividades foram especialmente selecionadas para complementar o teu currículo do 4º ano.',
            botaoTexto: 'Ver Atividades',
            botaoLink: '/dash/atividades'
        }
    },
    {
        id: 3,
        categoria: 'sistema',
        tipo: 'atualizacao',
        titulo: 'Nova funcionalidade: Conexão com Tutor',
        descricao: 'Agora podes conectar com professores para treinar!',
        tempo: 'Há 3 horas',
        tag: 'Novidade da Aplicação',
        tagClass: 'tag-update',
        iconClass: 'icon-update',
        iconColor: '#A855F7',
        temDot: false,
        detalhes: {
            tipo: 'Novidade da Aplicação',
            remetente: 'Equipa Mini Passageiros',
            tempo: 'Há 3 horas',
            intro: 'Temos o prazer de anunciar uma nova funcionalidade que vai melhorar a tua experiência de aprendizagem!',
            funcionalidade: {
                titulo: 'Conexão com Tutor',
                descricao: 'Agora podes conectar-te diretamente com professores para receber orientação personalizada e treinar os teus conhecimentos sobre segurança rodoviária.',
                beneficios: [
                    'Recebe recomendações personalizadas de atividades',
                    'Conecta-te com professores especializados',
                    'Acompanha o teu progresso com orientação profissional'
                ]
            },
            mensagem: 'Esta funcionalidade está disponível agora mesmo! Explora a secção de Professores para começar.',
            botaoTexto: 'Explorar Funcionalidade',
            botaoLink: '/dash/professores'
        }
    },
    {
        id: 2,
        categoria: 'atividades',
        tipo: 'resultado',
        titulo: 'Resultado da atividade "Equipamentos de Proteção"',
        descricao: 'Parabéns! Obtiveste 95 pontos na atividade.',
        tempo: 'Há 1 hora',
        tag: 'Resultado de Atividade',
        tagClass: 'tag-result',
        iconClass: 'icon-result',
        iconColor: '#F97316',
        temDot: true,
        detalhes: {
            tipo: 'Resultado de Atividade',
            remetente: 'Sistema',
            tempo: 'Há 1 hora',
            intro: 'Parabéns! Concluíste com sucesso a atividade "Equipamentos de Proteção".',
            titulo_feedback_resultado: 'Parabéns!',
            resultado: {
                pontuacao: 95,
                total: 100,
                percentagem: 95,
                tempoGasto: '12 minutos',
                questoesCorretas: 19,
                questoesTotal: 20
            },
            mensagem: 'Excelente trabalho! Demonstraste um bom conhecimento sobre os equipamentos de proteção necessários para a segurança rodoviária.',
            botaoTexto: 'Ver Detalhes',
            botaoLink: '/dash/atividades/detalhes/1/1'
        }
    },
    {
        id: 1,
        categoria: 'professores',
        tipo: 'recomendacao',
        titulo: 'Prof. Ana Silva recomendou nova atividade',
        descricao: 'A Prof. recomendou "Sinais de Trânsito" para ti. Abre a notificação para veres a mensagem completa.',
        tempo: 'Há 5 minutos',
        tag: 'Recomendação de Atividade',
        tagClass: 'tag-activity',
        iconClass: 'icon-activity',
        iconColor: '#3B82F6',
        temDot: true,
        detalhes: {
            tipo: 'Recomendação de Atividade',
            remetente: 'Prof. Ana Silva',
            tempo: 'Há 5 minutos',
            intro: 'Olá! Recomendo-te uma nova atividade que vai complementar os teus estudos sobre segurança rodoviária.',
            atividade: {
                titulo: 'Sinais de Trânsito',
                ano: '5º Ano',
                disciplina: 'Cidadania',
                professor: 'Profª Ana Paula',
                idioma: 'Português',
                descricao: 'Aprende a identificar e compreender os principais sinais de trânsito que encontras na cidade.'
            },
            mensagem: '"Esta atividade vai ajudar-te a ser mais consciente sobre a segurança quando andas pela cidade. É perfeita para complementar o que aprendeste sobre equipamentos de proteção!"',
            botaoTexto: 'Ver Atividade',
            botaoLink: '/dash/atividades/detalhes/1/2'
        }
    },
];

// Estado da aplicação (notificacaoSelecionada definido no load a partir do card ativo ou URL)
function painelProfessorNotificacoesAtivo() {
    const el = document.querySelector('.notifications-layout');
    return !!(el && el.dataset.painelProfessor === '1');
}

/** Ícone do cabeçalho em pedido/aceite/desfeito (categoria professores): aluno = recomendação; professor = utilizador. */
function iconeHeaderConexaoCategoriaProfessores() {
    if (painelProfessorNotificacoesAtivo()) {
        return {
            iconClass: 'icon-aluno',
            svg: '<svg width="24" height="24" viewBox="0 0 26 25" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto;"><path d="M22.3733 19.424C23.1435 19.1425 23.8085 18.631 24.2783 17.959C24.7482 17.2869 25.0001 16.4867 25 15.6667V5C25 3.93913 24.5786 2.92172 23.8284 2.17157C23.0783 1.42143 22.0609 1 21 1H5C3.93913 1 2.92172 1.42143 2.17157 2.17157C1.42143 2.92172 1 3.93913 1 5V15.6667C1 17.4227 2.13333 18.9147 3.70667 19.4533M7.66667 23.6667C7.66667 22.9594 7.94762 22.2811 8.44772 21.781C8.94781 21.281 9.62609 21 10.3333 21H15.6667C16.3739 21 17.0522 21.281 17.5523 21.781C18.0524 22.2811 18.3333 22.9594 18.3333 23.6667M10.3333 14.3333C10.3333 15.0406 10.6143 15.7189 11.1144 16.219C11.6145 16.719 12.2928 17 13 17C13.7072 17 14.3855 16.719 14.8856 16.219C15.3857 15.7189 15.6667 15.0406 15.6667 14.3333C15.6667 13.6261 15.3857 12.9478 14.8856 12.4477C14.3855 11.9476 13.7072 11.6667 13 11.6667C12.2928 11.6667 11.6145 11.9476 11.1144 12.4477C10.6143 12.9478 10.3333 13.6261 10.3333 14.3333Z" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        };
    }
    return {
        iconClass: 'icon-activity',
        svg: '<svg width="24" height="24" viewBox="0 0 18 20" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto;"><path d="M4.5 4.75C4.5 3.78477 5.30719 3 6.3 3H16.2C17.1928 3 18 3.78477 18 4.75V12.625C18 13.5902 17.1928 14.375 16.2 14.375H9.4725C9.14062 13.6777 8.63156 13.0762 7.99875 12.625H10.8V11.75C10.8 11.266 11.2022 10.875 11.7 10.875H13.5C13.9978 10.875 14.4 11.266 14.4 11.75V12.625H16.2V4.75H6.3V6.09258C5.77125 5.79453 5.15531 5.625 4.5 5.625V4.75ZM4.5 6.5C4.85457 6.5 5.20567 6.5679 5.53325 6.69982C5.86082 6.83173 6.15847 7.02509 6.40919 7.26884C6.65991 7.5126 6.85879 7.80198 6.99447 8.12046C7.13016 8.43894 7.2 8.78028 7.2 9.125C7.2 9.46972 7.13016 9.81106 6.99447 10.1295C6.85879 10.448 6.65991 10.7374 6.40919 10.9812C6.15847 11.2249 5.86082 11.4183 5.53325 11.5502C5.20567 11.6821 4.85457 11.75 4.5 11.75C4.14543 11.75 3.79433 11.6821 3.46675 11.5502C3.13918 11.4183 2.84153 11.2249 2.59081 10.9812C2.34009 10.7374 2.14121 10.448 2.00553 10.1295C1.86984 9.81106 1.8 9.46972 1.8 9.125C1.8 8.78028 1.86984 8.43894 2.00553 8.12046C2.14121 7.80198 2.34009 7.5126 2.59081 7.26884C2.84153 7.02509 3.13918 6.83173 3.46675 6.69982C3.79433 6.5679 4.14543 6.5 4.5 6.5ZM3.74906 12.625H5.24813C7.32094 12.625 9 14.2574 9 16.2699C9 16.6719 8.66531 17 8.24906 17H0.750938C0.334688 17 0 16.6746 0 16.2699C0 14.2574 1.67906 12.625 3.74906 12.625Z" fill="white"/></svg>',
    };
}

/** Chave usada nos separadores (aluno: categoria; professor: painel_filtro). */
function chaveFiltroListaCartao(card) {
    if (!card) {
        return '';
    }
    if (painelProfessorNotificacoesAtivo()) {
        const pf = card.dataset.painelFiltro;
        if (pf) {
            return String(pf).toLowerCase().trim();
        }
    }
    return (card.dataset.categoria || '').toLowerCase().trim();
}

let estado = {
    filtroAtivo: 'todas',
    notificacaoSelecionada: null,
    _detailBackup: null,
    _swipe: {
        activeId: null,
        startX: 0,
        startY: 0,
        deltaX: 0,
        isSwiping: false,
        pointerId: null,
    },
    _toast: {
        timer: null,
        /** Pilha de ações neste toast: «Desfazer» reverte do fim para o princípio. */
        actions: [],
    },
};

// Função para obter filtro da URL
function obterFiltroDaURL() {
    const urlParams = new URLSearchParams(window.location.search);
    const filtro = urlParams.get('filtro');
    const permitidos = painelProfessorNotificacoesAtivo()
        ? ['todas', 'atividades', 'alunos', 'grupos', 'sistema', 'arquivadas']
        : ['todas', 'atividades', 'professores', 'sistema'];
    if (filtro && permitidos.includes(filtro)) {
        return filtro;
    }
    return 'todas';
}

// Função para atualizar filtro na URL sem recarregar
function atualizarFiltroNaURL(filtro) {
    const urlParams = new URLSearchParams(window.location.search);
    if (filtro === 'todas') {
        urlParams.delete('filtro');
    } else {
        urlParams.set('filtro', filtro);
    }
    const novaURL = window.location.pathname + (urlParams.toString() ? '?' + urlParams.toString() : '');
    window.history.pushState({ filtro: filtro }, '', novaURL);
}

/** Clique na tag (ex.: «Nova Atividade», «Conexão Aceita») aplica o separador correspondente à categoria do cartão. */
function anexarCliqueTagFiltraCategoria() {
    const list = document.querySelector('.notifications-list');
    if (!list || list.dataset.tagFilterBound === '1') {
        return;
    }
    list.dataset.tagFilterBound = '1';
    list.addEventListener('click', function (e) {
        const tag = e.target.closest('.notification-tag');
        if (!tag) {
            return;
        }
        e.preventDefault();
        e.stopPropagation();
        const card = tag.closest('.notification-card');
        const chave = chaveFiltroListaCartao(card);
        const permitidas = painelProfessorNotificacoesAtivo()
            ? ['atividades', 'alunos', 'grupos', 'sistema']
            : ['atividades', 'professores', 'sistema'];
        if (chave && permitidas.includes(chave)) {
            aplicarFiltro(chave);
        }
    });
}

// Função para aplicar filtro visualmente e atualizar tabs
function aplicarFiltro(filtro) {
    estado.filtroAtivo = filtro;
    
    // Atualizar tabs ativas
    const tabs = document.querySelectorAll('.notification-tab');
    tabs.forEach(tab => {
        const tabFiltro = (tab.getAttribute('data-filtro') || tab.textContent.trim()).toLowerCase();
        if (tabFiltro === filtro) {
            tab.classList.add('active');
        } else {
            tab.classList.remove('active');
        }
    });
    
    // Filtrar visualmente sem remover/reinserir
    filtrarNotificacoesVisuais();

    // Garante um único cartão com destaque de seleção
    atualizarDestaqueNotificacao();
    
    // Atualizar URL sem recarregar
    atualizarFiltroNaURL(filtro);
}

/** Tempo mínimo em que o skeleton fica visível (evita flash subliminar em páginas rápidas). */
const NOTIFICACOES_SKEL_MIN_MS = 320;

/** Duração do fade-out do skeleton + fallback para transitionend (ms). */
const NOTIFICACOES_SKEL_FADE_MS = 480;

function ocultarSkeletonNotificacoesComTransicao() {
    const skel = document.getElementById('notifications-page-skeleton');
    if (!skel || skel.hidden) {
        return;
    }

    const reduced = typeof window.matchMedia === 'function'
        && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function finalizar() {
        skel.hidden = true;
        skel.setAttribute('aria-hidden', 'true');
        skel.removeAttribute('aria-busy');
        skel.classList.remove('notifications-page-skel--exiting');  
    }

    if (reduced) {
        finalizar();
        return;
    }

    let feito = false;
    function umaVez() {
        if (feito) {
            return;
        }
        feito = true;
        finalizar();
    }

    requestAnimationFrame(function() {
        skel.classList.add('notifications-page-skel--exiting');
    });

    skel.addEventListener(
        'transitionend',
        function noSkel(ev) {
            if (ev.target !== skel || ev.propertyName !== 'opacity') {
                return;
            }
            skel.removeEventListener('transitionend', noSkel);
            umaVez();
        }
    );

    setTimeout(umaVez, NOTIFICACOES_SKEL_FADE_MS);
}

// Inicialização quando o DOM estiver pronto
document.addEventListener('DOMContentLoaded', function() {
    const tSkelStart = typeof performance !== 'undefined' && performance.now ? performance.now() : 0;

    // Ler filtro da URL ao carregar
    const filtroInicial = obterFiltroDaURL();
    estado.filtroAtivo = filtroInicial;

    anexarCliqueTagFiltraCategoria();
    anexarSwipeArquivar();
    
    // Verificar se já existem notificações renderizadas pelo PHP
    const cardsExistentes = document.querySelectorAll('.notification-card');
    
    if (cardsExistentes.length === 0) {
        // Sem dados do servidor: não preencher com dados fixos; apenas configurar tabs
        aplicarFiltro(filtroInicial);
        const tabs = document.querySelectorAll('.notification-tab');
        tabs.forEach(tab => {
            tab.addEventListener('click', function() {
                const filtro = (this.getAttribute('data-filtro') || this.textContent.trim()).toLowerCase();
                aplicarFiltro(filtro);
            });
        });
        const markAllBtn = document.querySelector('.mark-all-read-btn');
        if (markAllBtn) markAllBtn.style.display = 'none';
    } else {
        // Se já existem cards do PHP, apenas adicionar event listeners
        adicionarEventListenersCards();
        
        // Aplicar filtro inicial
        aplicarFiltro(filtroInicial);
        
        // Adicionar listeners nas tabs para filtros
        const tabs = document.querySelectorAll('.notification-tab');
        tabs.forEach(tab => {
            tab.addEventListener('click', function() {
                const filtro = (this.getAttribute('data-filtro') || this.textContent.trim()).toLowerCase();
                aplicarFiltro(filtro);
            });
        });
        
        // Sincronizar detalhe com cartões visíveis (evita card ativo oculto pelo filtro inicial ?filtro=)
        const urlParams = new URLSearchParams(window.location.search);
        const idDaURL = urlParams.get('id');
        let notificacaoAtivaId = null;
        const vis = obterIdsCartoesVisiveis();

        if (vis.length === 0) {
            // Filtro inicial sem itens: nada a mostrar no painel
        } else if (idDaURL) {
            const idUrl = parseInt(idDaURL, 10);
            // Modo debug: ?id=123456 — o id não corresponde a um cartão; manter o cartão ativo do servidor ou o primeiro com detalhe.
            if (idUrl === 123456) {
                const cardAtivo = document.querySelector('.notification-card.active-notification');
                const idAtivo = cardAtivo ? parseInt(cardAtivo.dataset.id, 10) : null;
                const idOk = idAtivo && vis.includes(idAtivo) && notificacaoTemDetalhes(idAtivo)
                    ? idAtivo
                    : (vis.find(i => notificacaoTemDetalhes(i)) ?? vis[0]);
                estado.notificacaoSelecionada = idOk;
                notificacaoAtivaId = idOk;
                mostrarDetalhes(idOk, vis);
            } else if (vis.includes(idUrl) && notificacaoTemDetalhes(idUrl)) {
                estado.notificacaoSelecionada = idUrl;
                notificacaoAtivaId = idUrl;
                mostrarDetalhes(idUrl, vis);
            } else {
                sincronizarDetalhesComCartoesVisiveis(vis);
                notificacaoAtivaId = estado.notificacaoSelecionada;
            }
        } else {
            const cardAtivo = document.querySelector('.notification-card.active-notification');
            const idAtivo = cardAtivo ? parseInt(cardAtivo.dataset.id, 10) : null;
            const idOk = idAtivo && vis.includes(idAtivo) && notificacaoTemDetalhes(idAtivo)
                ? idAtivo
                : (vis.find(i => notificacaoTemDetalhes(i)) ?? vis[0]);
            estado.notificacaoSelecionada = idOk;
            notificacaoAtivaId = idOk;
            mostrarDetalhes(idOk, vis);
        }
        
        // Marcar automaticamente como lida a notificação ativa se ela tiver bolinha
        if (notificacaoAtivaId) {
            const cardAtivo = document.querySelector(`.notification-card[data-id="${notificacaoAtivaId}"]`);
            if (cardAtivo && cardAtivo.classList.contains('active-notification')) {
                const dot = cardAtivo.querySelector('.notification-dot');
                if (dot) {
                    // Marcar como lida automaticamente após um pequeno delay para garantir que a página carregou
                    setTimeout(() => {
                        marcarNotificacaoComoLida(notificacaoAtivaId, cardAtivo);
                    }, 300);
                }
            }
        }
        
        // Adicionar listener no botão "Marcar todas como lidas"
        const markAllBtn = document.querySelector('.mark-all-read-btn');
        if (markAllBtn) {
            markAllBtn.addEventListener('click', function() {
                marcarTodasComoLidas();
            });
        }
        
        // Atualizar visibilidade do botão baseado no número de não lidas
        atualizarVisibilidadeBotaoMarcarTodas();
    }

    const skelWait = Math.max(
        0,
        NOTIFICACOES_SKEL_MIN_MS - (typeof performance !== 'undefined' && performance.now ? performance.now() - tSkelStart : 0)
    );
    setTimeout(ocultarSkeletonNotificacoesComTransicao, skelWait);
});

function inicializarNotificacoes() {
    // Aplicar filtro inicial
    aplicarFiltro(estado.filtroAtivo);
    
    // Adicionar event listeners nas tabs de filtro
    const tabs = document.querySelectorAll('.notification-tab');
    tabs.forEach(tab => {
        tab.addEventListener('click', function() {
            const filtro = (this.getAttribute('data-filtro') || this.textContent.trim()).toLowerCase();
            aplicarFiltro(filtro);
            // Filtrar e renderizar notificações
            renderizarNotificacoes();
        });
    });
    
    // Renderizar notificações iniciais
    renderizarNotificacoes();
    
    // Mostrar detalhes da notificação selecionada (se houver)
    if (estado.notificacaoSelecionada != null) {
        mostrarDetalhes(estado.notificacaoSelecionada);
    }
}

function obterIdsCartoesVisiveis() {
    return Array.from(document.querySelectorAll('.notification-card'))
        .filter(c => c.style.display !== 'none')
        .map(c => parseInt(c.dataset.id, 10));
}

// Nova função para filtrar visualmente sem remover/reinserir cards
function filtrarNotificacoesVisuais() {
    const cards = document.querySelectorAll('.notification-card');
    const filtro = estado.filtroAtivo;
    const prof = painelProfessorNotificacoesAtivo();

    cards.forEach(card => {
        const categoria = (card.dataset.categoria || '').toLowerCase();
        const chaveLista = chaveFiltroListaCartao(card);
        const arquivada = String(card.dataset.arquivada || '').toLowerCase() === 'true';

        if (filtro === 'todas') {
            // Arquivadas nunca aparecem em «Todas» (professor e aluno).
            card.style.display = arquivada ? 'none' : '';
            return;
        }
        if (filtro === 'arquivadas') {
            // Aba dedicada: mostrar apenas arquivadas (professor e aluno).
            card.style.display = arquivada ? '' : 'none';
            return;
        }
        if (arquivada) {
            card.style.display = 'none';
            return;
        }
        if (prof) {
            if (filtro === 'atividades') {
                card.style.display = chaveLista === 'atividades' ? '' : 'none';
            } else if (filtro === 'alunos') {
                card.style.display = chaveLista === 'alunos' ? '' : 'none';
            } else if (filtro === 'grupos') {
                card.style.display = chaveLista === 'grupos' ? '' : 'none';
            } else if (filtro === 'sistema') {
                card.style.display = chaveLista === 'sistema' ? '' : 'none';
            } else {
                card.style.display = '';
            }
            return;
        }
        if (filtro === 'atividades' && categoria !== 'atividades') {
            card.style.display = 'none';
        } else if (filtro === 'professores' && categoria !== 'professores') {
            card.style.display = 'none';
        } else if (filtro === 'sistema' && categoria !== 'sistema') {
            card.style.display = 'none';
        } else {
            card.style.display = '';
        }
    });

    const visiveis = Array.from(cards).filter(c => c.style.display !== 'none');
    const filterEmptyEl = document.getElementById('notifications-filter-empty');
    const detailCard = document.querySelector('.notification-detail-card');
    const temNotificacoes = cards.length > 0;

    if (filterEmptyEl) {
        if (temNotificacoes && visiveis.length === 0) {
            filterEmptyEl.style.display = 'block';
            filterEmptyEl.setAttribute('aria-hidden', 'false');
            const labelFiltro = {
                todas: 'Todas',
                atividades: 'Atividades',
                professores: 'Professores',
                sistema: 'Sistema',
                arquivadas: 'Arquivadas',
                alunos: 'Alunos',
                grupos: 'Grupos',
            }[filtro] || filtro;
            const strongEl = filterEmptyEl.querySelector('.notifications-filter-empty-category');
            if (strongEl) strongEl.textContent = labelFiltro;
            if (detailCard) {
                estado._detailBackup = detailCard.innerHTML;
                detailCard.classList.add('notification-detail-empty', 'notification-detail-empty--filter-hint');
                const titulo = filtro === 'todas' ? 'Nenhuma notificação' : 'Seleciona uma notificação';
                const desc = filtro === 'todas'
                    ? 'Não há notificações para mostrar neste momento.'
                    : 'Quando selecionares uma entrada na lista à esquerda, o detalhe completo aparece neste painel.';
                detailCard.innerHTML = `
                    <div class="atividades-empty-state atividades-empty-state--center atividades-empty-state--in-detail" role="status" data-notification-detail-placeholder="filter-hint">
                        <div class="atividades-empty-state__icon" aria-hidden="true"><i class="fas fa-inbox"></i></div>
                        <h3 class="atividades-empty-state__title">${titulo}</h3>
                        <p class="atividades-empty-state__desc">${desc}</p>
                    </div>
                `;
            }
        } else {
            filterEmptyEl.style.display = 'none';
            filterEmptyEl.setAttribute('aria-hidden', 'true');
            if (detailCard && visiveis.length > 0) {
                const ids = visiveis.map(c => parseInt(c.dataset.id, 10));
                const tinhaBackup = !!estado._detailBackup;
                if (tinhaBackup) {
                    detailCard.innerHTML = estado._detailBackup;
                    detailCard.classList.remove('notification-detail-empty', 'notification-detail-empty--filter-hint');
                    estado._detailBackup = null;
                }
                const selecionadoNaoVisivel = estado.notificacaoSelecionada == null || !ids.includes(estado.notificacaoSelecionada);
                const precisaSincronizar = painelDetalheEhPlaceholderFiltro(detailCard)
                    || (!tinhaBackup && (painelDetalheEhPlaceholderFiltro(detailCard) || detailCard.classList.contains('notification-detail-empty')))
                    || selecionadoNaoVisivel;
                if (precisaSincronizar) {
                    sincronizarDetalhesComCartoesVisiveis(ids);
                }
            }
        }
    }

    sincronizarBotoesAcaoArquivarLista();
}

/** Texto singular/plural para um só tipo de ação no toast (pt). */
function textoToastEstadoArquivoUmTipo(modo, n) {
    const plural = n > 1;
    if (modo === 'desarquivado') {
        return plural
            ? `${n} notificações restauradas.`
            : 'Notificação restaurada.';
    }
    return plural ? `${n} notificações arquivadas.` : 'Notificação arquivada.';
}

/** Mensagem do toast a partir da pilha de ações (inclui contagem mista arquivar/restaurar). */
function textoToastEstadoArquivoPilha(actions) {
    let nArq = 0;
    let nRest = 0;
    for (let i = 0; i < actions.length; i++) {
        if (actions[i].mode === 'arquivado') nArq++;
        else nRest++;
    }
    if (nArq > 0 && nRest > 0) {
        const sArq =
            nArq === 1 ? '1 notificação arquivada' : `${nArq} notificações arquivadas`;
        const sRest =
            nRest === 1
                ? '1 notificação restaurada'
                : `${nRest} notificações restauradas`;
        return `${sArq}, ${sRest}.`;
    }
    if (nRest > 0) return textoToastEstadoArquivoUmTipo('desarquivado', nRest);
    if (nArq > 0) return textoToastEstadoArquivoUmTipo('arquivado', nArq);
    return '';
}

/** Reverte cada passo da pilha do toast, do mais recente ao mais antigo (desfaz tudo o que acumulou). */
async function reverterPilhaToastArquivo(pilha) {
    for (let i = pilha.length - 1; i >= 0; i--) {
        const { mode, id: nid } = pilha[i];
        try {
            if (mode === 'arquivado') {
                await desarquivarNotificacao(nid);
            } else {
                const archData = await arquivarNotificacao(nid);
                const card = document.querySelector(
                    `.notification-card[data-id="${CSS.escape(String(nid))}"]`
                );
                if (card) {
                    aplicarPosArquivarNoCartao(card, archData);
                    card.dataset.arquivada = 'true';
                    card.classList.add('is-archived');
                    card.classList.remove('swipe-open');
                    card.style.setProperty('--swipe-width', '0px');
                    const content = card.querySelector('.notification-card-content');
                    if (content) content.style.transform = '';
                }
            }
        } catch {
            /* continua a tentar reverter o resto da pilha */
        }
    }
    filtrarNotificacoesVisuais();
    atualizarDestaqueNotificacao();
}

/** Toast partilhado: ações rápidas acumulam contagem (só arquivar, só restaurar ou misto). «Desfazer» / «Desfazer tudo» reverte a pilha completa, na ordem inversa. */
function toastEstadoArquivo(id, modo) {
    const toast = document.getElementById('archive-toast');
    if (!toast) return;
    const textEl = toast.querySelector('.archive-toast-text');
    const btnUndo = toast.querySelector('.archive-toast-undo');
    if (!btnUndo || !textEl) return;

    if (estado._toast.timer) {
        clearTimeout(estado._toast.timer);
        estado._toast.timer = null;
    }

    estado._toast.actions.push({ mode: modo, id: String(id) });
    const nAcoes = estado._toast.actions.length;
    textEl.textContent = textoToastEstadoArquivoPilha(estado._toast.actions);
    if (nAcoes > 1) {
        btnUndo.textContent = 'Desfazer tudo';
        btnUndo.setAttribute(
            'aria-label',
            `Desfazer todas as ${nAcoes} alterações (arquivar ou restaurar)`
        );
    } else {
        btnUndo.textContent = 'Desfazer';
        btnUndo.setAttribute('aria-label', 'Desfazer esta alteração');
    }
    toast.style.display = 'block';
    btnUndo.disabled = false;
    btnUndo.onclick = async () => {
        const pilha = estado._toast.actions.slice();
        if (pilha.length === 0) return;
        if (estado._toast.timer) {
            clearTimeout(estado._toast.timer);
            estado._toast.timer = null;
        }
        btnUndo.disabled = true;
        await reverterPilhaToastArquivo(pilha);
        toast.style.display = 'none';
        estado._toast.actions = [];
        btnUndo.disabled = false;
    };
    estado._toast.timer = setTimeout(() => {
        toast.style.display = 'none';
        estado._toast.timer = null;
        estado._toast.actions = [];
        btnUndo.textContent = 'Desfazer';
        btnUndo.setAttribute('aria-label', 'Desfazer');
    }, 8000);
}

async function arquivarNotificacao(id) {
    const url = `/dash/notificacoes/arquivar?id=${encodeURIComponent(String(id))}`;
    const res = await fetch(url, { method: 'POST' });
    const data = await res.json().catch(() => null);
    if (!res.ok || !data || data.success !== true) {
        throw new Error((data && data.message) ? data.message : 'Falha ao arquivar');
    }
    return data;
}

/** Após arquivar: contador de não lidas + remove o ponto «nova» (arquivar marca como lida no servidor). */
function aplicarPosArquivarNoCartao(card, data) {
    if (!card) return;
    if (data && data.nao_lidas !== undefined) {
        atualizarContadorNaoLidas(data.nao_lidas);
        atualizarVisibilidadeBotaoMarcarTodas(data.nao_lidas);
    }
    const dot = card.querySelector('.notification-dot');
    if (dot) dot.remove();
}

function cartaoEstaArquivado(card) {
    return card && String(card.dataset.arquivada || '').toLowerCase() === 'true';
}

function cartaoEhConvite(card) {
    if (!card) return false;
    const id = card.dataset.id;
    if (!id) return false;
    const notif = obterNotificacaoPorId(id);
    const det = notif && notif.detalhes ? notif.detalhes : null;
    return !!(det && Array.isArray(det.acoes) && det.acoes.length);
}

/** Aluno: cartão arquivado restaura sempre. Professor: só na aba «Arquivadas». */
function gestoEUmDesarquivar(card) {
    if (!cartaoEstaArquivado(card)) {
        return false;
    }
    // Convites arquivados: nunca podem ser restaurados/desarquivados.
    if (cartaoEhConvite(card)) {
        return false;
    }
    if (painelProfessorNotificacoesAtivo()) {
        return estado.filtroAtivo === 'arquivadas';
    }
    return true;
}

function sincronizarBotoesAcaoArquivarLista() {
    const prof = painelProfessorNotificacoesAtivo();
    document.querySelectorAll('.notification-card .notification-archive-btn').forEach(btn => {
        const card = btn.closest('.notification-card');
        if (!card) return;
        const icon = btn.querySelector('i');
        const span = btn.querySelector('span');
        const arquivada = cartaoEstaArquivado(card);
        const ehConvite = cartaoEhConvite(card);
        const mostrarDesarquivar = (prof && estado.filtroAtivo === 'arquivadas') || (arquivada && !prof);
        if (arquivada && ehConvite) {
            btn.disabled = true;
            btn.title = 'Arquivado';
            btn.setAttribute('aria-label', 'Notificação arquivada');
            if (icon) icon.className = 'fas fa-lock';
            if (span) span.textContent = 'Arquivado';
        } else if (arquivada && mostrarDesarquivar) {
            btn.disabled = false;
            btn.title = 'Desarquivar';
            btn.setAttribute('aria-label', 'Desarquivar notificação');
            if (icon) icon.className = 'fas fa-box-open';
            if (span) span.textContent = 'Desarquivar';
        } else {
            btn.disabled = false;
            btn.title = 'Arquivar';
            btn.setAttribute('aria-label', 'Arquivar notificação');
            if (icon) icon.className = 'fas fa-box-archive';
            if (span) span.textContent = 'Arquivar';
        }
    });
}

async function desarquivarNotificacao(id) {
    const url = `/dash/notificacoes/desarquivar?id=${encodeURIComponent(String(id))}`;
    const res = await fetch(url, { method: 'POST' });
    const data = await res.json().catch(() => null);
    if (!res.ok || !data || data.success !== true) {
        throw new Error((data && data.message) ? data.message : 'Falha ao restaurar');
    }
    const card = document.querySelector(`.notification-card[data-id="${CSS.escape(String(id))}"]`);
    if (card) {
        card.dataset.arquivada = 'false';
        card.classList.remove('is-archived');
        card.classList.remove('swipe-open');
        card.style.setProperty('--swipe-width', '0px');
        const content = card.querySelector('.notification-card-content');
        if (content) content.style.transform = '';
        filtrarNotificacoesVisuais();
        atualizarDestaqueNotificacao();
    }
}

function fecharSwipeAberto(excetoId) {
    const cards = document.querySelectorAll('.notification-card');
    cards.forEach(card => {
        const id = card.dataset.id;
        if (!id || (excetoId && String(excetoId) === String(id))) return;
        card.classList.remove('dragging');
        card.classList.remove('swipe-open');
        card.style.setProperty('--swipe-width', '0px');
        const content = card.querySelector('.notification-card-content');
        if (content) content.style.transform = '';
    });
}

function anexarSwipeArquivar() {
    const list = document.querySelector('.notifications-list');
    if (!list || list.dataset.swipeBound === '1') return;
    list.dataset.swipeBound = '1';
    /** Mínimo em px; também exige uma fração da largura do cartão (o maior dos dois vale). */
    const LIMIAR_ARQUIVAR_MIN_PX = 220;
    const LIMIAR_ARQUIVAR_FRAC_LARGURA = 0.4;

    // Clique no botão "Arquivar"
    list.addEventListener('click', (e) => {
        const btn = e.target && e.target.closest ? e.target.closest('.notification-archive-btn') : null;
        if (!btn) return;
        const card = btn.closest('.notification-card');
        if (!card) return;
        e.preventDefault();
        e.stopPropagation();
        // Convite arquivado: nunca desarquivar (e nem re-arquivar).
        if (cartaoEstaArquivado(card) && cartaoEhConvite(card)) {
            return;
        }
        const id = card.dataset.id;
        if (!id) return;
        (async () => {
            try {
                if (gestoEUmDesarquivar(card)) {
                    await desarquivarNotificacao(id);
                    toastEstadoArquivo(id, 'desarquivado');
                } else {
                    const archData = await arquivarNotificacao(id);
                    aplicarPosArquivarNoCartao(card, archData);
                    card.dataset.arquivada = 'true';
                    card.classList.add('is-archived');
                    card.classList.remove('swipe-open');
                    card.style.setProperty('--swipe-width', '0px');
                    const content = card.querySelector('.notification-card-content');
                    if (content) content.style.transform = '';
                    filtrarNotificacoesVisuais();
                    atualizarDestaqueNotificacao();
                    toastEstadoArquivo(id, 'arquivado');
                }
            } catch {}
        })();
    }, true);

    // Swipe (touch/trackpad) para revelar ação
    list.addEventListener('pointerdown', (e) => {
        const card = e.target && e.target.closest ? e.target.closest('.notification-card') : null;
        if (!card) return;
        const content = card.querySelector('.notification-card-content');
        if (!content) return;
        estado._swipe.activeId = card.dataset.id || null;
        estado._swipe.startX = e.clientX;
        estado._swipe.startY = e.clientY;
        estado._swipe.deltaX = 0;
        estado._swipe.isSwiping = false;
        estado._swipe.pointerId = e.pointerId;
        try { content.setPointerCapture(e.pointerId); } catch {}
    });

    list.addEventListener('pointermove', (e) => {
        if (estado._swipe.pointerId == null || e.pointerId !== estado._swipe.pointerId) return;
        const id = estado._swipe.activeId;
        if (!id) return;
        const card = document.querySelector(`.notification-card[data-id="${CSS.escape(String(id))}"]`);
        if (!card) return;
        const content = card.querySelector('.notification-card-content');
        if (!content) return;
        const dx = e.clientX - estado._swipe.startX;
        const dy = e.clientY - estado._swipe.startY;
        if (!estado._swipe.isSwiping) {
            if (Math.abs(dx) < 8) return;
            if (Math.abs(dx) < Math.abs(dy)) return;
            estado._swipe.isSwiping = true;
            fecharSwipeAberto(id);
        }
        e.preventDefault();
        card.classList.add('dragging');
        const larguraMaximaCard = Math.max(1, card.clientWidth || 1);
        const widthPx = Math.min(Math.max(0, -dx), larguraMaximaCard);
        const desloc = -widthPx;
        estado._swipe.deltaX = desloc;
        content.style.transform = `translateX(${desloc}px)`;
        card.style.setProperty('--swipe-width', `${widthPx}px`);
    }, { passive: false });

    list.addEventListener('pointerup', (e) => {
        if (estado._swipe.pointerId == null || e.pointerId !== estado._swipe.pointerId) return;
        const id = estado._swipe.activeId;
        const wasSwiping = estado._swipe.isSwiping;
        const dx = estado._swipe.deltaX;
        estado._swipe.pointerId = null;
        estado._swipe.activeId = null;
        estado._swipe.isSwiping = false;
        estado._swipe.deltaX = 0;
        if (!id) return;
        const card = document.querySelector(`.notification-card[data-id="${CSS.escape(String(id))}"]`);
        if (!card) return;
        const content = card.querySelector('.notification-card-content');
        if (!content) return;
        card.classList.remove('dragging');
        card.classList.remove('swipe-open');
        if (!wasSwiping) return;

        const larguraMaximaCard = Math.max(1, card.clientWidth || 1);
        const larguraFinal = Math.min(Math.max(0, -dx), larguraMaximaCard);
        const limiarArquivar = Math.max(
            LIMIAR_ARQUIVAR_MIN_PX,
            Math.round(larguraMaximaCard * LIMIAR_ARQUIVAR_FRAC_LARGURA)
        );
        if (larguraFinal >= limiarArquivar) {
            (async () => {
                try {
                    if (gestoEUmDesarquivar(card)) {
                        await desarquivarNotificacao(id);
                        toastEstadoArquivo(id, 'desarquivado');
                    } else {
                        const archData = await arquivarNotificacao(id);
                        aplicarPosArquivarNoCartao(card, archData);
                        card.dataset.arquivada = 'true';
                        card.classList.add('is-archived');
                        card.classList.remove('swipe-open');
                        card.style.setProperty('--swipe-width', '0px');
                        content.style.transform = '';
                        filtrarNotificacoesVisuais();
                        atualizarDestaqueNotificacao();
                        toastEstadoArquivo(id, 'arquivado');
                    }
                } catch {
                    content.style.transform = '';
                    card.style.setProperty('--swipe-width', '0px');
                }
            })();
        } else {
            content.style.transform = '';
            card.classList.remove('swipe-open');
            card.style.setProperty('--swipe-width', '0px');
        }
    });
}

function renderizarNotificacoes() {
    const container = document.querySelector('.notifications-list');
    if (!container) return;
    
    // Filtrar notificações baseado no filtro ativo
    let notificacoesFiltradas = notificacoesData;
    
    if (estado.filtroAtivo === 'atividades') {
        notificacoesFiltradas = notificacoesData.filter(n => {
            const ch = n.painel_filtro || n.categoria;
            return painelProfessorNotificacoesAtivo() ? ch === 'atividades' : n.categoria === 'atividades';
        });
    } else if (estado.filtroAtivo === 'professores') {
        notificacoesFiltradas = notificacoesData.filter(n => n.categoria === 'professores');
    } else if (estado.filtroAtivo === 'alunos') {
        notificacoesFiltradas = notificacoesData.filter(n => (n.painel_filtro || n.categoria) === 'alunos');
    } else if (estado.filtroAtivo === 'grupos') {
        notificacoesFiltradas = notificacoesData.filter(n => (n.painel_filtro || n.categoria) === 'grupos');
    } else if (estado.filtroAtivo === 'sistema') {
        notificacoesFiltradas = notificacoesData.filter(n => n.categoria === 'sistema');
    }
    
    // Encontrar onde começar a inserir (após as tabs)
    const tabsContainer = container.querySelector('.notifications-tabs');
    
    // Remover todas as notificações existentes (exceto header e tabs)
    const cardsExistentes = container.querySelectorAll('.notification-card');
    cardsExistentes.forEach(card => card.remove());
    
    // Criar e inserir as notificações filtradas
    notificacoesFiltradas.forEach(notif => {
        const card = criarCardNotificacao(notif);
        if (tabsContainer && tabsContainer.nextSibling) {
            container.insertBefore(card, tabsContainer.nextSibling);
        } else {
            container.appendChild(card);
        }
    });
    
    // Adicionar event listeners aos cards
    adicionarEventListenersCards();
    
    // Se a notificação selecionada não estiver visível, selecionar a primeira
    if (!notificacoesFiltradas.find(n => n.id === estado.notificacaoSelecionada)) {
        if (notificacoesFiltradas.length > 0) {
            estado.notificacaoSelecionada = notificacoesFiltradas[0].id;
            mostrarDetalhes(estado.notificacaoSelecionada);
        }
    } else {
        // Atualizar destaque da notificação selecionada
        atualizarDestaqueNotificacao();
    }
}

function criarCardNotificacao(notif) {
    const card = document.createElement('div');
    card.className = 'notification-card';
    card.dataset.id = notif.id;
    card.dataset.categoria = notif.categoria || '';
    card.dataset.painelFiltro = notif.painel_filtro || notif.categoria || '';
    if (notif.tipo === 'resultado') {
        card.classList.add('notification-card--resultado');
    }
    card.dataset.tipo = notif.tipo || '';
    
    const sel = estado.notificacaoSelecionada;
    if (Number.isFinite(Number(notif.id)) && Number.isFinite(Number(sel)) && Number(notif.id) === Number(sel)) {
        card.classList.add('active-notification');
    }
    
    // Determinar o SVG do ícone baseado no tipo (conexão no professor: utilizador, no aluno: como recomendação)
    let iconClassEff = notif.iconClass;
    if (painelProfessorNotificacoesAtivo() && (notif.categoria || '') === 'professores' && ['pedido', 'aceite', 'desfeito'].includes(notif.tipo || '')) {
        iconClassEff = 'icon-aluno';
    }
    let iconBgLista = notif.iconColor;
    if (!painelProfessorNotificacoesAtivo() && (notif.categoria || '') === 'atividades') {
        iconBgLista = NOTIF_ATIVIDADES_ICON_BG_ALUNO;
    }
    let iconSvg = '';
    if (iconClassEff === 'icon-aluno') {
        iconSvg = `<svg width="24" height="24" viewBox="0 0 26 25" fill="none" xmlns="http://www.w3.org/2000/svg" style="display: block; margin: 0 auto;">
            <path d="M22.3733 19.424C23.1435 19.1425 23.8085 18.631 24.2783 17.959C24.7482 17.2869 25.0001 16.4867 25 15.6667V5C25 3.93913 24.5786 2.92172 23.8284 2.17157C23.0783 1.42143 22.0609 1 21 1H5C3.93913 1 2.92172 1.42143 2.17157 2.17157C1.42143 2.92172 1 3.93913 1 5V15.6667C1 17.4227 2.13333 18.9147 3.70667 19.4533M7.66667 23.6667C7.66667 22.9594 7.94762 22.2811 8.44772 21.781C8.94781 21.281 9.62609 21 10.3333 21H15.6667C16.3739 21 17.0522 21.281 17.5523 21.781C18.0524 22.2811 18.3333 22.9594 18.3333 23.6667M10.3333 14.3333C10.3333 15.0406 10.6143 15.7189 11.1144 16.219C11.6145 16.719 12.2928 17 13 17C13.7072 17 14.3855 16.719 14.8856 16.219C15.3857 15.7189 15.6667 15.0406 15.6667 14.3333C15.6667 13.6261 15.3857 12.9478 14.8856 12.4477C14.3855 11.9476 13.7072 11.6667 13 11.6667C12.2928 11.6667 11.6145 11.9476 11.1144 12.4477C10.6143 12.9478 10.3333 13.6261 10.3333 14.3333Z" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>`;
    } else if (iconClassEff === 'icon-activity' || iconClassEff === 'icon-request' || iconClassEff === 'icon-success') {
        iconSvg = `<svg width="24" height="24" viewBox="0 0 18 20" fill="none" xmlns="http://www.w3.org/2000/svg" style="display: block; margin: 0 auto;">
            <path d="M4.5 4.75C4.5 3.78477 5.30719 3 6.3 3H16.2C17.1928 3 18 3.78477 18 4.75V12.625C18 13.5902 17.1928 14.375 16.2 14.375H9.4725C9.14062 13.6777 8.63156 13.0762 7.99875 12.625H10.8V11.75C10.8 11.266 11.2022 10.875 11.7 10.875H13.5C13.9978 10.875 14.4 11.266 14.4 11.75V12.625H16.2V4.75H6.3V6.09258C5.77125 5.79453 5.15531 5.625 4.5 5.625V4.75ZM4.5 6.5C4.85457 6.5 5.20567 6.5679 5.53325 6.69982C5.86082 6.83173 6.15847 7.02509 6.40919 7.26884C6.65991 7.5126 6.85879 7.80198 6.99447 8.12046C7.13016 8.43894 7.2 8.78028 7.2 9.125C7.2 9.46972 7.13016 9.81106 6.99447 10.1295C6.85879 10.448 6.65991 10.7374 6.40919 10.9812C6.15847 11.2249 5.86082 11.4183 5.53325 11.5502C5.20567 11.6821 4.85457 11.75 4.5 11.75C4.14543 11.75 3.79433 11.6821 3.46675 11.5502C3.13918 11.4183 2.84153 11.2249 2.59081 10.9812C2.34009 10.7374 2.14121 10.448 2.00553 10.1295C1.86984 9.81106 1.8 9.46972 1.8 9.125C1.8 8.78028 1.86984 8.43894 2.00553 8.12046C2.14121 7.80198 2.34009 7.5126 2.59081 7.26884C2.84153 7.02509 3.13918 6.83173 3.46675 6.69982C3.79433 6.5679 4.14543 6.5 4.5 6.5ZM3.74906 12.625H5.24813C7.32094 12.625 9 14.2574 9 16.2699C9 16.6719 8.66531 17 8.24906 17H0.750938C0.334688 17 0 16.6746 0 16.2699C0 14.2574 1.67906 12.625 3.74906 12.625Z" fill="white"/>
        </svg>`;
    } else if (iconClassEff === 'icon-result') {
        iconSvg = `<svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display: block; margin: 0 auto;">
            <path d="M12 19C10.6318 18.21 9.07983 17.7942 7.5 17.7942C5.92017 17.7942 4.36817 18.21 3 19V5.99996C4.36817 5.21005 5.92017 4.79419 7.5 4.79419C9.07983 4.79419 10.6318 5.21005 12 5.99996M12 19C13.3682 18.21 14.9202 17.7942 16.5 17.7942C18.0798 17.7942 19.6318 18.21 21 19V5.99996C19.6318 5.21005 18.0798 4.79419 16.5 4.79419C14.9202 4.79419 13.3682 5.21005 12 5.99996M12 19V5.99996" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>`;
    } else if (iconClassEff === 'icon-update') {
        iconSvg = `<svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display: block; margin: 0 auto;">
            <path d="M5 12L10 17L20 7" stroke="white" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>`;
    } else if (iconClassEff === 'icon-new') {
        iconSvg = `<svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display: block; margin: 0 auto;">
            <path d="M13.5 6.5L17.5 10.5M19 16L17 19H21L19 22M4 20.0001H8L18.5 9.50006C18.7626 9.23741 18.971 8.92561 19.1131 8.58245C19.2553 8.23929 19.3284 7.87149 19.3284 7.50006C19.3284 7.12862 19.2553 6.76083 19.1131 6.41767C18.971 6.07451 18.7626 5.7627 18.5 5.50006C18.2374 5.23741 17.9256 5.02907 17.5824 4.88693C17.2392 4.74479 16.8714 4.67163 16.5 4.67163C16.1286 4.67163 15.7608 4.74479 15.4176 4.88693C15.0744 5.02907 14.7626 5.23741 14.5 5.50006L4 16.0001V20.0001Z" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>`;
    }
    
    const bgIconLista = attrStyleIconBg(iconBgLista);
    card.innerHTML = `
        <div class="notification-icon ${iconClassEff}"${bgIconLista}>
            ${iconSvg}
        </div>
        <div class="notification-info">
            <div class="notification-title-row">
                <h3 class="notification-title">${notif.titulo}</h3>
                ${notif.temDot ? '<span class="notification-dot"></span>' : ''}
            </div>
            <p class="notification-description">${notif.descricao}</p>
            <div class="notification-meta">
                <span class="notification-time">${notif.tempo}</span>
                <a href="#" class="notification-tag ${notif.tagClass}" role="button" title="Mostrar só notificações desta categoria">${notif.tag}</a>
            </div>
        </div>
    `;
    
    return card;
}

function adicionarEventListenersCards() {
    const cards = document.querySelectorAll('.notification-card');
    cards.forEach(card => {
        card.addEventListener('click', function() {
            const id = parseInt(this.dataset.id);
            
            // Marcar como lida se ainda não estiver lida
            const dot = this.querySelector('.notification-dot');
            if (dot) {
                marcarNotificacaoComoLida(id, this);
            }
            
            // Atualizar estado e painel (mostrarDetalhes alinha o destaque único na lista)
            estado.notificacaoSelecionada = id;
            mostrarDetalhes(id);
            
            // Atualizar URL sem recarregar (usando pushState)
            const urlParams = new URLSearchParams(window.location.search);
            urlParams.set('id', id);
            
            if (estado.filtroAtivo !== 'todas') {
                urlParams.set('filtro', estado.filtroAtivo);
            }
            
            const novaURL = window.location.pathname + '?' + urlParams.toString();
            window.history.pushState({ id: id, filtro: estado.filtroAtivo }, '', novaURL);
        });
    });
}

function marcarNotificacaoComoLida(id, cardElement) {
    // Fazer requisição para marcar como lida
    fetch(`/dash/notificacoes/marcar-lida?id=${id}`, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
        }
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            // Remover a bolinha visualmente
            const dot = cardElement.querySelector('.notification-dot');
            if (dot) {
                dot.remove();
            }
            
            // Atualizar contador de não lidas no header
            atualizarContadorNaoLidas(data.nao_lidas);
            
            // Atualizar visibilidade do botão
            atualizarVisibilidadeBotaoMarcarTodas(data.nao_lidas);
        } else {
            console.error('Erro ao marcar notificação como lida:', data.message);
        }
    })
    .catch(error => {
        console.error('Erro ao marcar notificação como lida:', error);
    });
}

function marcarTodasComoLidas() {
    const markAllBtn = document.querySelector('.mark-all-read-btn');
    if (!markAllBtn) return;
    
    // Adicionar animação
    markAllBtn.classList.add('animating');
    
    // Fazer requisição para marcar todas como lidas
    fetch('/dash/notificacoes/marcar-todas-lidas', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
        }
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            // Remover todas as bolinhas visualmente
            const dots = document.querySelectorAll('.notification-dot');
            dots.forEach(dot => dot.remove());
            
            // Atualizar contador de não lidas
            atualizarContadorNaoLidas(0);
            
            // Esconder o botão com animação suave
            setTimeout(() => {
                markAllBtn.classList.remove('animating');
                atualizarVisibilidadeBotaoMarcarTodas(0);
            }, 400);
        } else {
            console.error('Erro ao marcar todas como lidas:', data.message);
            markAllBtn.classList.remove('animating');
        }
    })
    .catch(error => {
        console.error('Erro ao marcar todas como lidas:', error);
        markAllBtn.classList.remove('animating');
    });
}

function atualizarContadorNaoLidas(naoLidas) {
    const subtitle = document.querySelector('.page-subtitle');
    if (subtitle && naoLidas !== undefined) {
        if (naoLidas === 0) {
            subtitle.textContent = 'Nenhuma nova mensagem';
        } else if (naoLidas === 1) {
            subtitle.textContent = '1 nova mensagem';
        } else {
            subtitle.textContent = `${naoLidas} novas mensagens`;
        }
    }
}

function atualizarVisibilidadeBotaoMarcarTodas(naoLidas) {
    const markAllBtn = document.querySelector('.mark-all-read-btn');
    if (!markAllBtn) return;
    
    // Se naoLidas não foi fornecido, contar as bolinhas no DOM
    if (naoLidas === undefined) {
        const dots = document.querySelectorAll('.notification-dot');
        naoLidas = dots.length;
    }
    
    if (naoLidas > 1) {
        // Mostrar botão se houver mais de uma não lida
        markAllBtn.classList.remove('hiding');
        markAllBtn.style.display = 'flex';
        setTimeout(() => {
            markAllBtn.style.opacity = '1';
            markAllBtn.style.transform = 'scale(1)';
        }, 10);
    } else {
        // Esconder botão se houver 1 ou menos não lidas
        markAllBtn.classList.add('hiding');
        setTimeout(() => {
            markAllBtn.style.display = 'none';
        }, 300);
    }
}

function atualizarDestaqueNotificacao() {
    const cards = document.querySelectorAll('.notification-card');
    const sel = estado.notificacaoSelecionada;
    const selNum = sel == null || sel === '' ? NaN : Number(sel);
    cards.forEach(card => {
        const id = parseInt(card.dataset.id, 10);
        const isActive = Number.isFinite(selNum) && Number.isFinite(id) && id === selNum;
        if (isActive) {
            card.classList.add('active-notification');
        } else {
            card.classList.remove('active-notification');
        }
    });
}

// Função para converter dados do JSON para o formato esperado
function converterDadosJSONParaFormato(dadosJSON) {
    if (!dadosJSON) return null;

    const vv = sanitizarVisualVariant(dadosJSON.visual_variant);
    let iconColor = '';
    if (dadosJSON.icon_color != null && String(dadosJSON.icon_color).trim() !== '') {
        iconColor = String(dadosJSON.icon_color).trim();
    } else if (vv && NOTIF_VARIANT_ICON_COLOR[vv]) {
        iconColor = NOTIF_VARIANT_ICON_COLOR[vv];
    }

    const cat = String(dadosJSON.categoria || '');
    let icUse = dadosJSON.icon_class != null ? String(dadosJSON.icon_class).trim() : '';
    let tagClassUse = dadosJSON.tag_class != null ? String(dadosJSON.tag_class).trim() : '';

    if (!painelProfessorNotificacoesAtivo() && cat === 'atividades') {
        iconColor = NOTIF_ATIVIDADES_ICON_BG_ALUNO;
    }

    return {
        id: dadosJSON.id,
        tipo: dadosJSON.tipo,
        categoria: dadosJSON.categoria,
        iconClass: icUse !== '' ? icUse : undefined,
        iconColor: iconColor !== '' ? iconColor : undefined,
        tagClass: tagClassUse !== '' ? tagClassUse : undefined,
        detalhes: {
            tipo: dadosJSON.tipo_detalhe || dadosJSON.tipo,
            tipo_detalhe: dadosJSON.tipo_detalhe || dadosJSON.tipo,
            remetente: dadosJSON.remetente,
            tempo: dadosJSON.tempo,
            intro: dadosJSON.intro,
            titulo_feedback_resultado: dadosJSON.titulo_feedback_resultado,
            mensagem: dadosJSON.mensagem,
            mensagem_professor: dadosJSON.mensagem_professor,
            como_comecar: dadosJSON.como_comecar,
            feedback_texto: dadosJSON.feedback_texto,
            informacao: dadosJSON.informacao,
            atividade: dadosJSON.atividade,
            resultado: dadosJSON.resultado,
            funcionalidade: dadosJSON.funcionalidade,
            atividades: dadosJSON.atividades,
            professor: dadosJSON.professor,
            informacao_curriculo: dadosJSON.informacao_curriculo,
            estado_atividades: dadosJSON.estado_atividades,
            acoes: Array.isArray(dadosJSON.acoes) ? dadosJSON.acoes : undefined,
            disciplina_nome: dadosJSON.disciplina_nome,
            disciplina_cor: dadosJSON.disciplina_cor,
            disciplina_cor_background: dadosJSON.disciplina_cor_background,
            disciplina_cor_borda: dadosJSON.disciplina_cor_borda,
            convite_contexto: Array.isArray(dadosJSON.convite_contexto) ? dadosJSON.convite_contexto : undefined,
            convite_decisao: dadosJSON.convite_decisao,
            convite_decidido_em: dadosJSON.convite_decidido_em,
            visual_variant: vv,
            icon_color: iconColor,
            botaoTexto: dadosJSON.botao?.texto || 'Ver Detalhes',
            botaoLink: dadosJSON.botao?.link ? dadosJSON.botao.link : '',
            botaoIcon: dadosJSON.botao?.icon || 'play'
        }
    };
}

function obterNotificacaoPorId(id) {
    const idKey = String(id);
    const numId = parseInt(idKey, 10);
    if (window.notificacoesDetalhesData) {
        const raw = window.notificacoesDetalhesData[idKey] ?? window.notificacoesDetalhesData[numId];
        if (raw) {
            return converterDadosJSONParaFormato(raw);
        }
    }
    return notificacoesData.find(n => n.id === numId || String(n.id) === idKey) || null;
}

function notificacaoTemDetalhes(id) {
    return obterNotificacaoPorId(id) !== null;
}

/** Sincroniza o painel direito com cartões visíveis (evita estado “hint” com cartão ativo). */
function sincronizarDetalhesComCartoesVisiveis(idsVisiveis) {
    if (!idsVisiveis || idsVisiveis.length === 0) {
        return;
    }
    const pref = estado.notificacaoSelecionada;
    const prefNum = pref == null || pref === '' ? NaN : Number(pref);
    let id = Number.isFinite(prefNum) && idsVisiveis.includes(prefNum) && notificacaoTemDetalhes(prefNum)
        ? prefNum
        : idsVisiveis.find(i => notificacaoTemDetalhes(i));
    if (id === undefined) {
        id = idsVisiveis[0];
    }
    estado.notificacaoSelecionada = id;
    mostrarDetalhes(id, idsVisiveis);
}

function painelDetalheEhPlaceholderFiltro(container) {
    if (!container) {
        return false;
    }
    return container.querySelector('[data-notification-detail-placeholder="filter-hint"]') !== null;
}

function mostrarDetalhes(id, idsAlternativos) {
    let notif = obterNotificacaoPorId(id);
    const alternativos = Array.isArray(idsAlternativos) ? idsAlternativos : [];

    if (!notif && alternativos.length) {
        for (const alt of alternativos) {
            if (alt === id) {
                continue;
            }
            notif = obterNotificacaoPorId(alt);
            if (notif) {
                id = alt;
                estado.notificacaoSelecionada = id;
                break;
            }
        }
    }

    const detalhesContainer = document.querySelector('.notification-detail-card');
    if (!detalhesContainer) {
        return;
    }

    if (!notif) {
        console.warn('Notificação não encontrada:', id);
        detalhesContainer.classList.add('notification-detail-empty', 'notification-detail-empty--filter-hint');
        detalhesContainer.innerHTML = `
            <div class="atividades-empty-state atividades-empty-state--center atividades-empty-state--in-detail" role="alert" data-notification-detail-placeholder="erro-detalhe">
                <div class="atividades-empty-state__icon" aria-hidden="true"><i class="fas fa-bell"></i></div>
                <h3 class="atividades-empty-state__title">Detalhe indisponível</h3>
                <p class="atividades-empty-state__desc">Não foi possível carregar o detalhe desta notificação. Tenta clicar noutra entrada da lista.</p>
            </div>
        `;
        return;
    }

    detalhesContainer.classList.remove('notification-detail-empty', 'notification-detail-empty--filter-hint');
    
    const detalhes = notif.detalhes;
    
    // Construir o HTML dos detalhes baseado no tipo
    let detalhesHTML = '';
    
    if (notif.tipo === 'recomendacao') {
        detalhesHTML = construirHTMLRecomendacao(detalhes);
    } else if (notif.tipo === 'resultado') {
        detalhesHTML = construirHTMLResultado(detalhes);
    } else if (notif.tipo === 'atualizacao') {
        detalhesHTML = construirHTMLAtualizacao(detalhes);
    } else if (notif.tipo === 'nova') {
        detalhesHTML = construirHTMLNova(detalhes);
    } else if (notif.tipo === 'lembrete') {
        detalhesHTML = construirHTMLLembrete(detalhes);
    } else if (notif.tipo === 'pedido' || notif.tipo === 'aceite') {
        detalhesHTML = construirHTMLProfessor(detalhes, notif.tipo);
    } else if (notif.tipo === 'desfeito') {
        detalhesHTML = construirHTMLConexaoDesfeita(detalhes);
    } else if (notif.tipo === 'atividade_respondida') {
        detalhesHTML = construirHTMLAtividadeRespondida(detalhes);
    } else if (notif.tipo === 'grupo_concluido') {
        detalhesHTML = construirHTMLGrupoConcluido(detalhes);
    } else {
        detalhesHTML = construirHTMLGenerico(detalhes);
    }
    
    detalhesContainer.innerHTML = detalhesHTML;

    estado.notificacaoSelecionada = id;
    if (typeof atualizarDestaqueNotificacao === 'function') {
        atualizarDestaqueNotificacao();
    }
}

function construirHTMLConexaoDesfeita(detalhes) {
    const intro = textoExibivel(detalhes.intro) || '';
    const btnTxt = textoExibivel(detalhes.botaoTexto) || 'Ver conexões';
    const btnLink = String(detalhes.botaoLink || '').trim() || '#';
    const btnIcon = textoExibivel(detalhes.botaoIcon) || 'user';
    const remet = textoExibivel(detalhes.remetente) || 'Sistema';
    const tempo = textoExibivel(detalhes.tempo) || '';
    const hi = iconeHeaderConexaoCategoriaProfessores();
    return `
        <div class="detail-header">
            <div class="detail-icon ${hi.iconClass}" style="background-color:#3B82F6;">
                ${hi.svg}
            </div>
            <div>
                <p class="detail-type">${detalhes.tipo_detalhe || 'Conexão Desfeita'}</p>
                <h2 class="detail-title">${remet} • ${tempo}</h2>
            </div>
        </div>
        <div class="detail-intro-box detail-intro-box--desfeito" style="background-color:#F1F5F9;">
            ${intro ? `<p class="detail-intro">${intro}</p>` : ''}
        </div>
        <a href="${btnLink}" class="detail-button">
            <i class="fas fa-${btnIcon}"></i>
            ${btnTxt}
        </a>
    `;
}

function construirHTMLGrupoConcluido(detalhes) {
    const intro = textoExibivel(detalhes.intro) || '';
    const atividades = Array.isArray(detalhes.atividades) ? detalhes.atividades : [];
    const btnTxt = textoExibivel(detalhes.botaoTexto) || 'Ver grupo';
    const btnLink = String(detalhes.botaoLink || '').trim() || '#';
    const btnIcon = textoExibivel(detalhes.botaoIcon) || 'users';
    const resumoTxt = textoExibivel(detalhes.mensagem) || '';

    const concluidas = atividades.filter(a => String((a && a.status) ? a.status : 'concluida').toLowerCase() === 'concluida');
    const blocosAtividades = chunkArray(concluidas, 3).map((grupo) => `
            <div class="detail-activity-group detail-activity-group--concluida" role="group" aria-label="Atividades concluídas">
                ${grupo.map((a) => htmlCartaoAtividadeNova(a, 'concluida')).join('')}
            </div>`).join('');
    return `
        <div class="detail-header">
            <div class="detail-icon icon-grupo-concluido" style="background-color:#22C55E;">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto;">
                    <path d="M3 21V19C3 17.9391 3.42143 16.9217 4.17157 16.1716C4.92172 15.4214 5.93913 15 7 15H11C12.0609 15 13.0783 15.4214 13.8284 16.1716C14.5786 16.9217 15 17.9391 15 19V21M16 3.13C16.8604 3.35031 17.623 3.85071 18.1676 4.55232C18.7122 5.25392 19.0078 6.11683 19.0078 7.005C19.0078 7.89318 18.7122 8.75608 18.1676 9.45769C17.623 10.1593 16.8604 10.6597 16 10.88M21 21V19C20.9949 18.1172 20.6979 17.2608 20.1553 16.5644C19.6126 15.868 18.8548 15.3707 18 15.15M5 7C5 8.06087 5.42143 9.07828 6.17157 9.82843C6.92172 10.5786 7.93913 11 9 11C10.0609 11 11.0783 10.5786 11.8284 9.82843C12.5786 9.07828 13 8.06087 13 7C13 5.93913 12.5786 4.92172 11.8284 4.17157C11.0783 3.42143 10.0609 3 9 3C7.93913 3 6.92172 3.42143 6.17157 4.17157C5.42143 4.92172 5 5.93913 5 7Z" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </div>
            <div>
                <p class="detail-type">${detalhes.tipo_detalhe || detalhes.tipo || 'Atividades Concluídas no Grupo'}</p>
                <h2 class="detail-title">${(detalhes.remetente || 'Sistema')} • ${detalhes.tempo || ''}</h2>
            </div>
        </div>
        <div class="detail-intro-box" style="background-color:#FFF7ED;">
            ${intro ? `<p class="detail-intro">${intro}</p>` : ''}
            ${blocosAtividades}
        </div>
        ${resumoTxt ? `<div class="detail-message"><h4>Resumo</h4><p>${resumoTxt}</p></div>` : ''}
        <a href="${btnLink}" class="detail-button">
            <i class="fas fa-${btnIcon}"></i>
            ${btnTxt}
        </a>
    `;
}

function construirHTMLRecomendacao(detalhes) {
    const d = detalhes || {};
    const act = (d.atividade && typeof d.atividade === 'object') ? d.atividade : {};
    const tipoTxt = textoExibivel(d.tipo);
    const remTxt = textoExibivel(d.remetente);
    const tempoTxt = textoExibivel(d.tempo);
    const tituloHeader = juntarComSeparador([remTxt, tempoTxt], ' • ');
    const introTxt = textoExibivel(d.intro);
    const msgTxt = textoExibivel(d.mensagem_professor) || textoExibivel(d.mensagem);
    const btnLink = String(d.botaoLink || '').trim() || '#';
    const btnRotuloFinal = textoExibivel(d.botaoTexto) || 'Abrir';

    const tituloAct = textoExibivel(act.titulo);
    const anoAct = textoExibivel(act.ano);
    const discAct = textoExibivel(act.disciplina);
    const profAct = textoExibivel(act.professor);
    const idiomaAct = textoExibivel(act.idioma);
    const descAct = textoExibivel(act.descricao);

    const svgAno = '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M14.6666 5.99992L7.99992 3.33325L1.33325 5.99992L7.99992 8.66658L14.6666 5.99992ZM14.6666 5.99992V9.99992M3.99992 7.06657V10.6666C3.99992 11.197 4.42135 11.7057 5.17149 12.0808C5.92164 12.4559 6.93905 12.6666 7.99992 12.6666C9.06078 12.6666 10.0782 12.4559 10.8283 12.0808C11.5785 11.7057 11.9999 11.197 11.9999 10.6666V7.06657" stroke="#6B7280" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    const svgDisc = '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M4.33333 5C4.33333 5.17681 4.40357 5.34638 4.5286 5.4714C4.65362 5.59643 4.82319 5.66667 5 5.66667C5.17681 5.66667 5.34638 5.59643 5.4714 5.4714C5.59643 5.34638 5.66667 5.17681 5.66667 5C5.66667 4.82319 5.59643 4.65362 5.4714 4.5286C5.34638 4.40357 5.17681 4.33333 5 4.33333C4.82319 4.33333 4.65362 4.40357 4.5286 4.5286C4.40357 4.65362 4.33333 4.82319 4.33333 5Z" stroke="#6B7280" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M2 4V7.448C2.00008 7.80159 2.1406 8.14068 2.39067 8.39067L7.53067 13.5307C7.83197 13.8319 8.24059 14.0012 8.66667 14.0012C9.09274 14.0012 9.50137 13.8319 9.80267 13.5307L13.5307 9.80267C13.8319 9.50137 14.0012 9.09274 14.0012 8.66667C14.0012 8.24059 13.8319 7.83197 13.5307 7.53067L8.39067 2.39067C8.14068 2.1406 7.80159 2.00008 7.448 2H4C3.46957 2 2.96086 2.21071 2.58579 2.58579C2.21071 2.96086 2 3.46957 2 4Z" stroke="#6B7280" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    const svgProf = '<svg width="22" height="18" viewBox="0 0 22 18" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M22 18H0V0H22V18Z" stroke="#E5E7EB"/><path d="M5.75 5.375C5.75 4.6166 6.42266 4 7.25 4H15.5C16.3273 4 17 4.6166 17 5.375V11.5625C17 12.3209 16.3273 12.9375 15.5 12.9375H9.89375C9.61719 12.3896 9.19297 11.917 8.66562 11.5625H11V10.875C11 10.4947 11.3352 10.1875 11.75 10.1875H13.25C13.6648 10.1875 14 10.4947 14 10.875V11.5625H15.5V5.375H7.25V6.42988C6.80937 6.1957 6.29609 6.0625 5.75 6.0625V5.375ZM5.75 6.75C6.04547 6.75 6.33806 6.80335 6.61104 6.907C6.88402 7.01065 7.13206 7.16257 7.34099 7.35409C7.54992 7.54561 7.71566 7.77298 7.82873 8.02322C7.9418 8.27345 8 8.54165 8 8.8125C8 9.08335 7.9418 9.35155 7.82873 9.60178C7.71566 9.85202 7.54992 10.0794 7.34099 10.2709C7.13206 10.4624 6.88402 10.6144 6.61104 10.718C6.33806 10.8217 6.04547 10.875 5.75 10.875C5.45453 10.875 5.16194 10.8217 4.88896 10.718C4.61598 10.6144 4.36794 10.4624 4.15901 10.2709C3.95008 10.0794 3.78434 9.85202 3.67127 9.60178C3.5582 9.35155 3.5 9.08335 3.5 8.8125C3.5 8.54165 3.5582 8.27345 3.67127 8.02322C3.78434 7.77298 3.95008 7.54561 4.15901 7.35409C4.36794 7.16257 4.61598 7.01065 4.88896 6.907C5.16194 6.80335 5.45453 6.75 5.75 6.75ZM5.12422 11.5625H6.37344C8.10078 11.5625 9.5 12.8451 9.5 14.4264C9.5 14.7422 9.22109 15 8.87422 15H2.62578C2.27891 15 2 14.7443 2 14.4264C2 12.8451 3.39922 11.5625 5.12422 11.5625Z" fill="#6B7280"/></svg>';

    let metaInterno = '';
    if (anoAct) metaInterno += `<span class="meta-item">${svgAno}<span>${anoAct}</span></span>`;
    if (discAct) metaInterno += `<span class="meta-item">${svgDisc}<span>${discAct}</span></span>`;
    if (profAct) metaInterno += `<span class="meta-item">${svgProf}<span>${profAct}</span></span>`;
    if (idiomaAct) metaInterno += `<span class="detail-badge">${idiomaAct}</span>`;
    const metaRow = metaInterno ? `<div class="detail-activity-meta">${metaInterno}</div>` : '';

    const tituloActHtml = tituloAct ? `<h3 class="detail-activity-title">${tituloAct}</h3>` : '';
    const descHtml = descAct ? `<div class="detail-activity-description"><p>${descAct}</p></div>` : '';
    const infoCol = (tituloActHtml || metaRow)
        ? `<div class="detail-activity-info">${tituloActHtml}${metaRow}</div>`
        : '';

    const titleOnlyCard = Boolean(tituloAct && !metaRow && !descHtml);
    const clsTitleOnly = titleOnlyCard ? ' detail-activity-card--title-only' : '';

    const blocoAtividade = (infoCol || descHtml)
        ? `
            <div class="detail-activity-card${clsTitleOnly}">
                <div class="detail-activity-header">
                    <div class="detail-activity-icon">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display: block; margin: 0 auto;">
                            <path d="M13.5 6.50006L17.5 10.5001M19 16.0001L17 19.0001H21L19 22.0001M4 20.0001H8L18.5 9.50006C18.7626 9.23741 18.971 8.92561 19.1131 8.58245C19.2553 8.23929 19.3284 7.87149 19.3284 7.50006C19.3284 7.12862 19.2553 6.76083 19.1131 6.41767C18.971 6.07451 18.7626 5.7627 18.5 5.50006C18.2374 5.23741 17.9256 5.02907 17.5824 4.88693C17.2392 4.74479 16.8714 4.67163 16.5 4.67163C16.1286 4.67163 15.7608 4.74479 15.4176 4.88693C15.0744 5.02907 14.7626 5.23741 14.5 5.50006L4 16.0001V20.0001Z" stroke="#07489E" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </div>
                    ${infoCol}
                </div>
                ${descHtml}
            </div>`
        : '';

    const tipoHtml = tipoTxt ? `<p class="detail-type">${tipoTxt}</p>` : '';
    const headerTituloHtml = tituloHeader ? `<h2 class="detail-title">${tituloHeader}</h2>` : '';
    const introHtml = introTxt ? `<p class="detail-intro">${introTxt}</p>` : '';
    const msgBloco = msgTxt
        ? `<div class="detail-message"><h4>Mensagem da Prof.:</h4><p>${msgTxt}</p></div>`
        : '';

    return `
        <div class="detail-header">
            <div class="detail-icon">
                <svg width="40" height="32" viewBox="0 0 40 32" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <path d="M10 4C10 1.79375 11.7937 0 14 0H36C38.2062 0 40 1.79375 40 4V22C40 24.2062 38.2062 26 36 26H21.05C20.3125 24.4062 19.1812 23.0312 17.775 22H24V20C24 18.8937 24.8937 18 26 18H30C31.1063 18 32 18.8937 32 20V22H36V4H14V7.06875C12.825 6.3875 11.4563 6 10 6V4ZM10 8C10.7879 8 11.5681 8.1552 12.2961 8.45672C13.0241 8.75825 13.6855 9.20021 14.2426 9.75736C14.7998 10.3145 15.2417 10.9759 15.5433 11.7039C15.8448 12.4319 16 13.2121 16 14C16 14.7879 15.8448 15.5681 15.5433 16.2961C15.2417 17.0241 14.7998 17.6855 14.2426 18.2426C13.6855 18.7998 13.0241 19.2417 12.2961 19.5433C11.5681 19.8448 10.7879 20 10 20C9.21207 20 8.43185 19.8448 7.7039 19.5433C6.97595 19.2417 6.31451 18.7998 5.75736 18.2426C5.20021 17.6855 4.75825 17.0241 4.45672 16.2961C4.15519 15.5681 4 14.7879 4 14C4 13.2121 4.15519 12.4319 4.45672 11.7039C4.75825 10.9759 5.20021 10.3145 5.75736 9.75736C6.31451 9.20021 6.97595 8.75825 7.7039 8.45672C8.43185 8.1552 9.21207 8 10 8ZM8.33125 22H11.6625C16.2687 22 20 25.7312 20 30.3312C20 31.25 19.2562 32 18.3312 32H1.66875C0.74375 32 0 31.2562 0 30.3312C0 25.7312 3.73125 22 8.33125 22Z" fill="#3B82F6"/>
                </svg>
            </div>
            <div>
                ${tipoHtml}
                ${headerTituloHtml}
            </div>
        </div>

        <div class="detail-intro-box">
            ${introHtml}
            ${blocoAtividade}
        </div>

        ${msgBloco}

        <a href="${btnLink}" class="detail-button">
            <i class="fas fa-${d.botaoIcon || 'play'}"></i>
            ${btnRotuloFinal}
        </a>
    `;
}

function construirHTMLResultado(detalhes) {
    const tipoRotulo = detalhes.tipo_detalhe || detalhes.tipo || 'Resultado de Atividade';
    const res = detalhes.resultado && typeof detalhes.resultado === 'object' ? detalhes.resultado : null;
    const btnResultadoFinal = textoExibivel(detalhes.botaoTexto) || 'Abrir';
    const tempoGastoTxt = res && res.tempoGasto != null ? String(res.tempoGasto) : '';
    const tempoGastoTitleAttr = tempoGastoTxt !== ''
        ? ` title="${tempoGastoTxt.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;')}"`
        : '';
    const blocoPontuacao = res
        ? `
            <div class="detail-activity-card detail-result-score-card">
                <div class="detail-result-score-inner">
                    <div class="detail-result-score-main">${res.pontuacao}/${res.total}</div>
                    <div class="detail-result-score-percent">${res.percentagem}% de acertos</div>
                    <div class="detail-result-score-stats">
                        <div class="detail-result-stat">
                            <div class="detail-result-stat-label">Questões Corretas</div>
                            <div class="detail-result-stat-value">${res.questoesCorretas}/${res.questoesTotal}</div>
                        </div>
                        <div class="detail-result-stat detail-result-stat--tempo">
                            <div class="detail-result-stat-label">${res.tempoLabel && String(res.tempoLabel).trim() !== '' ? res.tempoLabel : 'Tempo gasto'}</div>
                            <div class="detail-result-stat-value detail-result-stat-value--tempo"${tempoGastoTitleAttr}>${tempoGastoTxt}</div>
                        </div>
                    </div>
                </div>
            </div>`
        : '';

    const introRes = textoExibivel(detalhes.intro);
    const msgRes = textoExibivel(detalhes.feedback_texto) || textoExibivel(detalhes.mensagem);
    const linhaRemTempoRes = juntarComSeparador([textoExibivel(detalhes.remetente), textoExibivel(detalhes.tempo)], ' • ');
    const h2ResHtml = linhaRemTempoRes ? `<h2 class="detail-title">${linhaRemTempoRes}</h2>` : '';

    return `
        <div class="detail-header detail-header--resultado">
            <div class="detail-icon detail-icon--resultado">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display: block; margin: 0 auto;">
                    <path d="M12 19C10.6318 18.21 9.07983 17.7942 7.5 17.7942C5.92017 17.7942 4.36817 18.21 3 19V5.99996C4.36817 5.21005 5.92017 4.79419 7.5 4.79419C9.07983 4.79419 10.6318 5.21005 12 5.99996M12 19C13.3682 18.21 14.9202 17.7942 16.5 17.7942C18.0798 17.7942 19.6318 18.21 21 19V5.99996C19.6318 5.21005 18.0798 4.79419 16.5 4.79419C14.9202 4.79419 13.3682 5.21005 12 5.99996M12 19V5.99996" stroke="#ea580c" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </div>
            <div>
                <p class="detail-type">${tipoRotulo}</p>
                ${h2ResHtml}
            </div>
        </div>

        <div class="detail-intro-box detail-intro-box--resultado">
            ${introRes ? `<p class="detail-intro">${introRes}</p>` : ''}
            ${blocoPontuacao}
        </div>

        ${msgRes ? `<div class="detail-message">
            <h4>${detalhes.titulo_feedback_resultado || tituloFeedbackResultadoNotificacao(res ? res.percentagem : 0)}</h4>
            <p>${msgRes}</p>
        </div>` : ''}

        <a href="${String(detalhes.botaoLink || '').trim() || '#'}" class="detail-button">
            <i class="fas fa-${detalhes.botaoIcon || 'chart-line'}"></i>
            ${btnResultadoFinal}
        </a>
    `;
}

function construirHTMLAtualizacao(detalhes) {
    const comoComecarTxt = textoExibivel(detalhes.como_comecar) || textoExibivel(detalhes.mensagem) || '';
    return `
        <div class="detail-header">
            <div class="detail-icon" style="background-color: #F3E8FF; color: #A855F7;">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display: block; margin: 0 auto;">
                    <path d="M5 12L10 17L20 7" stroke="#A855F7" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </div>
            <div>
                <p class="detail-type">${detalhes.tipo}</p>
                <h2 class="detail-title">${detalhes.remetente} • ${detalhes.tempo}</h2>
            </div>
        </div>

        <div class="detail-intro-box" style="background-color: #FAF5FF;">
            <p class="detail-intro">${detalhes.intro}</p>
            
            <div class="detail-activity-card" style="background-color: #ffffff; border-color: #E9D5FF;">
                <div style="padding: 20px;">
                    <h3 style="font-size: 18px; font-weight: 600; color: #1F2937; margin-bottom: 12px;">
                        ${detalhes.funcionalidade.titulo}
                    </h3>
                    <p style="font-size: 14px; color: #6B7280; margin-bottom: 16px;">
                        ${detalhes.funcionalidade.descricao}
                    </p>
                    <div style="margin-top: 16px;">
                        <h4 style="font-size: 14px; font-weight: 600; color: #1F2937; margin-bottom: 8px;">Benefícios:</h4>
                        <ul style="list-style: none; padding: 0; margin: 0;">
                            ${detalhes.funcionalidade.beneficios.map(b => `
                                <li style="font-size: 14px; color: #6B7280; margin-bottom: 8px; padding-left: 24px; position: relative;">
                                    <span style="position: absolute; left: 0; color: #A855F7;">✓</span>
                                    ${b}
                                </li>
                            `).join('')}
                        </ul>
                    </div>
                </div>
            </div>
        </div>

        <div class="detail-message">
            <h4>Como começar:</h4>
            <p>${comoComecarTxt}</p>
        </div>

        ${detalhes.botaoLink && String(detalhes.botaoLink).trim() !== '' ? `
        <a href="${detalhes.botaoLink}" class="detail-button">
            <i class="fas fa-${detalhes.botaoIcon || 'rocket'}"></i>
            ${detalhes.botaoTexto || 'Explorar Funcionalidade'}
        </a>` : ''}
    `;
}

function normalizarStatusSubatividade(atividade) {
    const raw = String(atividade && atividade.status != null ? atividade.status : 'ativa').toLowerCase();
    return ['ativa', 'concluida', 'excluida'].includes(raw) ? raw : 'ativa';
}

function particionarAtividadesTipoNova(atividades) {
    const ativas = [];
    const concluidas = [];
    const excluidas = [];
    for (const a of atividades) {
        const st = normalizarStatusSubatividade(a);
        if (st === 'concluida') concluidas.push(a);
        else if (st === 'excluida') excluidas.push(a);
        else ativas.push(a);
    }
    return { ativas, concluidas, excluidas };
}

function chunkArray(arr, size) {
    const out = [];
    for (let i = 0; i < arr.length; i += size) {
        out.push(arr.slice(i, i + size));
    }
    return out;
}

function svgIconeSubatividadeNova(st) {
    if (st === 'concluida') {
        return `<svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display: block; margin: 0 auto;">
            <path d="M22 12C22 17.5228 17.5228 22 12 22C6.47715 22 2 17.5228 2 12C2 6.47715 6.47715 2 12 2C17.5228 2 22 6.47715 22 12Z" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
            <path d="M8 12.5L11 15.5L16 9.5" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>`;
    }
    if (st === 'excluida') {
        return `<svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display: block; margin: 0 auto;">
            <path d="M3 6h18" stroke-width="2" stroke-linecap="round"/>
            <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6h14z" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
            <path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
            <path d="M10 11v6M14 11v6" stroke-width="2" stroke-linecap="round"/>
        </svg>`;
    }
    return `<svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display: block; margin: 0 auto;">
        <path d="M13.5 6.50006L17.5 10.5001M19 16.0001L17 19.0001H21L19 22.0001M4 20.0001H8L18.5 9.50006C18.7626 9.23741 18.971 8.92561 19.1131 8.58245C19.2553 8.23929 19.3284 7.87149 19.3284 7.50006C19.3284 7.12862 19.2553 6.76083 19.1131 6.41767C18.971 6.07451 18.7626 5.7627 18.5 5.50006C18.2374 5.23741 17.9256 5.02907 17.5824 4.88693C17.2392 4.74479 16.8714 4.67163 16.5 4.67163C16.1286 4.67163 15.7608 4.74479 15.4176 4.88693C15.0744 5.02907 14.7626 5.23741 14.5 5.50006L4 16.0001V20.0001Z" stroke="#F97316" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
    </svg>`;
}

function htmlCartaoAtividadeNova(atividade, st) {
    const tit = textoExibivel(atividade.titulo);
    const disc = textoExibivel(atividade.disciplina);
    const desc = textoExibivel(atividade.descricao);
    const svgDiscNova = '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M4.33333 5C4.33333 5.17681 4.40357 5.34638 4.5286 5.4714C4.65362 5.59643 4.82319 5.66667 5 5.66667C5.17681 5.66667 5.34638 5.59643 5.4714 5.4714C5.59643 5.34638 5.66667 5.17681 5.66667 5C5.66667 4.82319 5.59643 4.65362 5.4714 4.5286C5.34638 4.40357 5.17681 4.33333 5 4.33333C4.82319 4.33333 4.65362 4.40357 4.5286 4.5286C4.40357 4.65362 4.33333 4.82319 4.33333 5Z" stroke="#6B7280" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M2 4V7.448C2.00008 7.80159 2.1406 8.14068 2.39067 8.39067L7.53067 13.5307C7.83197 13.8319 8.24059 14.0012 8.66667 14.0012C9.09274 14.0012 9.50137 13.8319 9.80267 13.5307L13.5307 9.80267C13.8319 9.50137 14.0012 9.09274 14.0012 8.66667C14.0012 8.24059 13.8319 7.83197 13.5307 7.53067L8.39067 2.39067C8.14068 2.1406 7.80159 2.00008 7.448 2H4C3.46957 2 2.96086 2.21071 2.58579 2.58579C2.21071 2.96086 2 3.46957 2 4Z" stroke="#6B7280" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    const titHtml = tit ? `<h3 class="detail-activity-title">${tit}</h3>` : '';
    const metaHtml = disc
        ? `<div class="detail-activity-meta"><span class="meta-item">${svgDiscNova}<span>${disc}</span></span></div>`
        : '';
    const infoHtml = (titHtml || metaHtml) ? `<div class="detail-activity-info">${titHtml}${metaHtml}</div>` : '';
    const descHtml = desc ? `<div class="detail-activity-description"><p>${desc}</p></div>` : '';
    const clsTitleOnly = tit && !disc && !desc ? ' detail-activity-card--title-only' : '';
    return `
                <div class="detail-activity-card detail-activity-card--nova detail-activity-card--status-${st}${clsTitleOnly}">
                    <div class="detail-activity-header">
                        <div class="detail-activity-icon detail-activity-icon--nova" aria-hidden="true">
                            ${svgIconeSubatividadeNova(st)}
                        </div>
                        ${infoHtml}
                    </div>
                    ${descHtml}
                </div>`;
}

function construirHTMLNova(detalhes) {
    const atividades = Array.isArray(detalhes.atividades) ? detalhes.atividades : [];
    const { ativas, concluidas, excluidas } = particionarAtividadesTipoNova(atividades);
    const blocosAtividades = [
        ...ativas.map((a) => htmlCartaoAtividadeNova(a, 'ativa')),
        ...chunkArray(concluidas, 3).map((grupo) => `
                <div class="detail-activity-group detail-activity-group--concluida" role="group" aria-label="Atividades concluídas">
                    ${grupo.map((a) => htmlCartaoAtividadeNova(a, 'concluida')).join('')}
                </div>`),
        ...chunkArray(excluidas, 3).map((grupo) => `
                <div class="detail-activity-group detail-activity-group--excluida" role="group" aria-label="Atividades excluídas">
                    ${grupo.map((a) => htmlCartaoAtividadeNova(a, 'excluida')).join('')}
                </div>`),
    ].join('');
    const resumoEstado = detalhes.estado_atividades || {};
    const qtdExcluidas = Number(resumoEstado.excluidas || 0);
    const qtdConcluidas = Number(resumoEstado.concluidas || 0);
    const qtdAtivas = Number(resumoEstado.ativas || 0);
    const totalEstados = qtdExcluidas + qtdConcluidas + qtdAtivas;
    let badgesHeaderHtml = '';
    if (totalEstados > 0) {
        const parts = [];
        if (qtdExcluidas > 0) {
            parts.push(`<span class="activity-status-tag activity-status-tag--excluida">${qtdExcluidas === 1 ? '1 excluída' : `${qtdExcluidas} excluídas`}</span>`);
        }
        if (qtdConcluidas > 0) {
            parts.push(`<span class="activity-status-tag activity-status-tag--concluida">${qtdConcluidas === 1 ? '1 concluída' : `${qtdConcluidas} concluídas`}</span>`);
        }
        if (qtdAtivas > 0) {
            parts.push(`<span class="activity-status-tag activity-status-tag--ativa">${qtdAtivas === 1 ? '1 disponível' : `${qtdAtivas} disponíveis`}</span>`);
        }
        badgesHeaderHtml = `<span class="detail-meta-sep" aria-hidden="true">·</span><div class="detail-header-status-badges" role="group" aria-label="Estado das atividades na notificação">${parts.join('')}</div>`;
    }

    const vv = sanitizarVisualVariant(detalhes.visual_variant);
    const clsHeaderVv = vv ? ` detail-header--vv-${vv}` : '';
    const clsIconVv = vv ? ` detail-icon--vv-${vv}` : '';
    const corIcone = (detalhes.icon_color && String(detalhes.icon_color).trim()) || (vv ? NOTIF_VARIANT_ICON_COLOR[vv] : '') || '#F97316';
    const tipoRaw = detalhes && detalhes.tipo ? String(detalhes.tipo).trim() : '';
    const tipoDetalhe = detalhes && detalhes.tipo_detalhe ? String(detalhes.tipo_detalhe).trim() : '';
    const isLembrete = tipoRaw === 'lembrete' || tipoDetalhe === 'Lembrete de Atividade';
    const infoCurriculo = detalhes && detalhes.informacao_curriculo != null ? String(detalhes.informacao_curriculo).trim() : '';
    const temInfoCurriculo = infoCurriculo !== '';
    const temResumoEstado = (qtdExcluidas > 0 || qtdConcluidas > 0);
    const infoBoxHtml = (!isLembrete && (temInfoCurriculo || temResumoEstado)) ? `
        <div class="detail-message">
            <h4>Informação:</h4>
            <p>${temInfoCurriculo ? infoCurriculo : detalhes.mensagem}</p>
            ${temResumoEstado ? `
            <p class="notification-status-summary">
                ${qtdExcluidas > 0 ? `${qtdExcluidas} atividade(s) indisponivel(is) (excluida(s)).` : ''}
                ${qtdConcluidas > 0 ? `${qtdConcluidas} atividade(s) concluida(s).` : ''}
            </p>` : ''}
        </div>` : '';

    return `
        <div class="detail-header${clsHeaderVv}">
            <div class="detail-icon${clsIconVv}"${attrStyleIconBg(corIcone)}>
                ${SVG_ICONE_DETALHE_NOVA}
            </div>
            <div class="detail-header-main">
                <p class="detail-type">${detalhes.tipo_detalhe || detalhes.tipo || 'Novas atividades'}</p>
                <div class="detail-title-row">
                    ${htmlNotifVariantPills(vv)}
                    <h2 class="detail-title">${detalhes.remetente} • ${detalhes.tempo}</h2>
                    ${badgesHeaderHtml}
                </div>
            </div>
        </div>

        <div class="detail-intro-box" style="background-color: #FFF7ED;">
            <p class="detail-intro">${detalhes.intro}</p>
            ${blocosAtividades}
        </div>

        ${infoBoxHtml}

        <a href="${detalhes.botaoLink}" class="detail-button">
            <i class="fas fa-${detalhes.botaoIcon || 'list'}"></i>
            ${detalhes.botaoTexto}
        </a>
    `;
}

function construirHTMLLembrete(detalhes) {
    const d = detalhes || {};
    const vv = sanitizarVisualVariant(d.visual_variant || 'lembrete');
    const clsHeaderVv = vv ? ` detail-header--vv-${vv}` : '';
    const clsIconVv = vv ? ` detail-icon--vv-${vv}` : '';
    const corIcone = (d.icon_color && String(d.icon_color).trim()) || (vv ? NOTIF_VARIANT_ICON_COLOR[vv] : '') || '#F97316';

    const tipoRotulo = d.tipo_detalhe || d.tipo || 'Lembrete de Atividade';
    const headerTxt = juntarComSeparador([textoExibivel(d.remetente) || 'Sistema', textoExibivel(d.tempo)], ' • ');
    const introTxt = textoExibivel(d.intro);

    const introHtml = introTxt ? `<p class="detail-intro">${introTxt}</p>` : '';

    return `
        <div class="detail-header${clsHeaderVv}">
            <div class="detail-icon${clsIconVv}"${attrStyleIconBg(corIcone)}>
                ${SVG_ICONE_DETALHE_LEMBRETE}
            </div>
            <div class="detail-header-main">
                <p class="detail-type">${tipoRotulo}</p>
                <div class="detail-title-row">
                    ${htmlNotifVariantPills(vv)}
                    <h2 class="detail-title">${headerTxt}</h2>
                </div>
            </div>
        </div>

        <div class="detail-intro-box" style="background-color: #FFF7ED;">
            ${introHtml}
        </div>
    `;
}

function construirHTMLAtividadeRespondida(detalhes) {
    const tipoRotulo = detalhes.tipo_detalhe || detalhes.tipo || 'Resultado de Atividade';
    const res = detalhes.resultado && typeof detalhes.resultado === 'object' ? detalhes.resultado : null;
    const headerTxt = juntarComSeparador([textoExibivel(detalhes.remetente), textoExibivel(detalhes.tempo)], ' • ');
    const introTxt = textoExibivel(detalhes.intro);

    const scoreCard = res
        ? `
            <div class="detail-activity-card detail-result-score-card">
                <div class="detail-result-score-inner">
                    <div class="detail-result-score-main">${Number(res.pontuacao ?? 0)}/${Number(res.total ?? 100)}</div>
                    <div class="detail-result-score-percent">${Number(res.percentagem ?? 0)}% de acertos</div>
                    <div class="detail-result-score-stats">
                        ${(Number(res.questoesTotal ?? 0) > 0) ? `
                        <div class="detail-result-stat">
                            <div class="detail-result-stat-label">Questões Corretas</div>
                            <div class="detail-result-stat-value">${Number(res.questoesCorretas ?? 0)}/${Number(res.questoesTotal ?? 0)}</div>
                        </div>` : ''}
                        <div class="detail-result-stat detail-result-stat--tempo">
                            <div class="detail-result-stat-label">${textoExibivel(res.tempoLabel) || 'Tempo'}</div>
                            <div class="detail-result-stat-value detail-result-stat-value--tempo">${textoExibivel(res.tempoGasto) || '—'}</div>
                        </div>
                    </div>
                </div>
            </div>`
        : '';

    const resumoTxt = textoExibivel(detalhes.informacao) || textoExibivel(detalhes.mensagem) || '';
    const resumoHtml = resumoTxt
        ? `<div class="detail-message"><h4>Resumo</h4><p>${resumoTxt}</p></div>`
        : '';

    return `
        <div class="detail-header detail-header--resultado">
            <div class="detail-icon detail-icon--resultado">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display: block; margin: 0 auto;">
                    <path d="M12 19C10.6318 18.21 9.07983 17.7942 7.5 17.7942C5.92017 17.7942 4.36817 18.21 3 19V5.99996C4.36817 5.21005 5.92017 4.79419 7.5 4.79419C9.07983 4.79419 10.6318 5.21005 12 5.99996M12 19C13.3682 18.21 14.9202 17.7942 16.5 17.7942C18.0798 17.7942 19.6318 18.21 21 19V5.99996C19.6318 5.21005 18.0798 4.79419 16.5 4.79419C14.9202 4.79419 13.3682 5.21005 12 5.99996M12 19V5.99996" stroke="#ea580c" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </div>
            <div>
                <p class="detail-type">${tipoRotulo}</p>
                ${headerTxt ? `<h2 class="detail-title">${headerTxt}</h2>` : ''}
            </div>
        </div>

        <div class="detail-intro-box detail-intro-box--resultado">
            ${introTxt ? `<p class="detail-intro">${introTxt}</p>` : ''}
            ${scoreCard}
        </div>

        ${resumoHtml}

        <a href="${String(detalhes.botaoLink || '').trim() || '#'}" class="detail-button">
            <i class="fas fa-${detalhes.botaoIcon || 'clipboard-list'}"></i>
            ${textoExibivel(detalhes.botaoTexto) || 'Ver Respostas'}
        </a>
    `;
}

function construirHTMLGenerico(detalhes) {
    return `
        <div class="detail-header">
            <div class="detail-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M5 12L10 17L20 7" stroke="white" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </div>
            <div>
                <p class="detail-type">${detalhes.tipo || 'Notificação'}</p>
                <h2 class="detail-title">${detalhes.remetente || 'Sistema'} • ${detalhes.tempo}</h2>
            </div>
        </div>
        <div class="detail-intro-box">
            <p class="detail-intro">${detalhes.intro || ''}</p>
        </div>
        <div class="detail-message">
            <p>${detalhes.mensagem || ''}</p>
        </div>
        <a href="${detalhes.botaoLink || '#'}" class="detail-button">
            <i class="fas fa-${detalhes.botaoIcon || 'arrow-right'}"></i>
            ${detalhes.botaoTexto || 'Ver'}
        </a>
    `;
}

function construirHTMLProfessor(detalhes, tipo) {
    const isPedido = tipo === 'pedido';
    const hi = iconeHeaderConexaoCategoriaProfessores();
    const acoes = Array.isArray(detalhes && detalhes.acoes) ? detalhes.acoes : null;
    if (acoes && acoes.length) {
        const rem = textoExibivel(detalhes.remetente) || 'Sistema';
        const tempo = textoExibivel(detalhes.tempo) || '';
        const intro = textoExibivel(detalhes.intro) || '';
        const disc = textoExibivel(detalhes.disciplina_nome) || '';
        const discStyle = estiloBadgeDisciplinaConvite(detalhes);
        const discClasses = ['detail-pill', 'detail-pill--disc'];
        if (discStyle) {
            discClasses.push('detail-pill--disc-materia', 'teacher-tag-subject');
        }
        const contexto = Array.isArray(detalhes.convite_contexto) ? detalhes.convite_contexto : [];
        const decisao = textoExibivel(detalhes.convite_decisao) || '';

        const pills = `
            <div class="detail-invite-pills" role="group" aria-label="Detalhes do convite">
                <span class="detail-pill detail-pill--invite">Convite</span>
                ${disc ? `<span class="${discClasses.join(' ')}"${discStyle ? ` style="${discStyle}"` : ''}>${disc}</span>` : ''}
                ${decisao === 'aceito' ? `<span class="detail-pill detail-pill--ok">Aceito</span>` : (decisao === 'recusado' ? `<span class="detail-pill detail-pill--no">Recusado</span>` : '')}
            </div>
        `;

        const contextoHtml = contexto.length
            ? `<div class="detail-context-card" role="note" aria-label="O que acontece com este convite">
                    <ul class="detail-context-list">
                        ${contexto.map((linha) => `<li>${textoExibivel(linha)}</li>`).join('')}
                    </ul>
               </div>`
            : '';
        const decisaoHtml = decisao
            ? `<div class="detail-decision-banner detail-decision-banner--${decisao === 'aceito' ? 'ok' : 'no'}">
                    ${decisao === 'aceito' ? 'Aceitou este convite.' : 'Recusou este convite.'}
               </div>`
            : '';

        const selId = estado && estado.notificacaoSelecionada != null ? String(estado.notificacaoSelecionada) : '';
        const cardAtivo = selId
            ? document.querySelector(`.notification-card[data-id="${CSS.escape(selId)}"]`)
            : document.querySelector('.notification-card.active-notification');
        const estaArquivada = cartaoEstaArquivado(cardAtivo);
        const acoesHtml = `
            <div class="detail-actions">
                ${acoes.map((a) => {
                    const txt = textoExibivel(a && a.texto);
                    const link = a && a.link != null ? String(a.link).trim() : '';
                    const icon = textoExibivel(a && a.icon) || 'rocket';
                    const variant = textoExibivel(a && a.variant) || 'primary';
                    if (!txt || !link) return '';
                    if (estaArquivada) {
                        return `<a href="#" aria-disabled="true" tabindex="-1" class="detail-button detail-button--${variant} detail-button--disabled">
                                    <i class="fas fa-${icon}"></i>
                                    ${txt}
                                </a>`;
                    }
                    return `<a href="${link}" class="detail-button detail-button--${variant}">
                                <i class="fas fa-${icon}"></i>
                                ${txt}
                            </a>`;
                }).join('')}
            </div>
        `;

        return `
            <div class="detail-header">
                <div class="detail-icon ${hi.iconClass}" style="background-color:#3B82F6;">
                    ${hi.svg}
                </div>
                <div>
                    <p class="detail-type">${detalhes.tipo || 'Convite de Conexão'}</p>
                    <div class="detail-title-row">
                        <h2 class="detail-title">${rem} • ${tempo}</h2>
                        ${pills}
                    </div>
                </div>
            </div>

            <div class="detail-intro-box">
                ${intro ? `<p class="detail-intro">${intro}</p>` : ''}
                ${contextoHtml}
                ${decisaoHtml}
            </div>

            ${acoesHtml}
        `;
    }
    return `
        <div class="detail-header">
            <div class="detail-icon ${hi.iconClass}" style="background-color:#3B82F6;">
                ${hi.svg}
            </div>
            <div>
                <p class="detail-type">${detalhes.tipo}</p>
                <h2 class="detail-title">${detalhes.remetente} • ${detalhes.tempo}</h2>
            </div>
        </div>

        <div class="detail-intro-box">
            <p class="detail-intro">${detalhes.intro}</p>
            
            <div class="detail-activity-card${(detalhes.professor && detalhes.professor.descricao != null && String(detalhes.professor.descricao).trim() !== '') ? '' : ' detail-activity-card--no-description'}">
                <div class="detail-activity-header">
                    <div class="detail-activity-icon">
                        <svg width="24" height="24" viewBox="0 0 18 20" fill="none" xmlns="http://www.w3.org/2000/svg" style="display: block; margin: 0 auto;">
                            <path d="M4.5 4.75C4.5 3.78477 5.30719 3 6.3 3H16.2C17.1928 3 18 3.78477 18 4.75V12.625C18 13.5902 17.1928 14.375 16.2 14.375H9.4725C9.14062 13.6777 8.63156 13.0762 7.99875 12.625H10.8V11.75C10.8 11.266 11.2022 10.875 11.7 10.875H13.5C13.9978 10.875 14.4 11.266 14.4 11.75V12.625H16.2V4.75H6.3V6.09258C5.77125 5.79453 5.15531 5.625 4.5 5.625V4.75ZM4.5 6.5C4.85457 6.5 5.20567 6.5679 5.53325 6.69982C5.86082 6.83173 6.15847 7.02509 6.40919 7.26884C6.65991 7.5126 6.85879 7.80198 6.99447 8.12046C7.13016 8.43894 7.2 8.78028 7.2 9.125C7.2 9.46972 7.13016 9.81106 6.99447 10.1295C6.85879 10.448 6.65991 10.7374 6.40919 10.9812C6.15847 11.2249 5.86082 11.4183 5.53325 11.5502C5.20567 11.6821 4.85457 11.75 4.5 11.75C4.14543 11.75 3.79433 11.6821 3.46675 11.5502C3.13918 11.4183 2.84153 11.2249 2.59081 10.9812C2.34009 10.7374 2.14121 10.448 2.00553 10.1295C1.86984 9.81106 1.8 9.46972 1.8 9.125C1.8 8.78028 1.86984 8.43894 2.00553 8.12046C2.14121 7.80198 2.34009 7.5126 2.59081 7.26884C2.84153 7.02509 3.13918 6.83173 3.46675 6.69982C3.79433 6.5679 4.14543 6.5 4.5 6.5ZM3.74906 12.625H5.24813C7.32094 12.625 9 14.2574 9 16.2699C9 16.6719 8.66531 17 8.24906 17H0.750938C0.334688 17 0 16.6746 0 16.2699C0 14.2574 1.67906 12.625 3.74906 12.625Z" fill="#3B82F6"/>
                        </svg>
                    </div>
                    <div class="detail-activity-info">
                        <h3 class="detail-activity-title">${detalhes.professor ? detalhes.professor.nome : ''}</h3>
                        <div class="detail-activity-meta">
                            <span class="meta-item">
                                <svg width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
                                    <path d="M4.33333 5C4.33333 5.17681 4.40357 5.34638 4.5286 5.4714C4.65362 5.59643 4.82319 5.66667 5 5.66667C5.17681 5.66667 5.34638 5.59643 5.4714 5.4714C5.59643 5.34638 5.66667 5.17681 5.66667 5C5.66667 4.82319 5.59643 4.65362 5.4714 4.5286C5.34638 4.40357 5.17681 4.33333 5 4.33333C4.82319 4.33333 4.65362 4.40357 4.5286 4.5286C4.40357 4.65362 4.33333 4.82319 4.33333 5Z" stroke="#6B7280" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                                    <path d="M2 4V7.448C2.00008 7.80159 2.1406 8.14068 2.39067 8.39067L7.53067 13.5307C7.83197 13.8319 8.24059 14.0012 8.66667 14.0012C9.09274 14.0012 9.50137 13.8319 9.80267 13.5307L13.5307 9.80267C13.8319 9.50137 14.0012 9.09274 14.0012 8.66667C14.0012 8.24059 13.8319 7.83197 13.5307 7.53067L8.39067 2.39067C8.14068 2.1406 7.80159 2.00008 7.448 2H4C3.46957 2 2.96086 2.21071 2.58579 2.58579C2.21071 2.96086 2 3.46957 2 4Z" stroke="#6B7280" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                                </svg>
                                <span>${detalhes.professor ? detalhes.professor.disciplina : ''}</span>
                            </span>
                            <span class="meta-item">
                                <svg width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
                                    <path d="M14.6666 5.99992L7.99992 3.33325L1.33325 5.99992L7.99992 8.66658L14.6666 5.99992ZM14.6666 5.99992V9.99992M3.99992 7.06657V10.6666C3.99992 11.197 4.42135 11.7057 5.17149 12.0808C5.92164 12.4559 6.93905 12.6666 7.99992 12.6666C9.06078 12.6666 10.0782 12.4559 10.8283 12.0808C11.5785 11.7057 11.9999 11.197 11.9999 10.6666V7.06657" stroke="#6B7280" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                                </svg>
                                <span>${detalhes.professor ? detalhes.professor.escola : ''}</span>
                            </span>
                        </div>
                    </div>
                </div>
                ${(detalhes.professor && detalhes.professor.descricao != null && String(detalhes.professor.descricao).trim() !== '') ? `<div class="detail-activity-description"><p>${detalhes.professor.descricao}</p></div>` : ''}
            </div>
        </div>

        ${(detalhes.mensagem_professor != null && String(detalhes.mensagem_professor).trim() !== '') ? `<div class="detail-message"><h4>${isPedido ? 'Mensagem do Prof.:' : 'Mensagem da Prof.:'}</h4><p>"${detalhes.mensagem_professor}"</p></div>` : ''}

        <a href="${detalhes.botaoLink}" class="detail-button">
            <i class="fas fa-${detalhes.botaoIcon || 'user'}"></i>
            ${detalhes.botaoTexto}
        </a>
    `;
}

