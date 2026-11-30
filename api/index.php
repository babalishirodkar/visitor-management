<?php
/**
 * GateDesk API Router (matching sungmi-erp pattern)
 * Central router: call with ?resource=gate&action=stats or POST JSON {resource, action, ...}
 */

define('API_ROUTER', true);
define('API_REQUEST', true);
if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
}

if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

require_once __DIR__ . '/../includes/helpers.php';
require_api_auth();

$raw = file_get_contents('php://input');
$json = json_decode($raw, true) ?: [];
$data = array_merge($_GET, $json, $_POST);

$resource = $_GET['resource'] ?? ($data['resource'] ?? '');
$action = $_GET['action'] ?? ($data['action'] ?? '');

if (!$resource) {
    echo json_encode(['success' => false, 'message' => 'Resource required']);
    exit;
}

$allowed = [
    'gate',
    'appointments',
    'visitors',
    'walkin',
    'approvals',
    'passes',
    'watchlist',
    'material_inward',
    'material_outward',
    'returns',
    'contractors',
    'safety',
    'vehicles',
    'reports',
    'notifications',
    'audit',
    'organization',
    'users',
    'dashboard',
    'permissions'
];

if (!in_array($resource, $allowed, true)) {
    echo json_encode(['success' => false, 'message' => 'Unknown resource: ' . htmlspecialchars($resource)]);
    exit;
}

$path = __DIR__ . '/' . $resource . '.php';
if (!file_exists($path)) {
    echo json_encode(['success' => false, 'message' => 'Resource handler not found']);
    exit;
}

// Forward request to module handler
require $path;
