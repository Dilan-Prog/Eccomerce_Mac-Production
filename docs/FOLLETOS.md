# Folletos (Catálogo General a doble página)

Página `/folletos`: header y footer del sitio, y en el body el lector del catálogo (diseño de Claude Design, propuesta B).
Enlace "Folletos" junto a Nosotros en los tres menús (`layouts/menu.blade.php` y `layouts/header.blade.php`).

| Pieza | Dónde |
|---|---|
| Rutas | `routes/web.php`: `folletos`, `folletos.pdf`, `folletos.fuente` |
| Controlador | `app/Http/Controllers/Frontend/FolletoController.php` |
| Vistas | `resources/views/frontend/pages/folletos.blade.php` + `partials/folleto.blade.php` |
| Lector (css/js/img) | `public/catalogo-mdn/` |
| Reglas de familias, frases, colores, orden | `public/catalogo-mdn/js/familias.js` (lo único que se edita a mano; reconoce marca, categoría, subcategoría, tercer nivel y nombre) |

- **Productos:** activos, aprobados y de marca activa, con o sin existencia. **Sin precios.** Salen en vivo de `/folletos/fuente.js`.
  Si se activa o desactiva un producto en el panel, el folleto cambia en la siguiente visita.
- **Páginas:** se arman solas. Una familia con más de 20 modelos ocupa una hoja completa, las de 7 a 20 van de dos en dos y las de 6 o menos de tres en tres.
  Si un producto no coincide con ninguna regla de `familias.js`, igual sale en una familia automática con su subcategoría como título.
- **PDF:** botón "Descargar PDF" del lector (imprime desde el navegador), o `/folletos/pdf` con hojas carta.
  Acepta `?paginas=marca:Honeywell` o `?paginas=4,5,6`.
- **QR:** `img/qr-tienda.svg` → macdelnorte.com/folletos y `img/qr-whatsapp.svg` → WhatsApp 81 3582 5559.

La copia de trabajo del diseño, con las herramientas para probar con un respaldo `.sql`, está en
`G:\Mi unidad\Trabajo\Empresas\Mac Del Norte\08 Sitio Web y Sistemas\Catalogo MDN`.
