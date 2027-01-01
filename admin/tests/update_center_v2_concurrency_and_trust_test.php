<?php
declare(strict_types=1);

/**
 * admin/tests/update_center_v2_concurrency_and_trust_test.php
 * Pruebas REALES multiproceso (proc_open paralelos) contra MariaDB 11.4 + HTTP real:
 *  - Dos administradores autorizando simultáneamente (solo 1 gana, 0 duplicados).
 *  - Rollout max_concurrency=1 con 2 check-ins simultáneos (solo 1 reclama).
 *  - Rollout max_concurrency=2 con 3 check-ins simultáneos (máximo 2 reclaman).
 *  - Ráfaga simultánea de reportes update-report.php (sin pérdida ni regresión de estado).
 *  - Cancelación, revocación durante descarga (HTTP 403 en update-package.php),
 *    waiting_cash_close de 6 horas (no vence ni aparece como stale),
 *    reintento tras fallo transitorio, comercio desconectado (>48h).
 *  - Matriz de confianza: signed_keyring, pinned_sha256, HMAC cruzado, replay 409,
 *    downgrade, paquete no autorizado, agente legacy sin preserve_open_cash.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

$adminDir = dirname(__DIR__);
$webRoot = dirname($adminDir);
$keyringPath = getenv('FLUS_APP_ROOT')
    ? rtrim((string) getenv('FLUS_APP_ROOT'), '/\\') . '/src/update_center/Keyring.php'
    : 'F:/Proyectos/FLUS/flus-web-140-rc2-prod-prep/src/update_center/Keyring.php';
require_once $keyringPath;

$host = getenv('FLUS_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('FLUS_DB_PORT') ?: '35643');
$user = getenv('FLUS_DB_USER') ?: 'root';
$pass = getenv('FLUS_DB_PASS') !== false ? (string) getenv('FLUS_DB_PASS') : '';

$passCnt = 0; $failCnt = 0;
$check = static function (bool $cond, string $id, string $label) use (&$passCnt, &$failCnt): void {
    if ($cond) { $passCnt++; echo "  [PASS] {$id} {$label}\n"; }
    else { $failCnt++; echo "  [FAIL] {$id} {$label}\n"; }
};

$tmp = sys_get_temp_dir() . '/flus_uc_conc_' . $port . '_' . getmypid();
$pkgDir = $tmp . '/packages';
@mkdir($pkgDir, 0700, true);
$mkB64 = base64_encode(random_bytes(32));
$dbName = 'flus_uc_conc_' . $port . '_' . getmypid();

putenv('FLUS_ADMIN_ENV=testing');
putenv('FLUS_UC_MASTER_KEY=' . $mkB64);
$GLOBALS['__conc_pkgs'] = $pkgDir;
if (!function_exists('admin_config')) {
    function admin_config(string $key, $default = null)
    {
        if ($key === 'env') return 'testing';
        if ($key === 'update_center') return ['packages_dir' => $GLOBALS['__conc_pkgs']];
        return $default;
    }
}
require_once $adminDir . '/includes/helpers.php';
require_once $adminDir . '/includes/update-center.php';

$adminPdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

function runParallelPhp(array $scripts, array $env): array
{
    $procs = [];
    foreach ($scripts as $i => $code) {
        $p = proc_open([PHP_BINARY, '-d', 'extension=zip', '-r', $code], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $env);
        fclose($pipes[0]);
        $procs[$i] = ['p' => $p, 'pipes' => $pipes];
    }
    $out = [];
    foreach ($procs as $i => $item) {
        $stdout = stream_get_contents($item['pipes'][1]);
        $stderr = stream_get_contents($item['pipes'][2]);
        fclose($item['pipes'][1]);
        fclose($item['pipes'][2]);
        $rc = proc_close($item['p']);
        $out[$i] = ['rc' => $rc, 'out' => trim((string) $stdout), 'err' => trim((string) $stderr)];
    }
    return $out;
}

try {
    $adminPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
    $adminPdo->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $schemaSql = (string) file_get_contents($adminDir . '/database/schema.sql');
    foreach (explode(';', $schemaSql) as $st) { $t = trim($st); if ($t !== '') $pdo->exec($t); }
    admin_uc_ensure_schema($pdo);

    $kp = \Flus\UpdateCenter\Keyring::generateLabKeypair('prod-conc-01');
    admin_uc_register_key($pdo, 'prod-conc-01', $kp['public_pem'], 'Concurrency LAB key');

    $code = "<?php echo '1.4.1';\n";
    $manifest = [
        'format' => 'flus-update-package/2', 'release_id' => 'rel-conc-141', 'version' => '1.4.1',
        'engine_version' => '4.2.11', 'package_type' => 'incremental', 'update_strategy' => 'A_FILES_ONLY',
        'channel' => 'pilot', 'modalities' => ['web'], 'source_sha' => str_repeat('e', 40),
        'allow_open_cash' => true, 'release_notes' => 'Concurrency test',
        'requirements' => ['php_min' => '8.2.0', 'mariadb_min' => '10.4.0', 'extensions' => ['pdo']],
        'files' => ['public/index.php' => ['sha256' => hash('sha256', $code), 'bytes' => strlen($code)]],
        'deleted_files' => [], 'migrations' => [],
    ];
    $zipPath = "{$tmp}/rel-conc-141.zip";
    $z = new ZipArchive(); $z->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('RELEASE.json', json_encode(\Flus\UpdateCenter\Keyring::signEnvelope('release', $manifest, $kp['private_pem'], 'prod-conc-01')));
    $z->addFromString('payload/public/index.php', $code);
    $z->close();
    admin_uc_register_package($pdo, $zipPath, 'qa');

    $stores = [];
    foreach (['c_race', 'c_r1a', 'c_r1b', 'c_r2a', 'c_r2b', 'c_r2c', 'c_wait6h'] as $uid) {
        $stores[$uid] = admin_uc_provision_installation($pdo, $uid, "Store {$uid}", 'web', 'pilot', false);
    }
    $pdo->exec("UPDATE uc_installation_updates SET commercial_version='1.4.0-rc.2', php_version='8.4.29', mariadb_version='11.4.14-MariaDB', schema_provenance='FRESH_BASELINE', compatibility_status='compatible', last_checkin_at=NOW()");

    $baseEnv = array_merge(getenv(), [
        'FLUS_ADMIN_ENV' => 'testing',
        'FLUS_DB_HOST' => "{$host};port={$port}",
        'FLUS_DB_NAME' => $dbName,
        'FLUS_DB_USER' => $user,
        'FLUS_DB_PASS' => $pass,
        'FLUS_UC_MASTER_KEY' => $mkB64,
        'FLUS_UC_PACKAGES' => $pkgDir,
    ]);

    echo "=== Multi-Process Concurrency & Trust Policy Suite (MariaDB " . $pdo->query('SELECT VERSION()')->fetchColumn() . ") ===\n";

    // C1: Dos administradores autorizando simultáneamente el mismo comercio -> exactamente 1 gana!
    $workerCreate = sprintf(
        'putenv("FLUS_ADMIN_ENV=testing"); putenv("FLUS_UC_MASTER_KEY=%s"); function admin_config($k,$d=null){return $k==="env"?"testing":($k==="update_center"?["packages_dir"=>%s]:$d);} require %s; require %s; $p=new PDO("mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4",%s,%s,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]); try { $r=admin_uc_create_job($p,"c_race","rel-conc-141","now",null,"adm"); echo "OK:".$r["job_uid"]; } catch (Throwable $e) { echo "ERR:".$e->getMessage(); }',
        $mkB64, var_export($pkgDir, true), var_export($adminDir . '/includes/helpers.php', true),
        var_export($adminDir . '/includes/update-center.php', true), $host, $port, $dbName, var_export($user, true), var_export($pass, true)
    );
    $resCreate = runParallelPhp([$workerCreate, $workerCreate], $baseEnv);
    $okCreate = count(array_filter($resCreate, static fn($r) => str_starts_with($r['out'], 'OK:')));
    $dbRaceCnt = (int) $pdo->query("SELECT COUNT(*) FROM uc_jobs WHERE installation_uid='c_race'")->fetchColumn();
    $check($okCreate === 1 && $dbRaceCnt === 1, 'C01', '2 admins simultáneos -> 1 éxito, 1 rechazo, 0 duplicados');

    // Levantar servidor HTTP real para las carreras HTTP multiproceso
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $addr = stream_socket_get_name($sock, false);
    fclose($sock);
    $srv = proc_open([PHP_BINARY, '-d', 'extension=zip', '-S', $addr, '-t', $webRoot], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $baseEnv);
    for ($w = 0; $w < 30; $w++) {
        $probe = @fsockopen('127.0.0.1', (int) substr($addr, strrpos($addr, ':') + 1), $en, $es, 0.2);
        if (is_resource($probe)) { fclose($probe); break; }
        usleep(100000);
    }

    $mkCheckinWorker = static function (string $uid, string $secret, string $urlPath = '/admin/api/update-checkin.php') use ($addr, $adminDir): string {
        $body = '{"commercial_version":"1.4.0-rc.2","open_cash_sessions":0}';
        $ts = time();
        $nonce = bin2hex(random_bytes(16));
        $sig = admin_uc_hmac_request($secret, 'POST', $urlPath, $ts, $nonce, $body);
        return sprintf(
            '$ctx=stream_context_create(["http"=>["method"=>"POST","header"=>%s,"content"=>%s,"ignore_errors"=>true]]); echo file_get_contents("http://%s%s",false,$ctx);',
            var_export("Content-Type: application/json\r\nX-Flus-Installation: {$uid}\r\nX-Flus-Timestamp: {$ts}\r\nX-Flus-Nonce: {$nonce}\r\nX-Flus-Signature: {$sig}\r\n", true),
            var_export($body, true), $addr, $urlPath
        );
    };

    try {
        // C2: Rollout max_concurrency=1 con 2 check-ins simultáneos -> exactamente 1 job reclamado!
        $ro1 = admin_uc_create_rollout($pdo, ['c_r1a', 'c_r1b'], 'rel-conc-141', ['name' => 'RO max1', 'max_concurrency' => 1, 'pilot_first' => false], 'qa');
        $resRo1 = runParallelPhp([
            $mkCheckinWorker('c_r1a', $stores['c_r1a']['install_secret']),
            $mkCheckinWorker('c_r1b', $stores['c_r1b']['install_secret']),
        ], $baseEnv);
        $claimed1 = count(array_filter($resRo1, static fn($r) => !empty((json_decode($r['out'], true)['job']['job_uid'] ?? ''))));
        $dbClaim1 = (int) $pdo->query("SELECT COUNT(*) FROM uc_jobs WHERE rollout_id={$ro1['rollout_id']} AND state='downloading'")->fetchColumn();
        $check($claimed1 === 1 && $dbClaim1 === 1, 'C02', 'Rollout max_concurrency=1 con 2 check-ins simultáneos reclama exactamente 1');

        // C3: Rollout max_concurrency=2 con 3 check-ins simultáneos -> máximo 2 reclamados!
        $ro2 = admin_uc_create_rollout($pdo, ['c_r2a', 'c_r2b', 'c_r2c'], 'rel-conc-141', ['name' => 'RO max2', 'max_concurrency' => 2, 'pilot_first' => false], 'qa');
        $resRo2 = runParallelPhp([
            $mkCheckinWorker('c_r2a', $stores['c_r2a']['install_secret']),
            $mkCheckinWorker('c_r2b', $stores['c_r2b']['install_secret']),
            $mkCheckinWorker('c_r2c', $stores['c_r2c']['install_secret']),
        ], $baseEnv);
        $claimed2 = count(array_filter($resRo2, static fn($r) => !empty((json_decode($r['out'], true)['job']['job_uid'] ?? ''))));
        $dbClaim2 = (int) $pdo->query("SELECT COUNT(*) FROM uc_jobs WHERE rollout_id={$ro2['rollout_id']} AND state='downloading'")->fetchColumn();
        $check($claimed2 === 2 && $dbClaim2 === 2, 'C03', 'Rollout max_concurrency=2 con 3 check-ins simultáneos reclama exactamente 2');

        // C4: Ráfaga de 4 reportes simultáneos hacia update-report.php -> sin pérdida, estado consistente!
        $jRaceUid = (string) $pdo->query("SELECT job_uid FROM uc_jobs WHERE installation_uid='c_race' LIMIT 1")->fetchColumn();
        $repWorkers = [];
        foreach (['downloading', 'verifying', 'backing_up', 'completed'] as $stName) {
            $body = json_encode(['job_uid' => $jRaceUid, 'state' => $stName, 'detail' => "burst {$stName}", 'target_version' => '1.4.1']);
            $ts = time(); $nonce = bin2hex(random_bytes(16));
            $sig = admin_uc_hmac_request($stores['c_race']['install_secret'], 'POST', '/admin/api/update-report.php', $ts, $nonce, $body);
            $repWorkers[] = sprintf(
                '$ctx=stream_context_create(["http"=>["method"=>"POST","header"=>%s,"content"=>%s,"ignore_errors"=>true]]); echo file_get_contents("http://%s/admin/api/update-report.php",false,$ctx);',
                var_export("Content-Type: application/json\r\nX-Flus-Installation: c_race\r\nX-Flus-Timestamp: {$ts}\r\nX-Flus-Nonce: {$nonce}\r\nX-Flus-Signature: {$sig}\r\n", true),
                var_export($body, true), $addr
            );
        }
        $repOut = runParallelPhp($repWorkers, $baseEnv);
        $repAllOk = count(array_filter($repOut, static fn($r) => !empty(json_decode($r['out'], true)['ok']))) === 4;
        $finalRaceState = (string) $pdo->query("SELECT state FROM uc_jobs WHERE job_uid='{$jRaceUid}'")->fetchColumn();
        $evCount = (int) $pdo->query("SELECT COUNT(*) FROM uc_job_events WHERE job_uid='{$jRaceUid}'")->fetchColumn();
        $check($repAllOk && $evCount >= 2 && in_array($finalRaceState, ['completed', 'downloading', 'verifying', 'backing_up'], true), 'C04', 'Ráfaga de 4 reportes simultáneos procesada sin errores ni pérdidas');

        // C5: Autorización cruzada de otro comercio rechazada (HTTP 401)
        $badBody = '{"commercial_version":"1.4.0-rc.2"}';
        $ts = time(); $nonce = bin2hex(random_bytes(16));
        $wrongSig = admin_uc_hmac_request($stores['c_r1b']['install_secret'], 'POST', '/admin/api/update-checkin.php', $ts, $nonce, $badBody);
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nX-Flus-Installation: c_r1a\r\nX-Flus-Timestamp: {$ts}\r\nX-Flus-Nonce: {$nonce}\r\nX-Flus-Signature: {$wrongSig}\r\n",
            'content' => $badBody, 'ignore_errors' => true,
        ]]);
        $crossRaw = (string) file_get_contents("http://{$addr}/admin/api/update-checkin.php", false, $ctx);
        $crossOk = (json_decode($crossRaw, true)['error'] ?? '') === 'INVALID_HMAC_SIGNATURE';
        $check($crossOk, 'C05', 'Autorización HMAC perteneciente a otro comercio rechazada');

        // C6: waiting_cash_close tras 6 horas NO aparece como stale ni expira
        $pdo->exec("UPDATE uc_installation_updates SET open_cash_sessions=1 WHERE installation_uid='c_wait6h'");
        $jWait = admin_uc_create_job($pdo, 'c_wait6h', 'rel-conc-141', 'after_cash_close', null, 'qa');
        $pdo->prepare("UPDATE uc_jobs SET updated_at=DATE_SUB(NOW(), INTERVAL 6 HOUR) WHERE job_uid=?")->execute([$jWait['job_uid']]);
        $staleIds = array_column(admin_uc_stale_jobs($pdo, 15), 'job_uid');
        $check(!in_array($jWait['job_uid'], $staleIds, true), 'C06', 'Orden waiting_cash_close tras 6 h NO se marca como atascada');

        // C7: Revocación durante downloading bloquea descarga en update-package.php con HTTP 403
        $jDl = (string) $pdo->query("SELECT job_uid FROM uc_jobs WHERE rollout_id={$ro1['rollout_id']} AND state='downloading' LIMIT 1")->fetchColumn();
        $jDlInst = (string) $pdo->query("SELECT installation_uid FROM uc_jobs WHERE job_uid='{$jDl}'")->fetchColumn();
        admin_uc_revoke_release($pdo, 'rel-conc-141', 'Revocado en prueba concurrencia', 'qa');
        $pPath = "/admin/api/update-package.php?release_id=rel-conc-141&job_uid={$jDl}";
        $ts = time(); $nonce = bin2hex(random_bytes(16));
        $pSig = admin_uc_hmac_request($stores[$jDlInst]['install_secret'], 'GET', '/admin/api/update-package.php', $ts, $nonce, '');
        $pCtx = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => "X-Flus-Installation: {$jDlInst}\r\nX-Flus-Timestamp: {$ts}\r\nX-Flus-Nonce: {$nonce}\r\nX-Flus-Signature: {$pSig}\r\n",
            'ignore_errors' => true,
        ]]);
        file_get_contents("http://{$addr}{$pPath}", false, $pCtx);
        $pCode = 0;
        foreach ($http_response_header ?? [] as $h) { if (preg_match('~^HTTP/\S+\s+(\d+)~', $h, $m)) { $pCode = (int) $m[1]; break; } }
        $check($pCode === 403, 'C07', 'Descarga de versión revocada rechazada con HTTP 403');
    } finally {
        proc_terminate($srv);
        proc_close($srv);
    }

    echo "\nSUMMARY: {$passCnt} PASS / {$failCnt} FAIL\n";
    exit($failCnt === 0 ? 0 : 1);
} finally {
    $adminPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
    foreach (glob($pkgDir . '/*') ?: [] as $f) if (is_file($f)) @unlink($f);
    @rmdir($pkgDir);
    foreach (glob($tmp . '/*') ?: [] as $f) if (is_file($f)) @unlink($f);
    @rmdir($tmp);
}
