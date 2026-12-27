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
| Configuración | `config/content_ingestion.php` | Locales (`es`, `en`), política de categorías (`create` \| `ignore`), rate limits, límites WebP y slugs reservados |
| Rutas API | `routes/api.php` | Grupo `/api/v1/content/*` protegido con `auth:sanctum`, `ability:content:write`, `admin.active` y throttles |
| Controlador base | `app/Http/Controllers/Api/V1/BaseIngestionApiController.php` | Sobre JSON uniforme (`success`, `message`, `data`, `meta`, `Location`, `204`, `409`) |
| Controlador de entradas | `app/Http/Controllers/Api/V1/ContentIngestionApiController.php` | Descubrimiento (`collections`), listado paginado, detalle, creación, actualización y borrado |
| Controlador multimedia | `app/Http/Controllers/Api/V1/ContentMediaApiController.php` | Subida con conversión automática a `.webp` sin EXIF y eliminación controlada |
| FormRequests | `app/Http/Requests/Api/V1/Content/{Base,Store,Update}ContentEntryRequest.php` y `{Upload,Delete}ContentMediaRequest.php` | Validación estricta en español y metadatos Scribe |
| Contrato y Registro | `app/Contracts/ContentCollectionHandler.php`, `app/Services/ContentIngestion/ContentIngestionRegistry.php` | Despacho dinámico por colección y alias |
| Handlers por colección | `app/Services/ContentIngestion/Handlers/{AbstractTranslatable,PageIngestion,NewsIngestion,PostIngestion,ProverbIngestion}Handler.php` | Adaptación de `Page`, `News`, `Post` y `Proverb` sin migraciones |
| Servicios auxiliares | `app/Services/ContentIngestion/{ContentMediaService,ContentSanitizer,CategoryResolver}.php`, `app/Support/YouTubeUrl.php` | Conversión WebP con Imagick, saneamiento XSS/editorial, resolución de categorías y YouTube |
| Reglas de validación | `app/Rules/{ValidPublicWebpPath,TranslatableString}.php` | Bloqueo de path traversal / no-WebP y soporte bilingüe cadena u objeto `{es, en}` |
| Seguridad y tokens | `app/Support/Auth/TokenAbilities.php`, `app/Http/Middleware/EnsureUserIsActiveAdmin.php`, `app/Models/ApiToken.php`, `app/Policies/ApiTokenPolicy.php` | Aislamiento de `content:write` frente a `session` y `*`, verificación de cuenta admin activa |
| Emisión de tokens | `app/Console/Commands/CreateApiTokenCommand.php`, `app/Filament/Admin/Resources/ApiTokenResource.php` | Comando `php artisan api:token:create` y gestión completa en `/admin/api-tokens` |

---

## 3. Seguridad, tokens y políticas

### Aislamiento de `content:write`
- `TokenAbilities::CONTENT_WRITE = 'content:write'` es exclusiva para ingesta administrativa.
- Los tokens de sesión estándar emitidos en `/api/v1/auth/login`, `/api/v1/auth/register` y `/api/v1/user/tokens` llevan únicamente `['session']` y reciben `403` en `/api/v1/content/*`.
- `EnsureUserIsActiveAdmin` (`admin.active`) exige usuario activo, no borrado lógicamente, rol `admin` o `superadmin` y ability explícita `content:write` (rechazando tokens legados con comodín `*`).
- Se aplican las Policies de cada modelo (`PagePolicy`, `NewsPolicy`, `PostPolicy`, `ProverbPolicy`): tanto `admin` como `superadmin` pueden consultar, crear y editar, mientras que **`DELETE` está reservado a `superadmin`** (`403` para `admin`).

### Emisión y revocación de tokens
1. **Consola Artisan:**
   ```bash
   php artisan api:token:create admin@desdechipiona.es "agente-editorial" --abilities=content:write --expires-days=90
   ```
2. **Panel Filament Admin (`/admin/api-tokens`):**
   - Permite listar, filtrar (usuario, expirados, sin usar), emitir tokens `content:write` (mostrando el texto plano una sola vez en notificación persistente) y revocar tokens individuales o todos los de un usuario.
   - Mantiene la frontera `Admin` vs `SuperAdmin`: un `Admin` no puede ver, emitir ni revocar tokens de un `SuperAdmin`.

### Rate limiting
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

---

## 5. Saneamiento editorial y multimedia WebP

- **Medios (`/api/v1/content/media`)**: acepta JPEG, PNG y WebP (máx. 10 MB y 25 MP, bloquea SVG), elimina metadatos EXIF y convierte siempre a `.webp` en `Storage::disk('public')` bajo `pages/`, `news/`, `posts/` o `content/inline/`.
- **Validación de rutas**: los campos `image` (alias `cover_path`) y `social_image` exigen una ruta `.webp` real dentro de los directorios permitidos (`ValidPublicWebpPath`).
- **Saneamiento editorial y XSS (`ContentSanitizer`)**: limpia etiquetas ejecutables (`<script>`, `<iframe>`, `on*`), neutraliza `javascript:`/`vbscript:`/`data:` en Markdown y aplica `Page::sanitizeContentBody()` para eliminar códigos internos `[F-XXXX]`, secciones `## Cuestiones abiertas` y checklists `- [ ]`.

---

## 6. Tests automatizados

- `tests/Feature/Api/ContentIngestionApiTest.php`
- `tests/Feature/Api/ContentMediaApiTest.php`
- `tests/Feature/Console/CreateApiTokenAndFilamentResourceTest.php`
