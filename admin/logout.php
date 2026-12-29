<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if (!request_is_post()) {
    redirect_to(admin_url('index.php'));
}

verify_csrf();

if (session_status() === PHP_SESSION_ACTIVE) {
    admin_logout_user();
}

redirect_to(admin_url('login.php?logged_out=1'));
