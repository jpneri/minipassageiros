(() => {
  const KEY_BASICO = "mp_ca_basico_payload";
  const KEY_CONTEUDO = "mp_ca_conteudo_payload";
  const KEY_MODO_APRENDER = "mp_ca_modo_aprender";
  const KEY_MODO_PRATICAR = "mp_ca_modo_praticar";

  function safeParse(raw) {
    try {
      return JSON.parse(raw);
    } catch (_) {
      return null;
    }
  }

  function readJson(key, fallback) {
    try {
      const raw = sessionStorage.getItem(key);
      if (!raw) return fallback;
      const v = safeParse(raw);
      return v == null ? fallback : v;
    } catch (_) {
      return fallback;
    }
  }

  function readModoAprenderFlag() {
    try {
      const v = sessionStorage.getItem(KEY_MODO_APRENDER);
      if (v === "0") return 0;
      if (v === "1") return 1;
    } catch (_) {}
    return 1;
  }

  function readModoPraticarFlag() {
    try {
      const v = sessionStorage.getItem(KEY_MODO_PRATICAR);
      if (v === "0") return 0;
      if (v === "1") return 1;
    } catch (_) {}
    return 1;
  }

  function readModoAprenderFromPayload(payload) {
    if (payload != null && payload.modo_aprender !== undefined && payload.modo_aprender !== null) {
      return Number(payload.modo_aprender) === 0 ? 0 : 1;
    }
    return readModoAprenderFlag();
  }

  function readModoPraticarFromPayload(payload) {
    if (payload != null && payload.modo_praticar !== undefined && payload.modo_praticar !== null) {
      return Number(payload.modo_praticar) === 0 ? 0 : 1;
    }
    return readModoPraticarFlag();
  }

  /**
   * Passo 1 — obrigatórios antes de avançar / publicar (objeto como em sessionStorage).
   * @returns {{ ok: boolean, msg?: string, field?: string }}
   */
  function validateBasicoPayload(b) {
    const titulo = String(b?.titulo || "").trim();
    if (titulo.length < 2) {
      return {
        ok: false,
        msg: "Indique um nome para a atividade (mínimo 2 caracteres).",
        field: "titulo",
      };
    }
    const tema = String(b?.tema || "").trim();
    if (!tema) {
      return { ok: false, msg: "Selecione um tema.", field: "tema" };
    }
    const desc = String(b?.descricao || "").trim();
    if (desc.length < 5) {
      return {
        ok: false,
        msg: "Preencha a descrição curta com pelo menos uma frase (mínimo 5 caracteres).",
        field: "descricao",
      };
    }
    const dIds = Array.isArray(b?.disciplina_ids)
      ? b.disciplina_ids.filter((x) => Number.isFinite(Number(x)) && Number(x) > 0)
      : [];
    const discId = b?.disciplina_id != null ? parseInt(String(b.disciplina_id), 10) : 0;
    if (!dIds.length && (!Number.isFinite(discId) || discId <= 0)) {
      return {
        ok: false,
        msg: "Adicione pelo menos uma disciplina (selecione um resultado da lista para criar o chip).",
        field: "disciplina",
      };
    }
    const anoIds = Array.isArray(b?.ano_letivo_ids)
      ? b.ano_letivo_ids.filter((x) => Number.isFinite(Number(x)) && Number(x) > 0)
      : [];
    if (!anoIds.length) {
      return {
        ok: false,
        msg: "Adicione pelo menos um ano letivo (chip com ano da lista).",
        field: "ano",
      };
    }
    return { ok: true };
  }

  /**
   * Passo 2 — blocos exportados (conteudo_json).
   * @returns {{ ok: boolean, msg?: string, blockIndex?: number }}
   */
  function validateConteudoBlocks(blocks) {
    const arr = Array.isArray(blocks) ? blocks : [];
    let hasMeaningful = false;
    for (let i = 0; i < arr.length; i++) {
      const b = arr[i];
      const type = String(b?.type || "").toLowerCase();
      if (type === "h1" || type === "h2" || type === "p") {
        const t = String(b?.text || "").trim();
        if (t.length >= 3) hasMeaningful = true;
      } else if (type === "quote") {
        const t = String(b?.text || "").trim();
        if (t.length >= 2) hasMeaningful = true;
      } else if (type === "image") {
        const url = String(b?.url || "").trim();
        if (!url) {
          return {
            ok: false,
            msg: "Há um bloco de imagem sem URL. Indique o endereço da imagem ou remova o bloco.",
            blockIndex: i,
          };
        }
        hasMeaningful = true;
      } else if (type === "video") {
        const url = String(b?.url || "").trim();
        if (!url) {
          return {
            ok: false,
            msg: "Há um bloco de vídeo sem URL. Cole o link (por exemplo YouTube) ou remova o bloco.",
            blockIndex: i,
          };
        }
        hasMeaningful = true;
      }
    }
    if (!hasMeaningful) {
      return {
        ok: false,
        msg:
          "O conteúdo da atividade está incompleto. Escreva pelo menos um título, parágrafo ou citação com texto, ou utilize um bloco de imagem/vídeo com URL válida.",
      };
    }
    return { ok: true };
  }

  function maqTipoPt(tipo) {
    const m = {
      introducao: "Parágrafo (explicação)",
      video: "Vídeo",
      multiple_choice: "Múltipla escolha",
      multiple_selection: "Seleção múltipla",
      column_matching: "Correlacionar colunas",
      text_input: "Complete a frase (escrever)",
      fill_blanks: "Complete a frase (selecionar)",
      image_multi_points: "Mapeamento visual",
      true_false: "Verdadeiro ou falso",
      drag_order: "Ordenar",
      map_drag: "Mapa",
    };
    return m[String(tipo || "").toLowerCase()] || String(tipo || "exercício");
  }

  /**
   * Questionários modo Aprender / Praticar — lista já exportada (`collectExercicios`).
   * @param {"aprender"|"praticar"} pageMode
   * @returns {{ ok: boolean, msg?: string, emptyList?: boolean }}
   */
  function validateMaqLista(exercicios, pageMode) {
    const mode = String(pageMode || "aprender").toLowerCase() === "praticar" ? "praticar" : "aprender";
    const list = Array.isArray(exercicios) ? exercicios : [];
    const filtered =
      mode === "praticar"
        ? list.filter((ex) => {
            const t = String(ex?.tipo_exercicio || "");
            return t !== "introducao" && t !== "video";
          })
        : list.slice();

    if (!filtered.length) {
      return {
        ok: false,
        emptyList: true,
        msg:
          mode === "praticar"
            ? "Adicione pelo menos uma pergunta ao questionário do modo Praticar antes de avançar."
            : "Adicione pelo menos um bloco ao questionário do modo Aprender antes de avançar.",
      };
    }

    let i = 0;
    for (const ex of filtered) {
      i += 1;
      const tipo = String(ex?.tipo_exercicio || "").toLowerCase();
      const rot = `${i} — ${maqTipoPt(tipo)}`;

      if (tipo === "introducao") {
        const txt = String(ex?.texto || "").trim();
        if (txt.length < 2) {
          return { ok: false, msg: `Bloco ${rot}: escreva o texto do parágrafo.` };
        }
        continue;
      }
      if (tipo === "video") {
        const v = String(ex?.video || "").trim();
        if (!v) {
          return { ok: false, msg: `Bloco ${rot}: indique o URL do vídeo (YouTube).` };
        }
        continue;
      }
      if (tipo === "multiple_choice" || tipo === "multiple_selection") {
        const tit = String(ex?.titulo_exercicio || "").trim();
        if (!tit) return { ok: false, msg: `Pergunta ${rot}: escreva o enunciado.` };
        const opcoes = Array.isArray(ex?.opcoes) ? ex.opcoes : [];
        function opcaoPreenchida(o) {
          if (!o || typeof o !== "object") return false;
          if (String(o.imagem_url || "").trim() !== "") return true;
          const tipoOp = String(o.tipo_opcao || "texto").toLowerCase();
          if (tipoOp === "imagem") return false;
          return String(o.texto != null ? o.texto : o || "").trim() !== "";
        }
        const preenchidas = opcoes.filter(opcaoPreenchida);
        if (preenchidas.length < 2) {
          return {
            ok: false,
            msg: `Pergunta ${rot}: preencha pelo menos duas opções (texto ou imagem).`,
          };
        }
        const rc = Array.isArray(ex?.resposta_correta)
          ? ex.resposta_correta
          : Array.isArray(ex?.respostas_corretas)
            ? ex.respostas_corretas
            : [];
        if (!rc.length) {
          return {
            ok: false,
            msg: `Pergunta ${rot}: marque pelo menos uma opção como correta.`,
          };
        }
        if (tipo === "multiple_selection" && rc.length < 2) {
          return {
            ok: false,
            msg: `Pergunta ${rot}: seleção múltipla exige pelo menos duas opções corretas.`,
          };
        }
        continue;
      }
      if (tipo === "column_matching") {
        const tit = String(ex?.titulo_exercicio || "").trim();
        if (!tit) return { ok: false, msg: `Pergunta ${rot}: escreva o enunciado.` };
        const L = Array.isArray(ex?.coluna_esquerda) ? ex.coluna_esquerda : [];
        const R = Array.isArray(ex?.coluna_direita) ? ex.coluna_direita : [];
        if (L.length < 2) {
          return {
            ok: false,
            msg: `Pergunta ${rot}: adicione pelo menos dois pares de correspondência.`,
          };
        }
        function cmItemOk(it) {
          if (!it || typeof it !== "object") return false;
          const tipo = String(it.tipo_opcao || "texto").toLowerCase();
          if (tipo === "imagem") return String(it.imagem_url || "").trim() !== "";
          return String(it.texto || "").trim() !== "";
        }
        for (let j = 0; j < L.length; j++) {
          if (!cmItemOk(L[j]) || !cmItemOk(R[j])) {
            return {
              ok: false,
              msg: `Pergunta ${rot}: complete ambas as colunas em cada linha (texto ou imagem).`,
            };
          }
        }
        continue;
      }
      if (tipo === "text_input") {
        const tit = String(ex?.titulo_exercicio || "").trim();
        if (!tit) return { ok: false, msg: `Pergunta ${rot}: escreva o enunciado.` };
        const lacunas = Array.isArray(ex?.lacunas) ? ex.lacunas : [];
        const okLac = lacunas.some((l) => String(l?.resposta_correta || "").trim());
        if (!lacunas.length || !okLac) {
          return {
            ok: false,
            msg: `Pergunta ${rot}: marque lacunas na frase e indique a resposta correta em cada uma.`,
          };
        }
        continue;
      }
      if (tipo === "fill_blanks") {
        const tit = String(ex?.titulo_exercicio || "").trim();
        if (!tit) return { ok: false, msg: `Pergunta ${rot}: escreva o enunciado.` };
        const lacunas = Array.isArray(ex?.lacunas) ? ex.lacunas : [];
        const bank = Array.isArray(ex?.palavras_opcoes) ? ex.palavras_opcoes : [];
        if (!lacunas.length) {
          return {
            ok: false,
            msg: `Pergunta ${rot}: marque palavras na frase para formar lacunas.`,
          };
        }
        if (bank.length < 2) {
          return {
            ok: false,
            msg: `Pergunta ${rot}: indique pelo menos duas palavras no banco de opções.`,
          };
        }
        continue;
      }
      if (tipo === "image_multi_points") {
        const tit = String(ex?.titulo_exercicio || "").trim();
        if (!tit) return { ok: false, msg: `Pergunta ${rot}: escreva o enunciado.` };
        const img = String(ex?.imagem_url || "").trim();
        if (!img) {
          return { ok: false, msg: `Pergunta ${rot}: carregue ou indique o URL da imagem.` };
        }
        const coords = ex?.coordenada_correta;
        const nCoords = Array.isArray(coords) ? coords.length : 0;
        if (!nCoords) {
          return {
            ok: false,
            msg: `Pergunta ${rot}: desenhe pelo menos uma zona correta sobre a imagem.`,
          };
        }
        continue;
      }
      if (tipo === "true_false") {
        const tit = String(ex?.titulo_exercicio || "").trim();
        if (!tit) {
          return { ok: false, msg: `Pergunta ${rot}: escreva a afirmação (verdadeiro ou falso).` };
        }
        continue;
      }
      if (tipo === "drag_order") {
        const tit = String(ex?.titulo_exercicio || "").trim();
        if (!tit) return { ok: false, msg: `Pergunta ${rot}: escreva o enunciado.` };
        const opcoes = Array.isArray(ex?.opcoes) ? ex.opcoes : [];
        const texts = opcoes.map((o) => String(o?.texto || "").trim()).filter(Boolean);
        if (texts.length < 2) {
          return {
            ok: false,
            msg: `Pergunta ${rot}: adicione pelo menos dois itens para ordenar.`,
          };
        }
        continue;
      }
      return {
        ok: false,
        msg: `Item ${rot}: tipo de exercício não reconhecido ou incompleto.`,
      };
    }
    return { ok: true };
  }

  /**
   * Último passo — publicação completa (payload como em `buildPayloadForCrmComplete`).
   * @returns {{ ok: boolean, msg?: string }}
   */
  function validateWizardPublish(payload) {
    const basico = readJson(KEY_BASICO, {});
    const mergedBasico = Object.assign({}, basico, {
      titulo: payload?.titulo ?? basico?.titulo,
      tema: payload?.tema ?? basico?.tema,
      descricao: payload?.descricao ?? basico?.descricao,
      disciplina_id: payload?.disciplina_id ?? basico?.disciplina_id,
      disciplina_ids: payload?.disciplina_ids ?? basico?.disciplina_ids,
      ano_letivo_ids: payload?.ano_letivo_ids ?? basico?.ano_letivo_ids,
    });
    const vb = validateBasicoPayload(mergedBasico);
    if (!vb.ok) return vb;

    const conteudo = readJson(KEY_CONTEUDO, {});
    const blocks = Array.isArray(conteudo?.conteudo_json) ? conteudo.conteudo_json : [];
    const vc = validateConteudoBlocks(blocks);
    if (!vc.ok) return vc;

    const modoA = readModoAprenderFromPayload(payload);
    const modoP = readModoPraticarFromPayload(payload);
    const exs = Array.isArray(payload?.exercicios) ? payload.exercicios : [];
    const nAp = exs.filter((e) => String(e?.modo_exercicio || "").toLowerCase() === "aprender").length;
    const nPr = exs.filter((e) => String(e?.modo_exercicio || "").toLowerCase() === "praticar").length;

    if (modoA === 1 && nAp < 1) {
      return {
        ok: false,
        msg:
          "Ative o modo Aprender com perguntas: adicione pelo menos um exercício no passo do questionário do modo Aprender (ou desative as perguntas nesse passo se não as quiser).",
      };
    }
    if (modoP === 1 && nPr < 1) {
      return {
        ok: false,
        msg:
          "O modo Praticar está ativo: adicione pelo menos uma pergunta ao questionário de prática ou desative o modo Praticar no passo correspondente.",
      };
    }

    return { ok: true };
  }

  window.mpCaValidateBasicoPayload = validateBasicoPayload;
  window.mpCaValidateConteudoBlocks = validateConteudoBlocks;
  window.mpCaValidateMaqLista = validateMaqLista;
  window.mpCaValidateWizardPublish = validateWizardPublish;
  window.mpCaReadModoPraticarFlag = readModoPraticarFlag;
  window.mpCaReadModoAprenderFlag = readModoAprenderFlag;
})();

