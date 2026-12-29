<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/license-generator.php';
require_once __DIR__ . '/license-cloud.php';
require_once __DIR__ . '/license-events.php';
require_once __DIR__ . '/license-notifications.php';
require_once __DIR__ . '/cloud-sync.php';
require_once __DIR__ . '/client-merge.php';
require_once __DIR__ . '/web-instances.php';
require_once __DIR__ . '/update-center.php';

admin_start_session();
