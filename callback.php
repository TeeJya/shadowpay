<?php
// callback.php — handles subscription + customer payments
require_once __DIR__ . '/lib.php';

session_start();
header('Content-Type: application/json');

// --- Simple logger ---
function log_event($message) {
    $logDir = __DIR__ . '/logs';
    if (!is_dir($logDir)) {
        mkdir($logDir, 0777, true);
    }
    $file = $logDir . '/callback.log';
    $entry = "[" . date('Y-m-d H:i:s') . "] " . $message . "\n";
    file_put_contents($file, $entry, FILE_APPEND);
}

// Read raw request
$raw = file_get_contents('php://input');
$data = json_decode($raw, true);

// Log raw input for debugging
log_event("RAW: " . $raw);

// Fallback for providers sending form-data
if (!is_array($data)) {
    $data = $_POST;
    log_event("POST: " . json_encode($data));
}

// Extract fields (reference is now user id or MerchantRequestID)
$reference = $data['user_id'] ?? $data['reference'] ?? $data['order_id'] ?? null;

if (!$reference && isset($data['Body']['stkCallback']['MerchantRequestID'])) {
    $reference = $data['Body']['stkCallback']['MerchantRequestID'];
}
if (!$reference && isset($data['Body']['stkCallback']['CheckoutRequestID'])) {
    $reference = $data['Body']['stkCallback']['CheckoutRequestID'];
}

// Always use reference as merchant_id
$merchant_id = $reference;

$status = strtolower($data['status'] ?? $data['Body']['stkCallback']['ResultCode'] ?? '');
$txn_id = $data['transaction_id'] ?? $data['Body']['stkCallback']['CheckoutRequestID'] ?? null;

// --- Extract CallbackMetadata ---
$amount   = null;
$phone    = null;
$account  = null;
$receipt  = null;

if (isset($data['Body']['stkCallback']['CallbackMetadata']['Item'])) {
    foreach ($data['Body']['stkCallback']['CallbackMetadata']['Item'] as $item) {
        switch ($item['Name']) {
            case 'Amount':
                $amount = $item['Value'];
                break;
            case 'MpesaReceiptNumber':
                $receipt = $item['Value'];
                break;
            case 'PhoneNumber':
                $phone = $item['Value'];
                break;
            case 'AccountReference':
            case 'BillRefNumber':
                $account = $item['Value'];
                break;
        }
    }
}

// --- Build description ---
if ($amount && $phone) {
    $description = "Payment of Ksh $amount from $phone" . ($account ? " to wallet $account" : "");
} elseif ($phone || $account) {
    $description = "Payment from $phone to wallet $account";
} else {
    $description = $data['Body']['stkCallback']['ResultDesc'] ?? "No phone/account info in callback";
}

log_event("Extracted: reference=$reference, status=$status, amount=$amount, txn_id=$txn_id, phone=$phone, account=$account");

// --- Validate reference ---
if (!$reference) {
    http_response_code(400);
    log_event("❌ Missing reference");
    echo json_encode(['ok' => false, 'error' => 'Missing reference']);
    exit;
}

// Load existing payments
$all = read_json('payments.json', ['payments' => []]);

// --- Determine merchant_id ---
$merchant_id = null;

// Case 1: merchant is logged in (subscription payment)
if (isset($_SESSION['user']['id'])) {
    $merchant_id = $_SESSION['user']['id'];
    log_event("Merchant ID from session: $merchant_id");
} else {
    // Case 2: external customer payment
    foreach ($all['payments'] as $p) {
        if ($p['reference'] === $reference && isset($p['merchant_id'])) {
            $merchant_id = $p['merchant_id'];
            log_event("Merchant ID from existing payment: $merchant_id");
            break;
        }
    }
}

// If still no merchant found → fallback to reference
if (!$merchant_id) {
    $merchant_id = $reference;
    log_event("Merchant ID from reference: $merchant_id");
}

// Extract provider reference
$provider_reference = $data['Body']['stkCallback']['MerchantRequestID'] ?? $data['Body']['stkCallback']['CheckoutRequestID'] ?? null;

// Try to resolve user id from mapping, but don’t fail hard
$user_id = null;
if ($provider_reference) {
    $user_id = get_user_id_by_reference($provider_reference);
}
if (!$user_id) {
    log_event("⚠️ Unable to resolve user mapping for provider reference $provider_reference. Falling back to merchant_id=$merchant_id");
    $user_id = $merchant_id; // fallback instead of rejecting
}

// --- Save or update payment ---
$found = false;
foreach ($all['payments'] as &$p) {
    $p_merchant = $p['merchant_id'] ?? $p['id'] ?? null;
    if ($p['reference'] === $reference && $p_merchant === $merchant_id) {
        $p['status']      = $status ?: $p['status'];
        $p['amount']      = $amount ?: $p['amount'];
        $p['txn_id']      = $txn_id ?: $p['txn_id'];
        $p['description'] = $description;
        $p['updated_at']  = date('c');
        $found = true;
        log_event("Updated existing payment $reference for merchant $merchant_id");
        break;
    }
}

if (!$found) {
    $all['payments'][] = [
        'reference'   => $reference,
        'merchant_id' => $merchant_id,
        'status'      => $status ?: 'pending',
        'amount'      => $amount,
        'txn_id'      => $txn_id,
        'description' => $description,
        'created_at'  => date('c'),
        'updated_at'  => date('c')
    ];
    log_event("Created new payment $reference for merchant $merchant_id");
}

// Save back to payments.json
write_json('payments.json', $all);

// --- Handle subscription auto-activation ---
if ($status === '0' || $status === 'success') { // Safaricom uses 0 for success
    $users = read_json('users.json', []);

    foreach ($users as &$user) {
        if ($user['id'] === $merchant_id) {
            if (!empty($user['subscription']['pending_requests'])) {
                foreach ($user['subscription']['pending_requests'] as &$req) {
                    if ($req['id'] === $reference) {
                        // Approve subscription
                        $user['subscription']['status'] = 'active';
                        $user['subscription']['active_until'] = strtotime("+{$req['duration_value']} {$req['duration_unit']}");
                        $req['status'] = 'approved';
                        $req['paid_at'] = time();
                        log_event("✅ Subscription activated for user $merchant_id, request $reference");
                        break;
                    }
                }
            }
            break;
        }
    }

    write_json('users.json', $users);
}

// --- Response ---
$response = [
    'ok'        => true,
    'reference' => $reference,
    'status'    => $status,
    'merchant'  => $merchant_id,
    'desc'      => $description
];

log_event("Response: " . json_encode($response));

echo json_encode($response);
