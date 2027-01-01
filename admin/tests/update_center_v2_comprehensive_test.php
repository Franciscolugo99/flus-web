<?php
declare(strict_types=1);

/**
 * admin/tests/update_center_v2_comprehensive_test.php
 * Suite integral de FLUS Admin Update Center v2.1 sobre MariaDB real + HTTP real.
 * Usa exclusivamente claves efímeras RSA-3072 de LAB y datos sintéticos.
 *
 * Uso:
 *   FLUS_DB_HOST=127.0.0.1 FLUS_DB_PORT=35643 php -d extension=zip admin/tests/update_center_v2_comprehensive_test.php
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
if (!is_file($keyringPath)) {
    fwrite(STDERR, "Keyring.php not found: {$keyringPath}\n");
    exit(2);
}
require_once $keyringPath;

$host = getenv('FLUS_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('FLUS_DB_PORT') ?: '35643');
$user = getenv('FLUS_DB_USER') ?: 'root';
$pass = getenv('FLUS_DB_PASS') !== false ? (string) getenv('FLUS_DB_PASS') : '';

$passCnt = 0;
$failCnt = 0;
$check = static function (bool $cond, string $id, string $label) use (&$passCnt, &$failCnt): void {
    if ($cond) {
        $passCnt++;
        echo "  [PASS] {$id} {$label}\n";
    } else {
        $failCnt++;
        echo "  [FAIL] {$id} {$label}\n";
    }
};

$tmp = sys_get_temp_dir() . '/flus_uc_v2_' . $port . '_' . getmypid();
$pkgDir = $tmp . '/packages';
@mkdir($pkgDir, 0700, true);
$mkB64 = base64_encode(random_bytes(32));
$mkFile = $tmp . '/uc_master.key';
file_put_contents($mkFile, $mkB64 . "\n");
$dbName = 'flus_uc_v2_test_' . $port . '_' . getmypid();

putenv('FLUS_ADMIN_ENV=production'); // probar política real production signed_keyring!
putenv('FLUS_UC_MASTER_KEY=' . $mkB64);

$GLOBALS['__v2_uc_cfg'] = [
    'enabled' => true,
    'master_key_file' => $mkFile,
    'packages_dir' => $pkgDir,
    'max_package_bytes' => 67108864,
    'require_https' => false,
    'release_policy' => 'signed_keyring',
    'allowed_prod_channels' => ['pilot', 'stable'],
];
if (!function_exists('admin_config')) {
    function admin_config(string $key, $default = null)
    {
        if ($key === 'env') return 'production';
        if ($key === 'update_center') return $GLOBALS['__v2_uc_cfg'];
        return $default;
    }
}
require_once $adminDir . '/includes/helpers.php';
require_once $adminDir . '/includes/update-center.php';

$adminPdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

try {
    $adminPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
    $adminPdo->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $schemaSql = (string) file_get_contents($adminDir . '/database/schema.sql');
    foreach (explode(';', $schemaSql) as $st) {
        $t = trim($st);
        if ($t !== '') $pdo->exec($t);
    }
    admin_uc_ensure_schema($pdo);
    // Verificar idempotencia x2 de migración aditiva
    admin_uc_ensure_schema($pdo);

    $mdbVer = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
    echo "=== FLUS Admin Update Center v2.1 Comprehensive Suite (MariaDB {$mdbVer}) ===\n";

    // Generar clave efímera prod-test-v2 (SOLO en memoria/tmp, jamás clave real!)
    $kp = \Flus\UpdateCenter\Keyring::generateLabKeypair('prod-labv2-01');
    admin_uc_register_key($pdo, 'prod-labv2-01', $kp['public_pem'], 'Ephemeral LAB RSA-3072');

    // Construir 2 paquetes firmados: 1.4.1 (A_FILES_ONLY, allow_open_cash=true) y 1.4.2 (B_COMPAT_MIGRATIONS, allow_open_cash=true)
    $buildPkg = static function (string $relId, string $ver, string $strategy, bool $allowCash, string $channel, array $migs = []) use ($kp, $tmp): string {
        $code = "<?php echo '{$ver}';\n";
        $manifest = [
            'format' => 'flus-update-package/2',
            'release_id' => $relId,
            'version' => $ver,
            'engine_version' => '4.2.11',
            'package_type' => 'incremental',
            'update_strategy' => $strategy,
            'channel' => $channel,
            'modalities' => ['web'],
            'source_sha' => str_repeat('d', 40),
            'allow_open_cash' => $allowCash,
            'release_notes' => "Release {$ver} ({$strategy})",
            'requirements' => ['php_min' => '8.2.0', 'mariadb_min' => '10.4.0', 'extensions' => ['pdo']],
            'files' => ['public/index.php' => ['sha256' => hash('sha256', $code), 'bytes' => strlen($code)]],
            'deleted_files' => [],
            'migrations' => array_map(static fn($m) => ['file' => $m['file'], 'sha256' => hash('sha256', $m['sql']), 'bytes' => strlen($m['sql'])], $migs),
        ];
        $env = \Flus\UpdateCenter\Keyring::signEnvelope('release', $manifest, $kp['private_pem'], 'prod-labv2-01');
        $zipPath = "{$tmp}/{$relId}.zip";
        $z = new ZipArchive();
        $z->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $z->addFromString('RELEASE.json', json_encode($env));
        $z->addFromString('payload/public/index.php', $code);
        foreach ($migs as $m) {
            $z->addFromString('migrations/' . $m['file'], $m['sql']);
        }
        $z->close();
        return $zipPath;
    };

    $zip141 = $buildPkg('flus-web-1.4.1-test', '1.4.1', 'A_FILES_ONLY', true, 'pilot');
    $zip142 = $buildPkg('flus-web-1.4.2-test', '1.4.2', 'B_COMPAT_MIGRATIONS', true, 'pilot', [
        ['file' => '075_sample.sql', 'sql' => "SELECT 1;\n"],
    ]);

    // S1: Política centralizada signed_keyring permite publicar ambas SIN editar approved_package_sha256!
    $reg141 = admin_uc_register_package($pdo, $zip141, 'qa_v2');
    $reg142 = admin_uc_register_package($pdo, $zip142, 'qa_v2');
    $check($reg141['ok'] && $reg142['ok'], 'S01', 'signed_keyring publica 1.4.1 y 1.4.2 sin pinned SHA manual');

    // Negativo: canal lab bloqueado bajo allowed_prod_channels=['pilot','stable']
    $zipLab = $buildPkg('flus-web-1.4.3-lab', '1.4.3', 'A_FILES_ONLY', true, 'lab');
    $labBlocked = false;
    try { admin_uc_register_package($pdo, $zipLab, 'qa_v2'); } catch (RuntimeException) { $labBlocked = true; }
    $check($labBlocked, 'S02', 'signed_keyring bloquea canal no autorizado (lab) en producción');

    // Negativo: pinned_sha256 sigue fallando cerrado si hash no coincide
    $GLOBALS['__v2_uc_cfg']['release_policy'] = 'pinned_sha256';
    $GLOBALS['__v2_uc_cfg']['approved_package_sha256'] = str_repeat('0', 64);
    $pinBlocked = false;
    try { admin_uc_register_package($pdo, $zip141, 'qa_v2'); } catch (RuntimeException) { $pinBlocked = true; }
    $check($pinBlocked, 'S03', 'pinned_sha256 sigue rechazando hash distinto (fail-closed)');
    $GLOBALS['__v2_uc_cfg']['release_policy'] = 'signed_keyring';

    // S4: Provisionar comercios cubriendo los 10 escenarios
    $sUpdated = admin_uc_provision_installation($pdo, 'store_updated', 'Comercio Actualizado', 'web', 'pilot', false);
    $sOutdated = admin_uc_provision_installation($pdo, 'store_outdated', 'Comercio Desactualizado', 'web', 'pilot', true);
    $sOffline = admin_uc_provision_installation($pdo, 'store_offline', 'Comercio Desconectado', 'web', 'pilot', false);
    $sCashLegacy = admin_uc_provision_installation($pdo, 'store_cash_legacy', 'Caja Abierta Legacy', 'web', 'pilot', false);
    $sCashCap = admin_uc_provision_installation($pdo, 'store_cash_cap', 'Caja Abierta Capaz', 'web', 'pilot', false);
    $sIncompat = admin_uc_provision_installation($pdo, 'store_incompat', 'Comercio Incompatible', 'web', 'pilot', false);

    $pdo->exec("UPDATE uc_installation_updates SET commercial_version='1.4.2', php_version='8.4.29', mariadb_version='11.4.14-MariaDB', schema_provenance='FRESH_BASELINE', compatibility_status='up_to_date', last_checkin_at=NOW() WHERE installation_uid='store_updated'");
    $pdo->exec("UPDATE uc_installation_updates SET commercial_version='1.4.0-rc.2', php_version='8.4.29', mariadb_version='11.4.14-MariaDB', schema_provenance='FRESH_BASELINE', compatibility_status='compatible', last_checkin_at=NOW() WHERE installation_uid IN ('store_outdated','store_cash_legacy','store_cash_cap')");
    $pdo->exec("UPDATE uc_installation_updates SET open_cash_sessions=1 WHERE installation_uid IN ('store_cash_legacy','store_cash_cap')");
    $pdo->exec("UPDATE uc_installation_updates SET commercial_version='1.4.0-rc.2', php_version='8.4.29', mariadb_version='11.4.14-MariaDB', schema_provenance='FRESH_BASELINE', compatibility_status='compatible', last_checkin_at=DATE_SUB(NOW(), INTERVAL 48 HOUR) WHERE installation_uid='store_offline'");
    $pdo->exec("UPDATE uc_installation_updates SET commercial_version='1.3.0', php_version='7.4.33', mariadb_version='10.3.10-MariaDB', schema_provenance='UNTRACKED_NON_EMPTY_SCHEMA', compatibility_status='incompatible', last_checkin_at=NOW() WHERE installation_uid='store_incompat'");

    // S5: Anti-downgrade y misma versión rechazados
    $downgradeBlocked = false;
    try { admin_uc_create_job($pdo, 'store_updated', 'flus-web-1.4.1-test', 'now', null, 'qa'); } catch (RuntimeException) { $downgradeBlocked = true; }
    $sameBlocked = false;
    try { admin_uc_create_job($pdo, 'store_updated', 'flus-web-1.4.2-test', 'now', null, 'qa'); } catch (RuntimeException) { $sameBlocked = true; }
    $check($downgradeBlocked && $sameBlocked, 'S04', 'Anti-downgrade rechaza versión anterior (1.4.1) e igual (1.4.2)');

    // S6: Comercio incompatible rechazado
    $incBlocked = false;
    try { admin_uc_create_job($pdo, 'store_incompat', 'flus-web-1.4.1-test', 'now', null, 'qa'); } catch (RuntimeException) { $incBlocked = true; }
    $check($incBlocked, 'S05', 'Comercio incompatible (PHP/MariaDB/untracked) bloqueado');

    // S7: Comercio desconectado (>48 h) se detecta como offline y acepta orden programada
    $schedMissingBlocked = false;
    try { admin_uc_create_job($pdo, 'store_offline', 'flus-web-1.4.1-test', 'scheduled', null, 'qa'); } catch (RuntimeException) { $schedMissingBlocked = true; }
    $jSched = admin_uc_create_job($pdo, 'store_offline', 'flus-web-1.4.1-test', 'scheduled', '2027-01-15 03:30:00', 'qa');
    $check($schedMissingBlocked && $jSched['state'] === 'waiting_schedule', 'S06', 'Orden programada exige fecha y entra en waiting_schedule');

    // S8: Caja abierta con agente legacy NO permite preserve_open_cash=true
    $cashLegBlocked = false;
    try { admin_uc_create_job($pdo, 'store_cash_legacy', 'flus-web-1.4.1-test', 'now', null, 'qa', null, false, true); } catch (RuntimeException) { $cashLegBlocked = true; }
    $jCashWait = admin_uc_create_job($pdo, 'store_cash_legacy', 'flus-web-1.4.1-test', 'after_cash_close', null, 'qa', null, false, false);
    $check($cashLegBlocked && $jCashWait['state'] === 'waiting_cash_close', 'S07', 'Agente legacy bloquea preserve_open_cash=1 y after_cash_close espera cierre');

    // S9: Levantar servidor HTTP real con config.local.php temporal y probar check-in v2.1 + report + rollback + withdraw/revoke + concurrencia
    $tmpCfgPath = $tmp . '/router_test.php';
    // Crear pequeña carpeta espejo web para pasar config vía env FLUS_DB_* y FLUS_UC_*
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $addr = stream_socket_get_name($sock, false);
    fclose($sock);
    $procEnv = array_merge(getenv(), [
        'FLUS_ADMIN_ENV' => 'testing',
        'FLUS_DB_HOST' => "{$host};port={$port}",
        'FLUS_DB_NAME' => $dbName,
        'FLUS_DB_USER' => $user,
        'FLUS_DB_PASS' => $pass,
        'FLUS_UC_MASTER_KEY' => $mkB64,
        'FLUS_UC_PACKAGES' => $pkgDir,
    ]);
    $srv = proc_open([PHP_BINARY, '-d', 'extension=zip', '-S', $addr, '-t', $webRoot], [['pipe','r'],['pipe','w'],['pipe','w']], $pipes, null, $procEnv);
    for ($w = 0; $w < 30; $w++) {
        $probe = @fsockopen('127.0.0.1', (int) substr($addr, strrpos($addr, ':') + 1), $en, $es, 0.2);
        if (is_resource($probe)) { fclose($probe); break; }
        usleep(100000);
    }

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
        $code = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('~^HTTP/\S+\s+(\d+)~', $h, $m)) { $code = (int) $m[1]; break; }
        }
        return ['http' => $code, 'json' => json_decode($raw, true) ?: []];
    };

    try {
        // S9a: Check-in capaz reporta agent_capabilities -> habilita preserve_open_cash solo para A_FILES_ONLY (NO para B_COMPAT_MIGRATIONS)
        $ciCap = $postSigned('/admin/api/update-checkin.php', 'store_cash_cap', $sCashCap['install_secret'], [
            'commercial_version' => '1.4.0-rc.2',
            'php_version' => '8.4.29',
            'mariadb_version' => '11.4.14-MariaDB',
            'schema_provenance' => 'FRESH_BASELINE',
            'open_cash_sessions' => 1,
            'agent_capabilities' => [
                'supports_open_cash_files_only' => true,
                'supports_open_cash_compat_migrations' => false,
                'supports_dynamic_job_auth' => true,
                'max_protocol_minor' => 1,
            ],
        ]);
        $check($ciCap['http'] === 200 && ($ciCap['json']['protocol_minor'] ?? 0) === 1, 'S08', 'Check-in v2.1 HTTP 200 persiste agent_capabilities y responde protocol_minor=1');

        $bMigBlocked = false;
        try { admin_uc_create_job($pdo, 'store_cash_cap', 'flus-web-1.4.2-test', 'now', null, 'qa', null, false, true); } catch (RuntimeException) { $bMigBlocked = true; }
        $jCashOk = admin_uc_create_job($pdo, 'store_cash_cap', 'flus-web-1.4.1-test', 'now', null, 'qa', null, false, true);
        $ciCap2 = $postSigned('/admin/api/update-checkin.php', 'store_cash_cap', $sCashCap['install_secret'], [
            'commercial_version' => '1.4.0-rc.2', 'open_cash_sessions' => 1,
        ]);
        $jobDelivered = $ciCap2['json']['job'] ?? [];
        $authHmacOk = false;
        if (!empty($jobDelivered['authorization']['hmac_sha256'])) {
            $gMsg = "UC-AUTH/2.1\n" . $jobDelivered['job_uid'] . "\nstore_cash_cap\n" . $jobDelivered['release_id'] . "\n" . $jobDelivered['package_sha256'] . "\n1\n" . $jobDelivered['authorization']['issued_at'];
            $authHmacOk = hash_equals(hash_hmac('sha256', $gMsg, $sCashCap['install_secret']), $jobDelivered['authorization']['hmac_sha256']);
        }
        $check($bMigBlocked && ($jobDelivered['preserve_open_cash'] ?? false) === true && $authHmacOk, 'S09', 'Agente capaz recibe preserve_open_cash=true + HMAC authorization (B_COMPAT bloqueado)');

        // Completar con turno abierto -> open_cash_sessions preservado en 1!
        $repComp = $postSigned('/admin/api/update-report.php', 'store_cash_cap', $sCashCap['install_secret'], [
            'job_uid' => $jCashOk['job_uid'], 'state' => 'completed', 'target_version' => '1.4.1', 'detail' => 'Actualizado con turno abierto',
        ]);
        $cashAfter = (int) $pdo->query("SELECT open_cash_sessions FROM uc_installation_updates WHERE installation_uid='store_cash_cap'")->fetchColumn();
        $check(!empty($repComp['json']['ok']) && $cashAfter === 1, 'S10', 'Completar orden preserve_open_cash=1 conserva open_cash_sessions=1');

        // S10: Retiro temporal (reversible) vs revocación (irreversible)
        $wd = admin_uc_withdraw_release($pdo, 'flus-web-1.4.2-test', 'Pausa operativa', 'qa');
        $wdBlocked = false;
        try { admin_uc_create_job($pdo, 'store_outdated', 'flus-web-1.4.2-test', 'now', null, 'qa'); } catch (RuntimeException) { $wdBlocked = true; }
        $repub = admin_uc_republish_release($pdo, 'flus-web-1.4.2-test', 'qa');
        $check($wd['ok'] && $wdBlocked && $repub['status'] === 'published', 'S11', 'Retirar bloquea nuevas órdenes y re-publicar las habilita');

        // S11: Rollout con pilot_first + fallo auto-pausa + recuperación exitosa + bloqueo terminal
        $ro = admin_uc_create_rollout($pdo, ['store_outdated', 'store_offline'], 'flus-web-1.4.2-test', [
            'name' => 'Rollout QA v2', 'pilot_first' => true, 'max_concurrency' => 1, 'auto_pause_on_error' => true,
        ], 'qa');
        $roSummary = admin_uc_rollout_summary($pdo, $ro['rollout_id']);
        $check($roSummary['total'] === 1 && $roSummary['waiting'] === 1, 'S12', 'Rollout omite tienda con orden activa y resume conteos reales');

        $jPilotUid = $ro['jobs_created'][0];
        $postSigned('/admin/api/update-report.php', 'store_outdated', $sOutdated['install_secret'], [
            'job_uid' => $jPilotUid, 'state' => 'failed', 'error_code' => 'MIGRATION_FAILED', 'detail' => 'SQL fail',
        ]);
        $roStatus = (string) $pdo->query("SELECT status FROM uc_rollouts WHERE id={$ro['rollout_id']}")->fetchColumn();
        $postSigned('/admin/api/update-report.php', 'store_outdated', $sOutdated['install_secret'], [
            'job_uid' => $jPilotUid, 'state' => 'recovering', 'detail' => 'Restaurando respaldo',
        ]);
        $postSigned('/admin/api/update-report.php', 'store_outdated', $sOutdated['install_secret'], [
            'job_uid' => $jPilotUid, 'state' => 'recovery_completed', 'detail' => 'Versión anterior restaurada',
        ]);
        $staleAfterRec = $postSigned('/admin/api/update-report.php', 'store_outdated', $sOutdated['install_secret'], [
            'job_uid' => $jPilotUid, 'state' => 'failed', 'detail' => 'Reporte atrasado',
        ]);
        $check($roStatus === 'paused' && !empty($staleAfterRec['json']['ignored_stale']), 'S13', 'Fallo auto-pausa rollout; recuperación cierra y bloquea reportes tardíos');

        // S12: Revocación cancela waiting_schedule y propaga en revoked_releases
        $rev = admin_uc_revoke_release($pdo, 'flus-web-1.4.1-test', 'Defecto crítico QA', 'qa');
        $ciRev = $postSigned('/admin/api/update-checkin.php', 'store_updated', $sUpdated['install_secret'], ['commercial_version' => '1.4.2']);
        $check($rev['cancelled_jobs'] >= 1 && in_array('flus-web-1.4.1-test', $ciRev['json']['revoked_releases'] ?? [], true), 'S14', 'Revocación cancela órdenes en espera y propaga revoked_releases');

        // S13: Orden duplicada bloqueada
        $dupBlocked = false;
        admin_uc_create_job($pdo, 'store_outdated', 'flus-web-1.4.2-test', 'now', null, 'qa');
        try { admin_uc_create_job($pdo, 'store_outdated', 'flus-web-1.4.2-test', 'now', null, 'qa'); } catch (RuntimeException) { $dupBlocked = true; }
        $check($dupBlocked, 'S15', 'Orden duplicada activa para la misma instalación bloqueada');

        // S14: Traducción humana de errores y duración
        $check(
            str_contains(admin_uc_human_error('MIGRATION_FAILED', null), 'recuperación automática')
            && admin_uc_format_duration('2026-12-31 10:00:00', '2026-12-31 10:02:15') === '2 min 15 s',
            'S16', 'Mensajes humanos de error y cálculo de duración correctos'
        );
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
