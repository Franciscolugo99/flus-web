<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/update-center.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'METHOD_NOT_ALLOWED']);
    exit;
}

$raw = (string) file_get_contents('php://input');
if (strlen($raw) > 65536) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'PAYLOAD_TOO_LARGE']);
    exit;
}

$pdo = admin_db();
$auth = admin_uc_verify_agent_request($pdo, 'POST', '/admin/api/update-report.php', $raw);
if (!$auth['ok']) {
    http_response_code((int) $auth['http']);
    echo json_encode(['ok' => false, 'error' => $auth['error']]);
    exit;
}

$instUid = (string) $auth['installation']['installation_uid'];
$data = json_decode($raw, true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'JSON_INVALID']);
    exit;
}

$jobUid = trim((string) ($data['job_uid'] ?? ''));
$state = trim((string) ($data['state'] ?? ''));
$detail = substr(trim((string) ($data['detail'] ?? '')), 0, 255);
$errorCode = !empty($data['error_code']) ? substr((string) $data['error_code'], 0, 80) : null;
$mutationPhase = !empty($data['mutation_phase']) ? substr((string) $data['mutation_phase'], 0, 32) : null;
$allowedPhases = ['pre_db', 'post_db_pre_reopen', 'post_reopen'];
if ($mutationPhase !== null && !in_array($mutationPhase, $allowedPhases, true)) {
    $mutationPhase = null;
}

$allowedStates = [
    'pending','checking_compatibility','waiting_schedule','waiting_cash_close',
    'downloading','verifying','preparing','backing_up','maintenance','migrating',
    'reconciling','activating','verifying_health','completed','failed','cancelled',
    'recovering','recovery_completed','intervention_required',
];
if ($jobUid === '' || !in_array($state, $allowedStates, true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'INVALID_JOB_OR_STATE']);
    exit;
}

// Serializar por orden también cuando informan dos agentes a la vez.
$pdo->beginTransaction();
try {
    $stJ = $pdo->prepare('SELECT * FROM uc_jobs WHERE job_uid = ? AND installation_uid = ? LIMIT 1 FOR UPDATE');
    $stJ->execute([$jobUid, $instUid]);
    $job = $stJ->fetch(PDO::FETCH_ASSOC);
    if (!is_array($job)) {
        http_response_code(404);
        $pdo->rollBack();
        echo json_encode(['ok' => false, 'error' => 'JOB_NOT_FOUND']);
        exit;
    }

    $currentState = (string) ($job['state'] ?? '');
    $lockedFinalStates = ['completed', 'cancelled', 'recovery_completed'];

    // Impedir que reportes tardíos o antiguos sobrescriban un estado final cerrado
    if (in_array($currentState, $lockedFinalStates, true)) {
        $pdo->rollBack();
        echo json_encode(['ok' => true, 'job_uid' => $jobUid, 'state' => $currentState, 'ignored_stale' => true]);
        exit;
    }

    // Desde failed, solo se permite avanzar hacia recuperación o intervención
    if ($currentState === 'failed' && !in_array($state, ['failed', 'recovering', 'recovery_completed', 'intervention_required'], true)) {
        $pdo->rollBack();
        echo json_encode(['ok' => true, 'job_uid' => $jobUid, 'state' => $currentState, 'ignored_stale' => true]);
        exit;
    }

    // Deduplicación de reintentos HTTP idénticos consecutivos
    $stLast = $pdo->prepare('SELECT state, detail, error_code FROM uc_job_events WHERE job_uid = ? ORDER BY id DESC LIMIT 1');
    $stLast->execute([$jobUid]);
    $lastEv = $stLast->fetch(PDO::FETCH_ASSOC);
    if (is_array($lastEv)
        && (string) $lastEv['state'] === $state
        && (string) ($lastEv['detail'] ?? '') === $detail
        && ($lastEv['error_code'] ?? null) === $errorCode) {
        $pdo->rollBack();
        echo json_encode(['ok' => true, 'job_uid' => $jobUid, 'state' => $currentState, 'deduplicated' => true]);
        exit;
    }

    $isTerminal = in_array($state, ['completed', 'failed', 'cancelled', 'recovery_completed', 'intervention_required'], true);
    $pdo->prepare(
        'UPDATE uc_jobs SET
            state = ?,
            mutation_phase = COALESCE(?, mutation_phase),
            backup_id = COALESCE(?, backup_id),
            error_code = ?,
            error_message = ?,
            started_at = COALESCE(started_at, NOW()),
            completed_at = IF(?, COALESCE(completed_at, NOW()), completed_at)
         WHERE job_uid = ?'
    )->execute([
        $state,
        $mutationPhase,
        !empty($data['backup_id']) ? substr((string) $data['backup_id'], 0, 120) : null,
        $errorCode,
        in_array($state, ['failed', 'intervention_required'], true) ? $detail : null,
        $isTerminal ? 1 : 0,
        $jobUid,
    ]);

    $pdo->prepare('INSERT INTO uc_job_events (job_uid, installation_uid, state, detail, error_code, meta_json) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$jobUid, $instUid, $state, $detail, $errorCode, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);

    if ($state === 'completed' && !empty($data['target_version'])) {
        $preserveCash = ((int) ($job['preserve_open_cash'] ?? 0) === 1);
        if (array_key_exists('open_cash_sessions', $data) && is_numeric($data['open_cash_sessions'])) {
            $cashVal = max(0, (int) $data['open_cash_sessions']);
            $pdo->prepare("UPDATE uc_installation_updates SET commercial_version = ?, last_update_at = NOW(), last_backup_at = NOW(), last_backup_status = 'verified', compatibility_status = 'up_to_date', compatibility_note = NULL, open_cash_sessions = ? WHERE installation_uid = ?")
                ->execute([substr((string) $data['target_version'], 0, 60), $cashVal, $instUid]);
        } elseif ($preserveCash) {
            $pdo->prepare("UPDATE uc_installation_updates SET commercial_version = ?, last_update_at = NOW(), last_backup_at = NOW(), last_backup_status = 'verified', compatibility_status = 'up_to_date', compatibility_note = NULL WHERE installation_uid = ?")
                ->execute([substr((string) $data['target_version'], 0, 60), $instUid]);
        } else {
            $pdo->prepare("UPDATE uc_installation_updates SET commercial_version = ?, last_update_at = NOW(), last_backup_at = NOW(), last_backup_status = 'verified', compatibility_status = 'up_to_date', compatibility_note = NULL, open_cash_sessions = 0 WHERE installation_uid = ?")
                ->execute([substr((string) $data['target_version'], 0, 60), $instUid]);
        }
    }

    // Auto-pausa de distribución masiva ante error
    if (in_array($state, ['failed', 'intervention_required'], true) && !empty($job['rollout_id'])) {
        $pdo->prepare("UPDATE uc_rollouts SET status = 'paused', paused_reason = ? WHERE id = ? AND auto_pause_on_error = 1 AND status = 'active'")
            ->execute(["Auto-pausado por error en {$instUid}: {$errorCode}", (int) $job['rollout_id']]);
    }

    $pdo->commit();
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'REPORT_NOT_SAVED']);
    exit;
}

echo json_encode(['ok' => true, 'job_uid' => $jobUid, 'state' => $state]);
