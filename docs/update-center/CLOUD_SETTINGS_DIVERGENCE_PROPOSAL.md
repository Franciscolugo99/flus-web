# Propuesta de Unificación: Divergencia `cloud-settings.php` (GitHub ↔ Wiroos)

## 1. Divergencia detectada

| Archivo | En `Franciscolugo99/flus-web` (`6a9fd67` / `v2.1`) | En Wiroos live (`/home/flusar/public_html/admin/`) |
|---|---|---|
| `admin/cloud-settings.php` | **Ausente** | Presente (`5050 B`, `0644`) — muestra estado del token `license.cloud_api_token` (sin revelarlo), endpoints HTTPS y guía de rotación |
| `admin/assets/css/cloud-settings.css` | **Ausente** | Presente (cargada vía `$page_stylesheet`) |
| `admin/includes/layout-header.php` | No incluye `$page_stylesheet` ni enlace `Configuracion cloud` | Incluye `$page_stylesheet` y ambos enlaces: **Actualizaciones** (`updates.php`) y **Configuracion cloud** (`cloud-settings.php`) |
| `admin/index.php`, `client-view.php`, `analytics.php`, `cloud-sync.php` | Versión de repo | Pequeñas diferencias de despliegue histórico en Wiroos |

**Impacto:** los paquetes incrementales de Update Center **NO deben sobrescribir** `admin/includes/layout-header.php` ni eliminar `admin/cloud-settings.php` hasta completar la unificación en GitHub.

## 2. Propuesta de PR de unificación (sin secretos ni sobrescritura productiva)

1. Abrir una rama dedicada desde `feature/flus-admin-update-center-v2-lab` (por ejemplo, `chore/reconcile-wiroos-cloud-settings`).
2. Importar **exclusivamente** el código fuente sanitizado de:
   - `admin/cloud-settings.php` (sin valores reales ni `config.local.php`, `*.pem` ni `error_log`).
   - `admin/assets/css/cloud-settings.css`.
   - Soporte aditivo `$page_stylesheet` y enlace `Configuracion cloud` en `admin/includes/layout-header.php`.
3. Verificar con `php -l` y búsqueda automática de patrones de secretos (`grep`/regex) antes del commit.
4. Validar en staging (`admin-test.flus.com.ar`) que `cloud-settings.php`, `cloud-sync.php`, `updates.php` y el menú móvil muestren ambos módulos con HTTP `200` y `0 px` de desborde.
5. Una vez mergeada esa rama, el repositorio vuelve a ser **fuente única de verdad** para futuros empaquetados de FLUS Admin.
