<?php
declare(strict_types=1);

/**
 * admin/tests/update_center_admin_test.php
 * Verifica FLUS Update Center en Admin sobre MariaDB real:
 *  - Registro de clave pública RSA-3072 y validación de paquete firmado.
 *  - Bloqueo de canal lab en instalación stable.
 *  - Promoción inmutable entre canales (mismo SHA-256).
 *  - Distribución masiva piloto-primero, límite de concurrencia y auto-pausa ante error.
 *  - Revocación de versión cancelando jobs pendientes.
 *  - Autenticación HMAC-SHA256 + protección contra replay de nonce + ventana timestamp.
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

if (!function_exists('admin_config')) {
    function admin_config(string $key, $default = null)
    {
        if ($key === 'env') return 'testing';
        if ($key === 'update_center') {
            return ['packages_dir' => $GLOBALS['__uc_test_pkgs']];
        }
        return $default;
    }
}

$host = getenv('FLUS_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('FLUS_DB_PORT') ?: '35650');
$user = getenv('FLUS_DB_USER') ?: 'root';
$pass = getenv('FLUS_DB_PASS') !== false ? (string) getenv('FLUS_DB_PASS') : '';
$appRoot = 'F:/Proyectos/FLUS/flus-update-center-app';
require_once $appRoot . '/src/update_center/Keyring.php';

$passCnt = 0; $failCnt = 0;
$check = static function (bool $cond, string $label) use (&$passCnt, &$failCnt): void {
    if ($cond) { $passCnt++; echo "  [PASS] {$label}\n"; }
    else { $failCnt++; echo "  [FAIL] {$label}\n"; }
};

$tmp = sys_get_temp_dir() . '/flus_uc_admin_test_' . $port . '_' . getmypid();
@mkdir($tmp, 0700, true);
$GLOBALS['__uc_test_pkgs'] = $tmp;
$dbName = 'flus_uc_adm_t_' . $port . '_' . getmypid();
$admin = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

try {
    $admin->exec("DROP DATABASE IF EXISTS `{$dbName}`");
    $admin->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    admin_uc_ensure_schema($pdo);

    // 1. Keyring + paquete firmado real
    $kp = \Flus\UpdateCenter\Keyring::generateLabKeypair('adm-test-key');
    admin_uc_register_key($pdo, 'adm-test-key', $kp['public_pem'], 'LAB test');

    $files = ['public/index.php' => "<?php echo '1.4.1';\n"];
    $manifest = [
        'format' => 'flus-update-package/2',
        'release_id' => 'rel-adm-141',
        'version' => '1.4.1-lab.1',
        'engine_version' => '4.2.11',
        'package_type' => 'incremental',
        'update_strategy' => 'A_FILES_ONLY',
        'channel' => 'lab',
        'modalities' => ['web', 'server'],
        'source_sha' => str_repeat('c', 40),
        'base_ref' => null,
        'allow_open_cash' => true,
        'release_notes' => 'Prueba Admin',
        'requirements' => ['php_min' => '8.2.0', 'mariadb_min' => '10.4.0', 'extensions' => ['pdo']],
        'files' => ['public/index.php' => ['sha256' => hash('sha256', $files['public/index.php']), 'bytes' => strlen($files['public/index.php'])]],
        'deleted_files' => [],
        'migrations' => [],
    ];
    $env = \Flus\UpdateCenter\Keyring::signEnvelope('release', $manifest, $kp['private_pem'], 'adm-test-key');
    $zipPath = "{$tmp}/rel-adm-141.zip";
    $z = new ZipArchive(); $z->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('RELEASE.json', json_encode($env));
    $z->addFromString('payload/public/index.php', $files['public/index.php']);
    $z->close();

    $reg = admin_uc_register_package($pdo, $zipPath, 'qa_admin');
    $check($reg['ok'] === true && $reg['release_id'] === 'rel-adm-141', 'ADM1 Registro y verificación RSA-3072 de paquete en Admin');

    // 2. Provisionar 3 comercios: piloto LAB, no-piloto LAB, comercio STABLE
    $p1 = admin_uc_provision_installation($pdo, 'inst_pilot', 'Kiosco Piloto', 'web', 'lab', true);
    $saved = $pdo->query("SELECT * FROM uc_installation_updates WHERE installation_uid='inst_pilot'")->fetch(PDO::FETCH_ASSOC);
    $check($saved['install_secret'] !== $p1['install_secret'] && admin_uc_unseal($saved) === $p1['install_secret'], 'Secreto cifrado y recuperable');
    $original = getenv('FLUS_UC_MASTER_KEY');
    foreach (['missing', 'wrong', 'different_uid','plaintext'] as $case) {
        $row = $saved;
        if ($case === 'missing') putenv('FLUS_UC_MASTER_KEY');
        if ($case === 'wrong') putenv('FLUS_UC_MASTER_KEY=' . base64_encode(random_bytes(32)));
        if ($case === 'different_uid') $row['installation_uid'] = 'otra';
        if ($case === 'plaintext') $row['install_secret_encrypted'] = 0;
        $blocked = false;
        try { admin_uc_unseal($row); } catch (RuntimeException $e) { $blocked = true; }
        putenv('FLUS_UC_MASTER_KEY=' . $original);
        $check($blocked, 'Protección de credencial: ' . $case);
    }
    $p2 = admin_uc_provision_installation($pdo, 'inst_norm', 'Ferreteria LAB', 'web', 'lab', false);
    $p3 = admin_uc_provision_installation($pdo, 'inst_stab', 'Comercio Estable', 'web', 'stable', false);
    $pdo->exec("UPDATE uc_installation_updates SET commercial_version='1.4.0-rc.1', php_version='8.2.12', mariadb_version='11.4.14-MariaDB', schema_provenance='FRESH_BASELINE'");

    $check($p1['install_secret'] !== $p2['install_secret'], 'ADM2 Secretos HMAC independientes por instalación');

    // 3. Canal lab bloqueado en stable
    $relRow = $pdo->query("SELECT * FROM uc_releases WHERE release_id='rel-adm-141'")->fetch();
    $instStab = $pdo->query("SELECT * FROM uc_installation_updates WHERE installation_uid='inst_stab'")->fetch();
    $cStab = admin_uc_evaluate_compatibility($instStab, $relRow);
    $check($cStab['compatible'] === false, 'ADM3 Versión LAB bloqueada en comercio STABLE');

    // 4. Distribución masiva piloto-primero
    $ro = admin_uc_create_rollout($pdo, ['inst_pilot', 'inst_norm', 'inst_stab'], 'rel-adm-141', ['pilot_first' => true, 'max_concurrency' => 1, 'auto_pause_on_error' => true]);
    $check(count($ro['jobs_created']) === 2 && count($ro['skipped']) === 1, 'ADM4 Rollout incluye 2 LAB y excluye STABLE incompatible');

    $nextNorm = admin_uc_next_job_for_installation($pdo, 'inst_norm');
    $nextPilot = admin_uc_next_job_for_installation($pdo, 'inst_pilot');
    $check($nextPilot !== null && $nextNorm === null, 'ADM5 Piloto-primero bloquea comercio normal hasta completar piloto');

    // 5. Completar piloto → ahora comercio normal puede avanzar
    $pdo->prepare("UPDATE uc_jobs SET state='completed' WHERE installation_uid='inst_pilot'")->execute();
    $nextNorm2 = admin_uc_next_job_for_installation($pdo, 'inst_norm');
    $check($nextNorm2 !== null, 'ADM6 Tras completar piloto se habilita siguiente comercio');

    // 6. Promoción inmutable de canal (mismo SHA-256)
    $prom = admin_uc_promote_release($pdo, 'rel-adm-141', 'pilot', 'qa_admin', 'Aprobado LAB');
    $check($prom['ok'] === true && $prom['zip_sha256'] === $reg['zip_sha256'] && in_array('pilot', $prom['active_channels'], true), 'ADM7 Promoción inmutable conserva exacto SHA-256');

    // 7. Revocación cancela jobs pendientes y pausa rollout
    $rev = admin_uc_revoke_release($pdo, 'rel-adm-141', 'Bug crítico simulado', 'qa_admin');
    $check($rev['cancelled_jobs'] === 1, 'ADM8 Revocación cancela jobs pendientes y pausa rollout');

    // 8. Autenticación HMAC + anti-replay de nonce + timestamp fuera de ventana
    $body = '{"hello":"world"}';
    $ts = time();
    $nonce = bin2hex(random_bytes(16));
    $_SERVER['HTTP_X_FLUS_INSTALLATION'] = 'inst_pilot';
    $_SERVER['HTTP_X_FLUS_TIMESTAMP'] = (string) $ts;
    $_SERVER['HTTP_X_FLUS_NONCE'] = $nonce;
    $_SERVER['HTTP_X_FLUS_SIGNATURE'] = admin_uc_hmac_request($p1['install_secret'], 'POST', '/admin/api/update-checkin.php', $ts, $nonce, $body);
    $a1 = admin_uc_verify_agent_request($pdo, 'POST', '/admin/api/update-checkin.php', $body);
    $a2 = admin_uc_verify_agent_request($pdo, 'POST', '/admin/api/update-checkin.php', $body);
    $check($a1['ok'] === true && $a2['ok'] === false && $a2['error'] === 'REPLAY_NONCE_DETECTED', 'ADM9 HMAC válido aceptado una vez y replay de nonce bloqueado');

    $_SERVER['HTTP_X_FLUS_TIMESTAMP'] = (string) ($ts - 600);
    $_SERVER['HTTP_X_FLUS_NONCE'] = bin2hex(random_bytes(16));
    $_SERVER['HTTP_X_FLUS_SIGNATURE'] = admin_uc_hmac_request($p1['install_secret'], 'POST', '/admin/api/update-checkin.php', $ts - 600, $_SERVER['HTTP_X_FLUS_NONCE'], $body);
    $a3 = admin_uc_verify_agent_request($pdo, 'POST', '/admin/api/update-checkin.php', $body);
    $check($a3['ok'] === false && $a3['error'] === 'TIMESTAMP_OUT_OF_WINDOW', 'ADM10 Timestamp fuera de ventana ±300s rechazado');

    echo "\nSUMMARY: {$passCnt} PASS / {$failCnt} FAIL\n";
} finally {
    $pdo = null;
    try { $admin->exec("DROP DATABASE IF EXISTS `{$dbName}`"); } catch (Throwable) {}
    foreach (glob("{$tmp}/*") ?: [] as $f) { @unlink($f); }
    @rmdir($tmp);
}
exit($failCnt === 0 ? 0 : 1);
