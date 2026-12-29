<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/../includes/security.php';

if (admin_is_logged_in()) {
    redirect_to(admin_url('index.php'));
}

$error = null;

if (request_is_post()) {
    verify_csrf();

    $login = trim((string) ($_POST['login'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $clientIp = security_client_ip();
    $loginIdentifier = strtolower($login);
    $rateLimited = false;

    if ($login !== '' && $password !== '') {
        try {
            $ipLimit = security_rate_limit('admin_login_ip', $clientIp, 10, 900);
            $loginLimit = security_rate_limit('admin_login_identifier', $loginIdentifier, 5, 900);
            if (!$ipLimit['allowed'] || !$loginLimit['allowed']) {
                $rateLimited = true;
                http_response_code(429);
                header('Retry-After: ' . max($ipLimit['retry_after'], $loginLimit['retry_after']));
                $error = 'Demasiados intentos. Esperá unos minutos antes de volver a probar.';
            }
        } catch (Throwable $e) {
            $rateLimited = true;
            $error = admin_public_error($e, 'No se pudo validar el acceso en este momento.');
        }
    }

    if ($rateLimited) {
        // The public error was set above.
    } elseif ($login === '' || $password === '') {
        $error = 'Ingresá usuario o email y contraseña.';
    } else {
        try {
            $pdo = admin_db();

            $stmt = $pdo->prepare("
                SELECT id, username, email, full_name, password_hash, is_active
                FROM admin_users
                WHERE (username = :username OR email = :email)
                LIMIT 1
            ");

            $stmt->execute([
                'username' => $login,
                'email' => $login,
            ]);

            $user = $stmt->fetch();

            if (!$user || !(int) $user['is_active']) {
                $error = 'Credenciales inválidas.';
            } elseif (!password_verify($password, (string) $user['password_hash'])) {
                $error = 'Credenciales inválidas.';
            } else {
                security_rate_limit_reset('admin_login_ip', $clientIp);
                security_rate_limit_reset('admin_login_identifier', $loginIdentifier);
                admin_login_user($user);

                $update = $pdo->prepare('UPDATE admin_users SET last_login_at = NOW() WHERE id = :id');
                $update->execute([
                    'id' => (int) $user['id'],
                ]);

                set_flash('success', 'Bienvenido al panel.');
                redirect_to(admin_url('index.php'));
            }
        } catch (Throwable $e) {
            $error = admin_public_error($e, 'No se pudo iniciar sesión. Revisá la configuración del panel.');
        }
    }
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Ingreso · <?= e(admin_config('app_name', 'FLUS Admin')) ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <link rel="icon" type="image/png" href="<?= e(admin_public_asset_url('img/favicon.png')) ?>">
    <link rel="stylesheet" href="<?= e(admin_url('assets/css/admin.css?v=' . (is_file(__DIR__ . '/assets/css/admin.css') ? filemtime(__DIR__ . '/assets/css/admin.css') : time()))) ?>">
</head>
<body class="login-page">
    <section class="login-card">
        <span class="sidebar__eyebrow">Acceso privado</span>
        <h1><?= e(admin_config('app_name', 'FLUS Admin')) ?></h1>
        <p>Panel interno para gestionar clientes, licencias, pagos y vencimientos de FLUS.</p>

        <?php if ($error): ?>
            <div class="alert alert--error"><?= e($error) ?></div>
        <?php endif; ?>

        <?php if (($_GET['logged_out'] ?? '') === '1'): ?>
            <div class="alert alert--success">Sesión cerrada correctamente.</div>
        <?php endif; ?>

        <?php if ($flash = get_flash()): ?>
            <div class="alert alert--<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div>
        <?php endif; ?>

        <form method="post" novalidate>
            <?= csrf_input() ?>

            <label>
                Usuario o email
                <input type="text" name="login" value="<?= e(old_input('login')) ?>" autocomplete="username" required>
            </label>

            <label>
                Contraseña
                <input type="password" name="password" autocomplete="current-password" required>
            </label>

            <button type="submit" class="button button--block">Ingresar</button>
        </form>
    </section>
</body>
</html>
