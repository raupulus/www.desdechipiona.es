# Módulo de Difusión Automática en Redes Sociales y Feed RSS (`social_publications`, `/feed.xml`)

*Última actualización: 2026-12-30*

## 1. Resumen del Módulo
Centraliza la **publicación programada real** (`published_at <= now()`), el **feed RSS 2.0 público** (`/feed.xml`) y la **difusión automática por goteo hacia redes sociales** para todos los contenidos editoriales de Desde Chipiona (`News`, `Page`, `Proverb` y `Post`).

Principios clave:
- **Publicación programada real**: `HasStatus::scopePublishedAndActive()` y `Proverb::scopeApproved()` ocultan automáticamente cualquier contenido con `published_at > now()` en frontend, buscador, sitemap, API pública y feed RSS hasta que llega su fecha y hora exacta (`Europe/Madrid`).
- **Arquitectura multicanal por drivers (`SocialChannelDriver`)**: hoy opera con `TelegramChannelDriver` reutilizando el bot principal (`TELEGRAM_BOT_TOKEN` + `TELEGRAM_CHANNEL_ID`), listo para incorporar futuros drivers (Bluesky, Mastodon, webhooks, etc.) registrando únicamente una clase nueva en `SocialPublisherRegistry`.
- **Cero duplicados y sin inundación histórica**: el observador `SocialPublishableObserver` solo encola automáticamente contenido nuevo o recién publicado/aprobado con `auto_share = true` (cuando la difusión global está activada). La clave única `(publishable_type, publishable_id, channel)` impide reenvíos duplicados al editar entradas ya enviadas.
- **Goteo anti-spam y ventana horaria**: `php artisan social:dispatch` (programado cada minuto en `routes/console.php`) envía como máximo **1 publicación por canal cada N minutos** (por defecto `10 min`) únicamente dentro de la ventana horaria activa (`08:00`–`22:00`, `Europe/Madrid`).
- **Imágenes WebP sin archivos temporales en disco**: `TelegramChannelDriver` transcodifica en memoria las portadas `.webp` locales a bytes JPEG (GD/Imagick) para cumplir con `sendPhoto` de Telegram sin almacenar jamás archivos `.jpg` en disco.

## 2. Archivos Principales Involucrados

| Capa / Tipo | Ruta del Archivo | Responsabilidad Principal |
|-------------|------------------|---------------------------|
| **Migración** | `database/migrations/2026_12_28_000010_create_social_publications_table_and_scheduling_columns.php` | Crea `social_publications`, `auto_share` en `news`/`pages`/`posts`/`proverbs` y `published_at` en `proverbs` |
| **Modelo y Policy** | `app/Models/SocialPublication.php`, `app/Policies/SocialPublicationPolicy.php` | Cola polimórfica, historial de envíos y permisos (`Admin`/`SuperAdmin`) |
| **Enums** | `app/Enums/SocialChannel.php`, `app/Enums/SocialPublicationStatus.php` | Canales soportados y estados (`pending`, `processing`, `sent`, `failed`, `skipped`) |
| **Contratos** | `app/Contracts/SocialPublishable.php`, `app/Contracts/SocialChannelDriver.php` | Interfaz común de modelos publicables y drivers de red social |
| **Servicios y Drivers** | `app/Services/SocialPublishing/` (`SocialMessage`, `SocialPublishResult`, `SocialMessageBuilder`, `SocialPublisherRegistry`, `SocialPublicationService`, `Drivers/TelegramChannelDriver.php`) | Formateo editorial, registro de canales, goteo, ventana horaria y cliente Telegram Bot API |
| **Observador** | `app/Observers/SocialPublishableObserver.php` | Sincroniza encolado automático, reprogramaciones y omisiones en `News`, `Page`, `Proverb` y `Post` |
| **Comando Artisan** | `app/Console/Commands/DispatchSocialPublicationsCommand.php` | Comando `social:dispatch {--channel=} {--force} {--dry-run}` ejecutado cada minuto |
| **Feed RSS 2.0** | `app/Http/Controllers/Web/FeedController.php`, `resources/views/feed/rss.blade.php`, `public/feed.xsl` | Feed `/feed.xml` servido inline (`application/xml`) con hoja visual XSL (`?type=news|pages|proverbs`), redirección `/feed` y autodescubrimiento en `<head>` |
| **Filament Admin** | `app/Filament/Admin/Resources/SocialPublicationResource.php` | Supervisión de cola, previsualización, envío inmediato, reintento y cancelación |

## 3. Esquema de Base de Datos
- **`social_publications`**: `id`, `publishable_type`, `publishable_id`, `channel`, `status`, `scheduled_for`, `published_at`, `external_id`, `external_url`, `attempts`, `last_attempt_at`, `last_error`, `payload` (JSON), `timestamps`.
  - Índice único: `(publishable_type, publishable_id, channel)`.
  - Índice de despacho: `(channel, status, scheduled_for)`.
- **Columnas añadidas**:
  - `news.auto_share`, `pages.auto_share`, `posts.auto_share` (`boolean`, default `true`).
  - `proverbs.auto_share` (`boolean`, default `true`) y `proverbs.published_at` (`timestamp`, nullable, indexado).

## 4. Configuración (`.env` y Ajustes en `/admin/settings`)
Variables de entorno (`config/services.php`):
- `TELEGRAM_BOT_TOKEN`: token del bot principal (compartido con el widget de login).
- `TELEGRAM_CHANNEL_ID`: canal o grupo destino (ej. `@desdechipiona` o `-100...`).
- `SOCIAL_AUTO_PUBLISH_ENABLED`: interruptor maestro (por defecto `false` hasta activar en producción).
- `SOCIAL_TELEGRAM_ENABLED`: habilita el canal Telegram (`true`).
- `SOCIAL_PUBLISH_INTERVAL_MINUTES`: intervalo mínimo de goteo entre envíos (`10`).
- `SOCIAL_PUBLISH_WINDOW_START` / `SOCIAL_PUBLISH_WINDOW_END`: ventana horaria (`08:00` – `22:00`, `Europe/Madrid`).
- `SOCIAL_PUBLISH_MAX_ATTEMPTS`: reintentos automáticos máximos ante errores temporales (`3`).

Todas estas opciones (excepto el secreto `TELEGRAM_BOT_TOKEN`) tienen su clave equivalente en la tabla `settings` (grupo `social_publishing`) para editarlas en caliente desde `/admin/settings`.

## 5. Rutas Web y Comandos
- `GET /feed.xml` (`feed.index`): Feed RSS 2.0 público (soporta `?type=news|pages|proverbs`).
- `GET /feed`: Redirección permanente `301` hacia `/feed.xml`.
- `php artisan social:dispatch`: Despacha hasta 1 elemento vencido por canal activo respetando ventana horaria e intervalo de goteo. Admite `--channel=telegram`, `--force` y `--dry-run`.

## 6. Integración en Filament (`/admin`) y API de Ingesta (`/api/v1/content/*`)
- **Recurso `Difusión en redes` (`/admin/social-publications`)**: badge con pendientes/fallidos, filtros por canal y estado, detalle con previsualización del mensaje y error, y acciones **Enviar ahora**, **Volver a encolar** y **Omitir envío**.
- **Recursos `News`, `Page`, `Proverb`, `Post`**: interruptor `Difundir en redes` (`auto_share`, activo por defecto), `published_at` con fecha y hora, y acción manual **Difundir en redes** para encolar contenidos históricos bajo demanda.
- **API v1 de ingesta**: acepta `auto_share` (booleano opcional, por defecto `true`) en todas las colecciones y `published_at` en `proverbs`.

## 7. Contenido Gestionable y Puesta en Marcha en Producción
1. Añadir el bot de Telegram como **administrador con permiso para publicar mensajes** en el canal `@desdechipiona`.
2. Configurar `TELEGRAM_CHANNEL_ID=@desdechipiona` en `.env` (o en `social_telegram_channel_id` dentro de `/admin/settings`).
3. Ejecutar las migraciones (`php artisan migrate --force`) y sembrar los ajustes (`php artisan db:seed --class=SettingSeeder`).
4. Activar `social_auto_publish_enabled = 1` en `/admin/settings` (o `SOCIAL_AUTO_PUBLISH_ENABLED=true` en `.env`) y verificar que el cron del sistema ejecuta `php artisan schedule:run` cada minuto.
