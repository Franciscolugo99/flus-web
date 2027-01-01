<?php
declare(strict_types=1);

/**
 * admin/includes/update-center.php — Núcleo de FLUS Update Center en FLUS Admin.
 * Incluye verificación RSA-3072 (`flus-signed/2`), autenticación HMAC-SHA256 + nonce
 * individual por instalación, gestión de canales y promociones inmutables, matriz de
 * compatibilidad, revocación y orquestación piloto-primero / pausa automática ante error.
 */

if (!function_exists('admin_uc_channels')) {
    function admin_uc_channels(): array
    {
        return ['dev', 'lab', 'beta', 'pilot', 'stable'];
    }

    function admin_uc_channel_labels(): array
    {
        return [
            'dev' => 'Desarrollo',
            'lab' => 'LAB',
            'beta' => 'Beta',
            'pilot' => 'Piloto',
            'stable' => 'Estable',
        ];
    }

    function admin_uc_channel_allows(string $releaseChannel, string $instChannel): bool
    {
        $rank = ['dev' => 0, 'lab' => 1, 'beta' => 2, 'pilot' => 3, 'stable' => 4];
        if (!isset($rank[$releaseChannel], $rank[$instChannel])) {
            return false;
        }
        return $rank[$releaseChannel] >= $rank[$instChannel];
    }

    function admin_uc_packages_dir(): string
    {
        $cfg = (array) admin_config('update_center', []);
        $custom = trim((string) ($cfg['packages_dir'] ?? (getenv('FLUS_UC_PACKAGES') ?: '')));
        if ($custom === '') {
            throw new RuntimeException('Configurá un repositorio privado de paquetes fuera del sitio.');
        }
        $dir = $custom;
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $path = realpath($dir);
        $root = realpath(dirname(__DIR__, 2));
        if (!$path || !$root || str_starts_with(strtolower($path . DIRECTORY_SEPARATOR), strtolower($root . DIRECTORY_SEPARATOR))) {
            throw new RuntimeException('El repositorio debe estar fuera del sitio.');
        }
        return $path;
    }

    function admin_uc_ensure_schema(PDO $pdo): bool
    {
        static $ready = false;
        if ($ready) {
            return true;
        }
        $sqlPath = dirname(__DIR__) . '/database/update_center.sql';
        if (is_file($sqlPath)) {
            $sql = (string) file_get_contents($sqlPath);
            foreach (explode(';', $sql) as $stmt) {
                $t = trim($stmt);
                if ($t === '') {
                    continue;
                }
                $pdo->exec($t);
            }
        }
        // Migración aditiva idempotente (MariaDB 10.4 / 10.11 / 11.4)
        $alters = [
            'ALTER TABLE uc_installation_updates ADD COLUMN IF NOT EXISTS agent_capabilities_json TEXT DEFAULT NULL',
            'ALTER TABLE uc_jobs ADD COLUMN IF NOT EXISTS preserve_open_cash TINYINT(1) NOT NULL DEFAULT 0',
        ];
        foreach ($alters as $alt) {
            try {
                $pdo->exec($alt);
            } catch (Throwable $e) {
                $msg = $e->getMessage();
                if (!str_contains($msg, 'Duplicate column') && !str_contains($msg, "doesn't exist")) {
                    throw $e;
                }
            }
        }
        $ready = true;
        return true;
    }

    function admin_uc_parse_capabilities(array $inst): array
    {
        $raw = $inst['agent_capabilities_json'] ?? null;
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            $decoded = [];
        }
        return [
            'supports_open_cash_files_only' => !empty($decoded['supports_open_cash_files_only']),
            'supports_open_cash_compat_migrations' => !empty($decoded['supports_open_cash_compat_migrations']),
            'supports_dynamic_job_auth' => !empty($decoded['supports_dynamic_job_auth']),
            'max_protocol_minor' => max(0, (int) ($decoded['max_protocol_minor'] ?? 0)),
        ];
    }

    function admin_uc_release_policy(): array
    {
        $cfg = (array) admin_config('update_center', []);
        $pinnedSingle = trim((string) ($cfg['approved_package_sha256'] ?? (getenv('FLUS_UC_APPROVED_SHA256') ?: '')));
        $pinnedList = [];
        if ($pinnedSingle !== '') {
            $pinnedList[] = strtolower($pinnedSingle);
        }
        if (isset($cfg['approved_package_sha256_list']) && is_array($cfg['approved_package_sha256_list'])) {
            foreach ($cfg['approved_package_sha256_list'] as $h) {
                $hs = strtolower(trim((string) $h));
                if ($hs !== '') {
                    $pinnedList[] = $hs;
                }
            }
        }
        $pinnedList = array_values(array_unique($pinnedList));
        $policy = trim((string) ($cfg['release_policy'] ?? ''));
        if ($policy === '') {
            $policy = $pinnedList !== [] ? 'pinned_sha256' : 'unconfigured';
        }
        $allowedChannels = ['pilot', 'stable'];
        if (isset($cfg['allowed_prod_channels']) && is_array($cfg['allowed_prod_channels']) && $cfg['allowed_prod_channels'] !== []) {
            $allowedChannels = array_values(array_intersect(
                array_map(static fn($c): string => strtolower(trim((string) $c)), $cfg['allowed_prod_channels']),
                admin_uc_channels()
            ));
        }
        return [
            'policy' => $policy,
            'allowed_prod_channels' => $allowedChannels,
            'pinned_hashes' => $pinnedList,
        ];
    }

    function admin_uc_release_metadata(array $rel): array
    {
        $strategy = (string) ($rel['update_strategy'] ?? 'A_FILES_ONLY');
        $migsCount = max(0, (int) ($rel['migrations_count'] ?? 0));
        $filesCount = max(0, (int) ($rel['files_count'] ?? 0));
        $allowOpenCash = !empty($rel['allow_open_cash']);
        $requiresMaintenance = true;
        $estSec = ($strategy === 'A_FILES_ONLY' && $migsCount === 0) ? 10 : ($migsCount > 0 ? 45 : 25);
        $estLabel = $estSec <= 15 ? '5–15 seg' : ($estSec <= 35 ? '20–40 seg' : '30–90 seg');
        return [
            'update_strategy' => $strategy,
            'allow_open_cash' => $allowOpenCash,
            'requires_maintenance' => $requiresMaintenance,
            'estimated_downtime_sec' => $estSec,
            'estimated_downtime_label' => $estLabel,
            'files_count' => $filesCount,
            'migrations_count' => $migsCount,
            'php_min' => (string) ($rel['php_min'] ?? '8.2.0'),
            'mariadb_min' => (string) ($rel['mariadb_min'] ?? '10.4.0'),
        ];
    }

    function admin_uc_human_error(?string $errorCode, ?string $rawMessage = null): string
    {
        $code = strtoupper(trim((string) $errorCode));
        $map = [
            'CANCELLED_BY_ADMIN' => 'Cancelada desde administración antes de aplicar cambios.',
            'RELEASE_REVOKED' => 'Cancelada automáticamente porque la versión fue revocada.',
            'RELEASE_WITHDRAWN' => 'Cancelada automáticamente porque la versión fue retirada.',
            'INVALID_SIGNATURE' => 'La firma digital del paquete no es válida. No se aplicó ningún cambio.',
            'DOWNLOAD_SHA_MISMATCH' => 'La descarga no coincidió con el hash esperado y fue descartada.',
            'DOWNLOAD_FAILED' => 'No se pudo completar la descarga; se reintentará en el próximo ciclo.',
            'BACKUP_FAILED' => 'No se pudo crear el respaldo previo. El comercio sigue en la versión anterior.',
            'MIGRATION_FAILED' => 'Falló una actualización de base de datos. Se activó la recuperación automática.',
            'HEALTH_CHECK_FAILED' => 'La verificación posterior falló. Se revirtió a la versión anterior.',
            'OPEN_CASH_SESSION' => 'Hay una caja abierta; se esperará al cierre del turno.',
            'PILOT_BASE_REQUIRED' => 'El paquete contiene archivos fuera del alcance piloto permitido.',
            'RECOVERY_COMPLETED' => 'Se restauró la versión anterior correctamente.',
        ];
        if ($code !== '' && isset($map[$code])) {
            return $map[$code];
        }
        $clean = trim((string) $rawMessage);
        if ($clean !== '' && strlen($clean) <= 180) {
            return $clean;
        }
        return $code !== '' ? "Requiere revisión ({$code})." : '';
    }

    function admin_uc_rollout_summary(PDO $pdo, int $rolloutId): array
    {
        $st = $pdo->prepare('SELECT state, COUNT(*) AS c FROM uc_jobs WHERE rollout_id = ? GROUP BY state');
        $st->execute([$rolloutId]);
        $out = ['total' => 0, 'completed' => 0, 'running' => 0, 'waiting' => 0, 'failed' => 0, 'cancelled' => 0];
        $runningStates = ['downloading','verifying','checking_compatibility','preparing','backing_up','maintenance','migrating','reconciling','activating','verifying_health','recovering'];
        $waitingStates = ['pending','waiting_schedule','waiting_cash_close'];
        $failedStates = ['failed','intervention_required'];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $state = (string) $row['state'];
            $c = (int) $row['c'];
            $out['total'] += $c;
            if (in_array($state, ['completed', 'recovery_completed'], true)) {
                $out['completed'] += $c;
            } elseif (in_array($state, $runningStates, true)) {
                $out['running'] += $c;
            } elseif (in_array($state, $waitingStates, true)) {
                $out['waiting'] += $c;
            } elseif (in_array($state, $failedStates, true)) {
                $out['failed'] += $c;
            } elseif ($state === 'cancelled') {
                $out['cancelled'] += $c;
            }
        }
        return $out;
    }

    function admin_uc_ux_stages(): array
    {
        return [
            ['key' => 'scheduled', 'label' => 'Programada', 'states' => ['pending', 'waiting_schedule']],
            ['key' => 'waiting', 'label' => 'Esperando condiciones', 'states' => ['checking_compatibility', 'waiting_cash_close']],
            ['key' => 'downloading', 'label' => 'Descargando', 'states' => ['downloading']],
            ['key' => 'verifying', 'label' => 'Verificando', 'states' => ['verifying', 'preparing']],
            ['key' => 'backing_up', 'label' => 'Creando respaldo', 'states' => ['backing_up']],
            ['key' => 'maintenance', 'label' => 'En mantenimiento', 'states' => ['maintenance']],
            ['key' => 'activating', 'label' => 'Actualizando', 'states' => ['activating']],
            ['key' => 'migrating', 'label' => 'Aplicando migraciones', 'states' => ['migrating', 'reconciling']],
            ['key' => 'health', 'label' => 'Comprobando funcionamiento', 'states' => ['verifying_health']],
            ['key' => 'completed', 'label' => 'Completada', 'states' => ['completed']],
            ['key' => 'recovering', 'label' => 'Recuperando versión anterior', 'states' => ['recovering', 'recovery_completed']],
            ['key' => 'intervention', 'label' => 'Requiere intervención', 'states' => ['failed', 'intervention_required', 'cancelled']],
        ];
    }

    function admin_uc_format_duration(?string $startedAt, ?string $completedAt): string
    {
        if (empty($startedAt)) {
            return '—';
        }
        $t0 = strtotime($startedAt);
        if ($t0 === false) {
            return '—';
        }
        $t1 = !empty($completedAt) ? strtotime($completedAt) : time();
        if ($t1 === false || $t1 < $t0) {
            return '—';
        }
        $sec = $t1 - $t0;
        $suffix = empty($completedAt) ? ' (en curso)' : '';
        if ($sec < 60) {
            return $sec . ' s' . $suffix;
        }
        $min = intdiv($sec, 60);
        $rem = $sec % 60;
        if ($min < 60) {
            return $min . ' min ' . $rem . ' s' . $suffix;
        }
        $hrs = intdiv($min, 60);
        $remM = $min % 60;
        return $hrs . ' h ' . $remM . ' min' . $suffix;
    }

    function admin_uc_relative_time(?string $dt): string
    {
        if (empty($dt)) {
            return 'Sin conexión';
        }
        $ts = strtotime($dt);
        if ($ts === false) {
            return 'Sin conexión';
        }
        $diff = time() - $ts;
        if ($diff < 0) {
            return 'ahora mismo';
        }
        if ($diff < 60) {
            return 'hace ' . max(1, $diff) . ' s';
        }
        if ($diff < 3600) {
            return 'hace ' . intdiv($diff, 60) . ' min';
        }
        if ($diff < 86400) {
            return 'hace ' . intdiv($diff, 3600) . ' h';
        }
        return 'hace ' . intdiv($diff, 86400) . ' d';
    }

    function admin_uc_canonical_sort(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map('admin_uc_canonical_sort', $value);
        }
        ksort($value, SORT_STRING);
        foreach ($value as $k => $v) {
            $value[$k] = admin_uc_canonical_sort($v);
        }
        return $value;
    }

    function admin_uc_canonical_json(mixed $value): string
    {
        return json_encode(
            admin_uc_canonical_sort($value),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    function admin_uc_verify_envelope(PDO $pdo, array $envelope, string $expectedKind = 'release'): array
    {
        if (($envelope['format'] ?? '') !== 'flus-signed/2'
            || ($envelope['kind'] ?? '') !== $expectedKind
            || ($envelope['alg'] ?? '') !== 'RSA-SHA256') {
            throw new RuntimeException('Formato o algoritmo de firma inválido.');
        }
        $kid = (string) ($envelope['kid'] ?? '');
        if ($kid === '') {
            throw new RuntimeException('El paquete no indica clave de firma (kid).');
        }
        $st = $pdo->prepare('SELECT * FROM uc_signing_keys WHERE kid = ? LIMIT 1');
        $st->execute([$kid]);
        $keyRow = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($keyRow)) {
            throw new RuntimeException("Clave de firma desconocida: {$kid}.");
        }
        if (!in_array((string) $keyRow['status'], ['active', 'verify_only'], true)) {
            throw new RuntimeException("Clave de firma revocada o inactiva: {$kid}.");
        }
        $pub = openssl_pkey_get_public((string) $keyRow['public_pem']);
        if ($pub === false) {
            throw new RuntimeException('Clave pública inválida en el servidor.');
        }
        $details = openssl_pkey_get_details($pub);
        if (!is_array($details) || ($details['type'] ?? -1) !== OPENSSL_KEYTYPE_RSA || (int) ($details['bits'] ?? 0) < 3072) {
            throw new RuntimeException('La clave pública debe ser RSA >= 3072 bits.');
        }
        $payloadBytes = base64_decode((string) ($envelope['payload_b64'] ?? ''), true);
        $sigBytes = base64_decode((string) ($envelope['sig_b64'] ?? ''), true);
        if (!is_string($payloadBytes) || $payloadBytes === '' || !is_string($sigBytes) || $sigBytes === '') {
            throw new RuntimeException('Codificación de firma inválida.');
        }
        $msg = "FLUS-UPDATE/2/{$expectedKind}\n" . $payloadBytes;
        if (openssl_verify($msg, $sigBytes, $pub, OPENSSL_ALGO_SHA256) !== 1) {
            throw new RuntimeException('Firma digital RSA-3072 inválida o paquete alterado.');
        }
        $payload = json_decode($payloadBytes, true);
        if (!is_array($payload) || admin_uc_canonical_json($payload) !== $payloadBytes) {
            throw new RuntimeException('Payload firmado no canónico.');
        }
        return ['kid' => $kid, 'payload' => $payload];
    }

    function admin_uc_hmac_request(string $secret, string $method, string $path, int $timestamp, string $nonce, string $body): string
    {
        $stringToSign = strtoupper($method) . "\n" . $path . "\n" . $timestamp . "\n" . $nonce . "\n" . hash('sha256', $body);
        return hash_hmac('sha256', $stringToSign, $secret);
    }

    function admin_uc_register_key(PDO $pdo, string $kid, string $publicPem, string $notes = ''): void
    {
        admin_uc_ensure_schema($pdo);
        $pub = openssl_pkey_get_public($publicPem);
        if ($pub === false) {
            throw new RuntimeException('La clave pública PEM no es válida.');
        }
        $details = openssl_pkey_get_details($pub);
        $bits = (int) ($details['bits'] ?? 0);
        if (!is_array($details) || ($details['type'] ?? -1) !== OPENSSL_KEYTYPE_RSA || $bits < 3072) {
            throw new RuntimeException('Solo se aceptan claves RSA de >= 3072 bits.');
        }
        $st = $pdo->prepare(
            'INSERT INTO uc_signing_keys (kid, public_pem, key_bits, status, notes)
             VALUES (?, ?, ?, \'active\', ?)
             ON DUPLICATE KEY UPDATE public_pem = VALUES(public_pem), key_bits = VALUES(key_bits), notes = VALUES(notes)'
        );
        $st->execute([$kid, $publicPem, $bits, $notes]);
    }

    function admin_uc_validate_rel_path(string $path): void
    {
        if ($path === '' || strlen($path) > 240 || str_contains($path, "\0") || str_contains($path, '\\') || str_starts_with($path, '/')) {
            throw new RuntimeException('Ruta no permitida dentro del paquete.');
        }
        if (preg_match('/^[A-Za-z]:/', $path) === 1 || preg_match('~^[A-Za-z0-9_][A-Za-z0-9_ ./-]*$~D', $path) !== 1) {
            throw new RuntimeException("Caracteres o unidad no permitidos en ruta: {$path}");
        }
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..' || trim($seg) !== $seg || str_ends_with($seg, '.')) {
                throw new RuntimeException("Segmento inseguro en ruta: {$path}");
            }
            if (preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:[ .]|$)/i', $seg) === 1) {
                throw new RuntimeException("Nombre reservado en ruta: {$path}");
            }
        }
    }

    function admin_uc_is_protected_path(string $relPath): bool
    {
        $p = strtolower($relPath);
        $leaf = basename($p);
        if (in_array($leaf, ['.htaccess', '.user.ini', 'php.ini', 'install.sql', 'config.php', 'config.local.php', 'config_arca.php', 'config_mp.php'], true)) {
            return true;
        }
        if (preg_match('~^(?:storage|tmp|private|uploads|sessions|certificates|tests|qa-next|\.git|docs/recert|docs/audit)/~', $p) === 1) {
            return true;
        }
        if (preg_match('~^public/(?:uploads|imgs|img/productos|install\.php|mp_qr_test\.php|license_cloud_mock\.php|api/license_cloud_mock\.php|HOTFIX_0\.11\.5\.txt)~', $p) === 1) {
            return true;
        }
        if (preg_match('~^src/config(?:[._-].*)?\.php$~', $p) === 1 || preg_match('~\.(?:pem|key|dpapi|sql\.bak)$~', $p) === 1) {
            return true;
        }
        return false;
    }

    function admin_uc_register_package(PDO $pdo, string $zipPath, string $actor = 'admin'): array
    {
        admin_uc_ensure_schema($pdo);
        if (!is_file($zipPath)) {
            throw new RuntimeException('El archivo ZIP no existe.');
        }
        $zipBytesCheck = (int) filesize($zipPath);
        if ($zipBytesCheck <= 0 || $zipBytesCheck > 134217728) {
            throw new RuntimeException('El paquete supera el límite máximo permitido (128 MB).');
        }
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('El archivo ZIP está dañado o incompleto.');
        }
        try {
            if ($zip->numFiles <= 0 || $zip->numFiles > 5000) {
                throw new RuntimeException('Cantidad de archivos del paquete fuera de límite.');
            }
            $seen = [];
            $totalUncomp = 0;
            $payloadEntries = [];
            $migrationEntries = [];
            $hasReleaseJson = false;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (!is_array($stat)) {
                    throw new RuntimeException('Entrada ilegible en el paquete ZIP.');
                }
                $name = (string) $stat['name'];
                if (str_ends_with($name, '/')) {
                    continue;
                }
                admin_uc_validate_rel_path($name);
                $low = strtolower($name);
                if (isset($seen[$low])) {
                    throw new RuntimeException("Entrada duplicada en paquete: {$name}");
                }
                $seen[$low] = true;
                if (((int) ($stat['encryption_method'] ?? 0)) !== 0) {
                    throw new RuntimeException("Entrada cifrada no permitida: {$name}");
                }
                $opsys = 0;
                $extAttr = 0;
                if ($zip->getExternalAttributesIndex($i, $opsys, $extAttr) && $opsys === ZipArchive::OPSYS_UNIX) {
                    if ((($extAttr >> 16) & 0170000) === 0120000) {
                        throw new RuntimeException("Enlace simbólico prohibido: {$name}");
                    }
                }
                $uncomp = (int) ($stat['size'] ?? 0);
                $comp = max(1, (int) ($stat['comp_size'] ?? 0));
                if ($uncomp < 0 || ($uncomp > 1048576 && ($uncomp / $comp) > 50.0)) {
                    throw new RuntimeException("Compresión sospechosa en {$name}");
                }
                $totalUncomp += $uncomp;
                if ($totalUncomp > 335544320) {
                    throw new RuntimeException('Tamaño descomprimido excede el límite (320 MB).');
                }
                if ($name === 'RELEASE.json') {
                    $hasReleaseJson = true;
                } elseif (str_starts_with($name, 'payload/')) {
                    $rel = substr($name, 8);
                    admin_uc_validate_rel_path($rel);
                    if (admin_uc_is_protected_path($rel)) {
                        throw new RuntimeException("Ruta protegida no permitida en paquete: {$rel}");
                    }
                    $payloadEntries[$rel] = $name;
                } elseif (str_starts_with($name, 'migrations/')) {
                    $mf = substr($name, 11);
                    admin_uc_validate_rel_path($mf);
                    if (!str_ends_with(strtolower($mf), '.sql')) {
                        throw new RuntimeException("Archivo de migración no SQL: {$mf}");
                    }
                    $migrationEntries[$mf] = $name;
                } else {
                    throw new RuntimeException("Entrada no permitida en paquete: {$name}");
                }
            }
            if (!$hasReleaseJson) {
                throw new RuntimeException('Falta RELEASE.json firmado dentro del paquete.');
            }
            $rawRel = $zip->getFromName('RELEASE.json');
            if (!is_string($rawRel) || $rawRel === '') {
                throw new RuntimeException('Falta RELEASE.json firmado dentro del paquete.');
            }
            $envelope = json_decode($rawRel, true);
            if (!is_array($envelope)) {
                throw new RuntimeException('RELEASE.json no es JSON válido.');
            }
            $ver = admin_uc_verify_envelope($pdo, $envelope, 'release');
            $m = $ver['payload'];
            if (admin_config('env', 'production') !== 'testing') {
                $policyInfo = admin_uc_release_policy();
                $zipShaCheck = strtolower((string) hash_file('sha256', $zipPath));
                $isProdKey = preg_match('/^prod-[A-Za-z0-9._-]+$/D', $ver['kid']) === 1;
                $isAllowedChan = in_array((string) ($m['channel'] ?? ''), $policyInfo['allowed_prod_channels'], true);
                if (!$isProdKey || !$isAllowedChan) {
                    throw new RuntimeException('Paquete no aprobado para distribución.');
                }
                if ($policyInfo['policy'] === 'signed_keyring') {
                    // Autorizado por cadena de confianza RSA-3072 (clave prod-* activa en uc_signing_keys)
                } elseif ($policyInfo['policy'] === 'pinned_sha256' && $policyInfo['pinned_hashes'] !== []) {
                    $matched = false;
                    foreach ($policyInfo['pinned_hashes'] as $ph) {
                        if (hash_equals($ph, $zipShaCheck)) {
                            $matched = true;
                            break;
                        }
                    }
                    if (!$matched) {
                        throw new RuntimeException('Paquete no aprobado para distribución.');
                    }
                } else {
                    throw new RuntimeException('Paquete no aprobado para distribución.');
                }
            }
            if (($m['format'] ?? '') !== 'flus-update-package/2') {
                throw new RuntimeException('Formato de paquete no soportado.');
            }

            // Verificar hashes y conteos exactos de archivos declarados dentro del ZIP
            $filesMap = (array) ($m['files'] ?? []);
            if (count($filesMap) !== count($payloadEntries)) {
                throw new RuntimeException('Los archivos del ZIP no coinciden con el manifiesto.');
            }
            foreach ($filesMap as $rel => $fMeta) {
                $content = $zip->getFromName('payload/' . $rel);
                if (!is_string($content)) {
                    throw new RuntimeException("Falta payload/{$rel} en el ZIP.");
                }
                if (strlen($content) !== (int) ($fMeta['bytes'] ?? -1)
                    || !hash_equals(strtolower((string) ($fMeta['sha256'] ?? '')), hash('sha256', $content))) {
                    throw new RuntimeException("Integridad inválida en payload/{$rel}.");
                }
            }
            $migs = (array) ($m['migrations'] ?? []);
            if (count($migs) !== count($migrationEntries)) {
                throw new RuntimeException('Las migraciones del ZIP no coinciden con el manifiesto.');
            }
            foreach ($migs as $mm) {
                $mf = (string) ($mm['file'] ?? '');
                $mc = $zip->getFromName('migrations/' . $mf);
                if (!is_string($mc) || strlen($mc) !== (int) ($mm['bytes'] ?? -1)
                    || !hash_equals(strtolower((string) ($mm['sha256'] ?? '')), hash('sha256', $mc))) {
                    throw new RuntimeException("Integridad inválida en migrations/{$mf}.");
                }
            }
        } finally {
            $zip->close();
        }

        $releaseId = (string) $m['release_id'];
        $zipSha = (string) hash_file('sha256', $zipPath);
        $zipBytes = (int) filesize($zipPath);
        $safeName = $zipSha . '.zip';
        $destZip = admin_uc_packages_dir() . '/' . $safeName;
        $known = $pdo->prepare('SELECT zip_sha256 FROM uc_releases WHERE release_id = ?');
        $known->execute([$releaseId]);
        $prior = $known->fetchColumn();
        if ($prior !== false && !hash_equals((string)$prior, $zipSha)) {
            throw new RuntimeException('Esa versión ya corresponde a otro paquete.');
        }
        if (!is_file($destZip)) {
            $temp = tempnam(dirname($destZip), 'uc_');
            try {
                if (!$temp || !copy($zipPath, $temp) || hash_file('sha256', $temp) !== $zipSha || !rename($temp, $destZip)) {
                    throw new RuntimeException('No se pudo almacenar el paquete verificado.');
                }
            } finally {
                if ($temp && is_file($temp)) unlink($temp);
            }
        }
        if (hash_file('sha256', $destZip) !== $zipSha) {
            throw new RuntimeException('El paquete guardado no coincide.');
        }

        $initChannel = (string) $m['channel'];
        $st = $pdo->prepare(
            'INSERT INTO uc_releases (
                release_id, version, engine_version, package_type, update_strategy,
                initial_channel, active_channels_json, modalities_json, source_sha, base_ref,
                min_from_version, php_min, mariadb_min, allow_open_cash, release_notes,
                kid, zip_filename, zip_sha256, zip_bytes, files_count, migrations_count,
                manifest_envelope_json, status, published_by
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'published\', ?
            ) ON DUPLICATE KEY UPDATE
                release_notes = VALUES(release_notes)'
        );
        $st->execute([
            $releaseId,
            (string) $m['version'],
            (string) ($m['engine_version'] ?? '4.2.11'),
            (string) ($m['package_type'] ?? 'incremental'),
            (string) ($m['update_strategy'] ?? 'A_FILES_ONLY'),
            $initChannel,
            json_encode([$initChannel], JSON_UNESCAPED_UNICODE),
            json_encode(array_values((array) ($m['modalities'] ?? ['web'])), JSON_UNESCAPED_UNICODE),
            (string) ($m['source_sha'] ?? ''),
            $m['base_ref'] ?? null,
            $m['min_from_version'] ?? null,
            (string) ($m['requirements']['php_min'] ?? '8.2.0'),
            (string) ($m['requirements']['mariadb_min'] ?? '10.4.0'),
            !empty($m['allow_open_cash']) ? 1 : 0,
            (string) ($m['release_notes'] ?? ''),
            $ver['kid'],
            $safeName,
            $zipSha,
            $zipBytes,
            count($filesMap),
            count($migs),
            json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $actor,
        ]);

        return ['ok' => true, 'release_id' => $releaseId, 'version' => (string) $m['version'], 'zip_sha256' => $zipSha, 'channel' => $initChannel];
    }

    function admin_uc_promote_release(PDO $pdo, string $releaseId, string $toChannel, string $actor = 'admin', string $notes = ''): array
    {
        if (!in_array($toChannel, admin_uc_channels(), true)) {
            throw new RuntimeException('Canal destino inválido.');
        }
        $st = $pdo->prepare('SELECT * FROM uc_releases WHERE release_id = ? LIMIT 1');
        $st->execute([$releaseId]);
        $rel = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($rel)) {
            throw new RuntimeException('Versión no encontrada.');
        }
        if ($rel['status'] === 'revoked') {
            throw new RuntimeException('No se puede promover una versión revocada.');
        }
        $channels = json_decode((string) $rel['active_channels_json'], true);
        if (!is_array($channels)) {
            $channels = [(string) $rel['initial_channel']];
        }
        if (!in_array($toChannel, $channels, true)) {
            $channels[] = $toChannel;
        }
        $pdo->prepare('UPDATE uc_releases SET active_channels_json = ? WHERE release_id = ?')
            ->execute([json_encode(array_values(array_unique($channels))), $releaseId]);
        $pdo->prepare(
            'INSERT INTO uc_channel_promotions (release_id, from_channel, to_channel, zip_sha256, source_sha, promoted_by, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $releaseId,
            (string) $rel['initial_channel'],
            $toChannel,
            (string) $rel['zip_sha256'],
            (string) $rel['source_sha'],
            $actor,
            $notes,
        ]);
        return ['ok' => true, 'release_id' => $releaseId, 'active_channels' => $channels, 'zip_sha256' => $rel['zip_sha256']];
    }

    function admin_uc_revoke_release(PDO $pdo, string $releaseId, string $reason, string $actor = 'admin'): array
    {
        $pdo->prepare("UPDATE uc_releases SET status = 'revoked', revoked_reason = ?, revoked_at = NOW() WHERE release_id = ?")
            ->execute([$reason !== '' ? $reason : 'Revocada por administración', $releaseId]);
        // Cancelar automáticamente todos los jobs pendientes, en espera o descargando de esta versión
        $st = $pdo->prepare(
            "UPDATE uc_jobs SET state = 'cancelled', error_code = 'RELEASE_REVOKED', error_message = ?, completed_at = NOW()
             WHERE release_id = ? AND state IN ('pending','waiting_schedule','waiting_cash_close','downloading')"
        );
        $st->execute(['Versión revocada por ' . $actor, $releaseId]);
        $pdo->prepare("UPDATE uc_rollouts SET status = 'paused', paused_reason = 'RELEASE_REVOKED' WHERE release_id = ? AND status = 'active'")
            ->execute([$releaseId]);
        return ['ok' => true, 'release_id' => $releaseId, 'cancelled_jobs' => $st->rowCount()];
    }

    function admin_uc_withdraw_release(PDO $pdo, string $releaseId, string $reason = '', string $actor = 'admin'): array
    {
        $stR = $pdo->prepare('SELECT status FROM uc_releases WHERE release_id = ? LIMIT 1');
        $stR->execute([$releaseId]);
        $status = $stR->fetchColumn();
        if ($status === false) {
            throw new RuntimeException('Versión no encontrada.');
        }
        if ($status === 'revoked') {
            throw new RuntimeException('Una versión revocada no puede pasar a retirada.');
        }
        $pdo->prepare("UPDATE uc_releases SET status = 'withdrawn', revoked_reason = ? WHERE release_id = ?")
            ->execute([$reason !== '' ? substr($reason, 0, 255) : 'Retirada temporalmente por administración', $releaseId]);
        $st = $pdo->prepare(
            "UPDATE uc_jobs SET state = 'cancelled', error_code = 'RELEASE_WITHDRAWN', error_message = ?, completed_at = NOW()
             WHERE release_id = ? AND state IN ('pending','waiting_schedule','waiting_cash_close','downloading')"
        );
        $st->execute(['Versión retirada temporalmente por ' . $actor, $releaseId]);
        $pdo->prepare("UPDATE uc_rollouts SET status = 'paused', paused_reason = 'RELEASE_WITHDRAWN' WHERE release_id = ? AND status = 'active'")
            ->execute([$releaseId]);
        return ['ok' => true, 'release_id' => $releaseId, 'cancelled_jobs' => $st->rowCount()];
    }

    function admin_uc_republish_release(PDO $pdo, string $releaseId, string $actor = 'admin'): array
    {
        $stR = $pdo->prepare('SELECT status FROM uc_releases WHERE release_id = ? LIMIT 1');
        $stR->execute([$releaseId]);
        $status = $stR->fetchColumn();
        if ($status === false) {
            throw new RuntimeException('Versión no encontrada.');
        }
        if ($status === 'revoked') {
            throw new RuntimeException('Una versión revocada no puede re-publicarse.');
        }
        if ($status !== 'withdrawn') {
            throw new RuntimeException('Solo pueden re-publicarse versiones retiradas.');
        }
        $pdo->prepare("UPDATE uc_releases SET status = 'published', revoked_reason = NULL WHERE release_id = ?")
            ->execute([$releaseId]);
        return ['ok' => true, 'release_id' => $releaseId, 'status' => 'published', 'by' => $actor];
    }

    function admin_uc_evaluate_compatibility(array $inst, array $rel): array
    {
        $reasons = [];
        $relStatus = (string) ($rel['status'] ?? '');
        if ($relStatus === 'withdrawn') {
            $reasons[] = 'Versión retirada temporalmente';
        } elseif ($relStatus !== 'published') {
            $reasons[] = 'Versión no publicada o revocada';
        }
        $activeChannels = json_decode((string) ($rel['active_channels_json'] ?? '[]'), true) ?: [];
        $instChan = (string) ($inst['channel'] ?? 'stable');
        $channelOk = false;
        foreach ($activeChannels as $rc) {
            if (admin_uc_channel_allows((string) $rc, $instChan)) {
                $channelOk = true;
                break;
            }
        }
        if (!$channelOk) {
            $reasons[] = "Canal '{$instChan}' no autorizado para esta versión";
        }
        $mods = json_decode((string) ($rel['modalities_json'] ?? '[]'), true) ?: [];
        if (!in_array((string) ($inst['modality'] ?? 'web'), $mods, true)) {
            $reasons[] = 'Modalidad incompatible';
        }
        $phpVer = (string) ($inst['php_version'] ?? '');
        if ($phpVer !== '' && version_compare($phpVer, (string) ($rel['php_min'] ?? '8.2.0'), '<')) {
            $reasons[] = "PHP insuficiente ({$phpVer} < {$rel['php_min']})";
        }
        $mdb = (string) ($inst['mariadb_version'] ?? '');
        if ($mdb !== '' && preg_match('/^(\d+\.\d+\.\d+)/', $mdb, $mm) === 1) {
            if (version_compare($mm[1], (string) ($rel['mariadb_min'] ?? '10.4.0'), '<')) {
                $reasons[] = "MariaDB insuficiente ({$mm[1]} < {$rel['mariadb_min']})";
            }
        }
        if (($inst['schema_provenance'] ?? '') === 'PARTIAL_DATA_MIGRATION_IN_PROGRESS') {
            $reasons[] = 'Migración previa interrumpida';
        }
        $isLegacy = (($inst['schema_provenance'] ?? '') === 'UNTRACKED_NON_EMPTY_SCHEMA');
        if ($isLegacy && ($rel['update_strategy'] ?? '') !== 'D_LEGACY_UNTRACKED') {
            $reasons[] = 'Requiere migración Tipo D (instalación antigua sin historial)';
        }

        $relVer = (string) ($rel['version'] ?? '0');
        $instVerRaw = trim((string) ($inst['commercial_version'] ?? ''));
        $instVer = $instVerRaw !== '' ? $instVerRaw : '0';
        $isUpgrade = version_compare($relVer, $instVer, '>');
        $isSame = ($instVerRaw !== '' && version_compare($relVer, $instVer, '='));
        $isDowngrade = ($instVerRaw !== '' && version_compare($relVer, $instVer, '<'));

        // Determinar soporte real de conservación de turno abierto (paquete AND capacidad del agente)
        $caps = admin_uc_parse_capabilities($inst);
        $strategy = (string) ($rel['update_strategy'] ?? 'A_FILES_ONLY');
        $relAllowsCash = !empty($rel['allow_open_cash']);
        $openCashSupported = false;
        $openCashReason = '';
        if (!$relAllowsCash) {
            $openCashReason = 'Este paquete requiere esperar al cierre de la última caja.';
        } elseif ($strategy === 'A_FILES_ONLY') {
            if ($caps['supports_open_cash_files_only']) {
                $openCashSupported = true;
            } else {
                $openCashReason = 'El agente instalado aún no reporta soporte para actualizar archivos con turno abierto.';
            }
        } elseif ($strategy === 'B_COMPAT_MIGRATIONS') {
            if ($caps['supports_open_cash_compat_migrations']) {
                $openCashSupported = true;
            } else {
                $openCashReason = 'El agente instalado aún no tiene habilitadas las migraciones compatibles con turno abierto.';
            }
        } else {
            $openCashReason = 'Esta estrategia requiere caja cerrada para proteger la integridad de datos.';
        }

        return [
            'compatible' => $reasons === [],
            'reasons' => $reasons,
            'open_cash_warning' => ((int) ($inst['open_cash_sessions'] ?? 0) > 0),
            'is_upgrade' => $isUpgrade,
            'is_same_version' => $isSame,
            'is_downgrade' => $isDowngrade,
            'open_cash_supported' => $openCashSupported,
            'open_cash_reason' => $openCashReason,
        ];
    }

    // Clave de 32 bytes en base64, separada de la BD y del árbol publicado.
    function admin_uc_master_key(): string
    {
        $encoded = getenv('FLUS_UC_MASTER_KEY');
        if (!$encoded) {
            $path = (string)(admin_config('update_center', [])['master_key_file'] ?? '');
            $encoded = $path !== '' && is_readable($path) ? trim((string)file_get_contents($path)) : '';
        }
        $key = base64_decode($encoded, true);
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('Clave privada del centro de actualizaciones no disponible.');
        }
        return $key;
    }

    function admin_uc_seal(string $uid, string $secret): string
    {
        // 12 + 16 + 64 bytes -> 124 en base64, más el prefijo en VARCHAR(128).
        if (strlen($secret) < 24 || strlen($secret) > 64) {
            throw new RuntimeException('Longitud de secreto no admitida.');
        }
        $iv = random_bytes(12);
        $cipher = openssl_encrypt($secret, 'aes-256-gcm', admin_uc_master_key(), OPENSSL_RAW_DATA, $iv, $tag, 'uc:v1:' . $uid, 16);
        if ($cipher === false) {
            throw new RuntimeException('No se pudo proteger la instalación.');
        }
        return 'v1:' . base64_encode($iv . $tag . $cipher);
    }

    function admin_uc_unseal(array $row): string
    {
        $sealed = (string)$row['install_secret'];
        $data = base64_decode(substr($sealed, 3), true);
        if ((int)$row['install_secret_encrypted'] !== 1 || !str_starts_with($sealed, 'v1:')
            || $data === false || strlen($data) < 52 || strlen($data) > 92) {
            throw new RuntimeException('Se requiere migración de credenciales.');
        }
        $value = openssl_decrypt(substr($data, 28), 'aes-256-gcm', admin_uc_master_key(), OPENSSL_RAW_DATA,
            substr($data, 0, 12), substr($data, 12, 16), 'uc:v1:' . $row['installation_uid']);
        if ($value === false) {
            throw new RuntimeException('No se pudo recuperar la credencial.');
        }
        return $value;
    }

    function admin_uc_provision_installation(
        PDO $pdo,
        string $installationUid,
        string $businessLabel,
        string $modality = 'web',
        string $channel = 'lab',
        bool $isPilot = false,
        ?string $secretPlain = null
    ): array {
        admin_uc_ensure_schema($pdo);
        $secret = $secretPlain ?? bin2hex(random_bytes(32));
        $st = $pdo->prepare(
            'INSERT INTO uc_installation_updates (installation_uid, business_label, modality, channel, install_secret, install_secret_encrypted, is_pilot)
             VALUES (?, ?, ?, ?, ?, 1, ?)'
        );
        $st->execute([$installationUid, $businessLabel, $modality, $channel, admin_uc_seal($installationUid, $secret), $isPilot ? 1 : 0]);
        return ['installation_uid' => $installationUid, 'install_secret' => $secret, 'channel' => $channel, 'modality' => $modality];
    }

    function admin_uc_create_job(
        PDO $pdo,
        string $installationUid,
        string $releaseId,
        string $scheduleMode = 'now',
        ?string $scheduledFor = null,
        string $actor = 'admin',
        ?int $rolloutId = null,
        bool $isPilotStep = false,
        bool $preserveOpenCash = false
    ): array {
        // Serializar por instalación para impedir carreras ante doble clic o dos admins simultáneos
        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }
        try {
            $stI = $pdo->prepare('SELECT * FROM uc_installation_updates WHERE installation_uid = ? LIMIT 1 FOR UPDATE');
            $stI->execute([$installationUid]);
            $inst = $stI->fetch(PDO::FETCH_ASSOC);
            if (!is_array($inst)) {
                throw new RuntimeException('Instalación no encontrada.');
            }
            $stR = $pdo->prepare('SELECT * FROM uc_releases WHERE release_id = ? LIMIT 1');
            $stR->execute([$releaseId]);
            $rel = $stR->fetch(PDO::FETCH_ASSOC);
            if (!is_array($rel)) {
                throw new RuntimeException('Versión no encontrada.');
            }
            $compat = admin_uc_evaluate_compatibility($inst, $rel);
            if (!$compat['compatible']) {
                throw new RuntimeException('Instalación incompatible: ' . implode('; ', $compat['reasons']));
            }
            if (!empty($inst['commercial_version']) && !$compat['is_upgrade']) {
                throw new RuntimeException('No se permite instalar una versión igual o anterior a la actual (' . $inst['commercial_version'] . ' → ' . $rel['version'] . ').');
            }
            if ((int) ($inst['updates_paused'] ?? 0) === 1) {
                throw new RuntimeException('Este comercio tiene las actualizaciones pausadas. Reanudalas antes de autorizar una nueva.');
            }
            $allowedModes = ['now', 'after_cash_close', 'scheduled'];
            if (!in_array($scheduleMode, $allowedModes, true)) {
                throw new RuntimeException('Momento de ejecución inválido.');
            }
            $schedNorm = null;
            if ($scheduledFor !== null && trim($scheduledFor) !== '') {
                $tsSched = strtotime(trim($scheduledFor));
                if ($tsSched === false) {
                    throw new RuntimeException('Fecha y hora programadas inválidas.');
                }
                $schedNorm = date('Y-m-d H:i:s', $tsSched);
                $scheduleMode = 'scheduled';
            } elseif ($scheduleMode === 'scheduled') {
                throw new RuntimeException('Indicá la fecha y hora para programar la actualización.');
            }
            if ($preserveOpenCash && !$compat['open_cash_supported']) {
                throw new RuntimeException($compat['open_cash_reason'] !== '' ? $compat['open_cash_reason'] : 'El paquete o el agente instalado no soporta conservar turnos abiertos.');
            }

            // Evitar jobs duplicados activos sobre la misma instalación
            $stDup = $pdo->prepare(
                "SELECT job_uid FROM uc_jobs WHERE installation_uid = ? AND state IN ('pending','waiting_schedule','waiting_cash_close','downloading','verifying','preparing','backing_up','maintenance','migrating','reconciling','activating','verifying_health','recovering') LIMIT 1 FOR UPDATE"
            );
            $stDup->execute([$installationUid]);
            $existingJob = $stDup->fetchColumn();
            if ($existingJob !== false) {
                throw new RuntimeException("Ya existe una actualización activa para este comercio ({$existingJob}).");
            }

            $jobUid = 'ucj_' . bin2hex(random_bytes(10));
            $initState = $schedNorm !== null ? 'waiting_schedule' : ($scheduleMode === 'after_cash_close' && (int) ($inst['open_cash_sessions'] ?? 0) > 0 ? 'waiting_cash_close' : 'pending');
            $st = $pdo->prepare(
                'INSERT INTO uc_jobs (
                    job_uid, rollout_id, installation_uid, release_id, target_version, from_version,
                    package_sha256, schedule_mode, scheduled_for, preserve_open_cash, state, is_pilot_step, authorized_by
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $jobUid,
                $rolloutId,
                $installationUid,
                $releaseId,
                (string) $rel['version'],
                $inst['commercial_version'] ?? null,
                (string) $rel['zip_sha256'],
                $scheduleMode,
                $schedNorm,
                $preserveOpenCash ? 1 : 0,
                $initState,
                $isPilotStep ? 1 : 0,
                $actor,
            ]);
            $cashNote = $preserveOpenCash ? ', conservar_turno=sí' : '';
            $pdo->prepare('INSERT INTO uc_job_events (job_uid, installation_uid, state, detail) VALUES (?, ?, ?, ?)')
                ->execute([$jobUid, $installationUid, $initState, "Autorizada por {$actor} (modo={$scheduleMode}{$cashNote})"]);
            if ($startedTx) {
                $pdo->commit();
            }
            return ['ok' => true, 'job_uid' => $jobUid, 'state' => $initState, 'preserve_open_cash' => $preserveOpenCash];
        } catch (Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    function admin_uc_create_rollout(PDO $pdo, array $installationUids, string $releaseId, array $opts = [], string $actor = 'admin'): array
    {
        $stR = $pdo->prepare('SELECT * FROM uc_releases WHERE release_id = ? LIMIT 1');
        $stR->execute([$releaseId]);
        $rel = $stR->fetch(PDO::FETCH_ASSOC);
        if (!is_array($rel) || $rel['status'] !== 'published') {
            throw new RuntimeException('La versión seleccionada no está publicada.');
        }
        $rolloutUid = 'ucr_' . bin2hex(random_bytes(8));
        $maxConc = max(1, (int) ($opts['max_concurrency'] ?? 1));
        $pilotFirst = !empty($opts['pilot_first']) ? 1 : 0;
        $autoPause = array_key_exists('auto_pause_on_error', $opts) ? (!empty($opts['auto_pause_on_error']) ? 1 : 0) : 1;
        $pdo->prepare(
            'INSERT INTO uc_rollouts (rollout_uid, name, release_id, channel, max_concurrency, pilot_first, auto_pause_on_error, schedule_mode, scheduled_for, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'active\', ?)'
        )->execute([
            $rolloutUid,
            (string) ($opts['name'] ?? "Distribución {$rel['version']}"),
            $releaseId,
            (string) ($opts['channel'] ?? $rel['initial_channel']),
            $maxConc,
            $pilotFirst,
            $autoPause,
            (string) ($opts['schedule_mode'] ?? 'now'),
            !empty($opts['scheduled_for']) ? (string) $opts['scheduled_for'] : null,
            $actor,
        ]);
        $rolloutId = (int) $pdo->lastInsertId();
        $created = [];
        $skipped = [];
        foreach (array_values(array_unique($installationUids)) as $uid) {
            try {
                $stI = $pdo->prepare('SELECT is_pilot FROM uc_installation_updates WHERE installation_uid = ? LIMIT 1');
                $stI->execute([$uid]);
                $isPilot = ((int) $stI->fetchColumn() === 1);
                $j = admin_uc_create_job(
                    $pdo,
                    $uid,
                    $releaseId,
                    (string) ($opts['schedule_mode'] ?? 'now'),
                    !empty($opts['scheduled_for']) ? (string) $opts['scheduled_for'] : null,
                    $actor,
                    $rolloutId,
                    $isPilot
                );
                $created[] = $j['job_uid'];
            } catch (Throwable $e) {
                $skipped[] = ['installation_uid' => $uid, 'reason' => $e->getMessage()];
            }
        }
        return ['ok' => true, 'rollout_id' => $rolloutId, 'rollout_uid' => $rolloutUid, 'jobs_created' => $created, 'skipped' => $skipped];
    }

    function admin_uc_next_job_for_installation(PDO $pdo, string $installationUid): ?array
    {
        $stPause = $pdo->prepare('SELECT updates_paused FROM uc_installation_updates WHERE installation_uid = ? LIMIT 1');
        $stPause->execute([$installationUid]);
        if ((int) $stPause->fetchColumn() === 1) {
            return null;
        }
        $st = $pdo->prepare(
            "SELECT j.*, r.status AS release_status, r.update_strategy, r.allow_open_cash,
                    r.release_notes, r.files_count, r.migrations_count,
                    ro.status AS rollout_status, ro.max_concurrency, ro.pilot_first
             FROM uc_jobs j
             INNER JOIN uc_releases r ON r.release_id = j.release_id
             LEFT JOIN uc_rollouts ro ON ro.id = j.rollout_id
             WHERE j.installation_uid = ?
               AND (
                   j.state IN ('pending','waiting_schedule','waiting_cash_close')
                   OR (j.state = 'downloading' AND j.updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))
               )
             ORDER BY j.id ASC
             LIMIT 1"
        );
        $st->execute([$installationUid]);
        $job = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($job)) {
            return null;
        }
        if ($job['release_status'] !== 'published') {
            return null;
        }
        if ($job['rollout_status'] !== null && $job['rollout_status'] !== 'active') {
            return null;
        }
        // Respetar límite de concurrencia y piloto primero cuando pertenece a un rollout
        if (!empty($job['rollout_id'])) {
            $rid = (int) $job['rollout_id'];
            $maxC = max(1, (int) ($job['max_concurrency'] ?? 1));
            $stAct = $pdo->prepare(
                "SELECT COUNT(*) FROM uc_jobs j
                 LEFT JOIN uc_installation_updates i ON i.installation_uid = j.installation_uid
                 WHERE j.rollout_id = ? AND j.job_uid <> ?
                   AND NOT (j.state = 'downloading' AND COALESCE(i.updates_paused,0) = 1)
                   AND j.state IN ('downloading','verifying','checking_compatibility','preparing','backing_up','maintenance','migrating','reconciling','activating','verifying_health','recovering')"
            );
            $stAct->execute([$rid, $job['job_uid']]);
            if ((int) $stAct->fetchColumn() >= $maxC) {
                return null;
            }
            if ((int) ($job['pilot_first'] ?? 0) === 1 && (int) ($job['is_pilot_step'] ?? 0) === 0) {
                $stPilot = $pdo->prepare(
                    "SELECT COUNT(*) FROM uc_jobs WHERE rollout_id = ? AND is_pilot_step = 1 AND state <> 'completed'"
                );
                $stPilot->execute([$rid]);
                if ((int) $stPilot->fetchColumn() > 0) {
                    return null;
                }
            }
        }
        $meta = admin_uc_release_metadata($job);
        $preserveOpenCash = !empty($job['preserve_open_cash']);
        $authGrant = null;
        try {
            $stSec = $pdo->prepare('SELECT installation_uid, install_secret, install_secret_encrypted FROM uc_installation_updates WHERE installation_uid = ? LIMIT 1');
            $stSec->execute([$installationUid]);
            $secRow = $stSec->fetch(PDO::FETCH_ASSOC);
            if (is_array($secRow)) {
                $plainSec = admin_uc_unseal($secRow);
                $issuedAt = gmdate('c');
                $grantMsg = "UC-AUTH/2.1\n" . $job['job_uid'] . "\n" . $installationUid . "\n" . $job['release_id'] . "\n" . $job['package_sha256'] . "\n" . ($preserveOpenCash ? '1' : '0') . "\n" . $issuedAt;
                $authGrant = [
                    'scope' => 'installation_job',
                    'issued_at' => $issuedAt,
                    'hmac_sha256' => hash_hmac('sha256', $grantMsg, $plainSec),
                ];
            }
        } catch (Throwable $e) {
            $authGrant = null;
        }
        $out = [
            'job_uid' => (string) $job['job_uid'],
            'release_id' => (string) $job['release_id'],
            'version' => (string) $job['target_version'],
            'package_sha256' => (string) $job['package_sha256'],
            'schedule_mode' => (string) $job['schedule_mode'],
            'scheduled_for' => empty($job['scheduled_for']) ? null
                : (new DateTimeImmutable((string) $job['scheduled_for'], new DateTimeZone(date_default_timezone_get())))->format(DATE_ATOM),
            'preserve_open_cash' => $preserveOpenCash,
            'update_strategy' => $meta['update_strategy'],
            'allow_open_cash' => $meta['allow_open_cash'],
            'requires_maintenance' => $meta['requires_maintenance'],
            'estimated_downtime_sec' => $meta['estimated_downtime_sec'],
            'release_notes' => (string) ($job['release_notes'] ?? ''),
        ];
        if ($authGrant !== null) {
            $out['authorization'] = $authGrant;
        }
        return $out;
    }

    // Only the authenticated check-in issues a reservation. Other callers can inspect eligibility.
    function admin_uc_claim_job_for_installation(PDO $pdo, string $installationUid): ?array
    {
        $candidate = admin_uc_next_job_for_installation($pdo, $installationUid);
        if ($candidate === null) {
            return null;
        }
        $lookup = $pdo->prepare('SELECT rollout_id FROM uc_jobs WHERE job_uid = ? AND installation_uid = ?');
        $lookup->execute([$candidate['job_uid'], $installationUid]);
        $rid = $lookup->fetchColumn();
        if ($rid === false) {
            return null;
        }
        if (!$rid) {
            if ($pdo->inTransaction()) {
                return $candidate;
            }
            $pdo->beginTransaction();
            try {
                $lock = $pdo->prepare('SELECT updates_paused FROM uc_installation_updates WHERE installation_uid = ? FOR UPDATE');
                $lock->execute([$installationUid]);
                if ((string)$lock->fetchColumn() !== '0') {
                    return null;
                }
                $claim = $pdo->prepare(
                    "UPDATE uc_jobs SET state='downloading', updated_at=NOW()
                     WHERE job_uid=? AND installation_uid=?
                       AND (state IN ('pending','waiting_schedule','waiting_cash_close')
                       OR (state='downloading' AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)))"
                );
                $claim->execute([$candidate['job_uid'], $installationUid]);
                if ($claim->rowCount() !== 1) {
                    return null;
                }
                $pdo->commit();
                return $candidate;
            } finally {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            }
        }

        // The first consistent read must occur AFTER the rollout mutex is acquired.
        // Starting a new transaction avoids reusing an older REPEATABLE READ snapshot.
        if ($pdo->inTransaction()) {
            throw new LogicException('La asignación requiere una transacción propia.');
        }
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT status FROM uc_rollouts WHERE id = ? FOR UPDATE');
            $lock->execute([$rid]);
            if ($lock->fetchColumn() !== 'active') {
                return null;
            }
            $lock = $pdo->prepare('SELECT updates_paused FROM uc_installation_updates WHERE installation_uid = ? FOR UPDATE');
            $lock->execute([$installationUid]);
            if ((string)$lock->fetchColumn() !== '0') {
                return null;
            }
            $lock = $pdo->prepare('SELECT id FROM uc_jobs WHERE job_uid = ? AND installation_uid = ? AND rollout_id = ? FOR UPDATE');
            $lock->execute([$candidate['job_uid'], $installationUid, $rid]);
            $id = $lock->fetchColumn();
            if (!$id) {
                return null;
            }
            $job = admin_uc_next_job_for_installation($pdo, $installationUid);
            if ($job === null || $candidate['job_uid'] !== $job['job_uid']) {
                return null;
            }
            $claim = $pdo->prepare(
                "UPDATE uc_jobs SET state='downloading', updated_at=NOW()
                 WHERE id=? AND (state IN ('pending','waiting_schedule','waiting_cash_close')
                 OR (state='downloading' AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)))"
            );
            $claim->execute([$id]);
            if ($claim->rowCount() !== 1) {
                return null;
            }
            $pdo->commit();
            return $job;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    function admin_uc_verify_agent_request(PDO $pdo, string $method, string $signPath, string $rawBody): array
    {
        admin_uc_ensure_schema($pdo);
        $instUid = trim((string) ($_SERVER['HTTP_X_FLUS_INSTALLATION'] ?? ''));
        $tsStr = trim((string) ($_SERVER['HTTP_X_FLUS_TIMESTAMP'] ?? ''));
        $nonce = trim((string) ($_SERVER['HTTP_X_FLUS_NONCE'] ?? ''));
        $sig = strtolower(trim((string) ($_SERVER['HTTP_X_FLUS_SIGNATURE'] ?? '')));

        if ($instUid === '' || $tsStr === '' || !ctype_digit($tsStr) || $nonce === '' || strlen($nonce) < 16 || $sig === '') {
            return ['ok' => false, 'http' => 401, 'error' => 'MISSING_AUTH_HEADERS'];
        }
        $ts = (int) $tsStr;
        if (abs(time() - $ts) > 300) {
            return ['ok' => false, 'http' => 401, 'error' => 'TIMESTAMP_OUT_OF_WINDOW'];
        }
        $st = $pdo->prepare('SELECT * FROM uc_installation_updates WHERE installation_uid = ? LIMIT 1');
        $st->execute([$instUid]);
        $inst = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($inst)) {
            return ['ok' => false, 'http' => 401, 'error' => 'UNKNOWN_INSTALLATION'];
        }
        try {
            $secret = admin_uc_unseal($inst);
            unset($inst['install_secret']);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'http' => 503, 'error' => 'INSTALLATION_KEY_UNAVAILABLE'];
        }
        $expected = admin_uc_hmac_request($secret, $method, $signPath, $ts, $nonce, $rawBody);
        if (!hash_equals($expected, $sig)) {
            return ['ok' => false, 'http' => 401, 'error' => 'INVALID_HMAC_SIGNATURE'];
        }
        // Anti-replay: nonce único por instalación
        try {
            $pdo->prepare('INSERT INTO uc_api_nonces (installation_uid, nonce, request_ts) VALUES (?, ?, ?)')
                ->execute([$instUid, $nonce, $ts]);
        } catch (PDOException $e) {
            return ['ok' => false, 'http' => 409, 'error' => 'REPLAY_NONCE_DETECTED'];
        }
        // Limpieza ligera de nonces viejos (> 1 hora)
        $pdo->prepare('DELETE FROM uc_api_nonces WHERE request_ts < ?')->execute([time() - 3600]);
        return ['ok' => true, 'installation' => $inst];
    }

    function admin_uc_update_installation_settings(PDO $pdo, string $installationUid, array $settings): void
    {
        $channel = (string) ($settings['channel'] ?? 'lab');
        if (!in_array($channel, admin_uc_channels(), true)) {
            throw new RuntimeException('Canal inválido.');
        }
        $isPilot = !empty($settings['is_pilot']) ? 1 : 0;
        $paused = !empty($settings['updates_paused']) ? 1 : 0;
        $label = trim((string) ($settings['business_label'] ?? ''));
        $clientId = isset($settings['client_id']) && (int) $settings['client_id'] > 0 ? (int) $settings['client_id'] : null;

        if ($label !== '') {
            $pdo->prepare('UPDATE uc_installation_updates SET business_label = ?, channel = ?, is_pilot = ?, updates_paused = ?, client_id = ? WHERE installation_uid = ?')
                ->execute([substr($label, 0, 190), $channel, $isPilot, $paused, $clientId, $installationUid]);
        } else {
            $pdo->prepare('UPDATE uc_installation_updates SET channel = ?, is_pilot = ?, updates_paused = ?, client_id = ? WHERE installation_uid = ?')
                ->execute([$channel, $isPilot, $paused, $clientId, $installationUid]);
        }
    }

    function admin_uc_rotate_installation_secret(PDO $pdo, string $installationUid): array
    {
        $st = $pdo->prepare('SELECT installation_uid FROM uc_installation_updates WHERE installation_uid = ? LIMIT 1');
        $st->execute([$installationUid]);
        if (!$st->fetchColumn()) {
            throw new RuntimeException('Instalación no encontrada.');
        }
        $newSecret = bin2hex(random_bytes(32));
        $sealed = admin_uc_seal($installationUid, $newSecret);
        $pdo->prepare('UPDATE uc_installation_updates SET install_secret = ?, install_secret_encrypted = 1 WHERE installation_uid = ?')
            ->execute([$sealed, $installationUid]);
        return ['installation_uid' => $installationUid, 'install_secret' => $newSecret];
    }

    function admin_uc_retry_job(PDO $pdo, string $jobUid, string $actor = 'admin'): array
    {
        $st = $pdo->prepare('SELECT * FROM uc_jobs WHERE job_uid = ? LIMIT 1');
        $st->execute([$jobUid]);
        $old = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($old)) {
            throw new RuntimeException('Trabajo no encontrado.');
        }
        if (!in_array((string) $old['state'], ['failed', 'cancelled', 'recovery_completed'], true)) {
            throw new RuntimeException('Solo se pueden reintentar trabajos fallidos, cancelados o ya recuperados.');
        }
        return admin_uc_create_job(
            $pdo,
            (string) $old['installation_uid'],
            (string) $old['release_id'],
            (string) ($old['schedule_mode'] ?? 'after_cash_close'),
            null,
            $actor,
            null,
            ((int) ($old['is_pilot_step'] ?? 0) === 1)
        );
    }

    function admin_uc_stale_jobs(PDO $pdo, int $minutes = 15): array
    {
        $mins = max(5, $minutes);
        $st = $pdo->prepare(
            "SELECT j.job_uid, j.installation_uid, j.target_version, j.state, j.updated_at, i.business_label
             FROM uc_jobs j
             LEFT JOIN uc_installation_updates i ON i.installation_uid = j.installation_uid
             WHERE j.state IN ('downloading','verifying','preparing','backing_up','maintenance','migrating','reconciling','activating','verifying_health','recovering')
               AND j.updated_at < DATE_SUB(NOW(), INTERVAL ? MINUTE)
             ORDER BY j.updated_at ASC"
        );
        $st->execute([$mins]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}
