/**
 * ============================================================================
 * MpAtividadeMeta — formatação da linha de meta de uma atividade
 * ----------------------------------------------------------------------------
 * Constrói a string "ano · tema · professor" usada como subtítulo dos cards de
 * atividade nos modais "Atribuir Atividade" e em listagens semelhantes.
 *
 * Regra anti-redundância: o `tema` é OMITIDO quando o seu nome (normalizado:
 * sem acentos, lowercase, espaços colapsados) coincide com o nome de QUALQUER
 * disciplina associada à atividade. Isto evita o caso "Matemática · Prof. X"
 * imediatamente abaixo de um chip "Matemática" já visível no card.
 *
 * Uso típico:
 *   var meta = MpAtividadeMeta.format(detalhesDaAtividade);
 *   // → "5º ano · Frações · Prof. Ana"
 *   // OU "5º ano · Prof. Ana"  (se tema == "Matemática" e disciplinas inclui Matemática)
 * ============================================================================
 */
(function (global) {
    'use strict';

    if (typeof global === 'undefined') return;
    if (global.MpAtividadeMeta) return;

    function normalizar(s) {
        var v = String(s == null ? '' : s).trim().toLowerCase();
        if (v.normalize) {
            v = v.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
        }
        return v.replace(/\s+/g, ' ');
    }

    function nomesDisciplinasNormalizados(det) {
        if (!det) return [];
        var out = [];
        if (Array.isArray(det.disciplinas)) {
            for (var i = 0; i < det.disciplinas.length; i++) {
                var d = det.disciplinas[i];
                if (d && d.nome) {
                    out.push(normalizar(d.nome));
                }
            }
        }
        if (det.disciplina_nome) {
            out.push(normalizar(det.disciplina_nome));
        }
        return out;
    }

    function rotuloProfessor(nome) {
        if (typeof global.mpRotuloProfessorPainel === 'function') {
            return global.mpRotuloProfessorPainel(nome);
        }
        var s = String(nome == null ? '' : nome).trim();
        return s ? 'Prof. ' + s : '';
    }

    /**
     * @param {object} det  Detalhes da atividade (campos esperados:
     *   `ano_letivo_nome`, `tema`, `professor_nome`, `disciplinas`,
     *   `disciplina_nome`)
     * @param {object} [opts]
     * @param {string} [opts.separator=' • ']
     * @returns {string}
     */
    function format(det, opts) {
        opts = opts || {};
        var sep = opts.separator || ' • ';
        var parts = [];
        if (det && det.ano_letivo_nome) {
            parts.push(det.ano_letivo_nome);
        }
        if (det && det.tema) {
            var temaNorm = normalizar(det.tema);
            var nomesDisc = nomesDisciplinasNormalizados(det);
            if (nomesDisc.indexOf(temaNorm) === -1) {
                parts.push(det.tema);
            }
        }
        if (det && det.professor_nome) {
            var rot = rotuloProfessor(det.professor_nome);
            if (rot) parts.push(rot);
        }
        return parts.join(sep);
    }

    global.MpAtividadeMeta = {
        format: format,
        _normalizar: normalizar
    };
})(typeof window !== 'undefined' ? window : this);
