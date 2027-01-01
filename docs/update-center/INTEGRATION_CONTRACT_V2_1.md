# FLUS Update Center — Contrato de Integración `v2.1` (Coordinación Admin ↔ Codex)

- **Protocolo base:** `flus-update-center/2` (sin cambios incompatibles)
- **Extensión aditiva:** `protocol_minor: 1`
- **Rama Admin:** `feature/flus-admin-update-center-v2-lab` (repo `Franciscolugo99/flus-web`)
- **Agentes anteriores (`2.0.0-lab.1`):** 100 % compatibles; los campos nuevos son opcionales y fallan cerrado (`false` / `0`) si se omiten.

> **Alcance de coordinación:** Este documento define la interfaz de FLUS Admin hacia el agente. No modifica `scripts/release_builder.py`, `src/update_center/Agent.php`, `MigrationExecutor.php`, `Preflight.php` ni `RecoveryCore.php` (propiedad de Codex).

---

## 1. Cadena de confianza y eliminación del hash manual por comercio

### Política en FLUS Admin (`config.local.php -> update_center`)

```php
'update_center' => [
    'enabled' => true,
    'master_key_file' => '/home/flusar/admin_private/uc_master.key',
    'packages_dir' => '/home/flusar/admin_private/uc_packages',
    'max_package_bytes' => 67108864,
    'require_https' => true,
    // 'signed_keyring' (centralizado RSA-3072) | 'pinned_sha256' (legacy fail-closed)
    'release_policy' => 'signed_keyring',
    'allowed_prod_channels' => ['pilot', 'stable'],
    // Solo usado cuando release_policy === 'pinned_sha256' (o si release_policy no se define y existe este valor)
    'approved_package_sha256' => '',
    // Alternativa opcional para múltiples hashes permitidos en modo pinned_sha256:
    // 'approved_package_sha256_list' => ['...'],
],
```

**Controles preservados en ambos modos (`env !== 'testing'`):**
1. Firma `flus-signed/2` con **RSA-SHA256 ≥ 3072 bits** y clave **`prod-*`** en estado `active` dentro de `uc_signing_keys`.
2. Payload JSON canónico exacto, verificación de tamaño y hash SHA-256 de cada archivo de `payload/` y cada `.sql` de `migrations/`.
3. Bloqueo de rutas protegidas (`config*.php`, `.htaccess`, `storage/`, `private/`, symlinks, zip bombs, path traversal).
4. Canal de origen dentro de `allowed_prod_channels` (por defecto `['pilot', 'stable']`).
5. **Anti-downgrade obligatorio:** `admin_uc_create_job()` rechaza versiones iguales o anteriores a la instalada.
6. **Autorización individual por instalación y orden:** un comercio nunca puede descargar ni activar un paquete sin una orden vigente emitida para su `installation_uid`.
7. **Revocación instantánea:** revocar una release cancela órdenes pendientes/en descarga, pausa rollouts activos y propaga `release_id` en `revoked_releases`.

### Evolución acordada para el lado del agente (Codex)

Cuando el agente declare `agent_capabilities.supports_dynamic_job_auth = true`, podrá aceptar paquetes sin editar `approved_package_sha256` en cada comercio siempre que verifique:
1. Firma RSA-3072 válida contra su `keyring.json` local (con `kid` `prod-*` activo).
2. `package_sha256` del paquete descargado idéntico al `job.package_sha256` entregado por Admin.
3. `job.authorization.hmac_sha256` válido con su `install_secret` local.
4. Release no incluida en `revoked_releases` ni en la lista de revocadas del `keyring.json`.
5. Versión destino estrictamente mayor que la instalada (anti-downgrade).
6. Migraciones declaradas una sola vez en `migrations/` (nunca duplicadas en `payload/migrations/`).

---

## 2. `POST /admin/api/update-checkin.php`

Autenticación obligatoria: headers `X-Flus-Installation`, `X-Flus-Timestamp` (±300 s), `X-Flus-Nonce` (único, anti-replay HTTP 409) y `X-Flus-Signature` (HMAC-SHA256 sobre `METHOD\nPATH\nTIMESTAMP\nNONCE\nSHA256(BODY)`).

### Request (campos existentes + bloque aditivo opcional)

```json
{
  "installation_uid": "nrkiosco_web_01",
  "commercial_version": "1.4.0-rc.2",
  "engine_version": "4.2.11",
  "engine_build": "2026-12-27-rc.1",
  "client_version": "1.4.0-rc.2",
  "sw_cache_version": "1.4.0-rc.2-cache-scope-v1",
  "agent_version": "2.1.0",
  "schema_provenance": "FRESH_BASELINE",
  "schema_version": "migrated-1.4.0",
  "table_count": 76,
  "trigger_count": 12,
  "php_version": "8.4.29",
  "mariadb_version": "11.4.14-MariaDB-cll-lve",
  "open_cash_sessions": 1,
  "disk_free_bytes": 50000000000,
  "last_backup_status": "verified",
  "current_job_uid": null,
  "agent_capabilities": {
    "supports_open_cash_files_only": true,
    "supports_open_cash_compat_migrations": false,
    "supports_dynamic_job_auth": true,
    "max_protocol_minor": 1
  }
}
```

Si `agent_capabilities` no se envía (agentes `2.0.0-lab.1`), Admin interpreta todas las capacidades como `false` / `0` y **no permite** habilitar `preserve_open_cash`.

### Response

```json
{
  "ok": true,
  "protocol": "flus-update-center/2",
  "protocol_minor": 1,
  "latest_version": "1.4.1",
  "latest_release_notes": "Correcciones de caja y redondeo.",
  "compatibility_status": "compatible",
  "revoked_releases": [],
  "current_job_status": null,
  "job": {
    "job_uid": "ucj_0123456789abcdef0123",
    "release_id": "flus-web-1.4.1-prod-r1",
    "version": "1.4.1",
    "package_sha256": "<sha256-hex-64>",
    "schedule_mode": "after_cash_close",
    "scheduled_for": null,
    "preserve_open_cash": false,
    "update_strategy": "B_COMPAT_MIGRATIONS",
    "allow_open_cash": true,
    "requires_maintenance": true,
    "estimated_downtime_sec": 30,
    "release_notes": "Correcciones de caja y redondeo.",
    "authorization": {
      "scope": "installation_job",
      "issued_at": "2026-12-31T23:59:00+00:00",
      "hmac_sha256": "<hmac-hex-64>"
    }
  }
}
```

### Fórmula exacta de `job.authorization.hmac_sha256`

```text
string_to_sign =
    "UC-AUTH/2.1\n"
    + job_uid + "\n"
    + installation_uid + "\n"
    + release_id + "\n"
    + package_sha256 + "\n"
    + (preserve_open_cash ? "1" : "0") + "\n"
    + issued_at

hmac_sha256 = HMAC-SHA256(install_secret, string_to_sign)
```

---

## 3. `GET/POST /admin/api/update-package.php`

Sin cambios de firma:
- `GET ?release_id=...&job_uid=...`: descarga autorizada del `.zip` firmado con soporte `Range: bytes=...` (`206 Partial Content`). Rechaza instalaciones pausadas, releases `withdrawn`/`revoked`, incompatibles o jobs en estado no descargable.
- `POST` con `{"action":"authorize_activation","job_uid":"...","release_id":"...","sha256":"...","challenge":"<32-hex>"}`: última validación antes de activar en `migrating`/`reconciling`.

---

## 4. `POST /admin/api/update-report.php`

Acepta los 19 estados técnicos de máquina (mapeados a **12 etapas claras** en la interfaz de Admin):

| Etapa UX (12) | Estados técnicos (`uc_jobs.state`) |
|---|---|
| 1. Programada | `pending`, `waiting_schedule` |
| 2. Esperando condiciones | `checking_compatibility`, `waiting_cash_close` |
| 3. Descargando | `downloading` |
| 4. Verificando | `verifying`, `preparing` |
| 5. Creando respaldo | `backing_up` |
| 6. En mantenimiento | `maintenance` |
| 7. Actualizando | `activating` |
| 8. Aplicando migraciones | `migrating`, `reconciling` |
| 9. Comprobando funcionamiento | `verifying_health` |
| 10. Completada | `completed` |
| 11. Recuperando versión anterior | `recovering`, `recovery_completed` |
| 12. Requiere intervención | `failed`, `intervention_required`, `cancelled` |

**Comportamiento ante `state = "completed"` con turno abierto:**
- Si el reporte incluye `open_cash_sessions` (entero `>= 0`), Admin persiste ese valor exacto.
- Si lo omite y la orden tiene `preserve_open_cash = 1`, Admin **conserva** el valor actual de `open_cash_sessions` (no lo pisa con `0`).
- Si lo omite y `preserve_open_cash = 0`, Admin mantiene el comportamiento previo (`open_cash_sessions = 0`).

**Inmutabilidad y resiliencia:**
- `completed`, `cancelled` y `recovery_completed` son terminales bloqueados (`ignored_stale: true`).
- Desde `failed`, solo se admite avanzar a `recovering`, `recovery_completed` o `intervention_required`.
- Reportes consecutivos idénticos se deduplican (`deduplicated: true`).
- `failed` o `intervention_required` en un rollout con `auto_pause_on_error = 1` pausan automáticamente ese rollout sin afectar otras órdenes ya independientes.
