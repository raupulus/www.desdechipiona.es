# Módulo: Ingesta Administrativa de Contenidos (API v1)

*Última actualización: 2026-12-27*

> Sistema administrativo de ingesta y sincronización bidireccional de contenidos y medios WebP bajo `/api/v1/content/*`, inspirado en la arquitectura de Api Raupulus y adaptado a Desde Chipiona (**cero migraciones**).

---

## 1. Objetivo y funcionalidad

Permite que scripts editoriales, clientes externos o agentes de IA puedan descubrir colecciones, subir imágenes optimizadas automáticamente a WebP sin EXIF y crear, consultar (incluidos borradores), actualizar (`PUT`/`PATCH`) y eliminar entradas en todas las colecciones editoriales de Desde Chipiona (`pages`, `news`, `posts` y `proverbs`).

Para integrar un cliente o agente de IA directamente, consulta el contrato copy-paste en [content-ingestion-agent-contract.md](content-ingestion-agent-contract.md).

---

## 2. Arquitectura y archivos principales

| Pieza | Archivo | Responsabilidad |
|---|---|---|
| Configuración | `config/content_ingestion.php` | Locales (`es`, `en`), política de categorías (`create` \| `ignore`), rate limits (IP y token), límites WebP y slugs reservados |
| Rutas API | `routes/api.php` | Grupo `/api/v1/content/*` protegido con `throttle.content.ip` (prioridad pre-`auth:sanctum`), `auth:sanctum`, `ability:content:write`, `admin.active` y `throttle:content-ingestion` |
| Controlador base | `app/Http/Controllers/Api/V1/BaseIngestionApiController.php` | Sobre JSON uniforme (`success`, `message`, `data`, `meta`, `Location`, `204`, `409`) |
| Controlador de entradas | `app/Http/Controllers/Api/V1/ContentIngestionApiController.php` | Descubrimiento (`collections`), listado paginado, detalle, creación, actualización (`404`/`403` antes de `422`) y borrado |
| Controlador multimedia | `app/Http/Controllers/Api/V1/ContentMediaApiController.php` | Subida con re-codificación obligatoria a `.webp` sin EXIF y eliminación reservada a `superadmin` con control referencial (`409`) |
| FormRequests | `app/Http/Requests/Api/V1/Content/{Base,Store,Update}ContentEntryRequest.php` y `{Upload,Delete}ContentMediaRequest.php` | Validación estricta en español, autorización de borrado y metadatos Scribe |
| Contrato y Registro | `app/Contracts/ContentCollectionHandler.php`, `app/Services/ContentIngestion/ContentIngestionRegistry.php` | Despacho dinámico por colección y alias |
| Handlers por colección | `app/Services/ContentIngestion/Handlers/{AbstractTranslatable,PageIngestion,NewsIngestion,PostIngestion,ProverbIngestion}Handler.php` | Adaptación de `Page`, `News`, `Post` y `Proverb` sin migraciones, semántica `PUT`/`PATCH` estricta y fechas en `APP_TIMEZONE` |
| Servicios auxiliares | `app/Services/ContentIngestion/{ContentMediaService,ContentSanitizer,CategoryResolver}.php`, `app/Support/YouTubeUrl.php`, `app/Support/Storage/MediaReferenceChecker.php` | Conversión WebP con Imagick/GD endurecido, saneamiento HTML5 DOM + Markdown, resolución segura de categorías con savepoint, YouTube e integridad referencial |
| Reglas de validación | `app/Rules/{ValidPublicWebpPath,TranslatableString}.php` | Bloqueo de path traversal, symlinks, directorios falsos y no-WebP; soporte bilingüe cadena u objeto `{es, en}` |
| Seguridad y tokens | `app/Support/Auth/TokenAbilities.php`, `app/Http/Middleware/EnsureUserIsActiveAdmin.php`, `app/Models/ApiToken.php`, `app/Policies/ApiTokenPolicy.php` | Aislamiento fail-closed de `content:write` frente a `session`, `*` y `TransientToken`; verificación de cuenta admin activa |
| Emisión de tokens | `app/Console/Commands/CreateApiTokenCommand.php`, `app/Filament/Admin/Resources/ApiTokenResource.php` | Comando `php artisan api:token:create` (expiración 1–3650 días) y gestión en `/admin/api-tokens` |

---

## 3. Seguridad, tokens y políticas

### Aislamiento de `content:write`
- `TokenAbilities::CONTENT_WRITE = 'content:write'` es exclusiva para ingesta administrativa.
- Los tokens de sesión estándar emitidos en `/api/v1/auth/login`, `/api/v1/auth/register`, `/api/v1/user/tokens` y el panel de usuario (`/panel`) llevan únicamente `['session']` y reciben `403` en `/api/v1/content/*`.
- `EnsureUserIsActiveAdmin` (`admin.active`) exige usuario activo, no borrado lógicamente, rol `admin` o `superadmin` y un token Sanctum persistido con ability explícita `content:write` (fail-closed: rechaza tokens legados con comodín `*` y `TransientToken` de sesión web).
- Se aplican las Policies de cada modelo (`PagePolicy`, `NewsPolicy`, `PostPolicy`, `ProverbPolicy`): tanto `admin` como `superadmin` pueden consultar, crear y editar, mientras que **`DELETE` (tanto de contenidos como de `/api/v1/content/media`) está reservado exclusivamente a `superadmin`** (`403` para `admin`).
- **Sobre JSON uniforme de errores**: en `/api/v1/content/*`, los errores `401`, `403`, `404`, `405`, `409` y `429` responden siempre `{ "success": false, "message": "..." }` (conservando `Allow` en `405` y `Retry-After` en `429`).

### Emisión y revocación de tokens
1. **Consola Artisan:**
   ```bash
   php artisan api:token:create admin@desdechipiona.es "agente-editorial" --abilities=content:write --expires-days=90
   ```
   (`--expires-days` admite valores enteros entre `1` y `3650`).
2. **Panel Filament Admin (`/admin/api-tokens`):**
   - Permite listar, filtrar (expirados, sin usar y, para `SuperAdmin`, por usuario), emitir tokens `content:write` con fecha de expiración futura opcional (mostrando el texto plano una sola vez en notificación persistente) y revocar tokens (los tokens son inmutables y nunca se editan).
   - **Frontera estricta `Admin` vs `SuperAdmin`**: un `Admin` únicamente puede ver, emitir y revocar **sus propios tokens**; solo un `SuperAdmin` puede consultar, emitir o revocar tokens de terceros (incluyendo cuentas en papelera).

### Rate limiting
- `content-ingestion-ip` (pre-autenticación, antes de `auth:sanctum`): `120 req/min` por IP (`RATE_LIMIT_CONTENT_INGESTION_IP`).
- `content-ingestion`: `60 req/min` por token (`RATE_LIMIT_CONTENT_INGESTION`).
- `content-ingestion-media`: `30 req/min` por token (`RATE_LIMIT_CONTENT_INGESTION_MEDIA`).
- En entorno `testing` los limitadores quedan desactivados (`Limit::none()`).

---

## 4. Colecciones soportadas

| Colección | Alias | Modelo | Identificador | Traducciones |
|---|---|---|---|---|
| `pages` | `page` | `App\Models\Page` | `slug` | `es`, `en` |
| `news` | `new` | `App\Models\News` | `slug` | `es`, `en` |
| `posts` | `blog`, `post` | `App\Models\Post` | `slug` | `es`, `en` |
| `proverbs` | `proverb`, `refranes` | `App\Models\Proverb` | `id` numérico | `es` |

### Semántica de fechas, traducciones y `PUT` vs `PATCH`
- **Fechas (`published_at`, `created_at`, `updated_at`, `?updated_since=`)**: las fechas ISO 8601 entrantes se convierten a `config('app.timezone')` (`Europe/Madrid`) para evitar desfases contra columnas PostgreSQL `TIMESTAMP WITHOUT TIME ZONE`, y se serializan en respuesta siempre en UTC (`...Z`) sin mutar el modelo.
- **Traducciones (`replaceTranslations`)**: en `PATCH`, enviar `null` en un idioma borra esa traducción sin afectar al resto; en `PUT`, se sustituye el mapa completo de traducciones. Si tras el saneamiento `title` o `content` quedan vacíos, la API responde `422`.
- **`PUT` completo vs `PATCH` parcial**: `PUT` resetea los campos anulables omitidos (incluyendo `excerpt`, `evidence_note`, `image`, `social_image`, `youtube_url`, `historical_era`, `period_label`, `year_start`, `year_end`, `source_references`, `latitude`, `longitude`, `location_name`, `published_at`, `seo` y en refranes `meaning`, `source_code`, `author_email`, `featured`, `related_page`) y aplica defaults seguros en columnas `NOT NULL` (`content_group = historia`, `evidence_level = consolidado` en páginas y `documentado` en noticias). `"seo": null` limpia los campos SEO del idioma activo (en `PATCH`) o de todos los idiomas (en `PUT`).

---

## 5. Saneamiento editorial y multimedia WebP

- **Medios (`/api/v1/content/media`)**:
  - **Subida (`POST`)**: acepta JPEG, PNG y WebP (máx. 10 MB y 25 MP, bloquea SVG y valida concordancia estricta `IMAGETYPE_*` vs MIME), aplica límites Imagick (`MEMORY`, `MAP`, `DISK`, `AREA`, `TIME`) con prefijo de decodificador explícito (`jpeg:`, `png:`, `webp:` + `[0]`), re-codifica obligatoriamente a `.webp` sin EXIF (sin passthrough de WebP crudo) en `Storage::disk('public')` bajo `pages/`, `news/`, `posts/` o `content/inline/`.
  - **Eliminación (`DELETE`)**: reservada exclusivamente a `superadmin` (`403` para `admin`). Antes de borrar verifica referencias activas o en papelera en `pages`, `news`, `posts`, `categories`, `slides`, `sections` y `users` (tanto en columnas de imagen como incrustadas en `content`); si la ruta está en uso responde `409 Conflict`.
- **Validación de rutas (`ValidPublicWebpPath`)**: exige un archivo regular `.webp` real (`fileExists`, `! is_link`, `is_file` y contención `realpath` dentro del disco) dentro de los directorios permitidos.
- **Limpieza automática (`CleansUpStorageFiles`)**: difiere el borrado físico mediante `DB::afterCommit()` y comprueba que la ruta no siga referenciada en otro atributo del mismo modelo ni en otros registros antes de eliminar.
- **Saneamiento editorial y XSS (`ContentSanitizer` + `SanitizesHtmlContent`)**:
  - Protege bloques cercados y spans de código Markdown para no corromper código técnico.
  - Neutraliza enlaces/imágenes Markdown peligrosos (incluyendo paréntesis anidados, `<javascript:...>`, tabs/espacios en esquemas y definiciones `[id]: javascript:...`).
  - Aplica `Page::sanitizeContentBody()` eliminando códigos internos `[F-XXXX]`, checkboxes `- [ ]` y secciones internas (`## Indicios pendientes`, `## Confirmación local`, `## Confirmación documental`, `## Para ampliar`, `## Notas de investigación`, `## Cuestiones abiertas`, `## Cómo citar esta ficha`, `## Fuentes`, `## Por documentar`, etc.).
  - Sanea cualquier HTML mediante el parser HTML5 nativo (`Dom\HTMLDocument`) con lista blanca estricta de etiquetas y atributos (sin `on*`, sin `style` y validando `href`/`src`/`cite` solo con `http://`, `https://`, `mailto:`, `/` y `#`, sin doble codificación de `&`).

---

## 6. Tests automatizados

- `tests/Feature/Api/ContentIngestionApiTest.php`
- `tests/Feature/Api/ContentMediaApiTest.php`
- `tests/Feature/Console/CreateApiTokenAndFilamentResourceTest.php`
- `tests/Unit/Traits/SanitizesHtmlContentTest.php`
