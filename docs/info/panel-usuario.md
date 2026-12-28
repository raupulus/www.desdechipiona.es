# Módulo: Panel Usuario (Filament) [RETIRADO / UNIFICADO EN /admin]

*Última actualización: 2026-12-28*

> **Nota de arquitectura:** El antiguo panel secundario `/panel` de la plantilla base ha sido **retirado del código** y unificado en el panel único de administración `/admin` (con gestión de tokens API en `/admin/api-tokens`). Todas las peticiones a `/panel` y `/panel/{any}` redirigen permanentemente a `/admin` mediante `routes/web.php`. No existe registro público de cuentas (0 registros).

---

## Estado actual

- **Panel activo único:** `/admin` (`App\Providers\Filament\AdminPanelProvider`), restringido a `superadmin` y `admin` con `is_active = true`.
- **Redirección heredada:** `GET /panel` y `GET /panel/{any}` → `302` hacia `/admin` (`routes/web.php`).
- **Tokens API:** gestionados de forma centralizada en `/admin/api-tokens` (`ApiTokenResource`) y mediante `php artisan api:token:create`.
