<?php
// Family Budget Planner configuration. install.sh writes this to /etc/budgetapp/config.php
// (owner root, group www-data, mode 0640). Keep it out of the web root.
return [
    'app_name'             => 'Family Budget Planner',
    'db_dsn'               => 'pgsql:host=localhost;port=5432;dbname=budgetapp',
    'db_user'              => 'budgetapp',
    'db_pass'              => 'CHANGE_ME',
    // Let visitors create their own accounts. Leave false and use app/bin/create-user.php instead.
    'allow_registration'   => false,
    'session_idle_minutes' => 30,
];
