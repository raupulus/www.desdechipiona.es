# Contrato Copy-Paste para Agentes IA — API v1 de Ingesta de Contenidos (Desde Chipiona)

*Última actualización: 2026-12-27*

> Copia y pega el bloque completo en el contexto de cualquier agente de IA, script o CLI que vaya a subir o sincronizar contenidos en **Desde Chipiona** (`https://desdechipiona.es`).

````markdown
# CONTRATO DE INTEGRACIÓN — API V1 DE INGESTA DE CONTENIDOS (DESDE CHIPIONA)

Vas a interactuar con la **API v1 administrativa de ingesta de contenidos** de **Desde Chipiona**. Respeta estrictamente todas las reglas de este contrato.

## 1. Configuración base y autenticación
- **Base URL:** `https://desdechipiona.es/api/v1/content` (configurable por variable de entorno).
- **Autenticación:** Laravel Sanctum Bearer Token persistido con ability explícita `content:write`, emitido para una cuenta `admin` o `superadmin` activa (vía `/admin/api-tokens` o `php artisan api:token:create`). Los tokens de sesión (`session`), comodín (`*`) y cookies de sesión son rechazados con `403`.
- **Cabeceras obligatorias:**
  - `Authorization: Bearer <API_TOKEN>`
  - `Accept: application/json`
  - En JSON: `Content-Type: application/json`
  - En subida multimedia: `multipart/form-data` (NO fijar `Content-Type: application/json`)

## 2. Sobre JSON estándar
- Éxito (`200` / `201`): `{ "success": true, "message": "...", "data": { ... } }`
- Listado paginado (`200`): `{ "success": true, "message": "...", "data": [ ... ], "meta": { "total", "per_page", "current_page", "last_page", "from", "to" } }`
- Eliminado (`204`): cuerpo vacío.
- Error (`401`, `403`, `404`, `405`, `409`, `429`): `{ "success": false, "message": "..." }`
- Validación (`422`): `{ "message": "...", "errors": { "campo": ["..."] } }`

## 3. Invariantes obligatorias
1. **Sin parámetro `platform`**: portal único (`requires_platform: false`).
2. **Bilingüe `es` / `en` (fallback `es`)** en `pages`, `news` y `posts`:
   - Puedes enviar `"locale": "es"` (o `"en"`) y cadenas simples en `title`, `excerpt`, `content`, `evidence_note`, `seo.*`.
   - O puedes enviar objetos `{"es": "...", "en": "..."}` en una sola petición.
   - En `PATCH`, enviar `"locale": "en"` actualiza solo el inglés sin borrar el español; enviar `null` en un idioma (p. ej. `{"en": null}` o `"seo": null`) elimina solo ese idioma.
   - En `PUT`, se sustituyen las traducciones completas y se resetean los campos anulables omitidos (incluyendo `excerpt`, `image`, `social_image`, `youtube_url`, `seo`, coordenadas, etc.).
3. **Imágenes SIEMPRE WebP en 2 pasos**:
   - Paso 1: sube PNG/JPG/WebP a `POST /api/v1/content/media` (`file`, `directory`: `pages|news|posts|content/inline`, `name` opcional). El servidor valida formato binario + MIME, quita EXIF, re-codifica obligatoriamente a WebP y devuelve `data.path` (`.webp`) y `data.url`.
   - Paso 2: pasa `data.path` en `image` (o alias `cover_path`) y `social_image`, y usa `data.url` en imágenes Markdown `![alt](url)`.
   - `DELETE /api/v1/content/media` requiere rol `superadmin` (`403` para `admin`) y devuelve `409 Conflict` si el archivo sigue referenciado en cualquier contenido (`pages`, `news`, `posts`, `categories`, `slides`, `sections` o `users`).
4. **Saneamiento editorial y XSS**:
   - Prohibido incluir códigos internos `[F-XXXX]`, checkboxes `- [ ]` o secciones internas (`## Indicios pendientes`, `## Confirmación local`, `## Confirmación documental`, `## Para ampliar`, `## Notas de investigación`, `## Cuestiones abiertas`, `## Cómo citar esta ficha`, `## Fuentes`, `## Por documentar`) en el texto publicado; el servidor los limpia automáticamente junto con HTML peligroso (`<script>`, `on*`, `style`, esquemas `javascript:`/`vbscript:`/`data:`), preservando bloques/spans de código Markdown.
   - Si tras el saneamiento `title` o `content` quedan vacíos (o `text` de refrán con < 5 caracteres), el servidor responde `422`.
   - Las fuentes documentales se envían estructuradas en `source_references`: `[{"id": "F-0001", "title": "...", "author": "...", "year": 1867, "url": "https://..."}]` (`id` máx. 20, `title`/`author` máx. 500, `year` máx. 30, `url` máx. 2048).
   - En `pages`: `period_label` máx. 120 caracteres y `year_end >= year_start`.
5. **Colecciones e identificadores**:
   - `pages` (alias `page`) → identificador `slug` (kebab-case)
   - `news` (alias `new`) → identificador `slug`
   - `posts` (alias `blog`, `post`) → identificador `slug`
   - `proverbs` (alias `proverb`, `refranes`) → identificador `id` numérico
6. **Permisos de borrado**: `DELETE` (entradas y medios) requiere rol `superadmin` (`admin` recibe `403`).
7. **Rate limits**: `120 req/min` pre-autenticación por IP, `60 req/min` general por token y `30 req/min` en `/media` por token.

## 4. Endpoints

### Descubrimiento
```http
GET /api/v1/content/collections
```

### Multimedia WebP
```http
POST /api/v1/content/media       (multipart/form-data: file, directory, name?)
DELETE /api/v1/content/media     (JSON: { "path": "pages/archivo-xxxx.webp" } — solo superadmin, 409 si en uso)
```

### Entradas por colección
```http
GET    /api/v1/content/{collection}?status=draft&q=faro&updated_since=2026-12-01T00:00:00Z&per_page=25
POST   /api/v1/content/{collection}
GET    /api/v1/content/{collection}/{identifier}?locale=es
PUT    /api/v1/content/{collection}/{identifier}
PATCH  /api/v1/content/{collection}/{identifier}
DELETE /api/v1/content/{collection}/{identifier}
```

## 5. Ejemplo de creación de página (`POST /api/v1/content/pages`)
```json
{
  "locale": "es",
  "slug": "faro-de-chipiona-archivo",
  "title": "El Faro de Chipiona: historia y construcción",
  "excerpt": "Cómo Jaime Font proyectó la torre más alta de España frente a la piedra de Salmedina.",
  "content": "## 1. El pulso del lugar\n\nTexto divulgativo en Markdown limpio.",
  "status": "draft",
  "is_active": true,
  "featured": true,
  "image": "pages/faro-portada-a1b2c3d4e5.webp",
  "social_image": "pages/faro-og-a1b2c3d4e5.webp",
  "categories": ["Patrimonio Marítimo", "Historia"],
  "content_group": "monumentos",
  "historical_era": "contemporanea",
  "period_label": "1863 – 1867",
  "year_start": 1863,
  "year_end": 1867,
  "evidence_level": "consolidado",
  "evidence_note": "Datos verificados en el archivo de la Autoridad Portuaria de Sevilla y proyectos de Obras Públicas.",
  "source_references": [
    {
      "id": "F-0001",
      "title": "Proyecto del Faro de Chipiona",
      "author": "Jaime Font y Escolá",
      "year": 1863,
      "url": "https://www.puertodesevilla.com"
    }
  ],
  "latitude": 36.7366,
  "longitude": -6.4416,
  "location_name": "Punta del Perro, Chipiona",
  "youtube_url": "https://www.youtube.com/watch?v=dQw4w9WgXcQ",
  "related_pages": ["corrales-de-pesca"],
  "seo": {
    "title": "El Faro de Chipiona — Desde Chipiona",
    "description": "Historia documentada del Faro de Chipiona y su construcción en el siglo XIX.",
    "keywords": "faro de chipiona, jaime font, salmedina"
  }
}
```

## 6. Ejemplo de creación de refrán (`POST /api/v1/content/proverbs`)
```json
{
  "text": "Con marea de aguaje, el corral se sale y el marisco se coge a puñados.",
  "meaning": "Dicho marinero sobre las grandes mareas vivas en los corrales de pesca de Chipiona.",
  "category": "mar",
  "status": "approved",
  "featured": true,
  "related_page": "corrales-de-pesca"
}
```
````
