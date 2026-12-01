/**
 * Mesmas funções que templates/crm/index.html.twig — getApiUrl, postApiFormData, postApiJson —
 * usando data-api-base no <body> (= API_BASE_URL no PHP), como no CrmController::index.
 */
(function (global) {
  "use strict";

  function mpCaGetApiUrl(path) {
    var cleanPath = path.charAt(0) === "/" ? path : "/" + path;
    var body = global.document && global.document.body;
    var raw = body && body.getAttribute("data-api-base");
    raw = raw ? String(raw).trim() : "";
    var base = raw.replace(/\/+$/, "");
    if (!base) {
      return "/api/v1" + cleanPath;
    }
    if (/\/api\/v1$/i.test(base)) {
      return base + cleanPath;
    }
    return base + "/api/v1" + cleanPath;
  }

  /** Alias — comportamento idêntico a getApiUrl do CRM. */
  function mpCaApiUrl(path) {
    return mpCaGetApiUrl(path);
  }

  /** Ordem alinhada ao CRM + data-session-api-token do dash (Passo 1). */
  function mpCaCrmBearerToken() {
    var body = global.document && global.document.body;
    if (body && body.dataset && body.dataset.sessionApiToken) {
      var s = String(body.dataset.sessionApiToken || "").trim();
      if (s) return s;
    }
    return (
      global.localStorage.getItem("mini_passageiros_api_key") ||
      global.localStorage.getItem("token") ||
      global.sessionStorage.getItem("mini_passageiros_api_key") ||
      global.sessionStorage.getItem("token") ||
      ""
    );
  }

  async function mpCaPostApiFormData(path, formData) {
    var headers = {};
    var token = mpCaCrmBearerToken();
    if (token) {
      headers.Authorization = "Bearer " + token;
    }
    var res = await fetch(mpCaGetApiUrl(path), {
      method: "POST",
      headers: headers,
      body: formData,
    });
    var data = null;
    try {
      data = await res.json();
    } catch (e) {
      data = {
        success: false,
        message: "Resposta não-JSON da API",
        raw_error: String(e),
      };
    }
    return {
      status: res.status,
      ok: res.ok && data && data.success === true,
      data: data,
    };
  }

  async function mpCaPostApiJson(path, payload) {
    var headers = { "Content-Type": "application/json" };
    var token = mpCaCrmBearerToken();
    if (token) {
      headers.Authorization = "Bearer " + token;
    }
    var res = await fetch(mpCaGetApiUrl(path), {
      method: "POST",
      headers: headers,
      body: JSON.stringify(payload),
    });
    var data = null;
    try {
      data = await res.json();
    } catch (e) {
      data = {
        success: false,
        message: "Resposta não-JSON da API",
        raw_error: String(e),
      };
    }
    return {
      status: res.status,
      ok: res.ok && data && data.success === true,
      data: data,
    };
  }

  global.mpCaGetApiUrl = mpCaGetApiUrl;
  global.mpCaApiUrl = mpCaApiUrl;
  global.mpCaCrmBearerToken = mpCaCrmBearerToken;
  global.mpCaPostApiFormData = mpCaPostApiFormData;
  global.mpCaPostApiJson = mpCaPostApiJson;
})(typeof window !== "undefined" ? window : this);
