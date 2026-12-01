/**
 * Inspector de debug desativado: não regista dados na consola nem em sessionStorage.
 * Mantém-se o ficheiro para URLs antigos; a app usa `if (window.MpAprenderInspector)` (fica inativo).
 */
(function () {
    'use strict';
    if (typeof window !== 'undefined') {
        window.MpAprenderInspector = null;
    }
})();
