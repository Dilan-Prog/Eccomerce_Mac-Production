/*
 * Bóveda → Tokens de la API /api/boveda/* (n8n). Ver docs/boveda/01-diseno.md §9.
 * - Formulario de creación: POST JSON; el token completo llega en data.token UNA sola vez y se muestra
 *   en un modal con botón Copiar (AU.revealSecret).
 * - "Revocar" de la tabla: se intercepta (fase de captura, antes que admin.js) para pedir confirmación.
 */
(function () {
  "use strict";

  const cfg = window.AU_BOVEDA_TOKENS || {};
  let tabla = null;

  function recargarTabla() {
    if (tabla && typeof tabla.fetchData === "function") {
      tabla.fetchData();
    } else {
      window.location.reload();
    }
  }

  function primerError(err) {
    const data = err && err.data;
    if (data && data.errors) {
      const primero = Object.values(data.errors)[0];
      if (Array.isArray(primero) && primero.length) return primero[0];
    }
    if (err && err.status === 403) return "No tienes permiso para esta acción.";
    return (data && data.message) || "Ocurrió un error.";
  }

  function iniciarFormulario() {
    const form = document.getElementById("bv-token-form");
    if (!form) return;

    form.addEventListener("submit", async (e) => {
      e.preventDefault();
      const boton = form.querySelector('button[type="submit"]');
      const nombre = form.elements.name.value.trim();
      if (!nombre) {
        AU.toast.error("Escribe un nombre para el token.");
        form.elements.name.focus();
        return;
      }

      boton.disabled = true;
      try {
        const data = await AU.request(form.getAttribute("data-url"), {
          method: "POST",
          body: {
            name: nombre,
            scope: form.elements.scope.value,
            expires_at: form.elements.expires_at.value || null,
          },
        });

        if (data.status !== "success" || !data.data || !data.data.token) {
          AU.toast.error(data.message || "No se pudo crear el token.");
          return;
        }

        form.reset();
        await AU.revealSecret({
          title: "Copia el token ahora",
          text:
            "Es la única vez que se muestra completo. Guárdalo en la credencial Header Auth de n8n " +
            "(Authorization: Bearer <token>). Si lo pierdes, crea otro y revoca este.",
          value: data.data.token,
        });
        AU.toast.success("Token creado.");
        recargarTabla();
      } catch (err) {
        AU.toast.error(primerError(err));
      } finally {
        boton.disabled = false;
      }
    });
  }

  function iniciarRevocar() {
    // Captura: corre antes del manejador genérico .au-action-item de admin.js (que no confirma).
    document.addEventListener(
      "click",
      async (e) => {
        const link = e.target.closest('.au-action-item[href$="/revocar"]');
        if (!link || !link.closest(cfg.tableEl || "#bv-tokens-table")) return;
        e.preventDefault();
        e.stopImmediatePropagation();

        const { confirmed } = await AU.confirm({
          title: "¿Revocar este token?",
          text: "Los flujos de n8n que lo usan empezarán a recibir 401 de inmediato. No se puede reactivar.",
          tone: "critical",
          confirmText: "Sí, revocar",
          cancelText: "Cancelar",
        });
        if (!confirmed) return;

        try {
          const data = await AU.request(link.getAttribute("href"), { method: "POST" });
          AU.toast[data.status === "success" ? "success" : "error"](data.message || "Listo");
          recargarTabla();
        } catch (err) {
          AU.toast.error(primerError(err));
        }
      },
      true
    );
  }

  function iniciarTabla() {
    if (!cfg.tableEl || !document.querySelector(cfg.tableEl) || !AU.AdminTable) return;
    tabla = new AU.AdminTable({
      el: cfg.tableEl,
      endpoint: cfg.tableData,
      rowSelectable: false,
      initialFilter: cfg.initialFilter || null,
    });
  }

  iniciarTabla();
  iniciarFormulario();
  iniciarRevocar();
})();
