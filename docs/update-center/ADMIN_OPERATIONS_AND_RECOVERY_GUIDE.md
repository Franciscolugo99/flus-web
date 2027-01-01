# FLUS Admin Update Center v2 — Guía Operativa, Instalación y Recuperación

## 1. Flujo diario de actualización (sin cPanel)

1. **Publicar versión firmada:** ir a **Actualizaciones → Versiones y canales**, seleccionar el `.zip` firmado con la clave offline `prod-*` y pulsar **Validar y publicar**.
   - Admin verifica automáticamente firma RSA-3072, payload canónico, ausencia de rutas protegidas y checksums de cada archivo/migración.
   - Si `release_policy = 'signed_keyring'`, no hace falta editar `approved_package_sha256` en `config.local.php` para cada versión nueva.
2. **Revisar compatibilidad:** comprobar archivos, migraciones, requisitos PHP/MariaDB, estrategia, soporte de turno abierto y notas de cambios.
3. **Probar primero en piloto:** en **Instalaciones**, ubicar el comercio piloto (ej. `NR Kiosco` / `nrkiosco_web_01`) y pulsar **Actualizar**.
   - Elegir momento: **Actualizar ahora**, **Cuando cierre la última caja** (recomendado mientras no esté certificada la migración con turno abierto) o **Programar fecha y hora**.
   - El panel muestra automáticamente si **Conservar turno abierto** está disponible para ese par paquete+agente; **Respaldo automático** y **Recuperación ante errores** son siempre obligatorios.
4. **Monitorear progreso:** en **Historial** consultar las 12 etapas visuales, duración, respaldo generado y evidencia descargable JSON.
5. **Promover o retirar:**
   - **Promover:** habilita el mismo paquete (idéntico SHA-256) en otro canal (`beta` → `pilot` → `stable`) con trazabilidad.
   - **Retirar (reversible):** oculta una versión y cancela órdenes pendientes sin invalidar la firma; puede re-publicarse si fue una pausa operativa.
   - **Revocar (irreversible):** para versiones defectuosas; cancela órdenes, pausa rollouts y agrega el `release_id` a `revoked_releases`.
6. **Distribución masiva:** en **Distribución masiva**, usar los filtros rápidos (**Seleccionar desactualizados** / **Por canal**), mantener **Empezar por comercios piloto** y **Detener automáticamente ante el primer error**, y definir `max_concurrency = 1` para el primer tramo.

---

## 2. Actualización incremental de FLUS Admin (`6a9fd67` → `v2`)

> **Solo aplicar en staging primero.** No aplicar en producción hasta validar staging y contar con autorización del propietario.

### Archivos modificados en FLUS Admin
- `admin/database/update_center.sql`
- `admin/includes/update-center.php`
- `admin/api/update-checkin.php`
- `admin/api/update-report.php`
- `admin/updates.php`
- `admin/assets/css/update-center.css`
- `admin/assets/js/update-center.js`

### Migración de base de datos (aditiva e idempotente)
```sql
ALTER TABLE uc_installation_updates
    ADD COLUMN IF NOT EXISTS agent_capabilities_json TEXT DEFAULT NULL;

ALTER TABLE uc_jobs
    ADD COLUMN IF NOT EXISTS preserve_open_cash TINYINT(1) NOT NULL DEFAULT 0;
```
No elimina columnas, no altera datos previos, ni toca `clients`, `licenses`, `payments`, `admin_users` o `web_instances`.

### Permisos requeridos en Wiroos
- PHP (`updates.php`, `includes/update-center.php`, `api/*.php`): `0600` (o `0644` según handler PHP del hosting).
- Estáticos (`assets/css/update-center.css`, `assets/js/update-center.js`): **`0644`** (evita HTTP 403 en Apache/LiteSpeed).
- Directorio privado (`/home/flusar/admin_private/` y `uc_packages/`): `0700`; `uc_master.key` y `config.local.php`: `0600`.

### Cambio opcional en `config.local.php` (solo cuando se autorice)
Cambiar `'release_policy' => 'signed_keyring'` y definir `'allowed_prod_channels' => ['pilot', 'stable']`. Mientras tanto, el valor existente `approved_package_sha256` mantiene el comportamiento `pinned_sha256` retrocompatible.

---

## 3. Procedimiento de recuperación / rollback

1. **Rollback de código Admin:** restaurar los 7 archivos previos de `6a9fd67` (respaldo previo obligatorio en `/home/flusar/admin_private/` antes de cualquier despliegue).
2. **Rollback de `config.local.php`:** restaurar `/home/flusar/admin_private/config.local.php.pre_uc` (`0600`).
3. **Esquema DB:** las 2 columnas nuevas son nullable/default `0` y totalmente inocuas para el código `6a9fd67`; no es necesario revertirlas ni correr `DROP COLUMN` en caliente.
4. **Incidentes de una versión:** usar **Revocar** en **Versiones y canales** o activar **Pausar actualizaciones** en el comercio afectado. Si una instalación falla en ejecución, el agente mantiene su respaldo y reporta `recovering` → `recovery_completed` (o `intervention_required`).
