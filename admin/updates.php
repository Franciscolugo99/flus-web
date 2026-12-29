<?php
declare(strict_types=1);

$page_title = 'Actualizaciones';
$active_menu = 'updates';

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/update-center.php';

admin_start_session();
require_admin_login();

$pdo = admin_db();
admin_uc_ensure_schema($pdo);
$actor = (string) (current_admin()['username'] ?? 'admin');

// Descarga de evidencia sanitizada de un job
if (isset($_GET['download_evidence'])) {
    $jobUid = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $_GET['download_evidence']);
    $stJ = $pdo->prepare('SELECT job_uid, installation_uid, release_id, from_version, target_version, package_sha256, state, mutation_phase, backup_id, error_code, error_message, authorized_by, started_at, completed_at, created_at FROM uc_jobs WHERE job_uid = ? LIMIT 1');
    $stJ->execute([$jobUid]);
    $j = $stJ->fetch(PDO::FETCH_ASSOC);
    if (is_array($j)) {
        $stEv = $pdo->prepare('SELECT state, detail, error_code, created_at FROM uc_job_events WHERE job_uid = ? ORDER BY id ASC');
        $stEv->execute([$jobUid]);
        $events = $stEv->fetchAll(PDO::FETCH_ASSOC);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="evidencia-' . $jobUid . '.json"');
        echo json_encode(['job' => $j, 'events' => $events], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

// Acciones POST (todas con CSRF)
if (request_is_post()) {
    verify_csrf();
    $action = (string) ($_POST['uc_action'] ?? '');
    try {
        if ($action === 'upload_release') {
            if (empty($_FILES['package_zip']['tmp_name']) || !is_uploaded_file((string) $_FILES['package_zip']['tmp_name'])) {
                throw new RuntimeException('Seleccioná un archivo .zip firmado.');
            }
            $res = admin_uc_register_package($pdo, (string) $_FILES['package_zip']['tmp_name'], $actor);
            set_flash('success', "Versión {$res['version']} publicada y verificada (canal {$res['channel']}).");
        } elseif ($action === 'promote_release') {
            $relId = (string) ($_POST['release_id'] ?? '');
            $toCh = (string) ($_POST['to_channel'] ?? '');
            $notes = trim((string) ($_POST['notes'] ?? ''));
            admin_uc_promote_release($pdo, $relId, $toCh, $actor, $notes);
            set_flash('success', "Versión {$relId} promovida al canal {$toCh} sin alterar el paquete.");
        } elseif ($action === 'revoke_release') {
            $relId = (string) ($_POST['release_id'] ?? '');
            $reason = trim((string) ($_POST['reason'] ?? 'Revocada desde FLUS Admin'));
            $res = admin_uc_revoke_release($pdo, $relId, $reason, $actor);
            set_flash('warning', "Versión {$relId} revocada. Se cancelaron {$res['cancelled_jobs']} actualización(es) pendiente(s).");
        } elseif ($action === 'create_job') {
            $instUid = (string) ($_POST['installation_uid'] ?? '');
            $relId = (string) ($_POST['release_id'] ?? '');
            $mode = (string) ($_POST['schedule_mode'] ?? 'now');
            $schedFor = trim((string) ($_POST['scheduled_for'] ?? ''));
            $res = admin_uc_create_job($pdo, $instUid, $relId, $mode, $schedFor !== '' ? $schedFor : null, $actor);
            set_flash('success', "Actualización autorizada para el comercio ({$res['job_uid']}).");
        } elseif ($action === 'cancel_job') {
            $jobUid = (string) ($_POST['job_uid'] ?? '');
            $st = $pdo->prepare("UPDATE uc_jobs SET state = 'cancelled', error_code = 'CANCELLED_BY_ADMIN', completed_at = NOW() WHERE job_uid = ? AND state IN ('pending','waiting_schedule','waiting_cash_close','downloading')");
            $st->execute([$jobUid]);
            if ($st->rowCount() > 0) {
                $pdo->prepare('INSERT INTO uc_job_events (job_uid, installation_uid, state, detail) SELECT job_uid, installation_uid, \'cancelled\', ? FROM uc_jobs WHERE job_uid = ?')
                    ->execute(["Cancelada por {$actor}", $jobUid]);
                set_flash('info', 'Actualización cancelada antes del punto de compromiso.');
            } else {
                set_flash('warning', 'La actualización ya superó el punto de cancelación.');
            }
        } elseif ($action === 'create_rollout') {
            $relId = (string) ($_POST['release_id'] ?? '');
            $insts = array_map('strval', (array) ($_POST['installations'] ?? []));
            if ($insts === []) {
                throw new RuntimeException('Seleccioná al menos un comercio.');
            }
            $res = admin_uc_create_rollout($pdo, $insts, $relId, [
                'name' => trim((string) ($_POST['rollout_name'] ?? 'Distribución programada')),
                'max_concurrency' => max(1, (int) ($_POST['max_concurrency'] ?? 1)),
                'pilot_first' => !empty($_POST['pilot_first']),
                'auto_pause_on_error' => !empty($_POST['auto_pause_on_error']),
                'schedule_mode' => (string) ($_POST['schedule_mode'] ?? 'now'),
            ], $actor);
            set_flash('success', 'Distribución creada: ' . count($res['jobs_created']) . ' iniciada(s), ' . count($res['skipped']) . ' omitida(s).');
        } elseif ($action === 'pause_rollout') {
            $rid = (int) ($_POST['rollout_id'] ?? 0);
            $pdo->prepare("UPDATE uc_rollouts SET status = 'paused', paused_reason = ? WHERE id = ?")->execute(["Pausado por {$actor}", $rid]);
            set_flash('warning', 'Distribución pausada.');
        } elseif ($action === 'resume_rollout') {
            $rid = (int) ($_POST['rollout_id'] ?? 0);
            $pdo->prepare("UPDATE uc_rollouts SET status = 'active', paused_reason = NULL WHERE id = ?")->execute([$rid]);
            set_flash('success', 'Distribución reanudada.');
        } elseif ($action === 'register_key') {
            $kid = trim((string) ($_POST['kid'] ?? ''));
            $pem = trim((string) ($_POST['public_pem'] ?? ''));
            $notes = trim((string) ($_POST['notes'] ?? ''));
            admin_uc_register_key($pdo, $kid, $pem, $notes);
            set_flash('success', "Clave pública de firma '{$kid}' registrada.");
        } elseif ($action === 'revoke_key') {
            $kid = trim((string) ($_POST['kid'] ?? ''));
            $pdo->prepare("UPDATE uc_signing_keys SET status = 'revoked', revoked_at = NOW() WHERE kid = ?")->execute([$kid]);
            set_flash('warning', "Clave de firma '{$kid}' revocada.");
        }
    } catch (Throwable $e) {
        set_flash('error', $e->getMessage());
    }
    redirect_to(admin_url('updates.php'));
}

// Datos para vistas
$installations = $pdo->query('SELECT * FROM uc_installation_updates ORDER BY is_pilot DESC, business_label ASC')->fetchAll(PDO::FETCH_ASSOC);
$releases = $pdo->query('SELECT * FROM uc_releases ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
$rollouts = $pdo->query('SELECT * FROM uc_rollouts ORDER BY id DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC);
$jobs = $pdo->query('SELECT * FROM uc_jobs ORDER BY id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
$keys = $pdo->query('SELECT id, kid, key_bits, status, notes, created_at, revoked_at FROM uc_signing_keys ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
$promotions = $pdo->query('SELECT * FROM uc_channel_promotions ORDER BY id DESC LIMIT 40')->fetchAll(PDO::FETCH_ASSOC);

$latestPublished = null;
foreach ($releases as $r) {
    if ($r['status'] === 'published') {
        $latestPublished = $r;
        break;
    }
}

$kpiUpdated = 0; $kpiPending = 0; $kpiIncompat = 0; $kpiOffline = 0; $kpiRunning = 0; $kpiFailed = 0;
foreach ($installations as $in) {
    $seenTs = !empty($in['last_checkin_at']) ? strtotime((string) $in['last_checkin_at']) : false;
    if ($seenTs === false || (time() - $seenTs) > 86400) {
        $kpiOffline++;
    }
    if ($in['compatibility_status'] === 'up_to_date') $kpiUpdated++;
    elseif ($in['compatibility_status'] === 'compatible') $kpiPending++;
    elseif ($in['compatibility_status'] === 'incompatible') $kpiIncompat++;
}
foreach ($jobs as $j) {
    if (in_array($j['state'], ['downloading','verifying','preparing','backing_up','maintenance','migrating','reconciling','activating','verifying_health','recovering','waiting_cash_close','pending','waiting_schedule'], true)) {
        $kpiRunning++;
    } elseif (in_array($j['state'], ['failed','intervention_required'], true)) {
        $kpiFailed++;
    }
}

$stateLabels = [
    'pending' => ['Pendiente', 'gray'],
    'checking_compatibility' => ['Comprobando', 'info'],
    'waiting_schedule' => ['Programada', 'info'],
    'waiting_cash_close' => ['Esperando caja', 'warn'],
    'downloading' => ['Descargando', 'info'],
    'verifying' => ['Verificando', 'info'],
    'preparing' => ['Preparando', 'info'],
    'backing_up' => ['Respaldando', 'info'],
    'maintenance' => ['Mantenimiento', 'warn'],
    'migrating' => ['Migrando', 'warn'],
    'reconciling' => ['Conciliando', 'info'],
    'activating' => ['Activando', 'warn'],
    'verifying_health' => ['Verificando salud', 'info'],
    'completed' => ['Completada', 'ok'],
    'failed' => ['Fallida', 'err'],
    'cancelled' => ['Cancelada', 'gray'],
    'recovering' => ['Recuperando', 'warn'],
    'recovery_completed' => ['Recuperada', 'ok'],
    'intervention_required' => ['Requiere atención', 'err'],
];

$channelLabels = admin_uc_channel_labels();

require_once __DIR__ . '/includes/layout-header.php';
?>
<link rel="stylesheet" href="<?= admin_url('assets/css/update-center.css?v=' . (is_file(__DIR__ . '/assets/css/update-center.css') ? filemtime(__DIR__ . '/assets/css/update-center.css') : time())) ?>">

<div class="uc-wrap">
  <div class="uc-tabs" role="tablist">
    <button type="button" class="uc-tab is-active" data-uc-tab="resumen">Resumen</button>
    <button type="button" class="uc-tab" data-uc-tab="instalaciones">Instalaciones (<?= count($installations) ?>)</button>
    <button type="button" class="uc-tab" data-uc-tab="versiones">Versiones y canales (<?= count($releases) ?>)</button>
    <button type="button" class="uc-tab" data-uc-tab="masivas">Distribución masiva</button>
    <button type="button" class="uc-tab" data-uc-tab="historial">Historial (<?= count($jobs) ?>)</button>
  </div>

  <!-- RESUMEN -->
  <section class="uc-panel is-active" data-uc-panel="resumen">
    <div class="uc-kpis">
      <div class="uc-kpi uc-kpi-ok"><div class="uc-kpi-lbl">Actualizadas</div><div class="uc-kpi-val"><?= $kpiUpdated ?></div></div>
      <div class="uc-kpi uc-kpi-info"><div class="uc-kpi-lbl">Pendientes</div><div class="uc-kpi-val"><?= $kpiPending ?></div></div>
      <div class="uc-kpi uc-kpi-warn"><div class="uc-kpi-lbl">Incompatibles</div><div class="uc-kpi-val"><?= $kpiIncompat ?></div></div>
      <div class="uc-kpi"><div class="uc-kpi-lbl">Desconectadas</div><div class="uc-kpi-val"><?= $kpiOffline ?></div></div>
      <div class="uc-kpi uc-kpi-info"><div class="uc-kpi-lbl">En curso</div><div class="uc-kpi-val"><?= $kpiRunning ?></div></div>
      <div class="uc-kpi uc-kpi-err"><div class="uc-kpi-lbl">Con error</div><div class="uc-kpi-val"><?= $kpiFailed ?></div></div>
      <div class="uc-kpi"><div class="uc-kpi-lbl">Versiones publicadas</div><div class="uc-kpi-val"><?= count(array_filter($releases, static fn($r) => $r['status'] === 'published')) ?></div></div>
    </div>

    <div class="uc-grid-2">
      <div class="uc-card">
        <h2>Última versión publicada</h2>
        <?php if ($latestPublished): ?>
          <p style="margin:0 0 8px;"><strong><?= e($latestPublished['version']) ?></strong> · <span class="uc-badge uc-badge-info"><?= e($channelLabels[$latestPublished['initial_channel']] ?? $latestPublished['initial_channel']) ?></span></p>
          <p class="uc-muted" style="margin:0 0 8px;"><?= e($latestPublished['release_notes'] ?: 'Sin notas') ?></p>
          <details class="uc-adv">
            <summary>Detalles técnicos</summary>
            <p class="uc-muted">ID: <?= e($latestPublished['release_id']) ?><br>SHA-256: <?= e(substr((string) $latestPublished['zip_sha256'], 0, 24)) ?>…<br>Clave: <?= e($latestPublished['kid']) ?> · Estrategia: <?= e($latestPublished['update_strategy']) ?></p>
          </details>
        <?php else: ?>
          <p class="uc-muted">Todavía no hay versiones publicadas.</p>
        <?php endif; ?>
      </div>

      <div class="uc-card">
        <h2>Claves de firma de confianza</h2>
        <div class="uc-table-wrap">
          <table class="uc-table" style="min-width:340px;">
            <thead><tr><th>Clave</th><th>Bits</th><th>Estado</th><th>Acción</th></tr></thead>
            <tbody>
            <?php foreach ($keys as $k): ?>
              <tr>
                <td><strong><?= e($k['kid']) ?></strong></td>
                <td><?= (int) $k['key_bits'] ?></td>
                <td><span class="uc-badge <?= $k['status'] === 'active' ? 'uc-badge-ok' : 'uc-badge-err' ?>"><?= e($k['status'] === 'active' ? 'Activa' : 'Revocada') ?></span></td>
                <td>
                  <?php if ($k['status'] === 'active'): ?>
                    <form method="post" style="display:inline;"><?= csrf_input() ?><input type="hidden" name="uc_action" value="revoke_key"><input type="hidden" name="kid" value="<?= e($k['kid']) ?>"><button type="submit" class="uc-btn uc-btn-danger uc-btn-sm" data-uc-confirm="¿Revocar la clave de firma <?= e($k['kid']) ?>?">Revocar</button></form>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            <?php if ($keys === []): ?><tr><td colspan="4" class="uc-muted">Sin claves registradas.</td></tr><?php endif; ?>
            </tbody>
          </table>
        </div>
        <details class="uc-adv">
          <summary>Registrar nueva clave pública RSA-3072</summary>
          <form method="post" style="margin-top:10px;display:grid;gap:8px;">
            <?= csrf_input() ?>
            <input type="hidden" name="uc_action" value="register_key">
            <div class="uc-field"><label>Identificador (kid)</label><input name="kid" required placeholder="prod-2026-01"></div>
            <div class="uc-field"><label>Clave pública PEM</label><textarea name="public_pem" rows="4" required placeholder="-----BEGIN PUBLIC KEY-----"></textarea></div>
            <div class="uc-field"><label>Notas</label><input name="notes" placeholder="Clave offline de release"></div>
            <button type="submit" class="uc-btn uc-btn-primary">Registrar clave</button>
          </form>
        </details>
      </div>
    </div>
  </section>

  <!-- INSTALACIONES -->
  <section class="uc-panel" data-uc-panel="instalaciones">
    <div class="uc-card">
      <h2>Comercios e instalaciones</h2>
      <div class="uc-filters">
        <div class="uc-field"><label>Buscar</label><input id="ucFilterQ" type="search" placeholder="Comercio o versión..."></div>
        <div class="uc-field"><label>Modalidad</label><select id="ucFilterModality"><option value="">Todas</option><option value="web">Web</option><option value="server">Server</option></select></div>
        <div class="uc-field"><label>Canal</label><select id="ucFilterChannel"><option value="">Todos</option><?php foreach ($channelLabels as $ck => $cl): ?><option value="<?= e($ck) ?>"><?= e($cl) ?></option><?php endforeach; ?></select></div>
        <div class="uc-field"><label>Estado</label><select id="ucFilterStatus"><option value="">Todos</option><option value="up_to_date">Actualizada</option><option value="compatible">Pendiente</option><option value="incompatible">Incompatible</option></select></div>
      </div>

      <div class="uc-table-wrap">
        <table class="uc-table">
          <thead><tr><th>Comercio</th><th>Modalidad</th><th>Canal</th><th>Instalada</th><th>Última conexión</th><th>Respaldo</th><th>Compatibilidad</th><th>Acción</th></tr></thead>
          <tbody>
          <?php foreach ($installations as $in): ?>
            <?php
              $cs = (string) $in['compatibility_status'];
              $cBadge = match ($cs) {
                  'up_to_date' => ['Actualizada', 'uc-badge-ok'],
                  'compatible' => ['Compatible', 'uc-badge-info'],
                  'incompatible' => ['Incompatible', 'uc-badge-err'],
                  default => ['Sin comprobar', 'uc-badge-gray'],
              };
            ?>
            <tr data-uc-inst-row
                data-search="<?= e($in['business_label'] . ' ' . $in['installation_uid'] . ' ' . ($in['commercial_version'] ?? '')) ?>"
                data-modality="<?= e($in['modality']) ?>"
                data-channel="<?= e($in['channel']) ?>"
                data-status="<?= e($cs) ?>">
              <td>
                <strong><?= e($in['business_label']) ?></strong>
                <?php if ((int) $in['is_pilot'] === 1): ?> <span class="uc-badge uc-badge-info">Piloto</span><?php endif; ?>
                <?php if ((int) $in['open_cash_sessions'] > 0): ?><div class="uc-muted">Caja abierta (<?= (int) $in['open_cash_sessions'] ?>)</div><?php endif; ?>
              </td>
              <td><?= e(ucfirst((string) $in['modality'])) ?></td>
              <td><span class="uc-badge uc-badge-gray"><?= e($channelLabels[$in['channel']] ?? $in['channel']) ?></span></td>
              <td><?= e($in['commercial_version'] ?: '—') ?></td>
              <td><?= e($in['last_checkin_at'] ? format_datetime($in['last_checkin_at']) : 'Desconectada') ?></td>
              <td><?= e($in['last_backup_status'] === 'verified' ? 'Verificado' : 'Pendiente') ?></td>
              <td>
                <span class="uc-badge <?= $cBadge[1] ?>"><?= e($cBadge[0]) ?></span>
                <?php if (!empty($in['compatibility_note'])): ?><div class="uc-muted"><?= e($in['compatibility_note']) ?></div><?php endif; ?>
              </td>
              <td>
                <button type="button" class="uc-btn uc-btn-primary uc-btn-sm"
                        data-uc-open-update
                        data-inst-uid="<?= e($in['installation_uid']) ?>"
                        data-label="<?= e($in['business_label']) ?>"
                        data-current="<?= e($in['commercial_version'] ?: '—') ?>"
                        data-open-cash="<?= (int) $in['open_cash_sessions'] ?>">
                  Actualizar
                </button>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if ($installations === []): ?><tr><td colspan="8" class="uc-muted">Todavía no hay instalaciones registradas.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>

  <!-- VERSIONES Y CANALES -->
  <section class="uc-panel" data-uc-panel="versiones">
    <div class="uc-card">
      <h2>Publicar paquete firmado</h2>
      <form method="post" enctype="multipart/form-data" style="display:flex;flex-wrap:wrap;gap:12px;align-items:end;">
        <?= csrf_input() ?>
        <input type="hidden" name="uc_action" value="upload_release">
        <div class="uc-field" style="flex:1;min-width:240px;"><label>Paquete ZIP firmado (flus-update-package/2)</label><input type="file" name="package_zip" accept=".zip" required></div>
        <button type="submit" class="uc-btn uc-btn-primary">Validar y publicar</button>
      </form>
      <p class="uc-muted" style="margin:8px 0 0;">Se verifica automáticamente la firma RSA-3072 y los hashes individuales de cada archivo antes de publicar.</p>
    </div>

    <div class="uc-card">
      <h2>Versiones registradas</h2>
      <div class="uc-table-wrap">
        <table class="uc-table">
          <thead><tr><th>Versión</th><th>Canales activos</th><th>Tipo</th><th>Estado</th><th>Notas</th><th>Acciones</th></tr></thead>
          <tbody>
          <?php foreach ($releases as $r): ?>
            <?php $chs = json_decode((string) $r['active_channels_json'], true) ?: []; ?>
            <tr>
              <td><strong><?= e($r['version']) ?></strong><div class="uc-muted"><?= e($r['release_id']) ?></div></td>
              <td><?php foreach ($chs as $c): ?><span class="uc-badge uc-badge-info" style="margin-right:4px;"><?= e($channelLabels[$c] ?? $c) ?></span><?php endforeach; ?></td>
              <td><?= e($r['package_type'] === 'full' ? 'Completa' : 'Incremental') ?></td>
              <td><span class="uc-badge <?= $r['status'] === 'published' ? 'uc-badge-ok' : 'uc-badge-err' ?>"><?= e($r['status'] === 'published' ? 'Publicada' : 'Revocada') ?></span></td>
              <td class="uc-muted"><?= e($r['release_notes'] ?: '—') ?></td>
              <td>
                <?php if ($r['status'] === 'published'): ?>
                  <form method="post" style="display:inline-flex;gap:4px;align-items:center;margin-right:6px;">
                    <?= csrf_input() ?>
                    <input type="hidden" name="uc_action" value="promote_release">
                    <input type="hidden" name="release_id" value="<?= e($r['release_id']) ?>">
                    <select name="to_channel" style="font-size:12px;padding:4px 6px;border-radius:6px;">
                      <?php foreach ($channelLabels as $ck => $cl): ?><option value="<?= e($ck) ?>"><?= e($cl) ?></option><?php endforeach; ?>
                    </select>
                    <button type="submit" class="uc-btn uc-btn-ghost uc-btn-sm">Promover</button>
                  </form>
                  <form method="post" style="display:inline;">
                    <?= csrf_input() ?>
                    <input type="hidden" name="uc_action" value="revoke_release">
                    <input type="hidden" name="release_id" value="<?= e($r['release_id']) ?>">
                    <input type="hidden" name="reason" value="Revocación preventiva desde Admin">
                    <button type="submit" class="uc-btn uc-btn-danger uc-btn-sm" data-uc-confirm="¿Revocar la versión <?= e($r['version']) ?>? Se cancelarán las actualizaciones pendientes.">Revocar</button>
                  </form>
                <?php else: ?>
                  <span class="uc-muted"><?= e($r['revoked_reason'] ?: 'Revocada') ?></span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if ($releases === []): ?><tr><td colspan="6" class="uc-muted">Sin versiones publicadas.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php if ($promotions !== []): ?>
      <div class="uc-card">
        <h2>Trazabilidad de promociones entre canales</h2>
        <div class="uc-table-wrap">
          <table class="uc-table">
            <thead><tr><th>Fecha</th><th>Release</th><th>Origen → Destino</th><th>SHA-256 paquete</th><th>Responsable</th></tr></thead>
            <tbody>
            <?php foreach ($promotions as $pm): ?>
              <tr>
                <td><?= e(format_datetime($pm['promoted_at'])) ?></td>
                <td><?= e($pm['release_id']) ?></td>
                <td><?= e(($channelLabels[$pm['from_channel']] ?? $pm['from_channel']) . ' → ' . ($channelLabels[$pm['to_channel']] ?? $pm['to_channel'])) ?></td>
                <td class="uc-muted"><?= e(substr((string) $pm['zip_sha256'], 0, 16)) ?>…</td>
                <td><?= e($pm['promoted_by'] ?: '—') ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>
  </section>

  <!-- DISTRIBUCIÓN MASIVA -->
  <section class="uc-panel" data-uc-panel="masivas">
    <div class="uc-card">
      <h2>Nueva distribución escalonada</h2>
      <form method="post" style="display:grid;gap:12px;">
        <?= csrf_input() ?>
        <input type="hidden" name="uc_action" value="create_rollout">
        <div class="uc-grid-2">
          <div class="uc-field"><label>Nombre</label><input name="rollout_name" required placeholder="Despliegue piloto 1.4.1"></div>
          <div class="uc-field"><label>Versión</label><select name="release_id" required><?php foreach ($releases as $r): if ($r['status'] !== 'published') continue; ?><option value="<?= e($r['release_id']) ?>"><?= e($r['version']) ?> (<?= e($r['initial_channel']) ?>)</option><?php endforeach; ?></select></div>
          <div class="uc-field"><label>Concurrencia máxima</label><input name="max_concurrency" type="number" min="1" max="20" value="1"></div>
          <div class="uc-field"><label>Momento</label><select name="schedule_mode"><option value="now">Actualizar cuando conecte</option><option value="after_cash_close">Cuando cierre la última caja</option></select></div>
        </div>
        <div style="display:flex;gap:18px;flex-wrap:wrap;font-size:13px;">
          <label><input type="checkbox" name="pilot_first" value="1" checked> Empezar por comercios piloto</label>
          <label><input type="checkbox" name="auto_pause_on_error" value="1" checked> Detener automáticamente ante el primer error</label>
        </div>
        <div>
          <strong style="font-size:13px;display:block;margin-bottom:6px;">Seleccionar comercios:</strong>
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:6px;font-size:13px;">
            <?php foreach ($installations as $in): ?>
              <label style="border:1px solid rgba(148,163,184,.3);border-radius:8px;padding:7px 10px;">
                <input type="checkbox" name="installations[]" value="<?= e($in['installation_uid']) ?>">
                <?= e($in['business_label']) ?> <span class="uc-muted">(<?= e($in['commercial_version'] ?: '—') ?>)</span>
              </label>
            <?php endforeach; ?>
          </div>
        </div>
        <div><button type="submit" class="uc-btn uc-btn-primary">Iniciar distribución</button></div>
      </form>
    </div>

    <div class="uc-card">
      <h2>Distribuciones activas e históricas</h2>
      <div class="uc-table-wrap">
        <table class="uc-table">
          <thead><tr><th>Nombre</th><th>Release</th><th>Estado</th><th>Concurrencia</th><th>Motivo</th><th>Acción</th></tr></thead>
          <tbody>
          <?php foreach ($rollouts as $ro): ?>
            <tr>
              <td><strong><?= e($ro['name']) ?></strong></td>
              <td><?= e($ro['release_id']) ?></td>
              <td><span class="uc-badge <?= $ro['status'] === 'active' ? 'uc-badge-ok' : 'uc-badge-warn' ?>"><?= e($ro['status'] === 'active' ? 'Activa' : 'Pausada') ?></span></td>
              <td><?= (int) $ro['max_concurrency'] ?></td>
              <td class="uc-muted"><?= e($ro['paused_reason'] ?: '—') ?></td>
              <td>
                <?php if ($ro['status'] === 'active'): ?>
                  <form method="post" style="display:inline;"><?= csrf_input() ?><input type="hidden" name="uc_action" value="pause_rollout"><input type="hidden" name="rollout_id" value="<?= (int) $ro['id'] ?>"><button type="submit" class="uc-btn uc-btn-ghost uc-btn-sm">Pausar</button></form>
                <?php else: ?>
                  <form method="post" style="display:inline;"><?= csrf_input() ?><input type="hidden" name="uc_action" value="resume_rollout"><input type="hidden" name="rollout_id" value="<?= (int) $ro['id'] ?>"><button type="submit" class="uc-btn uc-btn-primary uc-btn-sm">Reanudar</button></form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if ($rollouts === []): ?><tr><td colspan="6" class="uc-muted">Sin distribuciones creadas.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>

  <!-- HISTORIAL -->
  <section class="uc-panel" data-uc-panel="historial">
    <div class="uc-card">
      <h2>Historial de actualizaciones</h2>
      <div class="uc-table-wrap">
        <table class="uc-table">
          <thead><tr><th>Comercio</th><th>Versión</th><th>Fecha</th><th>Responsable</th><th>Estado</th><th>Respaldo</th><th>Evidencia / Acciones</th></tr></thead>
          <tbody>
          <?php foreach ($jobs as $j): ?>
            <?php [$lbl, $tone] = $stateLabels[$j['state']] ?? [$j['state'], 'gray']; ?>
            <tr>
              <td><?= e($j['installation_uid']) ?></td>
              <td><?= e(($j['from_version'] ?: '—') . ' → ' . $j['target_version']) ?></td>
              <td><?= e(format_datetime($j['created_at'])) ?></td>
              <td><?= e($j['authorized_by'] ?: '—') ?></td>
              <td>
                <span class="uc-badge uc-badge-<?= e($tone) ?>"><?= e($lbl) ?></span>
                <?php if (!empty($j['error_message'])): ?><div class="uc-muted"><?= e($j['error_message']) ?></div><?php endif; ?>
              </td>
              <td class="uc-muted"><?= e($j['backup_id'] ?: '—') ?></td>
              <td style="white-space:nowrap;">
                <a class="uc-btn uc-btn-ghost uc-btn-sm" href="<?= admin_url('updates.php?download_evidence=' . rawurlencode((string) $j['job_uid'])) ?>">Evidencia</a>
                <?php if (in_array($j['state'], ['pending','waiting_schedule','waiting_cash_close','downloading'], true)): ?>
                  <form method="post" style="display:inline;"><?= csrf_input() ?><input type="hidden" name="uc_action" value="cancel_job"><input type="hidden" name="job_uid" value="<?= e($j['job_uid']) ?>"><button type="submit" class="uc-btn uc-btn-danger uc-btn-sm" data-uc-confirm="¿Cancelar esta actualización?">Cancelar</button></form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if ($jobs === []): ?><tr><td colspan="7" class="uc-muted">Sin actualizaciones registradas todavía.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>
</div>

<!-- MODAL ACTUALIZACIÓN INDIVIDUAL -->
<div class="uc-modal" id="ucUpdateModal" role="dialog" aria-modal="true">
  <div class="uc-modal-box">
    <div class="uc-modal-head">
      <h3>Actualizar comercio</h3>
      <button type="button" class="uc-btn uc-btn-ghost uc-btn-sm" data-uc-close-modal>Cerrar</button>
    </div>
    <p style="margin:0 0 6px;"><strong id="ucModalLabel"></strong> · Versión actual: <span id="ucModalCurrent"></span></p>
    <p class="uc-muted" id="ucModalCash" style="margin:0 0 12px;"></p>
    <form method="post" style="display:grid;gap:12px;">
      <?= csrf_input() ?>
      <input type="hidden" name="uc_action" value="create_job">
      <input type="hidden" name="installation_uid" id="ucModalInstUid">
      <div class="uc-field">
        <label>Versión a instalar</label>
        <select name="release_id" required>
          <?php foreach ($releases as $r): if ($r['status'] !== 'published') continue; ?>
            <option value="<?= e($r['release_id']) ?>"><?= e($r['version']) ?> · <?= e($channelLabels[$r['initial_channel']] ?? $r['initial_channel']) ?> (<?= e($r['package_type']) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="uc-field">
        <label>Momento de ejecución</label>
        <select name="schedule_mode">
          <option value="now">Actualizar ahora (en el próximo ciclo del agente)</option>
          <option value="after_cash_close">Actualizar cuando cierre la última caja</option>
        </select>
      </div>
      <div class="uc-field">
        <label>Programar fecha y hora (opcional)</label>
        <input type="datetime-local" name="scheduled_for">
      </div>
      <p class="uc-muted" style="margin:0;">Antes de aplicar cambios se crea un respaldo verificable automático. Mantenimiento estimado: 1–2 min.</p>
      <div style="display:flex;gap:8px;justify-content:flex-end;">
        <button type="button" class="uc-btn uc-btn-ghost" data-uc-close-modal>Cancelar</button>
        <button type="submit" class="uc-btn uc-btn-primary">Autorizar actualización</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL CONFIRMACIÓN (sin confirm() nativo) -->
<div class="uc-modal" id="ucConfirmModal" role="dialog" aria-modal="true">
  <div class="uc-modal-box" style="max-width:420px;">
    <div class="uc-modal-head"><h3>Confirmar acción</h3></div>
    <p id="ucConfirmText" style="margin:0 0 16px;"></p>
    <div style="display:flex;gap:8px;justify-content:flex-end;">
      <button type="button" class="uc-btn uc-btn-ghost" data-uc-close-modal>Cancelar</button>
      <button type="button" class="uc-btn uc-btn-danger" id="ucConfirmYes">Confirmar</button>
    </div>
  </div>
</div>

<script src="<?= admin_url('assets/js/update-center.js?v=' . (is_file(__DIR__ . '/assets/js/update-center.js') ? filemtime(__DIR__ . '/assets/js/update-center.js') : time())) ?>"></script>
<?php require_once __DIR__ . '/includes/layout-footer.php'; ?>
