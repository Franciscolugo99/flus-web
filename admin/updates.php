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
            set_flash('warning', "Versión {$relId} revocada. Se cancelaron {$res['cancelled_jobs']} actualización(es) pendiente(s) o en descarga.");
        } elseif ($action === 'withdraw_release') {
            $relId = (string) ($_POST['release_id'] ?? '');
            $reason = trim((string) ($_POST['reason'] ?? 'Retirada temporalmente desde FLUS Admin'));
            $res = admin_uc_withdraw_release($pdo, $relId, $reason, $actor);
            set_flash('warning', "Versión {$relId} retirada temporalmente. Se cancelaron {$res['cancelled_jobs']} orden(es) pendiente(s).");
        } elseif ($action === 'republish_release') {
            $relId = (string) ($_POST['release_id'] ?? '');
            admin_uc_republish_release($pdo, $relId, $actor);
            set_flash('success', "Versión {$relId} re-publicada.");
        } elseif ($action === 'create_job') {
            $instUid = (string) ($_POST['installation_uid'] ?? '');
            $relId = (string) ($_POST['release_id'] ?? '');
            $mode = (string) ($_POST['schedule_mode'] ?? 'after_cash_close');
            $schedFor = trim((string) ($_POST['scheduled_for'] ?? ''));
            $preserveOpenCash = !empty($_POST['preserve_open_cash']);
            $res = admin_uc_create_job($pdo, $instUid, $relId, $mode, $mode === 'scheduled' ? $schedFor : null, $actor, null, false, $preserveOpenCash);
            set_flash('success', "Actualización autorizada para el comercio ({$res['job_uid']}).");
        } elseif ($action === 'retry_job') {
            $jobUid = (string) ($_POST['job_uid'] ?? '');
            $res = admin_uc_retry_job($pdo, $jobUid, $actor);
            set_flash('success', "Reintento autorizado como nuevo trabajo ({$res['job_uid']}).");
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
        } elseif ($action === 'provision_installation') {
            $label = trim((string) ($_POST['business_label'] ?? ''));
            $uid = trim((string) ($_POST['installation_uid'] ?? ''));
            $uid = preg_replace('/[^a-zA-Z0-9._-]/', '_', $uid);
            $modality = in_array((string) ($_POST['modality'] ?? 'web'), ['web', 'server'], true) ? (string) $_POST['modality'] : 'web';
            $channel = in_array((string) ($_POST['channel'] ?? 'lab'), admin_uc_channels(), true) ? (string) $_POST['channel'] : 'lab';
            $isPilot = !empty($_POST['is_pilot']);
            $clientId = (int) ($_POST['client_id'] ?? 0);
            if ($label === '' || $uid === '') {
                throw new RuntimeException('Completá el nombre del comercio y el identificador único.');
            }
            $prov = admin_uc_provision_installation($pdo, $uid, $label, $modality, $channel, $isPilot);
            if ($clientId > 0) {
                $pdo->prepare('UPDATE uc_installation_updates SET client_id = ? WHERE installation_uid = ?')->execute([$clientId, $uid]);
            }
            $_SESSION['uc_secret_once'] = [
                'title' => "Credencial inicial para {$label}",
                'installation_uid' => $prov['installation_uid'],
                'channel' => $prov['channel'],
                'modality' => $prov['modality'],
                'install_secret' => $prov['install_secret'],
            ];
            set_flash('success', "Comercio '{$label}' registrado. Copiá su credencial ahora: no volverá a mostrarse.");
            redirect_to(admin_url('updates.php?tab=instalaciones'));
        } elseif ($action === 'update_installation') {
            $uid = (string) ($_POST['installation_uid'] ?? '');
            admin_uc_update_installation_settings($pdo, $uid, [
                'business_label' => (string) ($_POST['business_label'] ?? ''),
                'channel' => (string) ($_POST['channel'] ?? 'lab'),
                'is_pilot' => !empty($_POST['is_pilot']),
                'updates_paused' => !empty($_POST['updates_paused']),
                'client_id' => (int) ($_POST['client_id'] ?? 0),
            ]);
            set_flash('success', 'Configuración del comercio actualizada.');
            redirect_to(admin_url('updates.php?tab=instalaciones'));
        } elseif ($action === 'rotate_secret') {
            $uid = (string) ($_POST['installation_uid'] ?? '');
            $rot = admin_uc_rotate_installation_secret($pdo, $uid);
            $_SESSION['uc_secret_once'] = [
                'title' => "Nueva credencial rotada ({$uid})",
                'installation_uid' => $rot['installation_uid'],
                'channel' => '',
                'modality' => '',
                'install_secret' => $rot['install_secret'],
            ];
            set_flash('warning', 'Credencial rotada. Actualizá agent.json en el comercio antes del próximo ciclo.');
            redirect_to(admin_url('updates.php?tab=instalaciones'));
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
                'schedule_mode' => (string) ($_POST['schedule_mode'] ?? 'after_cash_close'),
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

// Secreto de un solo uso tras alta o rotación (se elimina de sesión inmediatamente)
$secretOnce = null;
if (!empty($_SESSION['uc_secret_once']) && is_array($_SESSION['uc_secret_once'])) {
    $secretOnce = $_SESSION['uc_secret_once'];
    unset($_SESSION['uc_secret_once']);
}

// Datos para vistas
$installations = $pdo->query('SELECT * FROM uc_installation_updates ORDER BY is_pilot DESC, business_label ASC')->fetchAll(PDO::FETCH_ASSOC);
$releases = $pdo->query('SELECT * FROM uc_releases ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
$rollouts = $pdo->query('SELECT * FROM uc_rollouts ORDER BY id DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC);
$jobs = $pdo->query('SELECT * FROM uc_jobs ORDER BY id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
$keys = $pdo->query('SELECT id, kid, key_bits, status, notes, created_at, revoked_at FROM uc_signing_keys ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
$promotions = $pdo->query('SELECT * FROM uc_channel_promotions ORDER BY id DESC LIMIT 40')->fetchAll(PDO::FETCH_ASSOC);
$staleJobs = admin_uc_stale_jobs($pdo, 15);

$clientsList = [];
try {
    $clientsList = $pdo->query('SELECT id, legal_name, trade_name FROM clients ORDER BY COALESCE(NULLIF(trade_name,""), legal_name) ASC LIMIT 300')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable) {}

$instByUid = [];
foreach ($installations as $inRow) {
    $instByUid[(string) $inRow['installation_uid']] = $inRow;
}

$lastJobByInst = [];
$eventsByJob = [];
if ($jobs !== []) {
    $jobUids = array_map(static fn($j) => (string) $j['job_uid'], $jobs);
    $ph = implode(',', array_fill(0, count($jobUids), '?'));
    $stEvAll = $pdo->prepare("SELECT job_uid, state, detail, error_code, created_at FROM uc_job_events WHERE job_uid IN ({$ph}) ORDER BY id ASC");
    $stEvAll->execute($jobUids);
    foreach ($stEvAll->fetchAll(PDO::FETCH_ASSOC) as $evRow) {
        $eventsByJob[(string) $evRow['job_uid']][] = $evRow;
    }
    foreach ($jobs as $j) {
        $iu = (string) $j['installation_uid'];
        if (!isset($lastJobByInst[$iu])) {
            $lastJobByInst[$iu] = $j;
        }
    }
}

$latestPublished = null;
foreach ($releases as $r) {
    if ($r['status'] === 'published') {
        $latestPublished = $r;
        break;
    }
}

$availableVersionForInst = static function (array $inst) use ($releases): ?string {
    foreach ($releases as $rel) {
        if ($rel['status'] !== 'published') continue;
        $c = admin_uc_evaluate_compatibility($inst, $rel);
        if ($c['compatible'] && $c['is_upgrade']) {
            return (string) $rel['version'];
        }
    }
    return null;
};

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
    'pending' => ['Programada', 'gray'],
    'checking_compatibility' => ['Esperando condiciones', 'info'],
    'waiting_schedule' => ['Programada', 'info'],
    'waiting_cash_close' => ['Esperando cierre de caja', 'warn'],
    'downloading' => ['Descargando', 'info'],
    'verifying' => ['Verificando', 'info'],
    'preparing' => ['Verificando', 'info'],
    'backing_up' => ['Creando respaldo', 'info'],
    'maintenance' => ['En mantenimiento', 'warn'],
    'migrating' => ['Aplicando migraciones', 'warn'],
    'reconciling' => ['Aplicando migraciones', 'info'],
    'activating' => ['Actualizando', 'warn'],
    'verifying_health' => ['Comprobando funcionamiento', 'info'],
    'completed' => ['Completada', 'ok'],
    'failed' => ['Requiere intervención', 'err'],
    'cancelled' => ['Cancelada', 'gray'],
    'recovering' => ['Recuperando versión anterior', 'warn'],
    'recovery_completed' => ['Recuperada correctamente', 'ok'],
    'intervention_required' => ['Requiere intervención', 'err'],
];

$channelLabels = admin_uc_channel_labels();
$policyInfo = admin_uc_release_policy();
$uxStages = admin_uc_ux_stages();
$releaseMetaMap = [];
foreach ($releases as $rRow) {
    $rMeta = admin_uc_release_metadata($rRow);
    $rMeta['release_id'] = (string) $rRow['release_id'];
    $rMeta['version'] = (string) $rRow['version'];
    $rMeta['release_notes'] = (string) ($rRow['release_notes'] ?? '');
    $rMeta['status'] = (string) $rRow['status'];
    $rMeta['channel'] = (string) $rRow['initial_channel'];
    $rMeta['package_type'] = (string) $rRow['package_type'];
    $releaseMetaMap[(string) $rRow['release_id']] = $rMeta;
}
$rolloutSummaries = [];
foreach ($rollouts as $roRow) {
    $rolloutSummaries[(int) $roRow['id']] = admin_uc_rollout_summary($pdo, (int) $roRow['id']);
}
$compatByInstRel = [];
foreach ($installations as $inRow) {
    $iu = (string) $inRow['installation_uid'];
    $compatByInstRel[$iu] = [];
    foreach ($releases as $rRow) {
        if ($rRow['status'] !== 'published') continue;
        $cEval = admin_uc_evaluate_compatibility($inRow, $rRow);
        $compatByInstRel[$iu][(string) $rRow['release_id']] = [
            'compatible' => $cEval['compatible'],
            'is_upgrade' => $cEval['is_upgrade'],
            'open_cash_supported' => $cEval['open_cash_supported'],
            'open_cash_reason' => $cEval['open_cash_reason'],
            'reasons' => $cEval['reasons'],
        ];
    }
}

require_once __DIR__ . '/includes/layout-header.php';
?>
<link rel="stylesheet" href="<?= admin_url('assets/css/update-center.css?v=' . (is_file(__DIR__ . '/assets/css/update-center.css') ? filemtime(__DIR__ . '/assets/css/update-center.css') : time())) ?>">

<div class="uc-wrap">
  <div class="uc-toolbar">
    <div class="uc-tabs" role="tablist" aria-label="Secciones de actualizaciones">
      <button type="button" class="uc-tab is-active" data-uc-tab="resumen">Resumen</button>
      <button type="button" class="uc-tab" data-uc-tab="instalaciones">Instalaciones (<?= count($installations) ?>)</button>
      <button type="button" class="uc-tab" data-uc-tab="versiones">Versiones y canales (<?= count($releases) ?>)</button>
      <button type="button" class="uc-tab" data-uc-tab="masivas">Distribución masiva</button>
      <button type="button" class="uc-tab" data-uc-tab="historial">Historial (<?= count($jobs) ?>)</button>
    </div>
    <button type="button" class="uc-btn uc-btn-ghost uc-btn-sm" id="ucThemeToggle" aria-label="Cambiar tema claro u oscuro">Tema</button>
  </div>

  <?php if ($staleJobs !== []): ?>
    <div class="uc-alert-stale" role="alert">
      <strong>Atención: <?= count($staleJobs) ?> actualización(es) llevan más de 15 minutos sin avanzar.</strong>
      <span>
        <?= e(implode(' · ', array_map(
            static fn(array $sj): string => ($sj['business_label'] ?: $sj['installation_uid']) . ' (' . ($stateLabels[$sj['state']][0] ?? $sj['state']) . ')',
            $staleJobs
        ))) ?>
      </span>
    </div>
  <?php endif; ?>

  <!-- RESUMEN -->
  <section class="uc-panel is-active" data-uc-panel="resumen">
    <div class="uc-kpis">
      <div class="uc-kpi uc-kpi-ok"><div class="uc-kpi-lbl">Actualizadas</div><div class="uc-kpi-val"><?= $kpiUpdated ?></div></div>
      <div class="uc-kpi uc-kpi-info"><div class="uc-kpi-lbl">Disponibles</div><div class="uc-kpi-val"><?= $kpiPending ?></div></div>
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
          <table class="uc-table" style="min-width:320px;">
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
          <summary>Registrar nueva clave pública</summary>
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
      <div class="uc-card-head">
        <h2>Comercios e instalaciones</h2>
        <button type="button" class="uc-btn uc-btn-primary uc-btn-sm" data-uc-open-provision>+ Registrar comercio</button>
      </div>
      <div class="uc-filters">
        <div class="uc-field"><label>Buscar</label><input id="ucFilterQ" type="search" placeholder="Comercio o versión..."></div>
        <div class="uc-field"><label>Modalidad</label><select id="ucFilterModality"><option value="">Todas</option><option value="web">Web</option><option value="server">Server</option></select></div>
        <div class="uc-field"><label>Canal</label><select id="ucFilterChannel"><option value="">Todos</option><?php foreach ($channelLabels as $ck => $cl): ?><option value="<?= e($ck) ?>"><?= e($cl) ?></option><?php endforeach; ?></select></div>
        <div class="uc-field"><label>Estado</label><select id="ucFilterStatus"><option value="">Todos</option><option value="up_to_date">Actualizada</option><option value="compatible">Con actualización</option><option value="incompatible">Incompatible</option></select></div>
      </div>

      <div class="uc-table-wrap">
        <table class="uc-table">
          <thead>
            <tr>
              <th>Comercio</th>
              <th>Versión actual</th>
              <th>Disponible</th>
              <th>Última conexión</th>
              <th>Cajas abiertas</th>
              <th>Respaldo</th>
              <th>Compatibilidad</th>
              <th>Último resultado</th>
              <th>Acciones</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($installations as $in): ?>
            <?php
              $cs = (string) $in['compatibility_status'];
              $cBadge = match ($cs) {
                  'up_to_date' => ['Al día', 'uc-badge-ok'],
                  'compatible' => ['Compatible', 'uc-badge-info'],
                  'incompatible' => ['Incompatible', 'uc-badge-err'],
                  default => ['Sin comprobar', 'uc-badge-gray'],
              };
              $availVer = $availableVersionForInst($in);
              $lastJob = $lastJobByInst[(string) $in['installation_uid']] ?? null;
              [$ljLbl, $ljTone] = $lastJob ? ($stateLabels[$lastJob['state']] ?? [$lastJob['state'], 'gray']) : ['Sin historial', 'gray'];
              $isPaused = (int) ($in['updates_paused'] ?? 0) === 1;
            ?>
            <tr data-uc-inst-row
                data-search="<?= e($in['business_label'] . ' ' . $in['installation_uid'] . ' ' . ($in['commercial_version'] ?? '')) ?>"
                data-modality="<?= e($in['modality']) ?>"
                data-channel="<?= e($in['channel']) ?>"
                data-status="<?= e($cs) ?>">
              <td>
                <strong><?= e($in['business_label']) ?></strong>
                <div><code class="uc-uid"><?= e($in['installation_uid']) ?></code></div>
                <div class="uc-muted">
                  <?= e(ucfirst((string) $in['modality'])) ?> · <?= e($channelLabels[$in['channel']] ?? $in['channel']) ?>
                  <?php if ((int) $in['is_pilot'] === 1 && $in['channel'] !== 'pilot'): ?> · <span class="uc-badge uc-badge-info">Piloto</span><?php endif; ?>
                  <?php if ($isPaused): ?> · <span class="uc-badge uc-badge-warn">Pausado</span><?php endif; ?>
                </div>
              </td>
              <td><?= e($in['commercial_version'] ?: '—') ?></td>
              <td><?= $availVer ? '<strong>' . e($availVer) . '</strong>' : '<span class="uc-muted">—</span>' ?></td>
              <td>
                <?= e($in['last_checkin_at'] ? admin_uc_relative_time((string) $in['last_checkin_at']) : 'Desconectada') ?>
                <?php if (!empty($in['last_checkin_at'])): ?><div class="uc-muted"><?= e(format_datetime($in['last_checkin_at'])) ?></div><?php endif; ?>
              </td>
              <td>
                <?php if ((int) $in['open_cash_sessions'] > 0): ?>
                  <span class="uc-badge uc-badge-warn"><?= (int) $in['open_cash_sessions'] ?> abierta(s)</span>
                <?php else: ?>
                  <span class="uc-badge uc-badge-ok">Cerradas</span>
                <?php endif; ?>
              </td>
              <td><?= e($in['last_backup_status'] === 'verified' ? 'Verificado' : 'Pendiente') ?></td>
              <td>
                <span class="uc-badge <?= $cBadge[1] ?>"><?= e($cBadge[0]) ?></span>
                <?php if (!empty($in['compatibility_note'])): ?><div class="uc-muted"><?= e($in['compatibility_note']) ?></div><?php endif; ?>
              </td>
              <td><span class="uc-badge uc-badge-<?= e($ljTone) ?>"><?= e($ljLbl) ?></span></td>
              <td class="uc-actions-cell">
                <button type="button" class="uc-btn uc-btn-primary uc-btn-sm"
                        data-uc-open-update
                        data-inst-uid="<?= e($in['installation_uid']) ?>"
                        data-label="<?= e($in['business_label']) ?>"
                        data-current="<?= e($in['commercial_version'] ?: '—') ?>"
                        data-available="<?= e($availVer ?? '') ?>"
                        data-last-seen="<?= e($in['last_checkin_at'] ? admin_uc_relative_time((string) $in['last_checkin_at']) . ' (' . format_datetime($in['last_checkin_at']) . ')' : 'Desconectada') ?>"
                        data-status-label="<?= e($availVer ? 'Actualización disponible' : $cBadge[0]) ?>"
                        data-open-cash="<?= (int) $in['open_cash_sessions'] ?>"
                        <?= $isPaused ? 'disabled title="Reanudá las actualizaciones para este comercio"' : ($availVer === null ? 'disabled title="Sin versiones compatibles más recientes"' : '') ?>>
                  Actualizar
                </button>
                <button type="button" class="uc-btn uc-btn-ghost uc-btn-sm"
                        data-uc-open-edit-inst
                        data-inst-uid="<?= e($in['installation_uid']) ?>"
                        data-label="<?= e($in['business_label']) ?>"
                        data-channel="<?= e($in['channel']) ?>"
                        data-pilot="<?= (int) $in['is_pilot'] ?>"
                        data-paused="<?= $isPaused ? 1 : 0 ?>"
                        data-client-id="<?= (int) ($in['client_id'] ?? 0) ?>">
                  Configurar
                </button>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if ($installations === []): ?><tr><td colspan="9" class="uc-muted">Todavía no hay comercios registrados. Usá «+ Registrar comercio».</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>

  <!-- VERSIONES Y CANALES -->
  <section class="uc-panel" data-uc-panel="versiones">
    <div class="uc-card">
      <div class="uc-card-head">
        <h2>Publicar paquete firmado</h2>
        <span class="uc-badge <?= $policyInfo['policy'] === 'signed_keyring' ? 'uc-badge-ok' : 'uc-badge-info' ?>">
          <?= e($policyInfo['policy'] === 'signed_keyring' ? 'Política: Cadena de confianza RSA-3072' : ($policyInfo['policy'] === 'pinned_sha256' ? 'Política: Hash fijado en config' : 'Política: Sin configurar')) ?>
        </span>
      </div>
      <form method="post" enctype="multipart/form-data" style="display:flex;flex-wrap:wrap;gap:12px;align-items:end;">
        <?= csrf_input() ?>
        <input type="hidden" name="uc_action" value="upload_release">
        <div class="uc-field" style="flex:1;min-width:240px;"><label>Paquete ZIP firmado</label><input type="file" name="package_zip" accept=".zip" required></div>
        <button type="submit" class="uc-btn uc-btn-primary">Validar y publicar</button>
      </form>
      <p class="uc-muted" style="margin:8px 0 0;">Se verifica automáticamente la firma digital, la estructura de archivos y cada checksum antes de habilitarla.</p>
    </div>

    <div class="uc-card">
      <h2>Versiones registradas</h2>
      <div class="uc-table-wrap">
        <table class="uc-table">
          <thead><tr><th>Versión</th><th>Canales activos</th><th>Requisitos y alcance</th><th>Estado</th><th>Cambios incluidos</th><th>Acciones</th></tr></thead>
          <tbody>
          <?php foreach ($releases as $r): ?>
            <?php
              $chs = json_decode((string) $r['active_channels_json'], true) ?: [];
              $rm = admin_uc_release_metadata($r);
              $stBadge = match ($r['status']) {
                  'published' => ['Publicada', 'uc-badge-ok'],
                  'withdrawn' => ['Retirada', 'uc-badge-warn'],
                  default => ['Revocada', 'uc-badge-err'],
              };
            ?>
            <tr>
              <td><strong><?= e($r['version']) ?></strong><div class="uc-muted"><?= e($r['release_id']) ?></div></td>
              <td><?php foreach ($chs as $c): ?><span class="uc-badge uc-badge-info" style="margin-right:4px;"><?= e($channelLabels[$c] ?? $c) ?></span><?php endforeach; ?></td>
              <td>
                <div class="uc-muted"><?= e($r['package_type'] === 'full' ? 'Completa' : 'Incremental') ?> · <?= $rm['files_count'] ?> archivo(s) · <?= $rm['migrations_count'] ?> migración(es)</div>
                <div class="uc-muted">PHP ≥ <?= e($rm['php_min']) ?> · MariaDB ≥ <?= e($rm['mariadb_min']) ?> · Corte est.: <?= e($rm['estimated_downtime_label']) ?></div>
                <div class="uc-muted"><?= $rm['allow_open_cash'] ? 'Declara soporte turno abierto' : 'Requiere caja cerrada' ?></div>
              </td>
              <td><span class="uc-badge <?= $stBadge[1] ?>"><?= e($stBadge[0]) ?></span></td>
              <td class="uc-muted"><?= e($r['release_notes'] ?: '—') ?></td>
              <td class="uc-actions-cell">
                <?php if ($r['status'] === 'published'): ?>
                  <form method="post" style="display:inline-flex;gap:4px;align-items:center;">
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
                    <input type="hidden" name="uc_action" value="withdraw_release">
                    <input type="hidden" name="release_id" value="<?= e($r['release_id']) ?>">
                    <input type="hidden" name="reason" value="Retirada temporalmente desde Admin">
                    <button type="submit" class="uc-btn uc-btn-ghost uc-btn-sm" data-uc-confirm="¿Retirar temporalmente la versión <?= e($r['version']) ?>? Podrás re-publicarla después.">Retirar</button>
                  </form>
                  <form method="post" style="display:inline;">
                    <?= csrf_input() ?>
                    <input type="hidden" name="uc_action" value="revoke_release">
                    <input type="hidden" name="release_id" value="<?= e($r['release_id']) ?>">
                    <input type="hidden" name="reason" value="Revocación preventiva desde Admin">
                    <button type="submit" class="uc-btn uc-btn-danger uc-btn-sm" data-uc-confirm="¿Revocar definitivamente la versión <?= e($r['version']) ?>? Se cancelarán las actualizaciones pendientes o en descarga.">Revocar</button>
                  </form>
                <?php elseif ($r['status'] === 'withdrawn'): ?>
                  <form method="post" style="display:inline;">
                    <?= csrf_input() ?>
                    <input type="hidden" name="uc_action" value="republish_release">
                    <input type="hidden" name="release_id" value="<?= e($r['release_id']) ?>">
                    <button type="submit" class="uc-btn uc-btn-primary uc-btn-sm">Re-publicar</button>
                  </form>
                  <form method="post" style="display:inline;">
                    <?= csrf_input() ?>
                    <input type="hidden" name="uc_action" value="revoke_release">
                    <input type="hidden" name="release_id" value="<?= e($r['release_id']) ?>">
                    <input type="hidden" name="reason" value="Revocación definitiva desde Admin">
                    <button type="submit" class="uc-btn uc-btn-danger uc-btn-sm" data-uc-confirm="¿Revocar definitivamente la versión <?= e($r['version']) ?>?">Revocar</button>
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
          <div class="uc-field"><label>Nombre</label><input name="rollout_name" required placeholder="Despliegue piloto 1.4.0-rc.2"></div>
          <div class="uc-field"><label>Versión</label><select name="release_id" required><?php foreach ($releases as $r): if ($r['status'] !== 'published') continue; ?><option value="<?= e($r['release_id']) ?>"><?= e($r['version']) ?> (<?= e($channelLabels[$r['initial_channel']] ?? $r['initial_channel']) ?>)</option><?php endforeach; ?></select></div>
          <div class="uc-field"><label>Comercios simultáneos</label><input name="max_concurrency" type="number" min="1" max="20" value="1"></div>
          <div class="uc-field"><label>Momento</label><select name="schedule_mode"><option value="after_cash_close">Cuando cierre la última caja</option><option value="now">Actualizar cuando conecte</option></select></div>
        </div>
        <div style="display:flex;gap:18px;flex-wrap:wrap;font-size:13px;">
          <label><input type="checkbox" name="pilot_first" value="1" checked> Empezar por comercios piloto</label>
          <label><input type="checkbox" name="auto_pause_on_error" value="1" checked> Detener automáticamente ante el primer error</label>
        </div>
        <div>
          <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px;">
            <strong style="font-size:13px;">Seleccionar comercios:</strong>
            <div class="uc-actions-cell">
              <button type="button" class="uc-btn uc-btn-ghost uc-btn-sm" data-uc-bulk-select="outdated">Seleccionar desactualizados</button>
              <button type="button" class="uc-btn uc-btn-ghost uc-btn-sm" data-uc-bulk-select="channel" data-channel="pilot">Canal Piloto</button>
              <button type="button" class="uc-btn uc-btn-ghost uc-btn-sm" data-uc-bulk-select="channel" data-channel="stable">Canal Estable</button>
              <button type="button" class="uc-btn uc-btn-ghost uc-btn-sm" data-uc-bulk-select="none">Limpiar</button>
            </div>
          </div>
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:8px;font-size:13px;">
            <?php foreach ($installations as $in): ?>
              <?php
                $bAvail = $availableVersionForInst($in);
                $bPaused = (int) ($in['updates_paused'] ?? 0) === 1;
                $bOutdated = ($bAvail !== null && !$bPaused);
              ?>
              <label class="uc-bulk-item" data-bulk-channel="<?= e($in['channel']) ?>" data-bulk-outdated="<?= $bOutdated ? '1' : '0' ?>">
                <input type="checkbox" name="installations[]" value="<?= e($in['installation_uid']) ?>" <?= ($bPaused || $bAvail === null) ? 'disabled' : '' ?>>
                <span>
                  <strong><?= e($in['business_label']) ?></strong>
                  <span class="uc-muted">(<?= e($in['commercial_version'] ?: '—') ?> · <?= e($channelLabels[$in['channel']] ?? $in['channel']) ?>)</span>
                  <?php if ($bPaused): ?><span class="uc-badge uc-badge-warn">Pausado</span><?php elseif ($in['compatibility_status'] === 'incompatible'): ?><span class="uc-badge uc-badge-err">Incompatible</span><?php elseif ($bAvail !== null): ?><span class="uc-badge uc-badge-info">→ <?= e($bAvail) ?></span><?php else: ?><span class="uc-badge uc-badge-ok">Al día</span><?php endif; ?>
                </span>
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
          <thead><tr><th>Nombre</th><th>Release</th><th>Progreso</th><th>Estado</th><th>Simultáneos</th><th>Motivo</th><th>Acción</th></tr></thead>
          <tbody>
          <?php foreach ($rollouts as $ro): ?>
            <?php
              $rs = $rolloutSummaries[(int) $ro['id']] ?? ['total' => 0, 'completed' => 0, 'running' => 0, 'waiting' => 0, 'failed' => 0, 'cancelled' => 0];
              $pct = $rs['total'] > 0 ? (int) round(($rs['completed'] / $rs['total']) * 100) : 0;
            ?>
            <tr>
              <td><strong><?= e($ro['name']) ?></strong></td>
              <td><?= e($ro['release_id']) ?></td>
              <td style="min-width:150px;">
                <div class="uc-progress"><div class="uc-progress-bar" style="width:<?= $pct ?>%;"></div></div>
                <div class="uc-muted"><?= $rs['completed'] ?>/<?= $rs['total'] ?> listos · <?= $rs['running'] ?> en curso · <?= $rs['waiting'] ?> esperando<?= $rs['failed'] > 0 ? ' · ' . $rs['failed'] . ' error' : '' ?></div>
              </td>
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
      <div class="uc-filters">
        <div class="uc-field"><label>Buscar comercio o versión</label><input id="ucHistQ" type="search" placeholder="NR Kiosco, 1.4.1..."></div>
        <div class="uc-field"><label>Estado</label>
          <select id="ucHistState">
            <option value="">Todos</option>
            <option value="completed">Completada</option>
            <option value="waiting">Esperando / Programada</option>
            <option value="running">En curso</option>
            <option value="recovery_completed">Recuperada</option>
            <option value="failed">Requiere intervención</option>
            <option value="cancelled">Cancelada</option>
          </select>
        </div>
      </div>
      <div class="uc-table-wrap">
        <table class="uc-table">
          <thead><tr><th>Comercio</th><th>Versión</th><th>Fecha</th><th>Duración</th><th>Responsable</th><th>Estado</th><th>Respaldo</th><th>Acciones</th></tr></thead>
          <tbody>
          <?php foreach ($jobs as $j): ?>
            <?php
              [$lbl, $tone] = $stateLabels[$j['state']] ?? [$j['state'], 'gray'];
              $bLabel = (string) ($instByUid[(string) $j['installation_uid']]['business_label'] ?? $j['installation_uid']);
              $evList = $eventsByJob[(string) $j['job_uid']] ?? [];
              $evJson = json_encode($evList, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
              $durText = admin_uc_format_duration($j['started_at'] ?? null, $j['completed_at'] ?? null);
              $humanErr = (!empty($j['error_code']) || !empty($j['error_message'])) ? admin_uc_human_error($j['error_code'] ?? null, $j['error_message'] ?? null) : '';
              $stateCat = match ($j['state']) {
                  'completed' => 'completed',
                  'pending', 'waiting_schedule', 'waiting_cash_close', 'checking_compatibility' => 'waiting',
                  'recovery_completed' => 'recovery_completed',
                  'failed', 'intervention_required' => 'failed',
                  'cancelled' => 'cancelled',
                  default => 'running',
              };
            ?>
            <tr data-uc-hist-row
                data-search="<?= e($bLabel . ' ' . $j['installation_uid'] . ' ' . $j['target_version'] . ' ' . ($j['from_version'] ?? '')) ?>"
                data-state-cat="<?= e($stateCat) ?>">
              <td><strong><?= e($bLabel) ?></strong><div><code class="uc-uid"><?= e($j['installation_uid']) ?></code></div></td>
              <td><?= e(($j['from_version'] ?: '—') . ' → ' . $j['target_version']) ?><?php if (!empty($j['preserve_open_cash'])): ?><div class="uc-muted">Turno abierto preservado</div><?php endif; ?></td>
              <td><?= e(format_datetime($j['created_at'])) ?></td>
              <td class="uc-muted"><?= e($durText) ?></td>
              <td><?= e($j['authorized_by'] ?: '—') ?></td>
              <td>
                <span class="uc-badge uc-badge-<?= e($tone) ?>"><?= e($lbl) ?></span>
                <?php if ($humanErr !== ''): ?><div class="uc-muted"><?= e($humanErr) ?></div><?php endif; ?>
              </td>
              <td class="uc-muted"><?= e($j['backup_id'] ?: '—') ?></td>
              <td class="uc-actions-cell">
                <button type="button" class="uc-btn uc-btn-ghost uc-btn-sm"
                        data-uc-open-timeline
                        data-job-title="<?= e($bLabel . ' · ' . $j['target_version']) ?>"
                        data-job-state="<?= e($j['state']) ?>"
                        data-job-duration="<?= e($durText) ?>"
                        data-events="<?= e((string) $evJson) ?>">Ver pasos</button>
                <a class="uc-btn uc-btn-ghost uc-btn-sm" href="<?= admin_url('updates.php?download_evidence=' . rawurlencode((string) $j['job_uid'])) ?>">Evidencia</a>
                <?php if (in_array($j['state'], ['failed', 'cancelled', 'recovery_completed'], true)): ?>
                  <form method="post" style="display:inline;"><?= csrf_input() ?><input type="hidden" name="uc_action" value="retry_job"><input type="hidden" name="job_uid" value="<?= e($j['job_uid']) ?>"><button type="submit" class="uc-btn uc-btn-primary uc-btn-sm" data-uc-confirm="¿Autorizar un nuevo intento para <?= e($bLabel) ?>?">Reintentar</button></form>
                <?php endif; ?>
                <?php if (in_array($j['state'], ['pending','waiting_schedule','waiting_cash_close','downloading'], true)): ?>
                  <form method="post" style="display:inline;"><?= csrf_input() ?><input type="hidden" name="uc_action" value="cancel_job"><input type="hidden" name="job_uid" value="<?= e($j['job_uid']) ?>"><button type="submit" class="uc-btn uc-btn-danger uc-btn-sm" data-uc-confirm="¿Cancelar esta actualización?">Cancelar</button></form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if ($jobs === []): ?><tr><td colspan="8" class="uc-muted">Sin actualizaciones registradas todavía.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>
</div>

<script type="application/json" id="ucMetaData"><?= json_encode(['releases' => $releaseMetaMap, 'compat' => $compatByInstRel, 'stages' => $uxStages], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>

<!-- MODAL ACTUALIZACIÓN INDIVIDUAL -->
<div class="uc-modal" id="ucUpdateModal" role="dialog" aria-modal="true" aria-labelledby="ucUpdateModalTitle">
  <div class="uc-modal-box">
    <div class="uc-modal-head">
      <h3 id="ucUpdateModalTitle">Actualizar comercio</h3>
      <button type="button" class="uc-btn uc-btn-ghost uc-btn-sm" data-uc-close-modal>Cerrar</button>
    </div>
    <div class="uc-modal-summary">
      <div class="uc-modal-summary-head">
        <div>
          <strong id="ucModalLabel" style="font-size:16px;"></strong>
          <div><code class="uc-uid" id="ucModalUidText"></code></div>
        </div>
        <span class="uc-badge uc-badge-info" id="ucModalStatus">Actualización disponible</span>
      </div>
      <div class="uc-modal-facts">
        <div><span class="uc-muted">Versión instalada</span><strong id="ucModalCurrent">—</strong></div>
        <div><span class="uc-muted">Versión disponible</span><strong id="ucModalAvailable">—</strong></div>
        <div><span class="uc-muted">Última conexión</span><strong id="ucModalLastSeen">—</strong></div>
        <div><span class="uc-muted">Cajas abiertas</span><strong id="ucModalCashCount">—</strong></div>
      </div>
    </div>
    <form method="post" style="display:grid;gap:10px;">
      <?= csrf_input() ?>
      <input type="hidden" name="uc_action" value="create_job">
      <input type="hidden" name="installation_uid" id="ucModalInstUid">
      <div class="uc-field">
        <label>Versión a instalar</label>
        <select name="release_id" id="ucModalRelease" required>
          <?php foreach ($releases as $r): if ($r['status'] !== 'published') continue; ?>
            <option value="<?= e($r['release_id']) ?>"><?= e($r['version']) ?> · <?= e($channelLabels[$r['initial_channel']] ?? $r['initial_channel']) ?> (<?= e($r['package_type'] === 'full' ? 'Completa' : 'Incremental') ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <fieldset class="uc-radio-group">
        <legend>Momento de ejecución</legend>
        <label class="uc-radio-opt"><input type="radio" name="schedule_mode" value="now"> <span>Actualizar ahora</span></label>
        <label class="uc-radio-opt"><input type="radio" name="schedule_mode" value="after_cash_close" checked> <span>Cuando cierre la última caja</span></label>
        <label class="uc-radio-opt"><input type="radio" name="schedule_mode" value="scheduled"> <span>Programar actualización</span></label>
      </fieldset>
      <div class="uc-field" id="ucScheduleWrap" style="display:none;">
        <label>Fecha y hora programada</label>
        <input type="datetime-local" name="scheduled_for" id="ucModalScheduledFor">
      </div>
      <div class="uc-guarantees">
        <label class="uc-check-opt" id="ucOpenCashLabel">
          <input type="checkbox" name="preserve_open_cash" id="ucModalPreserveCash" value="1">
          <span>
            <strong>Conservar turno abierto</strong>
            <small class="uc-muted" id="ucModalOpenCashNote">Verificando compatibilidad...</small>
          </span>
        </label>
        <label class="uc-check-opt is-locked">
          <input type="checkbox" checked disabled>
          <span><strong>Respaldo automático obligatorio</strong><small class="uc-muted">Se crea y verifica antes de aplicar cambios.</small></span>
        </label>
        <label class="uc-check-opt is-locked">
          <input type="checkbox" checked disabled>
          <span><strong>Recuperación ante errores</strong><small class="uc-muted">Vuelve a la versión anterior si falla la verificación.</small></span>
        </label>
      </div>
      <div class="uc-release-preview" id="ucReleasePreview">
        <div><span class="uc-muted">Mantenimiento</span><strong id="ucPrevMaint">Sí</strong></div>
        <div><span class="uc-muted">Interrupción est.</span><strong id="ucPrevDowntime">—</strong></div>
        <div><span class="uc-muted">Contenido</span><strong id="ucPrevCounts">—</strong></div>
        <div><span class="uc-muted">Requisitos</span><strong id="ucPrevReqs">—</strong></div>
        <p class="uc-muted" id="ucPrevNotes" style="grid-column:1/-1;margin:4px 0 0;"></p>
      </div>
      <div style="display:flex;gap:8px;justify-content:flex-end;">
        <button type="button" class="uc-btn uc-btn-ghost" data-uc-close-modal>Cancelar</button>
        <button type="submit" class="uc-btn uc-btn-primary">Actualizar</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL REGISTRAR / VINCULAR COMERCIO -->
<div class="uc-modal" id="ucProvisionModal" role="dialog" aria-modal="true" aria-labelledby="ucProvTitle">
  <div class="uc-modal-box">
    <div class="uc-modal-head">
      <h3 id="ucProvTitle">Registrar o vincular comercio</h3>
      <button type="button" class="uc-btn uc-btn-ghost uc-btn-sm" data-uc-close-modal>Cerrar</button>
    </div>
    <form method="post" style="display:grid;gap:12px;">
      <?= csrf_input() ?>
      <input type="hidden" name="uc_action" value="provision_installation">
      <div class="uc-field">
        <label>Vincular a cliente existente (opcional)</label>
        <select name="client_id">
          <option value="0">— Sin vincular —</option>
          <?php foreach ($clientsList as $cl): ?>
            <option value="<?= (int) $cl['id'] ?>"><?= e($cl['trade_name'] ?: $cl['legal_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="uc-field"><label>Nombre visible del comercio</label><input name="business_label" required placeholder="Ej. NR Kiosco"></div>
      <div class="uc-field"><label>Identificador único de instalación</label><input name="installation_uid" required placeholder="ej. nrkiosco_web_01"></div>
      <div class="uc-grid-2">
        <div class="uc-field"><label>Modalidad</label><select name="modality"><option value="web">FLUS Web</option><option value="server">FLUS Server</option></select></div>
        <div class="uc-field"><label>Canal</label><select name="channel"><?php foreach ($channelLabels as $ck => $cl): ?><option value="<?= e($ck) ?>"><?= e($cl) ?></option><?php endforeach; ?></select></div>
      </div>
      <label style="font-size:13px;"><input type="checkbox" name="is_pilot" value="1"> Marcar como comercio piloto</label>
      <p class="uc-muted" style="margin:0;">La clave de conexión se muestra una sola vez. Guardala en un lugar seguro.</p>
      <div style="display:flex;gap:8px;justify-content:flex-end;">
        <button type="button" class="uc-btn uc-btn-ghost" data-uc-close-modal>Cancelar</button>
        <button type="submit" class="uc-btn uc-btn-primary">Registrar comercio</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL CONFIGURAR INSTALACIÓN -->
<div class="uc-modal" id="ucEditInstModal" role="dialog" aria-modal="true" aria-labelledby="ucEditInstTitle">
  <div class="uc-modal-box">
    <div class="uc-modal-head">
      <h3 id="ucEditInstTitle">Configurar comercio</h3>
      <button type="button" class="uc-btn uc-btn-ghost uc-btn-sm" data-uc-close-modal>Cerrar</button>
    </div>
    <form method="post" style="display:grid;gap:12px;">
      <?= csrf_input() ?>
      <input type="hidden" name="uc_action" value="update_installation">
      <input type="hidden" name="installation_uid" id="ucEditInstUid">
      <div class="uc-field"><label>Nombre visible</label><input name="business_label" id="ucEditInstLabel" required></div>
      <div class="uc-field">
        <label>Cliente vinculado (opcional)</label>
        <select name="client_id" id="ucEditInstClient">
          <option value="0">— Sin vincular —</option>
          <?php foreach ($clientsList as $cl): ?>
            <option value="<?= (int) $cl['id'] ?>"><?= e($cl['trade_name'] ?: $cl['legal_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="uc-field"><label>Canal</label><select name="channel" id="ucEditInstChannel"><?php foreach ($channelLabels as $ck => $cl): ?><option value="<?= e($ck) ?>"><?= e($cl) ?></option><?php endforeach; ?></select></div>
      <div style="display:flex;gap:18px;flex-wrap:wrap;font-size:13px;">
        <label><input type="checkbox" name="is_pilot" value="1" id="ucEditInstPilot"> Comercio piloto</label>
        <label><input type="checkbox" name="updates_paused" value="1" id="ucEditInstPaused"> Pausar actualizaciones</label>
      </div>
      <div style="display:flex;gap:8px;justify-content:flex-end;">
        <button type="button" class="uc-btn uc-btn-ghost" data-uc-close-modal>Cancelar</button>
        <button type="submit" class="uc-btn uc-btn-primary">Guardar cambios</button>
      </div>
    </form>
    <hr style="border:0;border-top:1px solid var(--border,#252d45);margin:16px 0;">
    <form method="post" style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
      <?= csrf_input() ?>
      <input type="hidden" name="uc_action" value="rotate_secret">
      <input type="hidden" name="installation_uid" id="ucRotateInstUid">
      <span class="uc-muted">¿Sospecha de filtración? Rotar la credencial invalida la anterior.</span>
      <button type="submit" class="uc-btn uc-btn-danger uc-btn-sm" data-uc-confirm="¿Rotar la credencial de este comercio? Tendrás que actualizar su agent.json.">Rotar credencial</button>
    </form>
  </div>
</div>

<!-- MODAL PASOS / TIMELINE -->
<div class="uc-modal" id="ucTimelineModal" role="dialog" aria-modal="true" aria-labelledby="ucTimelineTitle">
  <div class="uc-modal-box">
    <div class="uc-modal-head">
      <h3 id="ucTimelineTitle">Progreso de actualización</h3>
      <button type="button" class="uc-btn uc-btn-ghost uc-btn-sm" data-uc-close-modal>Cerrar</button>
    </div>
    <p id="ucTimelineSub" style="margin:0 0 4px;font-weight:600;"></p>
    <p class="uc-muted" id="ucTimelineDur" style="margin:0 0 12px;"></p>
    <div id="ucStagesGrid" class="uc-stages-grid"></div>
    <h4 style="margin:14px 0 8px;font-size:13px;">Registro detallado</h4>
    <ul id="ucTimelineList" class="uc-timeline"></ul>
  </div>
</div>

<!-- MODAL CREDENCIAL DE UN SOLO USO -->
<?php if ($secretOnce !== null): ?>
<div class="uc-modal is-open" id="ucSecretOnceModal" role="dialog" aria-modal="true" aria-labelledby="ucSecretTitle">
  <div class="uc-modal-box">
    <div class="uc-modal-head">
      <h3 id="ucSecretTitle"><?= e($secretOnce['title']) ?></h3>
      <button type="button" class="uc-btn uc-btn-ghost uc-btn-sm" data-uc-close-modal>Cerrar</button>
    </div>
    <p class="uc-muted" style="margin:0 0 10px;">Si el comercio ya está conectado, copiá solo la clave y reemplazá el valor de <code>install_secret</code>. Para una instalación nueva, completá la plantilla y guardala como <code>agent.json</code> fuera de la carpeta pública. <strong>La clave se muestra una sola vez.</strong></p>
    <?php
      $tplJson = json_encode([
          'environment' => 'production',
          'admin_url' => 'https://REEMPLAZAR.invalid',
          'installation_uid' => $secretOnce['installation_uid'],
          'install_secret' => $secretOnce['install_secret'],
          'channel' => $secretOnce['channel'] ?: 'pilot',
          'modality' => $secretOnce['modality'] ?: 'web',
          'approved_package_sha256' => '',
          'state_dir' => '/RUTA_PRIVADA/state',
          'keyring_path' => '/RUTA_PRIVADA/keyring.json',
          'db' => ['host' => 'localhost', 'port' => 3306, 'name' => '', 'user' => '', 'pass' => ''],
      ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    ?>
    <label for="ucSecretValue">Clave de conexión</label>
    <input id="ucSecretValue" class="uc-secret-box" style="box-sizing:border-box;margin:8px 0" readonly value="<?= e($secretOnce['install_secret']) ?>">
    <button type="button" class="uc-btn uc-btn-primary" id="ucCopyKeyBtn">Copiar solo la clave</button>
    <details><summary>Instalación nueva · completar dirección, rutas, paquete y base de datos</summary>
    <textarea aria-label="Plantilla de conexión" id="ucSecretTextarea"  class="uc-secret-box" style="box-sizing:border-box;margin:8px 0" rows="12" readonly><?= e((string) $tplJson) ?></textarea>
    <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:12px;">
      <button type="button" class="uc-btn uc-btn-primary" id="ucCopySecretBtn">Copiar plantilla de agent.json</button>
    </div></details>
    <div role="status" id="ucCopyStatus"></div>
    <div style="text-align:right">
      <button type="button" class="uc-btn uc-btn-ghost" data-uc-close-modal>Ya la guardé</button>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- MODAL CONFIRMACIÓN (sin confirm() nativo) -->
<div class="uc-modal" id="ucConfirmModal" role="dialog" aria-modal="true" aria-labelledby="ucConfirmTitle">
  <div class="uc-modal-box" style="max-width:420px;">
    <div class="uc-modal-head"><h3 id="ucConfirmTitle">Confirmar acción</h3></div>
    <p id="ucConfirmText" style="margin:0 0 16px;"></p>
    <div style="display:flex;gap:8px;justify-content:flex-end;">
      <button type="button" class="uc-btn uc-btn-ghost" data-uc-close-modal>Cancelar</button>
      <button type="button" class="uc-btn uc-btn-danger" id="ucConfirmYes">Confirmar</button>
    </div>
  </div>
</div>

<script src="<?= admin_url('assets/js/update-center.js?v=' . (is_file(__DIR__ . '/assets/js/update-center.js') ? filemtime(__DIR__ . '/assets/js/update-center.js') : time())) ?>"></script>
<?php require_once __DIR__ . '/includes/layout-footer.php'; ?>
