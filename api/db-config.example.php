<?php
/**
 * Optional Hostinger MySQL configuration.
 * Copy this file to `api/db-config.php` on the server (never commit `db-config.php` to Git).
 * When `api/db-config.php` is absent, `api/enquiry.php` automatically stores enquiries in SQLite (`api/enquiries.db`).
 */
return [
    'driver'   => 'mysql',
    'host'     => 'localhost',
    'port'     => '3306',
    'dbname'   => 'uXXXXXXXXX_brookstone',
    'username' => 'uXXXXXXXXX_admin',
    'password' => 'REPLACE_WITH_MYSQL_PASSWORD',
    'charset'  => 'utf8mb4',
];
