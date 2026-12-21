/*
 * Bóveda → Sincronizar (importar desde la carpeta del servidor / exportar .zip).
 * Ver docs/boveda/01-diseno.md §9. Sin jQuery: usa AU.request / AU.confirm / AU.toast.
 */
(function () {
  "use strict";

  const ETIQUETAS = {
    encontradas: "Archivos encontrados",
    procesadas: "Procesadas",
    nuevas: "Nuevas",
    actualizadas: "Actualizadas",
    sin_cambios: "Sin cambios",
    reactivadas: "Reactivadas",
    reescritas: "Reescritas",
    archivadas: "Archivadas",
    excluidas: "Excluidas",
    sensibles: "Sensibles",
    no_indexables: "No indexables",
    vacias: "Vacías",
    paginas: "Páginas",
    enlaces: "Enlaces",
    enlaces_rotos: "Enlaces rotos",
    conflictos: "Conflictos (se conservó la web)",
    equivalentes: "Mismo contenido, otro formato",
    errores: "Errores",
  };

  const esc = (v) => AU.escapeHtml(v);
  const fmt = (n) => (typeof n === "number" ? n.toLocaleString("es-MX") : esc(n));

  function lista(titulo, items, clase) {
    if (!items || !items.length) return "";
    return (
      `<div class="bv-herr-lista ${clase || ""}"><strong>${esc(titulo)}</strong><ul>` +
      items.map((i) => `<li>${esc(i)}</li>`).join("") +
      "</ul></div>"
    );
  }

  function pintarResultado(caja, data, mensaje, tono) {
    const c = data.contadores || {};
    const filas = Object.keys(c)
      .filter((k) => !(data.dry_run && ["nuevas", "actualizadas", "sin_cambios", "reactivadas", "reescritas", "archivadas", "equivalentes"].includes(k)))
      .map((k) => {
        const destacar = (k === "errores" || k === "conflictos") && c[k] > 0;
        return `<tr${destacar ? ' class="is-alerta"' : ""}><td>${esc(ETIQUETAS[k] || k)}</td><td>${fmt(c[k])}</td></tr>`;
      })
      .join("");

    const totalErrores = c.errores || 0;
    const totalConflictos = c.conflictos || 0;

    caja.innerHTML =
      `<div class="bv-herr-banda is-${esc(tono)}">${esc(mensaje)}` +
      (data.segundos !== undefined ? ` <span class="au-help-text">(${fmt(data.segundos)} s)</span>` : "") +
      "</div>" +
      `<table class="bv-herr-contadores"><tbody>${filas}</tbody></table>` +
      lista(totalConflictos > (data.conflictos || []).length ? `Conflictos (primeros ${data.conflictos.length} de ${totalConflictos})` : "Conflictos", data.conflictos, "is-warning") +
      lista(totalErrores > (data.errores || []).length ? `Errores (primeros ${data.errores.length} de ${totalErrores})` : "Errores", data.errores, "is-critical") +
      lista("Avisos", data.avisos, "");
    caja.hidden = false;
  }

  function actualizarResumen(boveda, resumen) {
    if (!resumen) return;
    const tarjeta = document.querySelector(`[data-bv-resumen="${boveda}"]`);
    if (!tarjeta) return;
    ["activas", "archivadas", "sensibles", "paginas", "enlaces_rotos"].forEach((k) => {
      const dd = tarjeta.querySelector(`[data-k="${k}"]`);
      if (dd && typeof resumen[k] === "number") dd.textContent = resumen[k].toLocaleString("es-MX");
    });
    const ultima = tarjeta.querySelector('[data-k="ultima_importacion"]');
    if (ultima && resumen.ultima_importacion) {
      const d = new Date(String(resumen.ultima_importacion).replace(" ", "T"));
      ultima.textContent = isNaN(d) ? resumen.ultima_importacion : d.toLocaleString("es-MX", { dateStyle: "short", timeStyle: "short" });
    }
  }

  function iniciarImportar() {
    const form = document.getElementById("bv-importar-form");
    const caja = document.getElementById("bv-importar-resultado");
    if (!form || !caja) return;
    const estado = form.querySelector("[data-bv-estado]");

    form.addEventListener("submit", async (e) => {
      e.preventDefault();
      const boveda = form.elements.boveda.value;
      const dryRun = form.elements.dry_run.checked;
      const sobrescribir = form.elements.sobrescribir_panel.checked;
      if (!boveda) return;

      if (!dryRun) {
        const { confirmed } = await AU.confirm({
          title: `¿Importar la bóveda "${boveda}"?`,
          text: sobrescribir
            ? "Se guardarán los cambios de la carpeta Y se sobrescribirán las notas editadas en la web. Lo que ya no exista en la carpeta se archiva."
            : "Se guardarán los cambios de la carpeta. Lo que ya no exista en la carpeta se archiva. Las notas editadas en la web se conservan.",
          tone: sobrescribir ? "critical" : "warning",
          confirmText: "Sí, importar",
          cancelText: "Cancelar",
        });
        if (!confirmed) return;
      }

      const boton = form.querySelector('button[type="submit"]');
      boton.disabled = true;
      estado.textContent = dryRun ? "Simulando… puede tardar unos minutos." : "Importando… puede tardar varios minutos, no cierres la página.";
      caja.hidden = true;

      try {
        const res = await AU.request(form.getAttribute("data-url"), {
          method: "POST",
          body: { boveda, dry_run: dryRun, sobrescribir_panel: sobrescribir },
        });
        const tono = res.status === "success" ? ((res.data.contadores || {}).conflictos > 0 ? "warning" : "success") : "warning";
        pintarResultado(caja, res.data || {}, res.message || "Listo", tono);
        actualizarResumen(boveda, (res.data || {}).resumen);
        AU.toast[res.status === "success" ? "success" : "error"](res.message || "Listo");
      } catch (err) {
        const data = err.data || {};
        if (data.data) {
          pintarResultado(caja, data.data, data.message || "Error", "critical");
        }
        AU.toast.error(data.message || (err.status === 403 ? "No tienes permiso para importar." : "La importación falló."));
      } finally {
        boton.disabled = false;
        estado.textContent = "";
      }
    });
  }

  function iniciarExportar() {
    document.addEventListener("click", (e) => {
      const link = e.target.closest("[data-bv-exportar]");
      if (!link) return;
      // La descarga la hace el navegador; solo se avisa porque armar el zip de la técnica tarda.
      AU.toast.success("Preparando el .zip… la descarga empezará en unos segundos.");
    });
  }

  iniciarImportar();
  iniciarExportar();
})();
