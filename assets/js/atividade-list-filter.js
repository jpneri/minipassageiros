/**
 * MpAtividadeListFilter — helper partilhado para excluir atividades em rascunho
 * das listas usadas pelos modais "Atribuir atividade" (perfil aluno, grupo,
 * meus grupos). Implementação Fase D.1 do plano "Rascunho real end-to-end"
 * (Jun 2026).
 *
 * Regra de produto: o professor não pode atribuir uma atividade que ainda
 * está em rascunho — primeiro tem de a publicar. Filtramos no frontend para
 * que essas atividades nem apareçam no modal, evitando confusão. Em paralelo,
 * o backend valida (Fase D.2) e o endpoint `POST /atribuicoes` responde 422
 * se um cliente forçar o id de uma rascunho.
 *
 * Uso:
 *     var filtrado = MpAtividadeListFilter.excluirRascunho(lista);
 *     var ocultas = MpAtividadeListFilter.contarRascunho(lista);
 *
 * O input pode ter `eh_rascunho` como `0`/`1` (BD), `'0'`/`'1'` (JSON
 * cast-strings), `true`/`false`, ou ausente — todos os formatos toleram.
 */
(function (global) {
    'use strict';

    function ehRascunho(item) {
        if (!item || typeof item !== 'object') return false;
        var v = item.eh_rascunho;
        if (v === true || v === 1) return true;
        if (v === false || v === 0 || v === null || v === undefined) return false;
        var n = parseInt(String(v), 10);
        return n === 1;
    }

    function excluirRascunho(lista) {
        if (!Array.isArray(lista)) return [];
        return lista.filter(function (item) { return !ehRascunho(item); });
    }

    function contarRascunho(lista) {
        if (!Array.isArray(lista)) return 0;
        var n = 0;
        for (var i = 0; i < lista.length; i++) {
            if (ehRascunho(lista[i])) n++;
        }
        return n;
    }

    /**
     * Mostra/oculta o hint "X atividade(s) em rascunho não aparece(m) aqui" no
     * rodapé do modal de atribuir. O markup vive em
     * `templates/professores/_modal_atribuir_atividade.html.twig` (partial) com
     * IDs derivados do `prefix` recebido. Plural correcto e pt-PT formal.
     */
    function actualizarHintRascunho(prefix, count) {
        var wrap = document.getElementById(prefix + '-rascunho-hint');
        var txt = document.getElementById(prefix + '-rascunho-hint-text');
        if (!wrap || !txt) return;
        var n = parseInt(String(count || 0), 10) || 0;
        if (n <= 0) {
            wrap.classList.add('d-none');
            txt.textContent = '';
            return;
        }
        txt.textContent = n === 1
            ? '1 atividade em rascunho não aparece aqui — publique-a para poder atribuir.'
            : n + ' atividades em rascunho não aparecem aqui — publique-as para poder atribuir.';
        wrap.classList.remove('d-none');
    }

    global.MpAtividadeListFilter = {
        ehRascunho: ehRascunho,
        excluirRascunho: excluirRascunho,
        contarRascunho: contarRascunho,
        actualizarHintRascunho: actualizarHintRascunho,
    };
})(window);
