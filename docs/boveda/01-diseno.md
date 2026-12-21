# Bóveda · 01 · Diseño (contrato)

> Fecha: 2026-12-21 · Rama: `feature/boveda` · Base: `docs/boveda/00-diagnostico.md`
> Este documento es el **contrato**: nombres de tablas, modelos, servicios, rutas y formatos JSON. Todo el código de la Fase 1 se escribe contra él. Si algo cambia durante la implementación, se actualiza aquí primero.

## 0. Alcance

| Fase | Incluye | Estado |
|---|---|---|
| **1** | Tablas, modelos, factories, importador de Obsidian (servicio + comando Artisan), API privada para n8n con tokens propios, comando para crear tokens, pruebas | En curso |
| **2** | Panel `admin-ui/boveda` (notas, versiones, propuestas), grafo de nodos, exportador `.md`, pantalla de tokens | Después de la revisión |

## 1. Cambios respecto al Prompt 2 (gana el diagnóstico)

| Prompt 2 | Decisión | Motivo |
|---|---|---|
| "API + Sanctum" | **Tokens propios** `boveda_api_tokens` + middleware `boveda.token` | El proyecto no usa Sanctum en la práctica. Aspel, Marketing y Attribution usan tokens `Bearer {key_id}.{secret}` con bcrypt (diagnóstico §4.2, opción B). |
| Librería YAML | **Lector propio de frontmatter** (`FrontmatterParser`) | `symfony/yaml` solo está en `packages-dev`, y el deploy hace `dump-autoload --no-dev` con `vendor/` versionado. Agregar un paquete obliga a commitear `vendor/`. El frontmatter de las bóvedas usa un subconjunto simple. |
| Formato de respuesta `{status, data}` | Se mantiene, **excepto** `GET /api/boveda/clientes/notas`, que devuelve un **arreglo plano** | n8n separa un arreglo en items sin nodos extra. Así solo se cambia el nodo "Bóveda · Leer notas". |
| Rutas | Nuevas: `/api/boveda/*` | `CLAUDE.md` pide preguntar antes de tocar rutas fuera de `/admin/*`. Son rutas **nuevas** de una API privada, sin vistas ni SEO, y las pidió el usuario explícitamente en el Prompt 2. No se modifica ninguna ruta existente. |

## 2. Tablas (prefijo `boveda_`)

Convenciones del diagnóstico: `foreignId()->constrained()`, estados como `string` + constantes, `longText` para cuerpos, `json` para frontmatter, sin `softDeletes`. FULLTEXT **solo si** `DB::getDriverName() === 'mysql'`. Migraciones con fecha `2026_12_21_1000NN`.

### 2.1 `boveda_notas`
| Columna | Tipo | Notas |
|---|---|---|
| `id` | id | |
| `boveda` | string(20) | `clientes` \| `tecnica` (`BovedaNota::BOVEDA_*`). Sin índice suelto: lo cubre el único |
| `ruta` | string(600) | Ruta relativa sin `.md`, con `/`. Ej. `20 Situaciones/Cotización completa` |
| `ruta_hash` | char(64) | `sha256(mb_strtolower(ruta))`. **Único con `boveda`** |
| `titulo` | string(255), index | Nombre del archivo sin `.md` (lo que resuelve `[[titulo]]`) |
| `carpeta` | string(255), nullable, index | Primer segmento de la ruta (`20 Situaciones`); null en la raíz |
| `tipo` | string(40), nullable, index | `frontmatter.tipo` (estilo, regla, situacion, empresa, ejemplo, indice, plantilla, equipo, categoria, texto-manual…) |
| `frontmatter` | json, nullable | Frontmatter completo ya parseado |
| `contenido` | longText | Cuerpo **sin** frontmatter. En `texto-manual`, solo lo que va **antes** de la primera `## Pág.` (las páginas van en `boveda_paginas`) |
| `aplica` | json, nullable | Lista (clientes) |
| `pasar_a_humano` | boolean, default false | |
| `orden` | unsignedInteger, nullable | Clientes: regla de §4.4 |
| `marca` | string(100), nullable, index | Técnica |
| `modelo` | string(150), nullable, index | Técnica |
| `codigo` | string(150), nullable, index | Técnica |
| `modelos_norm` | string(600), nullable | Lista normalizada para buscar por modelo: `,udc100,udc1000,dc2800,…,` (de `modelo` + `codigo`, separados por coma, `/`, `;`, paréntesis o espacio; minúsculas, sin guiones ni espacios). Se busca con `LIKE '%,x,%'` |
| `estado_comercial` | string(255), nullable | Técnica |
| `indexar` | boolean, default true | `false` = la API nunca la devuelve en búsquedas |
| `sensible` | boolean, default false | Precios, cotizaciones o datos de clientes detectados por la lista de exclusión |
| `estado` | string(20), default `activa`, index | `activa` \| `archivada` (archivada = ya no existe en la última importación) |
| `version` | unsignedInteger, default 1 | Sube con cada cambio de contenido |
| `hash_contenido` | char(64) | `sha256` del texto **normalizado** (sin BOM, CRLF → LF) |
| `product_id` | unsignedBigInteger nullable, index, **sin FK** | Enlace opcional al catálogo (se llena en la Fase 2). Sin FK porque `products` está desfasada y SQLite rechaza inserts si la tabla padre no existe |
| `importado_at` | timestamp nullable | |
| timestamps | | |

Índices: `unique(boveda, ruta_hash)`, `index(boveda, estado, tipo)`. MySQL: `FULLTEXT(titulo, contenido)`.
Archivos vacíos (0 bytes, hay 7 en `10 Equipos`): se importan con `indexar = false`.

### 2.2 `boveda_paginas` (texto de manuales)
| Columna | Tipo |
|---|---|
| `id` | id |
| `nota_id` | foreignId → `boveda_notas`, `cascadeOnDelete` |
| `numero` | unsignedInteger |
| `texto` | longText (texto de la página, sin el bloque `~~~~text` ni el encabezado) |
| timestamps | |

Índices: `unique(nota_id, numero)`. MySQL: `FULLTEXT(texto)`.

### 2.3 `boveda_enlaces`
| Columna | Tipo | Notas |
|---|---|---|
| `id` | id | |
| `origen_id` | foreignId → `boveda_notas`, `cascadeOnDelete` | |
| `destino_id` | foreignId nullable → `boveda_notas`, `nullOnDelete` | null = enlace roto o externo |
| `destino_texto` | string(600) | Destino tal como está escrito, sin alias ni ancla |
| `alias` | string(255), nullable | Texto después de `\|` |
| `ancla` | string(255), nullable | Texto después de `#` (ej. `page=3`) |
| `tipo` | string(20) | `nota` (resuelto o por resolver), `externo` (`90 Biblioteca/…`: PDF fuera de la bóveda), `frontmatter` (viene de un campo como `reemplazo`) |
| `campo` | string(60), nullable | Campo de frontmatter de origen (ej. `reemplazo`) |
| timestamps | | |

Índices: `index(origen_id)`, `index(destino_id)`. Los enlaces de una nota se **reemplazan completos** en cada importación de esa nota.
**No** se guardan los enlaces de los encabezados de página (`## Pág. N · [[…#page=N]]`): serían ≈31,000 filas y el PDF ya está en `frontmatter.documento`.

### 2.4 `boveda_versiones`
`id`, `nota_id` (FK cascade), `version` (unsignedInteger), `contenido` (longText), `frontmatter` (json nullable), `hash_contenido` (char 64), `origen` (string 20: `importacion` \| `panel` \| `propuesta`), `user_id` (unsignedBigInteger nullable, index; FK a `users` solo en MySQL), `created_at`. `unique(nota_id, version)`.
Se guarda una versión cada vez que cambia el contenido de una nota. En `texto-manual` no se versionan las páginas, solo el contenido y el frontmatter (para no duplicar ≈100 MB).

### 2.5 `boveda_propuestas`
| Columna | Tipo | Notas |
|---|---|---|
| `id` | id | |
| `nota_id` | foreignId nullable → `boveda_notas`, `nullOnDelete` | null = propone una nota nueva |
| `boveda` | string(20) | |
| `titulo` | string(255) | |
| `ruta_sugerida` | string(600), nullable | |
| `contenido` | longText | Contenido propuesto completo |
| `frontmatter` | json nullable | |
| `motivo` | text nullable | Por qué la IA lo propone |
| `contexto` | json nullable | Ej. `{lead_id, mensaje, conversacion}` |
| `estado` | string(20), default `pendiente`, index | `pendiente` \| `aprobada` \| `rechazada` |
| `version_base` | unsignedInteger nullable | Versión de la nota sobre la que se propuso (para detectar conflictos) |
| `token_id` | foreignId nullable → `boveda_api_tokens`, `nullOnDelete` | Quién la envió |
| `revisado_por` | unsignedBigInteger nullable, index (FK a `users` solo en MySQL) | Fase 2 |
| `revisado_at` | timestamp nullable | Fase 2 |
| `comentario_revision` | text nullable | Fase 2 |
| timestamps | | |

### 2.6 `boveda_api_tokens`
Igual a `marketing_api_tokens` (`name`, `key_id` string(20) único, `secret_hash`, `secret_last_four`, `status`, `last_used_at`) + `scope` string(20) (`lectura` \| `propuestas`) + `expires_at` timestamp nullable. El prefijo de `key_id` es `bv_` + 16 caracteres; el secreto es `Str::random(40)`.

## 3. Modelos (`app/Models`)

| Modelo | Tabla | Relaciones y métodos |
|---|---|---|
| `BovedaNota` | `boveda_notas` | `paginas()`, `enlacesSalientes()` (origen_id), `enlacesEntrantes()` (destino_id), `versiones()`, `propuestas()`, `product()`. Scopes: `activas()`, `deBoveda($b)`, `indexables()`. Constantes `BOVEDA_CLIENTES`, `BOVEDA_TECNICA`, `ESTADO_ACTIVA`, `ESTADO_ARCHIVADA`. Casts: `frontmatter`/`aplica` → array, `pasar_a_humano`/`indexar`/`sensible` → bool. |
| `BovedaPagina` | `boveda_paginas` | `nota()` |
| `BovedaEnlace` | `boveda_enlaces` | `origen()`, `destino()`. Constantes `TIPO_NOTA`, `TIPO_EXTERNO`, `TIPO_FRONTMATTER`. |
| `BovedaVersion` | `boveda_versiones` | `nota()`, `user()`. `const UPDATED_AT = null`. Constantes `ORIGEN_*`. |
| `BovedaPropuesta` | `boveda_propuestas` | `nota()`, `token()`, `revisor()`. Constantes `ESTADO_*`. |
| `BovedaApiToken` | `boveda_api_tokens` | Igual que `MarketingApiToken`: `findActiveByBearer(string $bearer, ?string $scopeRequerido)`, `touchLastUsed()`, `generar(string $nombre, string $scope): array{token: self, secreto: string}`. Constantes `SCOPE_LECTURA`, `SCOPE_PROPUESTAS`. `propuestas` incluye lectura. Un token con `expires_at` vencido no autentica. |

Factories en `database/factories/` para `BovedaNota`, `BovedaPagina` y `BovedaPropuesta`.

## 4. Importador (`app/Services/Boveda/`)

### 4.1 `FrontmatterParser` (puro, sin BD)
`parse(string $raw): array{frontmatter: array, cuerpo: string}`.
- Detecta `---\n…\n---` al inicio y tolera BOM y CRLF.
- Soporta `clave: valor`, cadenas con comillas simples o dobles, booleanos `true/false`, números, listas en línea `[a, "b c"]` y listas en bloque (`- x`).
- Cualquier línea que no entienda se guarda como cadena cruda; nunca lanza excepción.

### 4.2 `NotaParser` (puro)
`parse(string $rutaRelativa, string $raw): NotaParseada` (DTO en `app/Services/Boveda/NotaParseada.php`, propiedades públicas: `ruta`, `titulo`, `carpeta`, `tipo`, `frontmatter`, `contenido`, `paginas` (array `numero => texto`), `enlaces` (array de `{destino, alias, ancla, tipo, campo}`), `hash`).
- **Wikilinks:** `[[destino]]`, `[[destino|alias]]`, `[[destino#ancla|alias]]`, también dentro de valores de frontmatter (ej. `reemplazo: "[[Honeywell DC2800]]"` → enlace `tipo=frontmatter`, `campo=reemplazo`). Destinos que empiezan con `90 Biblioteca/` son `tipo=externo`.
- Se ignoran los enlaces dentro de bloques de código (` ``` ` y `~~~~`).
- **Páginas** (`tipo: texto-manual`): se procesa **línea por línea** con estado de fence (el cierre usa el mismo carácter y longitud que la apertura). Un encabezado de página es `^## Pág\. (\d+)(\s·.*)?# Bóveda · 01 · Diseño (contrato)

> Fecha: 2026-12-21 · Rama: `feature/boveda` · Base: `docs/boveda/00-diagnostico.md`
> Este documento es el **contrato**: nombres de tablas, modelos, servicios, rutas y formatos JSON. Todo el código de la Fase 1 se escribe contra él. Si algo cambia durante la implementación, se actualiza aquí primero.

## 0. Alcance

| Fase | Incluye | Estado |
|---|---|---|
| **1** | Tablas, modelos, factories, importador de Obsidian (servicio + comando Artisan), API privada para n8n con tokens propios, comando para crear tokens, pruebas | En curso |
| **2** | Panel `admin-ui/boveda` (notas, versiones, propuestas), grafo de nodos, exportador `.md`, pantalla de tokens | Después de la revisión |

## 1. Cambios respecto al Prompt 2 (gana el diagnóstico)

| Prompt 2 | Decisión | Motivo |
|---|---|---|
| "API + Sanctum" | **Tokens propios** `boveda_api_tokens` + middleware `boveda.token` | El proyecto no usa Sanctum en la práctica. Aspel, Marketing y Attribution usan tokens `Bearer {key_id}.{secret}` con bcrypt (diagnóstico §4.2, opción B). |
| Librería YAML | **Lector propio de frontmatter** (`FrontmatterParser`) | `symfony/yaml` solo está en `packages-dev`, y el deploy hace `dump-autoload --no-dev` con `vendor/` versionado. Agregar un paquete obliga a commitear `vendor/`. El frontmatter de las bóvedas usa un subconjunto simple. |
| Formato de respuesta `{status, data}` | Se mantiene, **excepto** `GET /api/boveda/clientes/notas`, que devuelve un **arreglo plano** | n8n separa un arreglo en items sin nodos extra. Así solo se cambia el nodo "Bóveda · Leer notas". |
| Rutas | Nuevas: `/api/boveda/*` | `CLAUDE.md` pide preguntar antes de tocar rutas fuera de `/admin/*`. Son rutas **nuevas** de una API privada, sin vistas ni SEO, y las pidió el usuario explícitamente en el Prompt 2. No se modifica ninguna ruta existente. |

## 2. Tablas (prefijo `boveda_`)

Convenciones del diagnóstico: `foreignId()->constrained()`, estados como `string` + constantes, `longText` para cuerpos, `json` para frontmatter, sin `softDeletes`. FULLTEXT **solo si** `DB::getDriverName() === 'mysql'`. Migraciones con fecha `2026_12_21_1000NN`.

### 2.1 `boveda_notas`
| Columna | Tipo | Notas |
|---|---|---|
| `id` | id | |
| `boveda` | string(20) | `clientes` \| `tecnica` (`BovedaNota::BOVEDA_*`). Sin índice suelto: lo cubre el único |
| `ruta` | string(600) | Ruta relativa sin `.md`, con `/`. Ej. `20 Situaciones/Cotización completa` |
| `ruta_hash` | char(64) | `sha256(mb_strtolower(ruta))`. **Único con `boveda`** |
| `titulo` | string(255), index | Nombre del archivo sin `.md` (lo que resuelve `[[titulo]]`) |
| `carpeta` | string(255), nullable, index | Primer segmento de la ruta (`20 Situaciones`); null en la raíz |
| `tipo` | string(40), nullable, index | `frontmatter.tipo` (estilo, regla, situacion, empresa, ejemplo, indice, plantilla, equipo, categoria, texto-manual…) |
| `frontmatter` | json, nullable | Frontmatter completo ya parseado |
| `contenido` | longText | Cuerpo **sin** frontmatter. En `texto-manual`, solo lo que va **antes** de la primera `## Pág.` (las páginas van en `boveda_paginas`) |
| `aplica` | json, nullable | Lista (clientes) |
| `pasar_a_humano` | boolean, default false | |
| `orden` | unsignedInteger, nullable | Clientes: regla de §4.4 |
| `marca` | string(100), nullable, index | Técnica |
| `modelo` | string(150), nullable, index | Técnica |
| `codigo` | string(150), nullable, index | Técnica |
| `modelos_norm` | string(600), nullable | Lista normalizada para buscar por modelo: `,udc100,udc1000,dc2800,…,` (de `modelo` + `codigo`, separados por coma, `/`, `;`, paréntesis o espacio; minúsculas, sin guiones ni espacios). Se busca con `LIKE '%,x,%'` |
| `estado_comercial` | string(255), nullable | Técnica |
| `indexar` | boolean, default true | `false` = la API nunca la devuelve en búsquedas |
| `sensible` | boolean, default false | Precios, cotizaciones o datos de clientes detectados por la lista de exclusión |
| `estado` | string(20), default `activa`, index | `activa` \| `archivada` (archivada = ya no existe en la última importación) |
| `version` | unsignedInteger, default 1 | Sube con cada cambio de contenido |
| `hash_contenido` | char(64) | `sha256` del texto **normalizado** (sin BOM, CRLF → LF) |
| `product_id` | unsignedBigInteger nullable, index, **sin FK** | Enlace opcional al catálogo (se llena en la Fase 2). Sin FK porque `products` está desfasada y SQLite rechaza inserts si la tabla padre no existe |
| `importado_at` | timestamp nullable | |
| timestamps | | |

Índices: `unique(boveda, ruta_hash)`, `index(boveda, estado, tipo)`. MySQL: `FULLTEXT(titulo, contenido)`.
Archivos vacíos (0 bytes, hay 7 en `10 Equipos`): se importan con `indexar = false`.

### 2.2 `boveda_paginas` (texto de manuales)
| Columna | Tipo |
|---|---|
| `id` | id |
| `nota_id` | foreignId → `boveda_notas`, `cascadeOnDelete` |
| `numero` | unsignedInteger |
| `texto` | longText (texto de la página, sin el bloque `~~~~text` ni el encabezado) |
| timestamps | |

Índices: `unique(nota_id, numero)`. MySQL: `FULLTEXT(texto)`.

### 2.3 `boveda_enlaces`
| Columna | Tipo | Notas |
|---|---|---|
| `id` | id | |
| `origen_id` | foreignId → `boveda_notas`, `cascadeOnDelete` | |
| `destino_id` | foreignId nullable → `boveda_notas`, `nullOnDelete` | null = enlace roto o externo |
| `destino_texto` | string(600) | Destino tal como está escrito, sin alias ni ancla |
| `alias` | string(255), nullable | Texto después de `\|` |
| `ancla` | string(255), nullable | Texto después de `#` (ej. `page=3`) |
| `tipo` | string(20) | `nota` (resuelto o por resolver), `externo` (`90 Biblioteca/…`: PDF fuera de la bóveda), `frontmatter` (viene de un campo como `reemplazo`) |
| `campo` | string(60), nullable | Campo de frontmatter de origen (ej. `reemplazo`) |
| timestamps | | |

Índices: `index(origen_id)`, `index(destino_id)`. Los enlaces de una nota se **reemplazan completos** en cada importación de esa nota.
**No** se guardan los enlaces de los encabezados de página (`## Pág. N · [[…#page=N]]`): serían ≈31,000 filas y el PDF ya está en `frontmatter.documento`.

### 2.4 `boveda_versiones`
`id`, `nota_id` (FK cascade), `version` (unsignedInteger), `contenido` (longText), `frontmatter` (json nullable), `hash_contenido` (char 64), `origen` (string 20: `importacion` \| `panel` \| `propuesta`), `user_id` (unsignedBigInteger nullable, index; FK a `users` solo en MySQL), `created_at`. `unique(nota_id, version)`.
Se guarda una versión cada vez que cambia el contenido de una nota. En `texto-manual` no se versionan las páginas, solo el contenido y el frontmatter (para no duplicar ≈100 MB).

### 2.5 `boveda_propuestas`
| Columna | Tipo | Notas |
|---|---|---|
| `id` | id | |
| `nota_id` | foreignId nullable → `boveda_notas`, `nullOnDelete` | null = propone una nota nueva |
| `boveda` | string(20) | |
| `titulo` | string(255) | |
| `ruta_sugerida` | string(600), nullable | |
| `contenido` | longText | Contenido propuesto completo |
| `frontmatter` | json nullable | |
| `motivo` | text nullable | Por qué la IA lo propone |
| `contexto` | json nullable | Ej. `{lead_id, mensaje, conversacion}` |
| `estado` | string(20), default `pendiente`, index | `pendiente` \| `aprobada` \| `rechazada` |
| `version_base` | unsignedInteger nullable | Versión de la nota sobre la que se propuso (para detectar conflictos) |
| `token_id` | foreignId nullable → `boveda_api_tokens`, `nullOnDelete` | Quién la envió |
| `revisado_por` | unsignedBigInteger nullable, index (FK a `users` solo en MySQL) | Fase 2 |
| `revisado_at` | timestamp nullable | Fase 2 |
| `comentario_revision` | text nullable | Fase 2 |
| timestamps | | |

### 2.6 `boveda_api_tokens`
Igual a `marketing_api_tokens` (`name`, `key_id` string(20) único, `secret_hash`, `secret_last_four`, `status`, `last_used_at`) + `scope` string(20) (`lectura` \| `propuestas`) + `expires_at` timestamp nullable. El prefijo de `key_id` es `bv_` + 16 caracteres; el secreto es `Str::random(40)`.

## 3. Modelos (`app/Models`)

| Modelo | Tabla | Relaciones y métodos |
|---|---|---|
| `BovedaNota` | `boveda_notas` | `paginas()`, `enlacesSalientes()` (origen_id), `enlacesEntrantes()` (destino_id), `versiones()`, `propuestas()`, `product()`. Scopes: `activas()`, `deBoveda($b)`, `indexables()`. Constantes `BOVEDA_CLIENTES`, `BOVEDA_TECNICA`, `ESTADO_ACTIVA`, `ESTADO_ARCHIVADA`. Casts: `frontmatter`/`aplica` → array, `pasar_a_humano`/`indexar`/`sensible` → bool. |
| `BovedaPagina` | `boveda_paginas` | `nota()` |
| `BovedaEnlace` | `boveda_enlaces` | `origen()`, `destino()`. Constantes `TIPO_NOTA`, `TIPO_EXTERNO`, `TIPO_FRONTMATTER`. |
| `BovedaVersion` | `boveda_versiones` | `nota()`, `user()`. `const UPDATED_AT = null`. Constantes `ORIGEN_*`. |
| `BovedaPropuesta` | `boveda_propuestas` | `nota()`, `token()`, `revisor()`. Constantes `ESTADO_*`. |
| `BovedaApiToken` | `boveda_api_tokens` | Igual que `MarketingApiToken`: `findActiveByBearer(string $bearer, ?string $scopeRequerido)`, `touchLastUsed()`, `generar(string $nombre, string $scope): array{token: self, secreto: string}`. Constantes `SCOPE_LECTURA`, `SCOPE_PROPUESTAS`. `propuestas` incluye lectura. Un token con `expires_at` vencido no autentica. |

Factories en `database/factories/` para `BovedaNota`, `BovedaPagina` y `BovedaPropuesta`.

## 4. Importador (`app/Services/Boveda/`)

### 4.1 `FrontmatterParser` (puro, sin BD)
`parse(string $raw): array{frontmatter: array, cuerpo: string}`.
- Detecta `---\n…\n---` al inicio y tolera BOM y CRLF.
- Soporta `clave: valor`, cadenas con comillas simples o dobles, booleanos `true/false`, números, listas en línea `[a, "b c"]` y listas en bloque (`- x`).
- Cualquier línea que no entienda se guarda como cadena cruda; nunca lanza excepción.

### 4.2 `NotaParser` (puro)
`parse(string $rutaRelativa, string $raw): NotaParseada` (DTO en `app/Services/Boveda/NotaParseada.php`, propiedades públicas: `ruta`, `titulo`, `carpeta`, `tipo`, `frontmatter`, `contenido`, `paginas` (array `numero => texto`), `enlaces` (array de `{destino, alias, ancla, tipo, campo}`), `hash`).
- **Wikilinks:** `[[destino]]`, `[[destino|alias]]`, `[[destino#ancla|alias]]`, también dentro de valores de frontmatter (ej. `reemplazo: "[[Honeywell DC2800]]"` → enlace `tipo=frontmatter`, `campo=reemplazo`). Destinos que empiezan con `90 Biblioteca/` son `tipo=externo`.
- Se ignoran los enlaces dentro de bloques de código (` ``` ` y `~~~~`).
 **fuera** de fence; acepta ` · [[…|abrir aquí]]` y ` · [abrir aquí](file:///…)`. Otros `## …` son texto normal. El texto de cada página es lo que hay entre encabezados, sin las líneas de fence. `contenido` = lo anterior a la primera página. **Nada de regex `/s` sobre el archivo completo** (hay archivos de 6.7 MB que rebasan `pcre.backtrack_limit`).
- Se ignoran enlaces dentro de fences, de código en línea (`` `…` ``) y de comentarios `%% … %%`. Embeds `![[X]]` cuentan como enlace a `X`. Enlaces solo con ancla (`[[#x]]`) se ignoran.
- **Técnica:** `marca`, `modelo`, `codigo` y `estado_comercial` se toman del frontmatter (strings; listas se unen con `, `) y se calcula `modelos_norm`.
- **Clientes:** `aplica` (lista; un string se separa por comas) y `pasar_a_humano` (bool).

### 4.3 `ImportadorObsidian`
`importar(string $boveda, string $rutaRaiz, array $opciones): ResultadoImportacion` con opciones `dry_run` (bool), `limite` (?int), `forzar` (bool), `archivar_faltantes` (bool, default true). El resultado incluye contadores `nuevas`, `actualizadas`, `sin_cambios`, `archivadas`, `excluidas`, `sensibles`, `errores[]` y `enlaces_rotos`.
1. Recorre `*.md` recursivo. Excluye las carpetas de `config('boveda.excluir_carpetas')` (`.obsidian`, `_sistema`, `Plantillas`, `.trash`) y los archivos `.base`.
2. Antes de procesar se arma la lista completa de rutas encontradas. Por archivo:
   - Siempre se recalculan `indexar` / `sensible` (por si cambió la config).
   - `sin_cambios` solo si el hash coincide **y** `estado = activa`. Si estaba archivada con el mismo hash → se reactiva sin subir versión.
   - Si el hash cambió (o es nueva) → upsert por `(boveda, ruta_hash)`, `version` + 1 (la primera importación es la versión 1), guarda `BovedaVersion` (origen `importacion`), reemplaza páginas y enlaces, `estado = activa`.
   - `--forzar` vuelve a parsear y reescribir páginas y enlaces aunque el hash no cambie, **sin** subir versión ni crear `BovedaVersion`.
   - Páginas en bloques de 200 filas o 1 MB como máximo (`max_allowed_packet`).
3. **Sensibles** → `indexar = false`, `sensible = true` (se importa para que el panel lo muestre, pero la API nunca lo devuelve) si se cumple cualquiera:
   - la ruta coincide con `config('boveda.patrones_sensibles')`: `/price\s*(list|book)|pricing|price\s+communication|hoja\s+de\s+precios|lista\s+de\s+precios/iu` (sin `\b`, para atrapar `Mobile_Station_Pricing_eop`; **no** se usa "cotización" porque marcaría las notas `Herramientas de Cotizacion`);
   - la ruta está en `config('boveda.rutas_sensibles')` (lista exacta, empieza con `80 Texto de manuales/GUIAS DE SELECCION HPS - quimicalderas - 0083` y `80 Texto de manuales/Bray - MAC DEL NORTE PMS-210219-MTY`);
   - el texto de la página 1 tiene `COTIZACI[ÓO]N` y además `RFC` o `Cliente`.
4. Cada archivo se procesa en su propia transacción. Un error en un archivo se registra en `errores` y se sigue con el siguiente. El comando se puede volver a correr y retoma por hash.
5. **Segunda pasada:** resuelve `destino_id` de los enlaces `tipo=nota|frontmatter` cuyo destino sea `null` **o** una nota archivada, en la misma bóveda. La resolución se hace en PHP con un mapa `mb_strtolower(Normalizer::normalize(x, NFC))` (no con `=` de SQL, que bajo `utf8mb4_unicode_ci` ignora acentos): primero por ruta exacta; si no, por título. Desempate: misma carpeta que el origen, luego ruta más corta, luego orden alfabético. Solo apunta a notas activas.
6. **Faltantes:** las notas activas de esa bóveda cuya ruta no está en la lista del paso 2 → `estado = archivada`. Solo si se recorrió todo (sin `--limit`), si `archivar_faltantes` y si **no hubo errores**. **Salvaguarda:** si se archivarían más del 20% de las activas **y** más de 10 notas, no archiva y lo reporta (evita vaciar la bóveda si la ruta está mal), salvo `--forzar-archivado`. Si la carpeta raíz no existe o no tiene ningún `.md`, el comando falla sin tocar nada.
7. `dry_run`: parsea y cuenta, sin escribir en la BD.

### 4.4 Regla de `orden` (clientes)
Igual que la Data Table actual de n8n:
- Se ordenan las notas por rango de tipo y luego por título (`Collator('es_MX')` si `intl` está disponible; si no, `strcmp` sobre el título en minúsculas sin acentos): `estilo=1, regla=2, empresa=3, situacion=4, ejemplo=5`, otros=9.
- `orden = rango * 10 + índice_global` (índice 0-based en esa lista ordenada).
- `Inicio.md` (`tipo: indice`) y `Plantillas/` no entran.
- Se recalcula al final de cada importación de `clientes`.

### 4.5 Comando
`php artisan boveda:importar {boveda : clientes|tecnica} {ruta : carpeta raíz de la bóveda} {--dry-run} {--limit=} {--forzar} {--forzar-archivado} {--sin-archivar}`. Imprime una tabla de contadores y los primeros 20 errores, y sale con código 1 si hubo errores.

### 4.6 Config `config/boveda.php`
`excluir_carpetas`, `patrones_sensibles` (regex), `rutas_sensibles` (lista exacta), `api.limite_busqueda` (default 8, máx. 25) y `api.longitud_fragmento` (default 600 caracteres).

## 5. API para n8n

Grupo en `routes/api.php`:
```php
Route::middleware(['throttle:boveda-api', 'boveda.json', 'boveda.token'])
    ->prefix('boveda')->name('boveda.api.')->group(...)
```
- `boveda.json` (`ForzarJsonBoveda`): pone `Accept: application/json`. Como `throttle` y `SubstituteBindings` corren antes, además `app/Exceptions/Handler.php` sobrescribe `shouldReturnJson()` con `$request->is('api/boveda/*') || parent::shouldReturnJson(...)` (Laravel 10 no tiene `shouldRenderJsonWhen()`), para que 429/404/422/500 de `/api/boveda/*` siempre salgan en JSON. Las rutas con parámetros llevan `whereNumber()`.
- `boveda.token` (`BovedaApiTokenMiddleware`): `Authorization: Bearer {key_id}.{secret}`. El parámetro opcional `:propuestas` exige ese scope. Error `401 {"status":"error","message":"Token inválido o revocado."}`; scope insuficiente → `403 {"status":"error","message":"El token no tiene permiso para esta acción."}`. Guarda el token en `$request->attributes->set('boveda_token', $token)`.
- Limitador `boveda-api`: 300/min por IP (`by('boveda-api:'.$request->ip())`), en `RouteServiceProvider::boot()`. No puede ser por token porque el throttle corre antes que `boveda.token`.
- Controlador: `App\Http\Controllers\Api\BovedaApiController` (la carpeta `Api` ya existe).

| Método y ruta | Scope | Respuesta |
|---|---|---|
| `GET /api/boveda/clientes/notas` `?tipo=&aplica=` | lectura | **Arreglo plano** ordenado por `orden`: `[{"nota","tipo","aplica","pasar_a_humano","orden","contenido"}]`. `aplica` = string `"a, b"` (vacío si no hay); `pasar_a_humano` = `"true"`/`"false"` (string, como la Data Table); `orden` = int; `contenido` = cuerpo con los wikilinks convertidos a texto (`[[X]]`→`X`, `[[X\|Y]]`→`Y`). Solo notas activas, sin `tipo=indice` ni `plantilla`. `aplica=cotizacion` filtra **en PHP** (token exacto) las que la contienen **o** no tienen `aplica`. Igual que la Data Table: `> [!tipo] X` → `> TIPO: X`, y se quitan las líneas `~~~~`. Si no hay notas devuelve `[]` (en n8n activar "Always Output Data"). |
| `GET /api/boveda/tecnica/buscar` `?q=&marca=&modelo=&tipo=&limite=` | lectura | `{"status":"success","data":[{"nota_id","titulo","ruta","tipo","marca","modelo","codigo","estado_comercial","reemplazo","pagina","fragmento","coincidencia"}]}`. Orden: (1) modelo exacto con `modelos_norm LIKE '%,x,%'` (`coincidencia: "modelo"`), (2) título que contiene el término (`"titulo"`), (3) texto (`"texto"`): FULLTEXT en modo BOOLEAN en MySQL (se quitan los operadores `+-<>()~*"@`; si algún término mide menos de 3 caracteres se usa `LIKE` sobre título y modelos), `LIKE … ESCAPE '!'` en otros motores, sobre `boveda_paginas.texto` y `boveda_notas.contenido`. Solo `activa` + `indexar = true`. Requiere `q` o `modelo` (si no, 422). `fragmento` = hasta `longitud_fragmento` caracteres alrededor de la coincidencia. |
| `GET /api/boveda/catalogo/buscar` `?q=&limite=` | lectura | Catálogo del sitio (¿manejamos este producto?). `{"status":"success","data":[{"id","nombre","sku","modelo","marca","categoria","subcategoria","descripcion_corta","url","url_pdf"}],"total","marcas":[{"id","nombre"}]}`. **Sin precios ni existencias.** Ver §12. |
| `GET /api/boveda/notas/{id}` | lectura | `{"status":"success","data":{"id","boveda","ruta","titulo","tipo","frontmatter","contenido","version","enlaces_salientes":[{"destino_id","titulo","alias","tipo"}],"enlaces_entrantes":[{"origen_id","titulo"}]}}`. Las páginas no se incluyen (ver siguiente). 404 si no existe, está archivada o tiene `indexar = false`. Los enlaces a notas no indexables o archivadas se omiten. |
| `GET /api/boveda/notas/{id}/paginas/{numero}` | lectura | `{"status":"success","data":{"nota_id","numero","texto"}}`. 404 si la nota no es activa e indexable. |
| `POST /api/boveda/propuestas` | **propuestas** | Body: `boveda` (req, clientes\|tecnica), `titulo` (req, máx. 255), `contenido` (req, máx. 200,000 caracteres), `nota_id` (opc; debe ser activa, indexable y de la misma `boveda`, si no 422 con el mismo mensaje que si no existiera), `ruta_sugerida`, `frontmatter` (obj), `motivo` (máx. 5,000), `contexto` (obj, máx. 20,000 caracteres serializado). Responde `201 {"status":"success","data":{"id","estado":"pendiente"}}`. Guarda `version_base` y `token_id`. |

La API **nunca** devuelve notas con `indexar = false` ni `estado = archivada`.

### 5.1 Tokens sin panel (Fase 1)
`php artisan boveda:token {nombre?} {--scope=lectura} {--expira=} {--revocar=}` crea el token y muestra `bv_xxx.secreto` **una sola vez**. `php artisan boveda:token --revocar={key_id}` lo desactiva. La pantalla del panel llega en la Fase 2.

### 5.2 Notas de implementación (Fase 1)
- `POST /propuestas` usa `->withoutMiddleware('boveda.token')->middleware('boveda.token:propuestas')` para no validar el token dos veces (dos bcrypt).
- FULLTEXT (MySQL): los términos de 3 caracteres o más van como `+palabra` en modo BOOLEAN; con términos más cortos se suma un `LIKE` sobre título y modelos. **Este camino no tiene pruebas automáticas (SQLite usa LIKE): hay que probarlo en staging con MySQL.** Riesgo: un stopword de InnoDB dentro de `+…` puede dejar la búsqueda vacía.
- Errores: 422 → `{"status":"error","message":<primer error>,"errors":{…}}`; 404 → `{"status":"error","message":"Nota no encontrada."}`. Un `limite` mayor al máximo se recorta a 25 en lugar de dar 422.
- `ContenidoParaAgente` produce exactamente el mismo `contenido` que la Data Table actual en las 23 notas de la bóveda de Clientes.
- `GET notas/{id}` devuelve el `contenido` crudo (markdown de Obsidian), no la versión para el agente.

## 6. Pruebas (PHPUnit, SQLite en memoria, sin RefreshDatabase)

- Helper `tests/Support/CreatesBovedaTables.php`: corre solo las migraciones `boveda_*` y crea una tabla mínima `users` si no existe (`Schema::hasTable`).
- `tests/Unit/Boveda/FrontmatterParserTest.php` y `NotaParserTest.php`: casos de las dos bóvedas reales (frontmatter con listas, `reemplazo: "[[…]]"`, `## Pág. N · [[…|abrir aquí]]`, `## Pág. N · [abrir aquí](file:///…)`, `## Otro encabezado` que no es página, fences `~~~~text` y ``` ``` ```, `%% %%`, `![[x]]`, `[[#x]]`, CRLF, BOM, archivo vacío).
- Prueba de patrones sensibles con los nombres reales: `ENRAF - Price list V13`, `Pricebook`, `Price Book`, `XYR 3000 Hoja de Precios`, `Mobile_Station_Pricing_eop`, las 2 rutas exactas, y que `Herramientas de Cotizacion` **no** se marque.
- `tests/Feature/Boveda/ImportadorObsidianTest.php`: mini bóveda de ejemplo en `tests/fixtures/boveda/{clientes,tecnica}/` (nuevas, sin cambios al reimportar, cambio → versión 2, archivado de faltantes y salvaguarda del 20%, enlaces resueltos y rotos, sensible → `indexar=false`, `orden`).
- `tests/Feature/Boveda/BovedaApiTest.php`: 401 sin token, token revocado o vencido, 403 lectura → POST, formato exacto de `clientes/notas` (claves y tipos), filtros, búsqueda por modelo y por texto (camino LIKE), exclusión de sensibles y archivadas, 404, propuesta 201 y validación 422 en JSON aunque no se mande `Accept`.
- Se compara contra la línea base: hoy fallan **25 pruebas de Breeze** (Auth, Profile, Example); no debe aparecer ninguna falla nueva.
- Comando para correrlas en local (el PHP de Laragon no trae SQLite activado):
  `php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit`

## 7. Fuera de alcance de la Fase 1

Panel, grafo, exportador `.md`, enlace automático a `products`, búsqueda semántica (Qdrant), ejecución en producción. **No se corre ninguna migración ni importación contra producción.**

## 8. Resultado de la Fase 1 (2026-12-21)

- **Cambio en el importador:** los pasos 5 y 6 de §4.3 van al revés. Primero se archivan los faltantes y luego se resuelven los enlaces, para que los enlaces a una nota recién archivada se recalculen en la misma corrida.
- **Dry-run, bóveda técnica (copia local, parte 1 de la descarga):**
  - 1,016 notas, 30,463 páginas y 6,976 enlaces.
  - 20 sensibles y 7 vacías, que se importan con `indexar = false`.
  - 662 enlaces rotos, en su mayoría manuales que faltan en esta copia.
  - 0 errores.
- **Dry-run, bóveda de clientes:** 24 notas, 38 enlaces, 0 rotos y 0 errores.
- **Importación completa en una SQLite temporal (técnica):** 11 s y 94 MB la primera vez (≈90 MB de texto). Al reimportar, 1.2 s, con todo `sin_cambios`.
- **Suite completa:** 653 pruebas. Las únicas fallas son las 24 de Breeze que ya existían; no hay fallas nuevas.
- **Pendiente para staging con MySQL:**
  - Correr las migraciones (FULLTEXT y FK a `users`).
  - Importar las dos bóvedas.
  - Probar la búsqueda FULLTEXT.
  - Crear el token de n8n con `php artisan boveda:token "n8n" --scope=propuestas`.

## 9. Fase 2 · Panel, grafo y exportador (contrato)

> El Prompt 2 llegó cortado después de la sección 2. Esta fase se diseñó con lo que sí estaba (panel de notas, versiones y propuestas; grafo; borradores de IA; exportador `.md`) y con la receta del diagnóstico §3.3 y §5.

### 9.1 Permisos
- Módulo `boveda` en `config/admin-modules.php`, con permisos granulares (`RoleModulePermission::GRANULAR_MODULE_KEYS`).
- `view`: listar, ver notas y grafo. `create`: crear notas y tokens. `edit`: editar, archivar, restaurar, aprobar o rechazar propuestas e importar. `delete`: borrar tokens. `export`: exportar a Obsidian.
- Cada controlador declara sus permisos en `__construct()` con `can-access-module:boveda,{acción}` (igual que `MarketingApiTokenController`).

### 9.2 Rutas (`routes/admin.php`, prefijo `/admin/boveda`, nombres `admin.boveda.*`)
Ya están declaradas en `routes/admin.php` (bloque "Bóveda"). Controladores en `app/Http/Controllers/Backend/`:
- `BovedaNotaController`: `index` (tabla), `tableData`, `buscar` (autocompletar `[[…]]`), `vistaPrevia` (POST markdown → HTML seguro), `create`, `store`, `show` (editor), `update`, `archivar`, `restaurar`, `paginas`, `versiones`, `versionMostrar`, `versionRestaurar`.
- `BovedaPropuestaController`: `index`, `tableData`, `show` (diff), `aprobar`, `rechazar`.
- `BovedaGrafoController`: `index`, `datos`.
- `BovedaTokenController`: `index`, `tableData`, `store` (devuelve el secreto **una vez**), `revocar`, `destroy`.
- `BovedaSincronizacionController`: `index`, `importar` (desde `config('boveda.rutas.*')`, con opción de dry-run), `exportar` (descarga `.zip`).

### 9.3 Servicios
- `RenderizadorNota` + `FrontmatterWriter` (ya hechos): arman el `.md` completo. Ida y vuelta verificada con las 1,040 notas reales: parsear → renderizar → parsear da lo mismo.
- `EditorNotas` (nuevo): `guardar(BovedaNota $nota, array $datos, User $user, string $origen)` y `crear(...)`.
  - En una transacción: actualiza los campos, recalcula los derivados con `NotaParser::parse(ruta, md)` (tipo, aplica, modelos, enlaces), `version + 1`, guarda `BovedaVersion` (origen `panel` o `propuesta`, con `user_id`) y pone `hash_contenido = RenderizadorNota::hash(md)`.
  - Reemplaza los enlaces y los resuelve.
  - En clientes, recalcula `orden`.
  - Si el `version_base` que manda el editor no coincide con la versión actual → 409 ("alguien más la cambió").
  - Las notas `texto-manual` no se editan desde el panel: solo se leen.
- `AprobadorPropuestas`: `aprobar(propuesta, user, ?contenidoEditado)` aplica la propuesta con `EditorNotas` (crea la nota si `nota_id` es null, en `ruta_sugerida` o `"00 Entrada/{titulo}"`) y marca `aprobada`, `revisado_por` y `revisado_at`. `rechazar(propuesta, user, comentario)`. Si la nota cambió desde `version_base`, se avisa en la pantalla, pero se puede aprobar.
- `GrafoBoveda`: `datos(array $filtros)` → `{nodos:[{id,titulo,tipo,carpeta,boveda,grado,sensible}], aristas:[{origen,destino,tipo}]}`. Filtros: `boveda`, `carpeta`, `tipo`, `centro` (nota_id) + `profundidad` (1–2), `incluir_manuales` (default false) y `max_nodos` (default 400). Solo notas activas y enlaces resueltos.
- `ExportadorObsidian`: `exportar(string $boveda, string $destino)` escribe `{ruta}.md` por cada nota activa (incluidas las sensibles, que son internas) y devuelve contadores.
  - `zip(string $boveda)` arma un `.zip` con `ZipArchive` si existe; si no, con un escritor propio (deflate con `gzdeflate`), porque el PHP local no trae la extensión zip.
  - Comando `boveda:exportar {boveda} {destino}`.
- **Conflicto al reimportar:** si una nota tiene el hash distinto y su última versión vino del panel o de una propuesta, el importador **no la sobrescribe**. La cuenta como `conflictos` (contador nuevo), salvo con `--sobrescribir-panel`. Así la web queda como fuente principal.

### 9.4 Vistas y JS (sin build, sin jQuery)
- Vistas en `resources/views/admin-ui/boveda/`: `notas/index`, `notas/editor`, `propuestas/index`, `propuestas/show`, `grafo/index`, `tokens/index`, `sincronizar/index`. Todas `@extends('admin-ui.layouts.master')`.
- JS en `public/admin-ui/js/boveda/`: `notas.js`, `editor.js`, `propuestas.js`, `grafo.js`, `tokens.js` y `sincronizar.js`. CSS en `public/admin-ui/css/components/boveda.css`. Todo cargado con `?v={{ filemtime(...) }}`.
- Librerías por CDN con versión fija (precedente Quill):
  - `cytoscape@3.30.2` (grafo);
  - `marked@12.0.2` + `dompurify@3.1.6` (vista previa en el navegador; la vista previa del servidor usa `Str::markdown` con `html_input=escape`);
  - `diff@5.2.0` (jsdiff, diferencias por línea).
- Editor: `<textarea>` monoespaciado con vista previa lado a lado, autocompletado de `[[` contra `notas.buscar` y campos del frontmatter como formulario (tipo, aplica, pasar_a_humano) más el YAML completo editable.

## 10. Resultado de la Fase 2 (2026-12-21)

- **Panel `/admin/boveda`:** notas (tabla con filtros), editor con vista previa, autocompletado de `[[…]]`, historial de versiones con diferencias y restaurar, enlaces entrantes y salientes, archivar y restaurar. También están las propuestas de la IA (diferencias, editar antes de aprobar, aprobar o rechazar), el grafo (Cytoscape), los tokens de la API y la pantalla de importar y exportar.
- **Ajustes al contrato:**
  - `EditorNotas` decide si hubo un cambio comparando el contenido ya leído, no el hash.
  - El importador trata como `equivalente` un archivo con hash distinto pero el mismo contenido.
  - **Archivar** desde el panel crea una versión de origen `panel`, así el reimport no reactiva la nota.
  - Las notas editadas en la web no se archivan al reimportar.
  - La lógica de enlaces y de orden se movió a `ResolvedorEnlaces` y `OrdenClientes`.
- **Pruebas:** 754 de PHP, en las que solo fallan las 24 de Breeze que ya fallaban, y 273 de JS. Probado a mano en Chrome con la base local: editar, guardar la versión 2, restaurar, grafo, rechazar una propuesta y las pantallas de tokens y de importar y exportar.
- **Exportación:** con los datos reales, exportar y volver a importar da los mismos números, sin errores ni conflictos.

## 11. Tokens de n8n unificados (Integraciones → n8n)

Pedido del usuario: unificar los módulos de n8n en **una tabla y una pantalla**, en un grupo propio del menú.

- **Una sola tabla:** `marketing_api_tokens` (no se renombra para no tocar Marketing/Atribución). Usos (`scope`): `marketing`, `attribution`, `boveda_lectura`, `boveda_propuestas`. Un token de un uso nunca abre las rutas de otro. Columna nueva `expires_at` (nullable) para todos.
- **Migración `2026_12_21_100007_unificar_tokens_n8n`:** agrega `expires_at`, copia los tokens de `boveda_api_tokens` (mismo `key_id` y `secret_hash`, así que un token ya pegado en n8n sigue sirviendo), reapunta `boveda_propuestas.token_id` (y su FK en MySQL) y borra `boveda_api_tokens`. Funciona en base nueva y en una staging que ya había corrido 100005/100006. `100006` ahora apunta su FK directo a `marketing_api_tokens`.
- **Modelo:** `MarketingApiToken` (se borró `BovedaApiToken`): `generar()`, `findActiveByBearer($bearer, string|array $usos)` (ahora también rechaza vencidos), `isExpired()`, `isBoveda()`, `SCOPES_BOVEDA`. Prefijo `bv_` (minúsculas) para la Bóveda, `mk_` para lo demás.
- **Middleware `boveda.token`:** acepta `boveda_lectura` o `boveda_propuestas`; `:propuestas` exige `boveda_propuestas` (403 si no). Otro uso, vencido o revocado → 401.
- **Panel:** grupo nuevo **Integraciones → n8n** (ruta `admin.marketing-tokens.*`, permiso `marketing-integracion`, etiqueta "Marketing e Integraciones (Tokens API n8n)"). Tabla con filtro Bóveda y columna Vence; tarjetas de ayuda de Atribución y de la API de la Bóveda. Se quitaron "Integración (n8n)" de Marketing y "Tokens API (n8n)" de Bóveda; `/admin/boveda/tokens` redirige a `/admin/marketing-tokens?filter=boveda`.
- **Comando `boveda:token`:** igual que antes (`--scope=lectura|propuestas`), crea en la tabla común.
- **Aspel** sigue aparte (no es n8n).

## 12. Catálogo del sitio para el agente de WhatsApp (`GET /api/boveda/catalogo/buscar`)

Para que el agente de n8n responda "¿manejan X?" con los productos dados de alta en la tienda. Va en el mismo grupo de la API (mismo throttle, JSON forzado y token `boveda_lectura`/`boveda_propuestas`; sin token → 401). Ruta `boveda.api.catalogo.buscar`, `BovedaApiController::catalogoBuscar()`. Solo lectura.

- **Parámetros:** `q` (requerido, texto de 2 a 120 caracteres), `limite` (opcional, entero 1–25, por omisión 10). Fuera de rango → `422 {"status":"error","message",…,"errors"}` (aquí `limite` > 25 **sí** da 422, no se recorta).
- **Qué productos:** solo `products.status = 1` e `is_approved = 1` (el mismo filtro de `FrontendProductController`).
- **Coincidencia:** `q` se parte en palabras (máx. 8); **cada** palabra debe aparecer en el nombre, SKU, modelo (`productModel`) o nombre de la marca. Se ignoran mayúsculas, espacios, guiones, guiones bajos, puntos y diagonales, así que `CSR-25AA`, `csr25aa` y `CSR 25AA` dan lo mismo.
- **Orden:** SKU/modelo igual a `q` normalizado → SKU/modelo que lo contiene → nombre que lo contiene → resto; luego por nombre.
- **Respuesta:** `data` trae hasta `limite` productos; `total` = cuántos coinciden en total. `descripcion_corta` = `short_description` sin HTML, máx. 300 caracteres. `url` = `route('product-detail', slug)` → `{APP_URL}/product-detail/{slug}` (la ficha pública de la tienda). `url_pdf` = `url_PDF` tal cual (o `null`).
- **`marcas`:** siempre presente. Solo se llena cuando **no** hubo productos: marcas con `status = 1` cuyo nombre contiene alguna palabra de `q` (máx. 10), para que el agente sepa que se maneja la marca aunque ese modelo no esté publicado.
- **Nunca** salen precios (`price`, `offert_price`, `aspel_*`, `price_personalizated`…) ni existencias (`qty*`): la consulta usa una lista cerrada de columnas.

Ejemplo (`GET /api/boveda/catalogo/buscar?q=csr 25aa&limite=5`):
```json
{"status":"success","data":[{"id":812,"nombre":"Minisplit Inverter 2 TR","sku":"CAR-1","modelo":"CSR-25AA","marca":"Carrier","categoria":"Aire acondicionado","subcategoria":"Minisplit","descripcion_corta":"Equipo eficiente de alta…","url":"{APP_URL}/product-detail/minisplit-inverter-2-tr","url_pdf":"https://…/ficha.pdf"}],"total":1,"marcas":[]}
```
Sin productos pero con marca: `{"status":"success","data":[],"total":0,"marcas":[{"id":4,"nombre":"Hitachi"}]}`.

Pruebas: `tests/Feature/Boveda/BovedaCatalogoApiTest.php` (SQLite; crea `products`, `brands`, `categories` y `subcategories` mínimas). El camino MySQL usa las mismas expresiones (`LOWER`/`REPLACE`/`LIKE … ESCAPE '!'`), pero conviene probarlo en staging con datos reales.
