/**
 * Análise de palavra-passe — mínimo (permite gravar) vs força (feedback honesto).
 */
(function (global) {
    'use strict';

    var VALIDATION_MESSAGE = 'A palavra-passe deve ter 8+ caracteres, letra maiúscula, letra minúscula, número e símbolo.';

    var SEQUENCES = [
        '0123456789',
        'abcdefghijklmnopqrstuvwxyz',
        'qwertyuiop',
        'asdfghjkl',
        'zxcvbnm'
    ];

    function getMinimumChecks(senha) {
        var s = senha || '';
        return {
            len: s.length >= 8,
            upper: /[A-Z]/.test(s),
            lower: /[a-z]/.test(s),
            number: /[0-9]/.test(s),
            symbol: /[^A-Za-z0-9]/.test(s)
        };
    }

    function isMinimumMet(checks) {
        return checks.len && checks.upper && checks.lower && checks.number && checks.symbol;
    }

    function countUniqueChars(s) {
        var seen = {};
        for (var i = 0; i < s.length; i++) {
            seen[s.charAt(i)] = true;
        }
        return Object.keys(seen).length;
    }

    function longestRepeatedRun(s) {
        var max = 1;
        var cur = 1;
        for (var i = 1; i < s.length; i++) {
            if (s.charAt(i) === s.charAt(i - 1)) {
                cur += 1;
                if (cur > max) max = cur;
            } else {
                cur = 1;
            }
        }
        return max;
    }

    function resolveRegraEl(opts, id, key) {
        if (opts[key]) {
            return opts[key];
        }
        if (opts.root) {
            return opts.root.querySelector('#' + id);
        }
        return document.getElementById(id);
    }

    function hasRepeatedRun(s) {
        return longestRepeatedRun(s) >= 3;
    }

    /**
     * Maior bloco contíguo de substring (2–4 chars) repetida 3+ vezes.
     * Ex.: "dededede" → { patternLen: 4, repeatCount: 2+, totalChars, ratio }
     */
    function analyzeRepeatedPattern(s) {
        var best = { patternLen: 0, repeatCount: 0, totalChars: 0, ratio: 0 };
        if (s.length < 6) {
            return best;
        }

        var patternLen;
        var i;
        var pattern;
        var count;
        var j;
        var totalChars;
        var ratio;

        for (patternLen = 2; patternLen <= 4; patternLen++) {
            for (i = 0; i <= s.length - patternLen * 3; i++) {
                pattern = s.substring(i, i + patternLen);
                count = 1;
                j = i + patternLen;
                while (j + patternLen <= s.length && s.substring(j, j + patternLen) === pattern) {
                    count += 1;
                    j += patternLen;
                }
                if (count >= 3) {
                    totalChars = patternLen * count;
                    ratio = totalChars / s.length;
                    if (totalChars > best.totalChars) {
                        best = { patternLen: patternLen, repeatCount: count, totalChars: totalChars, ratio: ratio };
                    }
                }
            }
        }
        return best;
    }

    function hasRepeatedPattern(s) {
        return analyzeRepeatedPattern(s).repeatCount >= 3;
    }

    function hasSequentialRun(s, minLen) {
        var lower = s.toLowerCase();
        var i;
        var j;
        var chunk;
        var reversed;

        for (i = 0; i < SEQUENCES.length; i++) {
            var seq = SEQUENCES[i];
            for (j = 0; j <= seq.length - minLen; j++) {
                chunk = seq.substring(j, j + minLen);
                reversed = chunk.split('').reverse().join('');
                if (lower.indexOf(chunk) !== -1 || lower.indexOf(reversed) !== -1) {
                    return true;
                }
            }
        }
        return false;
    }

    function hasWeakPrefix(s) {
        return /^(password|senha|minipa|123456|qwerty|abc123)/i.test(s);
    }

    /**
     * Teto de score por repetição — limita sem empilhar penalizações.
     * Repetição impede subir a nota; padding extra não a derruba abaixo do prefixo.
     */
    function computeRepetitionCap(s, pattern, charRun) {
        var hasPattern = pattern.repeatCount >= 3;
        var hasCharRep = charRun >= 3;

        if (!hasPattern && !hasCharRep) {
            var openCap = 100;
            if (hasSequentialRun(s, 4)) {
                openCap = 45;
            }
            if (hasWeakPrefix(s)) {
                openCap = Math.min(openCap, 40);
            }
            return openCap;
        }

        var cap = 55;

        if (charRun >= 6 && (charRun / s.length) >= 0.35) {
            cap = 38;
        }

        if (hasSequentialRun(s, 4)) {
            cap = Math.min(cap, 45);
        }
        if (hasWeakPrefix(s)) {
            cap = Math.min(cap, 40);
        }

        return cap;
    }

    /**
     * Checklist do mínimo obrigatório (não mede força real).
     */
    function analisarSenha(senha) {
        var checks = getMinimumChecks(senha);
        var met = 0;
        if (checks.len) met += 1;
        if (checks.upper) met += 1;
        if (checks.lower) met += 1;
        if (checks.number) met += 1;
        if (checks.symbol) met += 1;

        return { checks: checks, pontos: met, minOk: isMinimumMet(checks) };
    }

    function isSenhaValida(senha) {
        return isMinimumMet(getMinimumChecks(senha));
    }

    /**
     * Score 0–100 e nível visual — independente do mínimo, mas só sobe após cumprir regras.
     * Repetição limita (cap) o score; não empilha deduções nem desce a 0 com mínimo OK.
     */
    function calcularForcaSenha(senha) {
        var s = senha || '';
        var checks = getMinimumChecks(s);
        var MIN_SCORE_VALID = 22;

        if (s.length === 0) {
            return { score: 0, nivel: 'muito_fraca', minOk: false };
        }

        if (!isMinimumMet(checks)) {
            var partial = 0;
            if (checks.len) partial += 1;
            if (checks.upper) partial += 1;
            if (checks.lower) partial += 1;
            if (checks.number) partial += 1;
            if (checks.symbol) partial += 1;
            return { score: Math.min(30, partial * 6), nivel: 'muito_fraca', minOk: false };
        }

        var score = 45;
        var unique = countUniqueChars(s);
        var pattern = analyzeRepeatedPattern(s);
        var charRun = longestRepeatedRun(s);
        var isRepetitive = hasRepeatedPattern(s) || charRun >= 3;

        if (unique >= 8) score += 12;
        else if (unique >= 6) score += 6;
        else score -= 18;

        if (!isRepetitive) {
            if (s.length >= 10) score += 5;
            if (s.length >= 12) score += 10;
            if (s.length >= 14) score += 5;
        }

        score = Math.min(score, computeRepetitionCap(s, pattern, charRun));

        if (isRepetitive && s.length > 14) {
            score += Math.min(5, Math.floor((s.length - 14) / 12));
        }

        score = Math.max(MIN_SCORE_VALID, Math.min(100, score));

        var nivel = 'fraca';
        if (score >= 70) nivel = 'forte';
        else if (score >= 40) nivel = 'media';

        return { score: score, nivel: nivel, minOk: true };
    }

    /**
     * @param {object} opts
     */
    function bindSenhaStrength(opts) {
        if (!opts || !opts.inputNova || !opts.inputConf) {
            return function () { return false; };
        }

        var regraLen = resolveRegraEl(opts, 'regra-len', 'regraLen');
        var regraUpper = resolveRegraEl(opts, 'regra-upper', 'regraUpper');
        var regraLower = resolveRegraEl(opts, 'regra-lower', 'regraLower');
        var regraNumber = resolveRegraEl(opts, 'regra-number', 'regraNumber');
        var regraSymbol = resolveRegraEl(opts, 'regra-symbol', 'regraSymbol');

        function setRegraEstado(el, ok) {
            if (!el) return;
            el.classList.toggle('ok', !!ok);
        }

        function atualizar() {
            var nova = opts.inputNova.value || '';
            var conf = opts.inputConf.value || '';
            var checks = getMinimumChecks(nova);
            var forca = calcularForcaSenha(nova);
            var senhaValida = isSenhaValida(nova);
            var coincide = conf !== '' && nova === conf;

            setRegraEstado(regraLen, checks.len);
            setRegraEstado(regraUpper, checks.upper);
            setRegraEstado(regraLower, checks.lower);
            setRegraEstado(regraNumber, checks.number);
            setRegraEstado(regraSymbol, checks.symbol);

            if (opts.strengthBar) {
                opts.strengthBar.style.width = forca.score + '%';
                if (forca.nivel === 'forte') opts.strengthBar.style.background = '#16A34A';
                else if (forca.nivel === 'media') opts.strengthBar.style.background = '#FACC15';
                else opts.strengthBar.style.background = '#EF4444';
            }

            if (opts.strengthLabel) {
                var textoNivel = 'muito fraca';
                if (forca.nivel === 'forte') textoNivel = 'forte';
                else if (forca.nivel === 'media') textoNivel = 'boa';
                else if (forca.minOk) textoNivel = 'fraca';
                opts.strengthLabel.textContent = 'Nível: ' + textoNivel;
            }
            if (opts.strengthValue) {
                opts.strengthValue.textContent = String(forca.score) + '%';
            }

            if (opts.root) {
                opts.root.classList.remove('senha-level-weak', 'senha-level-medium', 'senha-level-strong');
                if (forca.nivel === 'forte') opts.root.classList.add('senha-level-strong');
                else if (forca.nivel === 'media') opts.root.classList.add('senha-level-medium');
                else if (nova.length > 0) opts.root.classList.add('senha-level-weak');
            }

            if (opts.matchText) {
                opts.matchText.classList.remove('ok', 'erro');
                if (conf === '') {
                    opts.matchText.textContent = '';
                } else if (coincide) {
                    opts.matchText.classList.add('ok');
                    opts.matchText.textContent = 'As palavras-passe coincidem.';
                } else {
                    opts.matchText.classList.add('erro');
                    opts.matchText.textContent = 'As palavras-passe não coincidem.';
                }
            }

            if (opts.btnSalvar) {
                opts.btnSalvar.disabled = !(senhaValida && coincide);
            }

            return senhaValida && coincide;
        }

        opts.inputNova.addEventListener('input', atualizar);
        opts.inputConf.addEventListener('input', atualizar);
        atualizar();

        return atualizar;
    }

    global.MpSenhaStrength = {
        version: '20260619',
        analisarSenha: analisarSenha,
        calcularForcaSenha: calcularForcaSenha,
        isSenhaValida: isSenhaValida,
        validationMessage: function () { return VALIDATION_MESSAGE; },
        bindSenhaStrength: bindSenhaStrength
    };
})(typeof window !== 'undefined' ? window : this);
