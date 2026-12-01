/**
 * Formatação de nome de professor no painel (evita «Prof. Prof. …» quando o nome já traz título).
 */
(function (global) {
    'use strict';

    function nomeSemTituloProfessor(nome) {
        var s = String(nome == null ? '' : nome).trim();
        var i;
        for (i = 0; i < 12; i++) {
            var antes = s;
            s = s.replace(/^professora\.?\s+/i, '');
            s = s.replace(/^professor\.?\s+/i, '');
            s = s.replace(/^profa\.?\s+/i, '');
            s = s.replace(/^prof\.ª\s*/i, '');
            s = s.replace(/^profª\s*/i, '');
            s = s.replace(/^prof\.\s*/i, '');
            s = s.replace(/^prof\s+/i, '');
            if (s === antes) {
                break;
            }
        }
        return s.trim();
    }

    function rotuloProfessorPainel(nome) {
        var limpo = nomeSemTituloProfessor(nome);
        return limpo ? 'Prof. ' + limpo : '';
    }

    global.mpNomeSemTituloProfessor = nomeSemTituloProfessor;
    global.mpRotuloProfessorPainel = rotuloProfessorPainel;
})(typeof window !== 'undefined' ? window : this);
