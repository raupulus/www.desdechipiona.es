# Contrato Copy-Paste para Agentes IA — API v1 de Ingesta de Contenidos (Desde Chipiona)

*Última actualización: 2026-12-27*

> Copia y pega el bloque completo en el contexto de cualquier agente de IA, script o CLI que vaya a subir o sincronizar contenidos en **Desde Chipiona** (`https://desdechipiona.es`).

````markdown
# CONTRATO DE INTEGRACIÓN — API V1 DE INGESTA DE CONTENIDOS (DESDE CHIPIONA)

Vas a interactuar con la **API v1 administrativa de ingesta de contenidos** de **Desde Chipiona**. Respeta estrictamente todas las reglas de este contrato.

## 1. Configuración base y autenticación
- **Base URL:** `https://desdechipiona.es/api/v1/content` (configurable por variable de entorno).
- **Autenticación:** Laravel Sanctum Bearer Token con ability explícita `content:write`, emitido para una cuenta `admin` o `superadmin` activa (vía `/admin/api-tokens` o `php artisan api:token:create`).
- **Cabeceras obligatorias:**
  - `Authorization: Bearer <API_TOKEN>`
  - `Accept: application/json`
  - En JSON: `Content-Type: application/json`
  - En subida multimedia: `multipart/form-data` (NO fijar `Content-Type: application/json`)

## 2. Sobre JSON estándar
- Éxito (`200` / `201`): `{ "success": true, "message": "...", "data": { ... } }`
- Listado paginado (`200`): `{ "success": true, "message": "...", "data": [ ... ], "meta": { "total", "per_page", "current_page", "last_page", "from", "to" } }`
- Eliminado (`204`): cuerpo vacío.
- Error (`401`, `403`, `404`, `409`, `429`): `{ "success": false, "message": "..." }`
- Validación (`422`): `{ "message": "...", "errors": { "campo": ["..."] } }`

## 3. Invariantes obligatorias
1. **Sin parámetro `platform`**: portal único (`requires_platform: false`).
2. **Bilingüe `es` / `en` (fallback `es`)** en `pages`, `news` y `posts`:
   - Puedes enviar `"locale": "es"` (o `"en"`) y cadenas simples en `title`, `excerpt`, `content`, `evidence_note`, `seo.*`.
   - O puedes enviar objetos `{"es": "...", "en": "..."}` en una sola petición.
   - En `PATCH`, enviar `"locale": "en"` actualiza solo el inglés sin borrar el español.
3. **Imágenes SIEMPRE WebP en 2 pasos**:
   - Paso 1: sube PNG/JPG/WebP a `POST /api/v1/content/media` (`file`, `directory`: `pages|news|posts|content/inline`, `name` opcional). El servidor quita EXIF y devuelve `data.path` (`.webp`) y `data.url`.
   - Paso 2: pasa `data.path` en `image` (o alias `cover_path`) y `social_image`, y usa `data.url` en imágenes Markdown `![alt](url)`.
4. **Saneamiento editorial y XSS**:
   - Prohibido incluir códigos internos `[F-XXXX]`, secciones `## Cuestiones abiertas` o tareas `- [ ]` en el texto publicado; el servidor además los limpia automáticamente junto con cualquier etiqueta HTML peligrosa.
   - Las fuentes documentales se envían estructuradas en `source_references`: `[{"id": "F-0001", "title": "...", "author": "...", "year": 1867, "url": "https://..."}]`.
5. **Colecciones e identificadores**:
   - `pages` (alias `page`) → identificador `slug` (kebab-case)
   - `news` (alias `new`) → identificador `slug`
   - `posts` (alias `blog`, `post`) → identificador `slug`
   - `proverbs` (alias `proverb`, `refranes`) → identificador `id` numérico
6. **Permisos de borrado**: `DELETE` requiere rol `superadmin` (`admin` recibe `403`).
7. **Rate limits**: `60 req/min` general y `30 req/min` en `/media`.

## 4. Endpoints

### Descubrimiento
```http
GET /api/v1/content/collections
```

### Multimedia WebP
```http
POST /api/v1/content/media       (multipart/form-data: file, directory, name?)
DELETE /api/v1/content/media     (JSON: { "path": "pages/archivo-xxxx.webp" })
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
