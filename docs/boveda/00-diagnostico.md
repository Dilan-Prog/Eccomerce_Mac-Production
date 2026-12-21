# Bóveda · 00 · Diagnóstico del sistema actual

> Fecha: 2026-12-21 · Repositorio: `Eccomerce-Mac-Del-Norte` (rama `main`, commit `83e7f34c`)
> Método: investigación de **solo lectura** con 6 subagentes en paralelo (stack, base de datos, panel y permisos, rutas y APIs, frontend del panel, despliegue y operación). No se modificó código ni se tocó la base de datos. Los hallazgos clave se volvieron a verificar a mano.
> Lo usa como entrada el **Prompt 2 (construcción)**.

---

## 0. Resumen ejecutivo

1. **Stack:** Laravel **10.48.29**, PHP `^8.1` (local 8.2.35; producción probablemente 8.3 por `.cpanel.yml`), MySQL (`utf8mb4_unicode_ci`, `strict`). El panel es **propio**: no hay Filament, Livewire, Inertia, Scout ni spatie/permission.
2. **Panel vigente:** `admin-ui` (43 vistas). Usa CSS y JS propios **sin build** (archivos estáticos en `public/admin-ui/`), tablas `AU.AdminTable` y modales `AU.FormModal`. El layout Stisla es legado (3 vistas). **Bóveda se construye sobre `admin-ui`.**
3. **Permisos:** catálogo `config/admin-modules.php` + `role_module_permissions` + middleware `can-access-module:{key}[,{acción}]`. Un admin con `role_id = null` o con rol de sistema **siempre pasa**.
4. **API privada:** existe un patrón probado de tokens `Bearer {key_id}.{secret}` (bcrypt, `last_used_at`, scope) para Aspel, Marketing (n8n) y Attribution. **Se recomienda un sistema de tokens propio para Bóveda** (`boveda.token`).
5. **No hay**: búsqueda de texto completo (solo `LIKE`), colas reales (`QUEUE_CONNECTION=sync`, sin tabla `jobs`, sin `app/Jobs`), librerías de grafos, editor Markdown, CI, monitoreo de errores ni respaldos en código.
6. **Despliegue:** cPanel compartido con auto-deploy por git. **No corre `migrate`** (se hace a mano), **`vendor/` está versionado** (12,426 archivos) y hace `config:cache`.
7. **Riesgos a cuidar:** desfase entre migraciones y esquema real de `products`, `UploadPath` que lee `env()` con `config:cache`, sin worker ni cron confirmados en producción, y la regla de `CLAUDE.md` de **no tocar rutas ni vistas del frontend**.

---

## 1. Stack e infraestructura

| Concepto | Valor | Evidencia |
|---|---|---|
| Laravel | v10.48.29 (`^10.10`) | `composer.json:14`, `composer.lock:1875` |
| PHP requerido / local / producción | `^8.1` / 8.2.35 / probablemente 8.3 (**por confirmar**) | `composer.json:8`, `.cpanel.yml` (`ea-php83`) |
| Extensiones locales | `fileinfo`, `gd`, `intl`, `mbstring`, `pdo_mysql`; sin `redis` ni `imagick` | `php -m` |
| Auth | Sanctum 3.3.3 (solo `GET /api/user`), Breeze 1.29 en dev | `composer.json:15,27`, `routes/api.php:26` |
| Markdown | `league/commonmark` 2.6.1 **transitivo** (vía framework) | `composer.lock:2333` |
| Front build | Vite 5 solo para el sitio público (`app`, `auth`, `checkout`) | `vite.config.js` |
| CSS / JS público | Bootstrap 5.3.3 (CDN) + jQuery | `frontend/layouts/master.blade.php:133` |

**Ausentes:** Jetstream, Fortify, Passport, Filament, Nova, Backpack, Voyager, spatie/laravel-permission, Scout, Meilisearch, Algolia, TNTSearch, Parsedown, spatie/medialibrary, Horizon, Telescope, Livewire e Inertia.

**Riesgos para actualizar Laravel** (no bloquean Bóveda):
- `yoeunes/toastr` está **abandonado** (48 usos en Backend).
- `yajra/laravel-datatables` está fijado en `10.0` exacto y ya no se usa (`app/DataTables` no existe).
- Sanctum 3 solo soporta hasta Laravel 10.
- `laravel-dompdf` 2.2 llega hasta Laravel 11.

---

## 2. Base de datos y modelos

### 2.1 Motor y convenciones
- MySQL `utf8mb4_unicode_ci`, `strict = true`, sin prefijo de tablas (`config/database.php`). Local MySQL 8.0.30. **Producción: por confirmar si es MySQL 8 o MariaDB y su versión.** Esto decide si se pueden usar FULLTEXT InnoDB, CTE recursivas y el parser `ngram`.
- 125 migraciones. Formato `YYYY_MM_DD_HHMMSS_create_X_table` / `add_X_to_Y_table`.
- **Código reciente (2026):** `foreignId()->constrained()` con `cascadeOnDelete` / `nullOnDelete`. Estados como `string` + constantes en el modelo (se evitan los `enum`). No hay `softDeletes` en ningún modelo.
- **Catálogo antiguo (2024):** `integer('category_id')` con signo y sin FK.
- Los tests corren en **SQLite `:memory:`** (`phpunit.xml:24-25`) y cargan solo las migraciones necesarias. Todo lo específico de MySQL (FULLTEXT, `DB::statement`) debe ir protegido con `if (DB::getDriverName() === 'mysql')`.

### 2.2 Catálogo (para ligar fichas técnicas con productos)
- `products`: `id` (BIGINT), `name`, `slug`, `category_id`, `sub_category_id`, `child_category_id`, `brand_id`, `sku` (**único**), `productModel`, `url_PDF`, `status`, `is_approved`, `short_description` / `long_description`, SEO. Relaciones: `category()`, `brand()`, galerías, variantes y reseñas (`app/Models/Product.php:52-80`). **No tiene** `subCategory()` ni `childCategory()`.
- `brands` (`name`, `slug`, `logo`, `status`): el modelo `Brand` está **vacío** (sin relaciones ni `fillable`).
- `categories` → `subcategories` → `child_categories` (con `slug` y `status`).
- `aspel_products` (`cve_art` único, `descr`, `campo_libre_modelo`) se cruza con `products.sku` / `productModel`.
- **Clave de enlace recomendada:** modelo de la ficha → `products.sku` / `products.productModel` / `aspel_products.cve_art`.

### 2.3 Desfase entre migraciones y esquema real
- `Product::$fillable` incluye `qty_aspel`, `qty_personalizated`, `aspel_price`, `aspel_offert_price`, `price_personalizated` y `price_offert_personalizated`, pero **ninguna migración las crea**. Además, `2026_08_02_130001` usa `->after('aspel_price')`.
- `2026_05_11_161050_add_column.php:14` altera la tabla `product` (singular), que no existe.
- **Consecuencia:** `migrate:fresh` probablemente no reproduce producción. Las migraciones de Bóveda deben ser **independientes** del catálogo: FK nullable hacia `products.id`, sin depender de columnas dudosas.

### 2.4 Búsqueda existente
- **No hay** `whereFullText`, `MATCH … AGAINST`, Scout ni índices FULLTEXT. Solo `LIKE '%…%'`: `FrontendProductController.php:106-113`, `AdminCotizacionController.php:210-212` y `AttributionLabController.php:313-315` (este con `ESCAPE`, el patrón más seguro).

### 2.5 Patrones reutilizables
| Necesidad de Bóveda | Precedente | Evidencia |
|---|---|---|
| Tokens de API | `marketing_api_tokens` (`key_id` único, `secret_hash` oculto, `scope`, `last_used_at`) | `app/Models/MarketingApiToken.php:248-289` |
| Propuestas de IA con estado | `web_leads` (status string + constantes, `*_sent_at` / `*_error`, índices compuestos) | `create_web_leads_table` |
| Cuerpo largo + JSON | `email_templates` (`longText body` + `json blocks_json`) | migración y modelo |
| Importación incremental por hash | `image_hash_cache` (`char(32) path_hash` único + `file_size` / `file_mtime`) | migración y modelo |
| Ajustes clave/valor | `web_lead_settings` con `get()` / `put()` | `app/Models/WebLeadSetting.php:25-41` |

**Volúmenes:** `TEXT` tiene un tope de 64 KB, así que el cuerpo de notas y páginas de manual va en `longText`.

---

## 3. Autenticación, roles y panel de administración

### 3.1 Áreas y guards
- Un solo guard `web` (sesión) con `App\Models\User` (`config/auth.php`). No hay Gates ni Policies.
- `users.role` (enum `admin`, `vendor`, `user`, `associate`, `technician`) + `users.role_id` (FK nullable a `roles`) + `users.is_protected`.
- Grupos de rutas (`RouteServiceProvider.php:91-104`):
  - `admin.php` → `web`, `auth`, `role:admin`, prefijo `/admin`, nombres `admin.*`
  - `technician.php` → `role:technician|admin`
  - `associate.php` → `role:associate`
  - `services.php` está vacío y no se registra (**por confirmar su propósito**).

### 3.2 Permisos por módulo
- Catálogo: `config/admin-modules.php` (15 claves). Alimenta el formulario de Roles y su validación.
- Tabla `role_module_permissions`: `can_access` + `can_view/create/edit/delete/export`. Las acciones granulares solo aplican a las claves de `RoleModulePermission::GRANULAR_MODULE_KEYS` (`aspel`, `aspel-integracion`, `cotizaciones`, `marketing-integracion`).
- `User::canAccessModule()` / `canPerform()` (`User.php:90-119`) devuelven **true** si `role_id` es null o el rol es de sistema.
- El middleware se aplica en el constructor del controlador: `can-access-module:products` (`BrandController.php:24-27`) o por acción con `->only([...])` (`EmailCampaignController.php:30-33`).
- El menú lateral se filtra con `@if ($__auUser->canAccessModule('key'))` (`admin-ui/layouts/sidebar.blade.php`).

### 3.3 Cómo se arma un módulo admin (receta)
1. Clave en `config/admin-modules.php`. Si necesita acciones granulares, agregarla también a `GRANULAR_MODULE_KEYS`.
2. Rutas en `routes/admin.php`. Las fijas (`table-data`, `create-fragment`, `{id}/edit-fragment`, `bulk`) van **antes** de `Route::resource`.
3. Controlador en `app/Http/Controllers/Backend/` con el middleware de módulo en `__construct`.
4. Tabla: clase en `app/Support/AdminTable/Queries/` que extiende `AdminTableQuery` (`baseQuery()`, `columns()`, `filters()`, `rowActions()`).
5. Vistas en `resources/views/admin-ui/<modulo>/`: `index.blade.php` (`@extends('admin-ui.layouts.master')`) y `_form.blade.php` (fragmento para `AU.FormModal`).
6. JS en `public/admin-ui/js/<modulo>/` y CSS en `public/admin-ui/css/components/`, cargados con `@push` y `?v={{ filemtime(...) }}` (convención obligatoria, `master.blade.php:41-47`).
7. Entrada en `sidebar.blade.php`.

- **Validación:** inline (`$request->validate()` o un método privado `validateData()`). Solo existe un FormRequest de admin.
- **Respuestas:** JSON `{status, message}` si `wantsJson()`. Si no, `toastr()` y redirect.
- Controladores de referencia: `BrandController` (CRUD simple), `EmailCampaignController` (permisos por acción, solo JSON) y `AdminCotizacionController` (módulo complejo).

### 3.4 Reglas de `CLAUDE.md`
- **No modificar rutas ni vistas del frontend** (todo lo que no esté bajo `/admin/*`) por SEO. Si algo parece requerirlo, detenerse y preguntar.
- Bug conocido: `ImageUploadTrait::updateImage()` no borra la imagen anterior. Solo aplica si Bóveda maneja imágenes.

---

## 4. Rutas y APIs

### 4.1 `routes/api.php` (24 rutas, sin versionado)
| Grupo | Middleware | Uso |
|---|---|---|
| `/api/user` | `throttle:api`, `auth:sanctum` | Ejemplo de Laravel, sin uso real |
| `/api/aspel/*` (5) | `throttle:api` (60/min), `aspel.token` | Sincronización desde Aspel |
| `/api/marketing/*` (18) | `throttle:marketing-api` (600/min), `marketing.token` | **Las consume n8n** |
| `/api/attribution/lookup` | `throttle:attribution-api` (120/min), `attribution.token` | Atribución |

### 4.2 Patrón de tokens (para replicar)
- **Formato:** `Authorization: Bearer {key_id}.{secret}`. `key_id` lleva prefijo (`ak_`, `mk_`) + 16 caracteres; `secret` es `Str::random(40)`.
- **Almacenamiento:** `secret_hash` (bcrypt, oculto) y `secret_last_four`. El token completo se muestra **una sola vez** al crear o regenerar.
- **Validación:** `findActiveByBearer()` (busca por `key_id` con `status = 1`, aplica `Hash::check`, compara el scope y envuelve todo en try/catch), luego `touchLastUsed()`.
- **No hay** expiración (`expires_at`) ni permisos por endpoint.
- **Error:** `401 {"status":"error","message":"Token inválido o revocado."}`.
- **Panel:** `routes/admin.php:193-205`, clave `marketing-integracion` y menú "Integración (n8n)".

**Recomendación (opción B, mantiene el aislamiento que ya sigue el proyecto):**
- Tabla `boveda_api_tokens` con el mismo esquema + `scope` (`read` / `propose`) + `expires_at` nullable.
- Modelo `BovedaApiToken` y middleware `boveda.token`.
- Limitador `boveda-api` en `RouteServiceProvider::boot()`.
- Grupo `/api/boveda/*` con el throttle **antes** del token.
- Controlador `BovedaApiTokenController` con prefijo `bv_`.
- Clave de módulo propia.

### 4.3 Convenciones de respuesta y errores
- No hay JSON Resources. Se responde `{"status":"success","data":…}` / `{"status":"error","message":…}`.
- `app/Exceptions/Handler.php` no trata la API aparte. Las validaciones, 404 y 500 solo devuelven JSON si la petición trae **`Accept: application/json`**. Hay que forzarlo con un middleware en el grupo de Bóveda o exigirlo a n8n.
- No usar el middleware `signed`: su excepción redirige con toastr.
- CORS: `api/*` con `*`. Es irrelevante para n8n (de servidor a servidor), pero está muy abierto.

### 4.4 Colisiones
- No existe nada llamado `boveda` / `vault`. `/api/boveda/*` y `/admin/boveda*` están libres.
- Comodines existentes: `/uploads/{path}`, `product-detail/{slug}`, `br/mcdonnell-miller/{slug}`. No hay `Route::fallback`.

---

## 5. Frontend del panel (para el editor, el grafo y la revisión)

- **Layout vigente:** `resources/views/admin-ui/layouts/master.blade.php`.
  - Tiene `@stack('styles')` (línea 14) y `@stack('scripts')` (línea 67).
  - FontAwesome local y Google Fonts por CDN.
  - CSS con variables `--au-*` bajo `.admin-ui-v2`.
- **Helpers JS globales** (`public/admin-ui/js/core/dom.js`): `AU.qs/qsa/on/debounce/escapeHtml/csrfToken` y `AU.request` (fetch + CSRF + JSON), más `AU.toast`, `AU.confirm` y `AU.FormModal`.
- **Paso de datos a la vista:** `window.AU_X = @json(...)` y luego el script del módulo (ejemplo: `admin-ui/attribution-lab/index.blade.php:410-415`).
- **Sin jQuery, DataTables ni Bootstrap** en `admin-ui`.
- **Editores existentes:** Quill 2.0.3 por CDN jsdelivr con versión fija (plantillas de email). No hay editor Markdown, CodeMirror ni Monaco.
- **Grafos y diff:** no hay ninguna librería (se buscaron cytoscape, vis-network, d3, sigma, mermaid, drawflow y jsplumb).
- **CSP:** no hay `Content-Security-Policy` en app ni en `public/.htaccess`, así que los CDN no se bloquean. Por confirmar si el servidor agrega cabeceras.
- **Pruebas JS:** `npm run test:js` (`node --test tests/js/*.test.cjs`). `lab.js` está escrito como UMD para probar sus funciones puras en Node; es el modelo para el parser de `[[wikilinks]]` y frontmatter.

**Recomendación de ubicación:**
- Vistas en `resources/views/admin-ui/boveda/`.
- JS en `public/admin-ui/js/boveda/` (`editor.js`, `graph.js`, `review.js`), vanilla UMD.
- CSS en `public/admin-ui/css/components/boveda.css`.
- Librerías de terceros: CDN con versión fija (precedente Quill) o copia local en `public/admin-ui/vendor/` (carpeta nueva). Candidatos:
  - grafo: **Cytoscape.js** o vis-network;
  - diff: jsdiff / diff2html;
  - Markdown: `<textarea>` + vista previa con marked + DOMPurify, o EasyMDE.
- CodeMirror 6 exige bundler o ESM, y el admin no tiene build.

---

## 6. Despliegue, colas y operación

| Tema | Estado | Evidencia |
|---|---|---|
| Deploy | cPanel, `/home/macdelno/public_html`, auto-deploy por git | `.cpanel.yml` |
| Pasos del deploy | `composer dump-autoload --no-dev`, limpia `bootstrap/cache`, `optimize:clear`, `storage:link`, `config:cache`, `route:cache`, `view:cache` | `.cpanel.yml` |
| Migraciones | **Manuales**, el deploy no corre `migrate` | `.cpanel.yml`, `docs/atribucion-folio.md:93,556,915` |
| `vendor/` | **Versionado en git** (12,426 archivos). Un paquete nuevo obliga a commitear `vendor/` | `git ls-files vendor` |
| Colas | `sync`; sin tabla `jobs` ni `job_batches`; sin `app/Jobs` | `config/queue.php:16` |
| Trabajo diferido existente | `dispatch(fn)->afterResponse()` | `WebLeadController.php:35` |
| Scheduler | `app:sync-aspel-qty` / `-prices` cada hora (`withoutOverlapping`) | `app/Console/Kernel.php:13-23` |
| Cron `schedule:run` en producción | **Por confirmar** | `docs/aspel/README.md:46,96` |
| n8n como cron externo | Ya se usa (`GET /api/marketing/sequences/due`) | `routes/api.php` |
| Caché / sesión / logs | `file` / `file` / `single` sin rotación | `config/*`, `.env.example` |
| Monitoreo, respaldos, CI | No hay (sin Sentry, sin spatie/backup, sin `.github/workflows`) | — |
| Límites PHP en servidor | **Por confirmar** (`max_execution_time`, `memory_limit`, `upload_max_filesize`) | — |

### 6.1 Precedentes para un importador masivo
- **`WatermarkProductImages.php`:** `--dry-run --limit --reset`, **reanudable** con un log de procesados. Es el mejor modelo para hosting compartido.
- **`SyncAspelQty` / `SyncAspelPrices`:** `--dry-run --batch`, `chunk()` y actualizaciones en bloque.
- **`AspelSyncController`:** ingesta por API con validación por registro y rechazo parcial (422 solo si todo falla). Su cliente manda solo lo que cambió (huellas md5).
- **`app/Services/DuplicateImages/*`:** recorre el disco con `cursor()` y compara por hash.

### 6.2 Almacenamiento
- `UploadPath::base()` hace `env('UPLOADS_BASE_PATH') ?: public_path()` (`app/Support/UploadPath.php:22`). **Con `config:cache`, `env()` devuelve `null` fuera de `config/`**, así que puede caer en `public/`, que el deploy borra. **Por confirmar en producción.**
- **Para Bóveda:** el contenido va a la BD (`longText`) y, si se guardan archivos (PDF originales), en `storage/app/boveda`. Nunca bajo `public/`.
- Subir ≈100 MB por HTTP no es viable con los límites usuales: hay que importar en lotes (API troceada o comando artisan sobre archivos ya copiados al servidor).

---

## 7. Implicaciones de diseño para el Prompt 2

1. **Esquema propio y autocontenido:** tablas `boveda_*` con `foreignId()->constrained()` entre ellas, `string` para estados, `longText` para cuerpos, `json` para frontmatter y `char(64)` de hash de contenido + ruta para importar de forma incremental. Enlace opcional a `products.id` (nullable, `nullOnDelete`) y a `brands` / `categories` sin depender del desfase del catálogo.
2. **Búsqueda:** FULLTEXT de MySQL creado solo si `DB::getDriverName() === 'mysql'`, con respaldo `LIKE … ESCAPE` para SQLite en los tests. Confirmar la versión de MySQL de producción antes de decidir el parser.
3. **Grafo:** guardar los enlaces `[[wikilink]]` como filas (`boveda_enlaces`: origen → destino, tipo), no calcularlos en cada carga. El grafo se sirve como JSON (nodos y aristas) a Cytoscape.js. Con ≈1,060 nodos conviene filtrar por carpeta, tipo o vecindad.
4. **Importación:** comando artisan reanudable (`boveda:importar --dry-run --limit --desde=`), modelado en `WatermarkProductImages`, más un endpoint `POST /api/boveda/importar` por lotes para sincronizar desde la PC. Sin cola: lotes cortos y llamadas repetidas desde n8n o la PC.
5. **API para n8n:** `/api/boveda/*` con `boveda.token` (scopes `read` / `propose`), `throttle:boveda-api` y un middleware que fuerce `Accept: application/json`. Respuestas `{status, data|message}`.
6. **Propuestas de IA:** tabla con estado (`pendiente` / `aprobada` / `rechazada`), autor (token), diff contra la versión actual, `revisado_por` y `revisado_at`. Para "aprobar" hace falta agregar `boveda` a `GRANULAR_MODULE_KEYS` y usar la acción `edit`, o crear una acción nueva.
7. **Privacidad:** como los admins completos siempre pasan `canAccessModule`, si Bóveda debe ser más restringida hace falta un control extra (lista de usuarios o el patrón de `RoleController.php:44-48`).
8. **Despliegue:** las migraciones se corren a mano en producción. No agregar paquetes de Composer salvo que sea necesario (implica commitear `vendor/`). Las librerías JS van por CDN fijo o en `public/admin-ui/vendor/`.
9. **Datos sensibles:** la Bóveda Técnica actual tiene listas de precios y una cotización con el RFC de un cliente (revisión del 18-12-2026). El importador necesita una lista de exclusión y un campo `indexar` / `sensible`.

---

## 8. Por confirmar (preguntas concretas)

| # | Pregunta | Para qué importa |
|---|---|---|
| 1 | ¿Producción usa MySQL 8 o MariaDB? ¿Qué versión? | FULLTEXT InnoDB, CTE recursivas, parser `ngram` |
| 2 | ¿Qué versión de PHP y qué límites (`memory_limit`, `max_execution_time`, `upload_max_filesize`, `post_max_size`) tiene el cPanel? | Tamaño de lotes de importación |
| 3 | ¿Existe el cron `* * * * * php artisan schedule:run` en producción? | Tareas programadas de Bóveda |
| 4 | ¿Se puede tener un worker de colas (o un cron con `queue:work --stop-when-empty`)? | Procesar importaciones o propuestas en segundo plano |
| 5 | ¿`UPLOADS_BASE_PATH` funciona en producción con `config:cache`? | Dónde guardar archivos sin que el deploy los borre |
| 6 | ¿Hay un dump del esquema real de producción? ¿`migrate:fresh` funciona hoy? | Desfase de `products` |
| 7 | ¿Cuánta cuota de disco y de BD hay disponible (≈100 MB de texto + índices)? | Viabilidad en cPanel vs. mudanza a VPS |
| 8 | ¿Bóveda debe ser visible para todos los admins completos o solo para usuarios específicos? | Control de acceso extra |
| 9 | ¿Tokens propios para Bóveda (recomendado) o un scope dentro de `marketing_api_tokens`? | Aislamiento y permisos |
| 10 | ¿Los tokens deben expirar? | Hoy ninguno expira |
| 11 | ¿Cuál es la fuente maestra: Obsidian (se importa) o el panel (Obsidian solo como borrador)? | Dirección de la sincronización y conflictos |
| 12 | ¿Se guardan los PDF originales o solo el texto extraído? | Almacenamiento |
| 13 | ¿Propósito de `routes/services.php` (vacío, no registrado)? | Evitar choques |
| 14 | ¿El servidor o un proxy agregan cabeceras CSP? | Carga de librerías por CDN |

---

## Anexo · Archivos clave

- **Configuración:** `composer.json`, `composer.lock`, `.cpanel.yml`, `vite.config.js`, `config/{database,queue,filesystems,cors,admin-modules}.php`, `phpunit.xml`
- **Rutas:** `routes/{web,admin,api,auth,technician,associate}.php`, `app/Providers/RouteServiceProvider.php`, `app/Http/Kernel.php`
- **Tokens:** `app/Models/{MarketingApiToken,AspelApiToken}.php`, `app/Http/Middleware/{MarketingApiTokenMiddleware,AspelApiTokenMiddleware,ModuleAccessMiddleware,RoleMiddleware}.php`, `app/Http/Controllers/Backend/MarketingApiTokenController.php`
- **Permisos:** `app/Models/{User,Role,RoleModulePermission}.php`, `app/Http/Controllers/Backend/RoleController.php`
- **Panel:** `resources/views/admin-ui/layouts/{master,sidebar}.blade.php`, `public/admin-ui/js/core/*`, `app/Support/AdminTable/*`, `app/Http/Controllers/Backend/{BrandController,EmailCampaignController}.php`
- **Catálogo:** `app/Models/{Product,Brand,Category,Subcategory,ChildCategory}.php`
- **Importación:** `app/Console/Commands/{WatermarkProductImages,SyncAspelQty,SyncAspelPrices}.php`, `app/Http/Controllers/AspelSyncController.php`, `app/Services/DuplicateImages/*`
- **Almacenamiento:** `app/Support/UploadPath.php`, `app/Traits/ImageUploadTrait.php`
- **Reglas:** `CLAUDE.md`
