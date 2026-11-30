<?php
// Prevent multiple inclusions
if (!defined('CONFIG_LOADED')) {
    define('CONFIG_LOADED', true);

    // Set application timezone to match local server time (IST +05:30)
    date_default_timezone_set('Asia/Kolkata');

    // Dynamic Protocol & Host Detection
    $is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') 
        || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    $protocol = $is_https ? 'https://' : 'http://';
    $http_host = $_SERVER['HTTP_HOST'] ?? 'localhost';

    // Resolve the mount path for WAMP subfolders and PHP's built-in server.
    $app_root = str_replace('\\', '/', __DIR__);
    $script_file = str_replace('\\', '/', $_SERVER['SCRIPT_FILENAME'] ?? '');
    $script_name = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
    $base_url_path = '';
    if (str_starts_with($script_file, $app_root . '/')) {
        $relative_script = substr($script_file, strlen($app_root));
        if (str_ends_with($script_name, $relative_script)) {
            $base_url_path = substr($script_name, 0, -strlen($relative_script));
        }
    }
    $site_url = $protocol . $http_host . rtrim($base_url_path, '/') . '/';

    define('SITE_URL', $site_url);
    define('BASE_PATH', str_replace('\\', '/', __DIR__));

    // Database Configuration (Ready for MySQL integration)
    $db_host = "localhost";
    $db_user = "root";
    $db_pass = "";
    $db_name = "visitor_management";

    // Global site constants
    define('APP_NAME', 'GateDesk');
    define('APP_TAGLINE', 'Enterprise Visitor & Gate Pass Management');
    define('EARLY_ENTRY_GRACE_MIN', 30);
    define('OVERSTAY_GRACE_MIN', 15);
    define('OVERSTAY_REMINDER_MIN', 30);
    define('MAX_PASS_REISSUES', 2);

    if (!defined('INWARD_RECEIPT_REMINDER_HOURS')) define('INWARD_RECEIPT_REMINDER_HOURS', 24);
    if (!defined('INWARD_RECEIPT_ESCALATION_HOURS')) define('INWARD_RECEIPT_ESCALATION_HOURS', 72);
    if (!defined('MATERIAL_OUT_PASS_VALID_DAYS')) define('MATERIAL_OUT_PASS_VALID_DAYS', 3);
    if (!defined('MATERIAL_IN_PASS_VALID_DAYS')) define('MATERIAL_IN_PASS_VALID_DAYS', 30);
    if (!defined('INWARD_OVER_RECEIPT_TOLERANCE_PERCENT')) define('INWARD_OVER_RECEIPT_TOLERANCE_PERCENT', 5);
    if (!defined('BLOCK_BLOCKED_VEHICLES')) define('BLOCK_BLOCKED_VEHICLES', false);

    // Gate pass card dimensions (portrait, 3 x 4 in)
    define('PASS_WIDTH_MM', 76);
    define('PASS_HEIGHT_MM', 102);
}
