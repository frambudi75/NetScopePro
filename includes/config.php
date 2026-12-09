<?php
ob_start();
/**
 * NetScope Pro Configuration
 */

// Auto-Detection for Docker Environment
if (getenv('DOCKER_ENV') === '1') {
    require_once __DIR__ . '/config.docker.php';
} else {
    // Database Configuration (Default for XAMPP / Local)
    define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
    define('DB_PORT', getenv('DB_PORT') ?: '3306');
    define('DB_NAME', getenv('DB_NAME') ?: 'ipmanage');
    define('DB_USER', getenv('DB_USER') ?: 'root');
    define('DB_PASS', getenv('DB_PASS') ?: '');
}

if (file_exists(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}
require_once __DIR__ . '/version.php';
require_once __DIR__ . '/settings.helper.php';
require_once __DIR__ . '/updater.php';

// Regional Settings
date_default_timezone_set('Asia/Jakarta');
if (is_dir('D:/xampp/php/extras/mibs')) {
    putenv("MIBDIRS=D:/xampp/php/extras/mibs");
} elseif (is_dir('C:/xampp/php/extras/mibs')) {
    putenv("MIBDIRS=C:/xampp/php/extras/mibs");
}

// Dynamic Configuration from Database
define('DISCOVERY_AGGRESSIVE_MODE', Settings::enabled('discovery_aggressive'));
define('ENABLE_NMAP_FALLBACK', Settings::enabled('nmap_enabled'));
define('ENABLE_MASSCAN', Settings::enabled('masscan_enabled'));
define('MASSCAN_RATE', max(100, (int)Settings::get('masscan_rate', 1000)));

// Dynamic App Base Path Detection (supports root, subfolders, and reverse proxies)
if (!defined('APP_BASE_PATH')) {
    $doc_root = !empty($_SERVER['DOCUMENT_ROOT']) ? str_replace('\\', '/', realpath($_SERVER['DOCUMENT_ROOT']) ?: $_SERVER['DOCUMENT_ROOT']) : '';
    $app_dir = str_replace('\\', '/', realpath(__DIR__ . '/..') ?: '');
    if ($doc_root && $app_dir && strpos($app_dir, $doc_root) === 0) {
        $sub = substr($app_dir, strlen($doc_root));
        $base = '/' . trim(str_replace('\\', '/', $sub), '/');
        $base = ($base === '/') ? '/' : $base . '/';
    } else {
        $script_dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
        $base = ($script_dir === '/' || $script_dir === '.' || $script_dir === '') ? '/' : rtrim($script_dir, '/') . '/';
    }
    define('APP_BASE_PATH', $base);
}

// Application Configuration
if (!defined('APP_NAME')) define('APP_NAME', 'NetScope Pro');
if (!defined('APP_URL')) define('APP_URL', getenv('APP_URL') ?: 'http://localhost/netscopepro');
if (!defined('ENCRYPTION_KEY')) define('ENCRYPTION_KEY', getenv('ENCRYPTION_KEY') ?: '');
if (!defined('DEVELOPER_EMAIL')) define('DEVELOPER_EMAIL', 'frambudihabib@gmail.com');

// Error reporting (exclude deprecation notices for PHP 8.1+ compatibility)
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
ini_set('display_errors', 1);

// Standard success/error responses
if (!function_exists('json_response')) {
function json_response($data, $status = 200) {
    if (ob_get_length()) ob_clean(); // Clear any warnings/garbage before JSON
    header('Content-Type: application/json');
    http_response_code($status);
    echo json_encode($data);
    exit;
}
}

/**
 * Auth Helpers
 */
function is_admin() {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'admin';
}

function is_viewer() {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'viewer';
}
