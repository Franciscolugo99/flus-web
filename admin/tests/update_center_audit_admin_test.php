<?php
declare(strict_types=1);

/**
 * admin/tests/update_center_audit_admin_test.php
 * Pruebas independientes de seguridad, estados y recuperación en FLUS Admin.
 *
 * Uso:
 *   FLUS_DB_HOST=127.0.0.1 FLUS_DB_PORT=35670 php -d extension=zip admin/tests/update_center_audit_admin_test.php
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

putenv('FLUS_ADMIN_ENV=testing');
putenv('FLUS_UC_MASTER_KEY=' . base64_encode(random_bytes(32)));
$adminDir = dirname(__DIR__);
require_once $adminDir . '/includes/helpers.php';
require_once $adminDir . '/includes/update-center.php';
$appCandidates = array_filter([
    getenv('FLUS_APP_ROOT') ?: null,
    dirname($adminDir, 2) . '/flus-uc-audit-app',
    dirname($adminDir, 2) . '/flus-web-app',
]);
$keyringPath = null;
foreach ($appCandidates as $cand) {
    $try = rtrim((string)$cand, "/\\") . '/src/update_center/Keyring.php';
    if (is_file($try)) {
        $keyringPath = $try;
        break;
    }
}
if ($keyringPath === null) {
    fwrite(STDERR, "Keyring.php not found. Set FLUS_APP_ROOT to the flus-web-app root directory.\n");
    exit(2);
}
require_once $keyringPath;

if (!function_exists('admin_config')) {
    function admin_config(string $key, $default = null)
    {
        if ($key === 'env') return 'testing';
        if ($key === 'update_center') return ['packages_dir' => $GLOBALS['__uc_aud_pkgs']];
        return $default;
    }
}

$host = getenv('FLUS_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('FLUS_DB_PORT') ?: '35670');
$user = getenv('FLUS_DB_USER') ?: 'root';
$pass = getenv('FLUS_DB_PASS') !== false ? (string) getenv('FLUS_DB_PASS') : '';

$passCnt = 0; $failCnt = 0;
$check = static function (bool $cond, string $id, string $label) use (&$passCnt, &$failCnt): void {
    if ($cond) { $passCnt++; echo "  [PASS] {$id} {$label}\n"; }
    else { $failCnt++; echo "  [FAIL] {$id} {$label}\n"; }
};

$tmp = sys_get_temp_dir() . '/flus_uc_adm_aud_' . $port . '_' . getmypid();
@mkdir($tmp, 0700, true);
$GLOBALS['__uc_aud_pkgs'] = $tmp;
$dbName = 'flus_uc_adm_aud_' . $port . '_' . getmypid();
$adminPdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

try {
    $adminPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
    $adminPdo->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    // Cargar schema real de clientes/licencias/pagos para comprobar que no se alteran
    $schemaSql = (string) file_get_contents($adminDir . '/database/schema.sql');
    foreach (explode(';', $schemaSql) as $st) {
        $t = trim($st);
        if ($t !== '') $pdo->exec($t);
    }
    $pdo->exec("INSERT INTO clients (legal_name, trade_name, status) VALUES ('Cliente Prueba SA','Kiosco Prueba','activo')");
    $clientId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO licenses (client_id, license_key, status, starts_at, expires_at, plan_type) VALUES ({$clientId}, 'LIC-TEST-001', 'activa', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY), 'mensual')");
    $pdo->exec("INSERT INTO payments (client_id, paid_at, period_from, period_to, amount, method) VALUES ({$clientId}, CURDATE(), CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY), 25000.00, 'transferencia')");

    admin_uc_ensure_schema($pdo);
    $mdbVer = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
    echo "=== FLUS Admin Independent Audit Suite (MariaDB {$mdbVer}, port={$port}) ===\n";

    $kp = \Flus\UpdateCenter\Keyring::generateLabKeypair('adm-aud-key');
    admin_uc_register_key($pdo, 'adm-aud-key', $kp['public_pem'], 'Audit test');

    $makeZip = static function (string $path, array $entries, array $manifest) use ($kp): void {
        $env = \Flus\UpdateCenter\Keyring::signEnvelope('release', $manifest, $kp['private_pem'], 'adm-aud-key');
        $z = new ZipArchive();
        $z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $z->addFromString('RELEASE.json', json_encode($env));
        foreach ($entries as $name => $bytes) {
            $z->addFromString($name, $bytes);
        }
        $z->close();
    };

    $okCode = "<?php echo 'ok';\n";
    $okZip = "{$tmp}/rel-aud-141.zip";
    $makeZip($okZip, ['payload/public/index.php' => $okCode], [
        'format' => 'flus-update-package/2',
        'release_id' => 'rel-aud-141',
        'version' => '1.4.1-lab.1',
        'engine_version' => '4.2.11',
        'package_type' => 'incremental',
        'update_strategy' => 'A_FILES_ONLY',
        'channel' => 'lab',
        'modalities' => ['web'],
        'source_sha' => str_repeat('a', 40),
        'allow_open_cash' => true,
        'requirements' => ['php_min' => '8.2.0', 'mariadb_min' => '10.4.0', 'extensions' => ['pdo']],
        'files' => ['public/index.php' => ['sha256' => hash('sha256', $okCode), 'bytes' => strlen($okCode)]],
        'deleted_files' => [],
        'migrations' => [],
    ]);
    $reg = admin_uc_register_package($pdo, $okZip, 'auditor');
    $check(!empty($reg['ok']), 'ADMA1', 'Paquete válido registrado');

    // Paquetes maliciosos rechazados en Admin (config.php y path traversal)
    $badCfgZip = "{$tmp}/bad-cfg.zip";
    $makeZip($badCfgZip, ['payload/src/config.php' => '<?php // evil'], [
        'format' => 'flus-update-package/2', 'release_id' => 'rel-bad-1', 'version' => '1.4.2-lab.1',
        'channel' => 'lab', 'modalities' => ['web'], 'source_sha' => str_repeat('b', 40),
        'files' => ['src/config.php' => ['sha256' => hash('sha256', '<?php // evil'), 'bytes' => 13]], 'migrations' => [],
    ]);
    $rejCfg = false;
    try { admin_uc_register_package($pdo, $badCfgZip, 'auditor'); } catch (RuntimeException $e) { $rejCfg = true; }
    $check($rejCfg, 'ADMA2', 'Admin rechaza paquete que intenta sobrescribir src/config.php');

    $badTravZip = "{$tmp}/bad-trav.zip";
    $makeZip($badTravZip, ['payload/../evil.php' => '<?php'], [
        'format' => 'flus-update-package/2', 'release_id' => 'rel-bad-2', 'version' => '1.4.2-lab.2',
        'channel' => 'lab', 'modalities' => ['web'], 'source_sha' => str_repeat('b', 40),
        'files' => ['../evil.php' => ['sha256' => hash('sha256', '<?php'), 'bytes' => 5]], 'migrations' => [],
    ]);
    $rejTrav = false;
    try { admin_uc_register_package($pdo, $badTravZip, 'auditor'); } catch (RuntimeException $e) { $rejTrav = true; }
    $check($rejTrav, 'ADMA3', 'Admin rechaza path traversal en ZIP');

    // Provisionar A y B
    $instA = admin_uc_provision_installation($pdo, 'comercio_a', 'Comercio A', 'web', 'lab', true);
    $instB = admin_uc_provision_installation($pdo, 'comercio_b', 'Comercio B', 'web', 'lab', false);
    $pdo->exec("UPDATE uc_installation_updates SET commercial_version='1.4.0-rc.1', php_version='8.2.12', mariadb_version='11.4.14-MariaDB', schema_provenance='FRESH_BASELINE'");

    $jobA = admin_uc_create_job($pdo, 'comercio_a', 'rel-aud-141', 'after_cash_close', null, 'auditor');
    $check(admin_uc_next_job_for_installation($pdo, 'comercio_b') === null, 'ADMA4', 'Comercio B no recibe el trabajo autorizado para Comercio A');

    // updates_paused bloquea entrega y creación de jobs
    admin_uc_update_installation_settings($pdo, 'comercio_a', ['channel' => 'lab', 'is_pilot' => true, 'updates_paused' => true, 'client_id' => $clientId]);
    $check(admin_uc_next_job_for_installation($pdo, 'comercio_a') === null, 'ADMA5', 'Comercio pausado no recibe jobs pendientes');
    admin_uc_update_installation_settings($pdo, 'comercio_a', ['channel' => 'lab', 'is_pilot' => true, 'updates_paused' => false, 'client_id' => $clientId]);

    // Descarga interrumpida > 5 min se vuelve a ofrecer para reanudar Range 206
    $pdo->prepare("UPDATE uc_jobs SET state='downloading', updated_at=DATE_SUB(NOW(), INTERVAL 6 MINUTE) WHERE job_uid=?")->execute([$jobA['job_uid']]);
    $reoffered = admin_uc_next_job_for_installation($pdo, 'comercio_a');
    $check(is_array($reoffered) && ($reoffered['job_uid'] ?? '') === $jobA['job_uid'], 'ADMA6', 'Job atascado en downloading (>5 min) se re-ofrece para Range 206');

    // Alerta de stale jobs > 15 min
    $pdo->prepare("UPDATE uc_jobs SET updated_at=DATE_SUB(NOW(), INTERVAL 20 MINUTE) WHERE job_uid=?")->execute([$jobA['job_uid']]);
    $stales = admin_uc_stale_jobs($pdo, 15);
    $check(count($stales) === 1 && $stales[0]['job_uid'] === $jobA['job_uid'], 'ADMA7', 'admin_uc_stale_jobs() detecta job detenido > 15 min');

    // Probar update-report.php real vía servidor HTTP embebido: deduplicación y no sobrescritura de completed
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $addr = stream_socket_get_name($sock, false);
    fclose($sock);
    $env = [
        'FLUS_ADMIN_ENV' => 'testing',
        'FLUS_DB_HOST' => $host,
        'FLUS_DB_PORT' => (string) $port,
        'FLUS_DB_NAME' => $dbName,
        'FLUS_DB_USER' => $user,
        'FLUS_DB_PASS' => $pass,
        'FLUS_UC_MASTER_KEY' => getenv('FLUS_UC_MASTER_KEY'),
        'FLUS_UC_PACKAGES' => $tmp,
    ];
    // Write temporary config.local.php? NO — pass env vars cleanly (update-center reads FLUS_DB_HOST with port if needed)
    $env['FLUS_DB_HOST'] = "{$host};port={$port}";
    $procEnv = array_merge(getenv(), $env);
    $srv = proc_open([PHP_BINARY, '-d', 'extension=zip', '-S', $addr, '-t', $adminDir . '/..'], [['pipe','r'],['pipe','w'],['pipe','w']], $pipes, null, $procEnv);
    $ready = false;
    for ($w = 0; $w < 25; $w++) {
        $probe = @fsockopen('127.0.0.1', (int) substr($addr, strrpos($addr, ':') + 1), $en, $es, 0.2);
        if (is_resource($probe)) { fclose($probe); $ready = true; break; }
        usleep(120000);
    }
    try {
        $postSigned = static function (string $urlPath, string $uid, string $secret, array $payload) use ($addr): array {
            $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
            $ts = time();
            $nonce = bin2hex(random_bytes(16));
            $sig = admin_uc_hmac_request($secret, 'POST', $urlPath, $ts, $nonce, $body);
            $ctx = stream_context_create(['http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nX-Flus-Installation: {$uid}\r\nX-Flus-Timestamp: {$ts}\r\nX-Flus-Nonce: {$nonce}\r\nX-Flus-Signature: {$sig}\r\n",
                'content' => $body,
                'ignore_errors' => true,
            ]]);
            $raw = (string) file_get_contents("http://{$addr}{$urlPath}", false, $ctx);
            return json_decode($raw, true) ?: [];
        };

        $r1 = $postSigned('/admin/api/update-report.php', 'comercio_a', $instA['install_secret'], [
            'job_uid' => $jobA['job_uid'], 'state' => 'completed', 'detail' => 'OK final', 'target_version' => '1.4.1-lab.1',
        ]);
        $rDup = $postSigned('/admin/api/update-report.php', 'comercio_a', $instA['install_secret'], [
            'job_uid' => $jobA['job_uid'], 'state' => 'completed', 'detail' => 'OK final', 'target_version' => '1.4.1-lab.1',
        ]);
        $rStale = $postSigned('/admin/api/update-report.php', 'comercio_a', $instA['install_secret'], [
            'job_uid' => $jobA['job_uid'], 'state' => 'downloading', 'detail' => 'Reporte atrasado',
        ]);
        $finalState = (string) $pdo->query("SELECT state FROM uc_jobs WHERE job_uid='{$jobA['job_uid']}'")->fetchColumn();
        $evCnt = (int) $pdo->query("SELECT COUNT(*) FROM uc_job_events WHERE job_uid='{$jobA['job_uid']}' AND state='completed'")->fetchColumn();
        $check(!empty($r1['ok']) && !empty($rDup['ignored_stale']) && !empty($rStale['ignored_stale']) && $finalState === 'completed' && $evCnt === 1, 'ADMA8', 'Estados finales bloquean reportes tardíos y evitan duplicados');

        // Revocación durante downloading -> cancela el job y update-package devuelve 403
        $jobB = admin_uc_create_job($pdo, 'comercio_b', 'rel-aud-141', 'now', null, 'auditor');
        $pdo->prepare("UPDATE uc_jobs SET state='downloading' WHERE job_uid=?")->execute([$jobB['job_uid']]);
        $revRes = admin_uc_revoke_release($pdo, 'rel-aud-141', 'Revocado durante descarga', 'auditor');
        $stB = (string) $pdo->query("SELECT state FROM uc_jobs WHERE job_uid='{$jobB['job_uid']}'")->fetchColumn();
        $check($revRes['cancelled_jobs'] >= 1 && $stB === 'cancelled', 'ADMA9', 'Revocación cancela jobs en estado downloading');

        // Rotación de secreto invalida credencial anterior
        $oldSec = $instA['install_secret'];
        $rot = admin_uc_rotate_installation_secret($pdo, 'comercio_a');
        $rOld = $postSigned('/admin/api/update-report.php', 'comercio_a', $oldSec, ['job_uid' => $jobA['job_uid'], 'state' => 'downloading']);
        $check(($rOld['error'] ?? '') === 'INVALID_HMAC_SIGNATURE' && $rot['install_secret'] !== $oldSec, 'ADMA10', 'Rotación de credencial invalida el secreto anterior');

        // Conservación intacta de clients, licenses y payments
        $check(
            (int) $pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn() === 1
            && (int) $pdo->query('SELECT COUNT(*) FROM licenses')->fetchColumn() === 1
            && (float) $pdo->query('SELECT SUM(amount) FROM payments')->fetchColumn() === 25000.0,
            'ADMA11', 'Clientes, licencias y pagos existentes preservados intactos'
        );
    } finally {
        proc_terminate($srv);
        proc_close($srv);
    }

    echo "\nSUMMARY: {$passCnt} PASS / {$failCnt} FAIL\n";
    exit($failCnt === 0 ? 0 : 1);
} finally {
    $adminPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
    foreach (glob($tmp . '/*') ?: [] as $f) if (is_file($f)) @unlink($f);
    @rmdir($tmp);
}
