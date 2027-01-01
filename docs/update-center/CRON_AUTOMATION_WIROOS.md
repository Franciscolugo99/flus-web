# FLUS Update Center — Estrategia de Automatización y Cron en Wiroos

> **Estado actual:** **DOCUMENTADO — NO HABILITADO EN PRODUCCIÓN.**
> No instalar ningún trabajo de cron permanente hasta completar la auditoría externa de `1.4.1`/turno abierto por Codex y recibir autorización expresa del propietario.

---

## 1. Estrategia recomendada para Wiroos / cPanel

En hosting compartido Wiroos (sin daemons persistentes ni colas Redis), el patrón más seguro y estable es **polling saliente periódico desde el comercio hacia FLUS Admin** mediante un script CLI con bloqueo exclusivo (`flock`).

| Parámetro | Valor recomendado | Motivo |
|---|---|---|
| Frecuencia en piloto | Cada **10 min** (`*/10 * * * *`) | Respuesta rápida sin saturar CPU/I/O en Wiroos |
| Frecuencia en producción | Cada **15 min** (`*/15 * * * *`) | Menor carga global al escalar a decenas de comercios |
| Jitter por comercio | `0–45 s` (derivado del hash del `installation_uid`) | Evita picos simultáneos sobre `flus.com.ar/admin` |
| Bloqueo anti-solapamiento | `flock -n /home/<user>/<priv>/uc_tick.lock` | Impide dos ejecuciones simultáneas del mismo comercio |
| Timeout HTTP | `12 s` total / `5 s` conexión | Si Admin no responde, el POS sigue operando con normalidad |
| Descarga interrumpida | HTTP `Range` (`206 Partial Content`) + re-oferta tras `5 min` | Resiliente a cortes de red sin reiniciar desde cero |
| Concurrencia por rollout | `max_concurrency = 1` (subir gradualmente a `2–5`) | Controlado en Admin mediante `FOR UPDATE` en `uc_rollouts` |

---

## 2. Plantilla de cron para activación futura (NO instalar todavía)

```cron
*/15 * * * * /usr/bin/flock -n /home/flusar/nrkiosco_private/uc_tick.lock /usr/local/bin/php /home/flusar/nrkiosco/scripts/update_agent.php --config=/home/flusar/nrkiosco_private/agent.json --tick >> /home/flusar/nrkiosco_private/uc_cron.log 2>&1
```

Notas para Wiroos:
- El archivo `agent.json` y `uc_tick.lock` deben vivir **fuera de `public/`** con permisos `0600` y directorio `0700`.
- Rotar o truncar `uc_cron.log` si supera `1 MiB` (o usar una tarea semanal ligera).
- Verificar con `flock` disponible en el servidor antes de activar; el agente PHP también toma su propio lock interno en `state_dir`.

---

## 3. Garantías ante fallos y condiciones borde

1. **Comercio desconectado:** si pasan >24 h sin check-in, Admin lo contabiliza en *Desconectadas* y conserva la orden pendiente sin caducarla erróneamente.
2. **Reintentos e interrupciones:** reportes HTTP duplicados son idempotentes (`deduplicated: true`); descargas detenidas >5 min en `downloading` vuelven a ofrecerse para reanudación.
3. **Órdenes duplicadas:** `admin_uc_create_job()` bloquea la creación de una segunda orden activa para el mismo `installation_uid`.
4. **Actualizaciones simultáneas:** `admin_uc_claim_job_for_installation()` serializa con `SELECT ... FOR UPDATE` sobre `uc_rollouts`, `uc_installation_updates` y `uc_jobs` evitando superar `max_concurrency` o saltar `pilot_first`.
5. **Cancelación y revocación:** antes del punto de compromiso (`pending`, `waiting_schedule`, `waiting_cash_close`, `downloading`), la cancelación o revocación detiene la orden de inmediato. Una vez iniciada la mutación, el botón *Cancelar* desaparece y rige la recuperación automática.
6. **Pausa individual y global:** `updates_paused = 1` en un comercio detiene entregas inmediatamente sin afectar al resto.
7. **Pausa automática en rollout:** ante `failed` o `intervention_required`, un rollout con `auto_pause_on_error = 1` se pausa solo para evitar propagación.
8. **Caja abierta:** con `after_cash_close`, las órdenes esperan indefinidamente sin vencer y sin afectar el turno abierto. Con `preserve_open_cash`, Admin solo autoriza cuando tanto el manifiesto firmado del paquete como las `agent_capabilities` reportadas por el comercio lo soportan explícitamente.
