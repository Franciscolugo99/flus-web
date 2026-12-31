<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/update-center.php';

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$pdo = admin_db();
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$raw = $method === 'POST' ? (string) file_get_contents('php://input') : '';
$auth = admin_uc_verify_agent_request($pdo, $method, '/admin/api/update-package.php', $raw);
if (!$auth['ok']) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code((int) $auth['http']);
    echo json_encode(['ok' => false, 'error' => $auth['error']]);
    exit;
}

$inst = $auth['installation'];
$instUid = (string) $inst['installation_uid'];
if ((int) ($inst['updates_paused'] ?? 0) === 1) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'INSTALLATION_PAUSED']);
    exit;
}
// Signed, non-cacheable activation check. Bind the response to this exact job and archive.
if ($method === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $req = json_decode($raw, true);
    if (!is_array($req) || ($req['action'] ?? '') !== 'authorize_activation'
        || !is_string($req['challenge'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $req['challenge'])) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'INVALID_ACTIVATION_REQUEST']);
        exit;
    }
    $stmt = $pdo->prepare(
        "SELECT r.* FROM uc_jobs j
         JOIN uc_releases r ON r.release_id=j.release_id
         JOIN uc_installation_updates i ON i.installation_uid=j.installation_uid
         LEFT JOIN uc_rollouts ro ON ro.id=j.rollout_id
         WHERE j.installation_uid=? AND j.job_uid=? AND j.release_id=? AND j.package_sha256=?
           AND i.updates_paused=0 AND r.status='published'
           AND j.state IN ('migrating','reconciling')
           AND (j.rollout_id IS NULL OR ro.status='active') LIMIT 1"
    );
    $stmt->execute([$instUid, $req['job_uid'] ?? null, $req['release_id'] ?? null, $req['sha256'] ?? null]);
    $rel = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$rel || !admin_uc_evaluate_compatibility($inst, $rel)['compatible']) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'ACTIVATION_NOT_AUTHORIZED']);
        exit;
    }
    echo json_encode(['ok' => true, 'challenge' => $req['challenge']]);
    exit;
}
$releaseId = trim((string) ($_GET['release_id'] ?? ''));
$jobUid = trim((string) ($_GET['job_uid'] ?? ''));

$stR = $pdo->prepare('SELECT * FROM uc_releases WHERE release_id = ? LIMIT 1');
$stR->execute([$releaseId]);
$rel = $stR->fetch(PDO::FETCH_ASSOC);
if (!is_array($rel) || $rel['status'] !== 'published') {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'RELEASE_NOT_AVAILABLE_OR_REVOKED']);
    exit;
}

// Autorización explícita por instalación y canal
$compat = admin_uc_evaluate_compatibility($inst, $rel);
if (!$compat['compatible']) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'INSTALLATION_NOT_AUTHORIZED', 'reasons' => $compat['reasons']]);
    exit;
}
if ($jobUid === '') {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'JOB_REQUIRED']);
    exit;
} else {
    $stJ = $pdo->prepare('SELECT id, state FROM uc_jobs WHERE job_uid = ? AND installation_uid = ? AND release_id = ? LIMIT 1');
    $stJ->execute([$jobUid, $instUid, $releaseId]);
    $jr = $stJ->fetch(PDO::FETCH_ASSOC);
    if (!is_array($jr) || !in_array($jr['state'], ['pending','waiting_cash_close','downloading'], true)) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'JOB_NOT_AUTHORIZED']);
        exit;
    }
}

$zipPath = admin_uc_packages_dir() . '/' . basename((string) $rel['zip_filename']);
if (!is_file($zipPath)) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'PACKAGE_FILE_MISSING']);
    exit;
}

$size = (int) filesize($zipPath);
$start = 0;
$end = $size - 1;
$rangeHeader = (string) ($_SERVER['HTTP_RANGE'] ?? '');
if ($rangeHeader !== '' && preg_match('/^bytes=(\d+)-(\d*)$/', trim($rangeHeader), $rm) === 1) {
    $start = (int) $rm[1];
    $end = ($rm[2] !== '') ? min($size - 1, (int) $rm[2]) : $size - 1;
    if ($start >= $size || $start > $end) {
        http_response_code(416);
        header("Content-Range: bytes */{$size}");
        exit;
    }
    http_response_code(206);
    header("Content-Range: bytes {$start}-{$end}/{$size}");
} else {
    http_response_code(200);
}

$len = $end - $start + 1;
header('Content-Type: application/zip');
header('Accept-Ranges: bytes');
header('Content-Length: ' . $len);
header('X-Flus-Package-Sha256: ' . (string) $rel['zip_sha256']);

$fp = fopen($zipPath, 'rb');
if ($fp) {
    fseek($fp, $start);
    $rem = $len;
    while ($rem > 0 && !feof($fp)) {
        $chunk = fread($fp, min(65536, $rem));
        if ($chunk === false) {
            break;
        }
        echo $chunk;
        $rem -= strlen($chunk);
    }
    fclose($fp);
}
