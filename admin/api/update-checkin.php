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
$auth = admin_uc_verify_agent_request($pdo, 'POST', '/admin/api/update-checkin.php', $raw);
if (!$auth['ok']) {
    http_response_code((int) $auth['http']);
    echo json_encode(['ok' => false, 'error' => $auth['error']]);
    exit;
}

$inst = $auth['installation'];
$instUid = (string) $inst['installation_uid'];
$data = json_decode($raw, true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'JSON_INVALID']);
    exit;
}

// Actualizar telemetría estrictamente técnica (sin PII ni datos comerciales)
$capsJson = null;
if (isset($data['agent_capabilities']) && is_array($data['agent_capabilities'])) {
    $capsNorm = [
        'supports_open_cash_files_only' => !empty($data['agent_capabilities']['supports_open_cash_files_only']),
        'supports_open_cash_compat_migrations' => !empty($data['agent_capabilities']['supports_open_cash_compat_migrations']),
        'supports_dynamic_job_auth' => !empty($data['agent_capabilities']['supports_dynamic_job_auth']),
        'max_protocol_minor' => max(0, (int) ($data['agent_capabilities']['max_protocol_minor'] ?? 0)),
    ];
    $capsJson = json_encode($capsNorm, JSON_UNESCAPED_SLASHES);
}
$pdo->prepare(
    'UPDATE uc_installation_updates SET
        commercial_version = ?, engine_version = ?, engine_build = ?, client_version = ?,
        sw_cache_version = ?, agent_version = ?, agent_capabilities_json = COALESCE(?, agent_capabilities_json),
        schema_provenance = ?, schema_version = ?,
        table_count = ?, trigger_count = ?, php_version = ?, mariadb_version = ?,
        open_cash_sessions = ?, disk_free_bytes = ?, last_backup_status = ?,
        last_checkin_at = NOW(), last_backup_at = COALESCE(?, last_backup_at),
        last_update_at = COALESCE(?, last_update_at)
     WHERE installation_uid = ?'
)->execute([
    substr((string) ($data['commercial_version'] ?? ''), 0, 60) ?: null,
    substr((string) ($data['engine_version'] ?? ''), 0, 40) ?: null,
    substr((string) ($data['engine_build'] ?? ''), 0, 60) ?: null,
    substr((string) ($data['client_version'] ?? ''), 0, 60) ?: null,
    substr((string) ($data['sw_cache_version'] ?? ''), 0, 120) ?: null,
    substr((string) ($data['agent_version'] ?? ''), 0, 40) ?: null,
    $capsJson,
    substr((string) ($data['schema_provenance'] ?? ''), 0, 60) ?: null,
    substr((string) ($data['schema_version'] ?? ''), 0, 120) ?: null,
    max(0, (int) ($data['table_count'] ?? 0)),
    max(0, (int) ($data['trigger_count'] ?? 0)),
    substr((string) ($data['php_version'] ?? ''), 0, 40) ?: null,
    substr((string) ($data['mariadb_version'] ?? ''), 0, 80) ?: null,
    max(0, (int) ($data['open_cash_sessions'] ?? 0)),
    max(0, (int) ($data['disk_free_bytes'] ?? 0)),
    substr((string) ($data['last_backup_status'] ?? 'unknown'), 0, 30),
    !empty($data['last_backup_at']) ? date('Y-m-d H:i:s', strtotime((string) $data['last_backup_at'])) : null,
    !empty($data['last_update_at']) ? date('Y-m-d H:i:s', strtotime((string) $data['last_update_at'])) : null,
    $instUid,
]);

// Re-evaluar compatibilidad con la última versión compatible del canal
$stI = $pdo->prepare('SELECT * FROM uc_installation_updates WHERE installation_uid = ? LIMIT 1');
$stI->execute([$instUid]);
$freshInst = $stI->fetch(PDO::FETCH_ASSOC);

$latest = null;
$latestNotes = null;
$compatStatus = 'up_to_date';
$compatNote = null;
$rels = $pdo->query("SELECT * FROM uc_releases WHERE status = 'published' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
foreach ($rels as $rel) {
    $c = admin_uc_evaluate_compatibility($freshInst, $rel);
    if ($c['compatible'] && $c['is_upgrade']) {
        $latest = (string) $rel['version'];
        $latestNotes = (string) ($rel['release_notes'] ?? '');
        $compatStatus = 'compatible';
        $compatNote = $c['open_cash_warning'] ? 'Turno de caja abierto' : null;
        break;
    }
    if (!$c['compatible'] && $c['is_upgrade'] && $compatStatus === 'up_to_date') {
        $compatStatus = 'incompatible';
        $compatNote = implode('; ', $c['reasons']);
    }
}
$pdo->prepare('UPDATE uc_installation_updates SET compatibility_status = ?, compatibility_note = ? WHERE installation_uid = ?')
    ->execute([$compatStatus, $compatNote !== null ? substr($compatNote, 0, 255) : null, $instUid]);

$revoked = $pdo->query("SELECT release_id FROM uc_releases WHERE status = 'revoked'")->fetchAll(PDO::FETCH_COLUMN);
$currentJobStatus = null;
$reportedJobUid = trim((string) ($data['current_job_uid'] ?? ''));
if ($reportedJobUid !== '') {
    $stCur = $pdo->prepare('SELECT state FROM uc_jobs WHERE job_uid = ? AND installation_uid = ? LIMIT 1');
    $stCur->execute([$reportedJobUid, $instUid]);
    $curVal = $stCur->fetchColumn();
    if ($curVal !== false) {
        $currentJobStatus = (string) $curVal;
    }
}
$job = admin_uc_claim_job_for_installation($pdo, $instUid);

echo json_encode([
    'ok' => true,
    'protocol' => 'flus-update-center/2',
    'protocol_minor' => 1,
    'latest_version' => $latest,
    'latest_release_notes' => $latestNotes,
    'compatibility_status' => $compatStatus,
    'revoked_releases' => array_values(array_map('strval', $revoked)),
    'current_job_status' => $currentJobStatus,
    'job' => $job,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
