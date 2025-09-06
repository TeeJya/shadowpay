<?php
require_once __DIR__ . '/lib.php';

header('Content-Type: application/json');

// Get inputs
$reference = $_GET['reference'] ?? null;
$api_key   = $_GET['api_key'] ?? null;

if (!$reference || !$api_key) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Missing reference or api_key']);
    exit;
}

// Load users to find merchant
$users = read_json('users.json', []);
$user_id = null;

foreach ($users as $user) {
    if (!empty($user['api_keys'])) {
        foreach ($user['api_keys'] as $key) {
            if ($key['key'] === $api_key) {
                $user_id = $user['id']; // <-- use "id"
                break 2; // stop both loops
            }
        }
    }
}

if (!$user_id) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Invalid API key']);
    exit;
}

// Load payments
$all = read_json('payments.json', ['payments' => []]);

// Find the payment belonging to this user
foreach ($all['payments'] as $p) {
    // Use merchant_id if present, else fallback to id
    $merchant = $p['merchant_id'] ?? $p['id'] ?? null;
    if ($merchant === $user_id) {
        $p['id'] = $user_id; // Add user id to response
        echo json_encode(['ok' => true, 'payment' => $p]);
        exit;
    }
}

// If not found
http_response_code(404);
echo json_encode(['ok' => false, 'error' => 'Payment not found or not yours']);
