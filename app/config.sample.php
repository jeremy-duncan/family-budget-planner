<?php
// Family Budget Planner configuration. install.sh writes this to /etc/budgetapp/config.php
// (owner root, group www-data, mode 0640). Keep it out of the web root.
return [
    'app_name'             => 'Family Budget Planner',
    'db_dsn'               => 'pgsql:host=localhost;port=5432;dbname=budgetapp',
    'db_user'              => 'budgetapp',
    'db_pass'              => 'CHANGE_ME',
    // 32 random bytes, base64 (openssl rand -base64 32). Encrypts MFA secrets; keep it with your backups.
    'secret_key'           => 'CHANGE_ME',
    // Let visitors create their own accounts (they start as Viewers and must enroll MFA).
    'allow_registration'   => false,
    'session_idle_minutes' => 30,
];
