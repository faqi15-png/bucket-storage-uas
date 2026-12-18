<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

function is_admin_authenticated(): bool
{
    return isset($_SESSION['admin_id'])
        && is_int($_SESSION['admin_id'])
        && $_SESSION['admin_id'] > 0;
}

function require_admin(): void
{
    start_app_session();
    header('Cache-Control: no-store, private');
}
