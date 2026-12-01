/**
 * Caminho da miniatura por disciplina: alinha slug da API com nomes de ficheiro em
 * /assets/img/atividade_detalhe/atividades_miniaturas/ (ex.: historia-e-geografia → historia-geografia.svg).
 */
(function () {
  var ALIASES = {
    'historia-e-geografia': 'historia-geografia',
    'geografia-e-historia': 'historia-geografia'
  };

  function slugify(valor) {
    var texto = String(valor || '')
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-+|-+$/g, '');
    return texto || 'default';
  }

  function slugParaArquivo(raw) {
    if (raw == null || raw === '') return 'default';
    var s = String(raw).trim();
    if (!s) return 'default';
    if (/\s/.test(s) || /[^\x00-\x7F]/.test(s)) {
      s = slugify(s);
    } else {
      s = s.toLowerCase().replace(/[^a-z0-9-]/g, '');
      if (!s) s = 'default';
    }
    if (ALIASES[s]) s = ALIASES[s];
    return s;
  }

  window.mpCaminhoMiniaturaDisciplina = function (raw) {
    var base = '/assets/img/atividade_detalhe/atividades_miniaturas/';
    var name = slugParaArquivo(raw);
    if (!name || name === 'default') return base + 'default.png';
    return base + name + '.svg';
  };
})();
