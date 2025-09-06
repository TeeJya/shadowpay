<?php
// index.php - Complete Merchant Portal & Payment Gateway
// Features: User Auth, Profile Management, Payment Accounts, Payment Links, API Keys, Subscriptions.
// All-in-one file, no database required.

// --- CONFIGURATION & SETUP ---
date_default_timezone_set('Africa/Nairobi');
if (session_status() == PHP_SESSION_NONE) {
    session_start();
}

define('USERS_FILE', __DIR__ . '/users.json');
define('ADMIN_CONFIG_FILE', __DIR__ . '/admin_config.json');
define('MPESA_LOG', __DIR__ . '/mpesa_log.json');
define('REPORTS_FILE', __DIR__ . '/reports.json');
define('PAYMENTS_FILE', __DIR__ . '/payments.json');
// IMPORTANT: Use a secure, randomly generated 32-byte key.
define('ENC_KEY', hex2bin('3f1a5b6c7d8e9fa0b1c2d3e4f506172839a4b5c6d7e8f9a0b1c2d3e4f5a6b7c8'));

// --- HELPER FUNCTIONS ---
function respondJson($arr, $code = 200){ http_response_code($code); header('Content-Type:application/json'); echo json_encode($arr); exit; }
function now_ts(){ return time(); }
function encryptVal($plain){ $iv = random_bytes(16); $ct = openssl_encrypt($plain,'AES-256-CBC', ENC_KEY, OPENSSL_RAW_DATA, $iv); return base64_encode($iv.$ct); }
function decryptVal($b64){ $data = @base64_decode($b64); if ($data===false || strlen($data) < 17) return null; $iv = substr($data,0,16); $ct = substr($data,16); return openssl_decrypt($ct,'AES-256-CBC', ENC_KEY, OPENSSL_RAW_DATA, $iv); }
function load_users(){ if(!file_exists(USERS_FILE)) return []; $s = @file_get_contents(USERS_FILE); $a = @json_decode($s,true); return is_array($a)?$a:[]; }
function save_users($a){ file_put_contents(USERS_FILE, json_encode($a, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), LOCK_EX); }
function load_reports(){ if(!file_exists(REPORTS_FILE)) return []; $s=@file_get_contents(REPORTS_FILE); $a=@json_decode($s,true); return is_array($a)?$a:[]; }
function save_reports($a){ file_put_contents(REPORTS_FILE, json_encode($a, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), LOCK_EX); }
function load_admin_config(){
    if (!file_exists(ADMIN_CONFIG_FILE)){
        $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off' ? 'https' : 'http');
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $path = dirname($_SERVER['PHP_SELF']);
        $callback_base = rtrim("$protocol://$host$path", '/');

        $defaults = [
            'logoText'=>'Merchant Portal',
            'consumerKey'=>'YOUR_SANDBOX_CONSUMER_KEY', 'consumerSecret'=>'YOUR_SANDBOX_CONSUMER_SECRET',
            'passkey'=>'YOUR_SANDBOX_PASSKEY', 'storeNumber'=>'174379',
            'callbackUrl'=> $callback_base . '/callback.php', 'environment'=>'sandbox',
            'footerText'=>'© ' . date('Y') . ' Merchant Portal',
            'subscription_account_type'=>'paybill', 'subscription_account_number'=>'174379', 'subscription_account_ref'=>'SUBS',
            'api_docs'=>'<p>API Endpoint: <code>POST ' . $callback_base . '/?action=api_stk</code></p><h4>Parameters:</h4><ul><li><code>api_key</code>: Your generated API key.</li><li><code>phone</code>: Customer phone number (e.g., 0712345678).</li><li><code>amount</code>: The amount to charge.</li></ul>',
            'packages'=>[
                ['id'=>1,'name'=>'Weekly','amount'=>50,'duration_value'=>7,'duration_unit'=>'days'],
                ['id'=>2,'name'=>'Monthly','amount'=>180,'duration_value'=>30,'duration_unit'=>'days'],
                ['id'=>3,'name'=>'Yearly','amount'=>500,'duration_value'=>365,'duration_unit'=>'days']
            ]
        ];
        file_put_contents(ADMIN_CONFIG_FILE, encryptVal(json_encode($defaults, JSON_PRETTY_PRINT)), LOCK_EX);
        return $defaults;
    }
    $dec = decryptVal(file_get_contents(ADMIN_CONFIG_FILE));
    return is_array($arr = @json_decode($dec, true)) ? $arr : [];
}
function log_mpesa($title,$data){ file_put_contents(MPESA_LOG, date('c')." | $title | ".json_encode($data)."\n", FILE_APPEND|LOCK_EX); }
function generate_id($prefix='id'){ return $prefix . bin2hex(random_bytes(8)); }

// --- DARAJA STK PUSH FUNCTION ---
function daraja_stk_push($phone, $amount, $transactionType, $partyB, $accountRef, $cfg){
    $p = '254' . substr(preg_replace('/\D/','', $phone), -9);
    $env = strtolower($cfg['environment'] ?? 'sandbox');
    $oauthUrl = ($env === 'production') ? 'https://api.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' : 'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials';
    $stkUrl = ($env === 'production') ? 'https://api.safaricom.co.ke/mpesa/stkpush/v1/processrequest' : 'https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest';

    $cred = base64_encode(($cfg['consumerKey'] ?? '') . ':' . ($cfg['consumerSecret'] ?? ''));
    $ch = curl_init($oauthUrl);
    curl_setopt_array($ch, [CURLOPT_HTTPHEADER => ["Authorization: Basic $cred"], CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false]);
    $r = curl_exec($ch);
    $token = @json_decode($r, true)['access_token'] ?? null;
    if (!$token) { log_mpesa('Auth Failed', ['response' => $r]); curl_close($ch); return ['ok'=>false,'message'=>'Failed to get auth token. Check admin credentials.']; }
    curl_close($ch);

    $ts = date('YmdHis');
    $businessShortCode = $cfg['storeNumber'] ?? '';
    $pw = base64_encode($businessShortCode . ($cfg['passkey'] ?? '') . $ts);
    $body = json_encode([
        'BusinessShortCode'=>$businessShortCode, 'Password'=>$pw, 'Timestamp'=>$ts,
        'TransactionType'=>$transactionType, 'Amount'=>round($amount), 'PartyA'=>$p,
        'PartyB'=>$partyB, 'PhoneNumber'=>$p, 'CallBackURL'=>$cfg['callbackUrl'] ?? '',
        'AccountReference'=>preg_replace('/[^A-Za-z0-9]/', '', $accountRef), 'TransactionDesc'=>'Payment'
    ]);
    $ch = curl_init($stkUrl);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => ["Authorization: Bearer $token", 'Content-Type: application/json'],
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false
    ]);
    $resp = curl_exec($ch); $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    log_mpesa('STK Push', ['request' => $body, 'response' => $resp, 'http_code' => $http_code]);
    $dec = @json_decode($resp, true);
    if ($http_code == 200 && isset($dec['ResponseCode']) && $dec['ResponseCode'] == '0') return ['ok'=>true,'data'=>$dec];
    return ['ok'=>false,'message'=>$dec['errorMessage'] ?? $dec['ResponseDescription'] ?? 'STK push failed.'];
}

// --- PHP API ENDPOINTS ---
$admin_cfg = load_admin_config();
$action = $_POST['action'] ?? $_GET['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // --- GUEST ACTIONS ---
    if ($action === 'register') {
        $username = trim($_POST['username'] ?? ''); $email = strtolower(trim($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? ''; $phone = preg_replace('/\D/','', $_POST['phone'] ?? '');
        if (!$username || !$email || !$password) respondJson(['status'=>'error','message'=>'Username, email, and password are required.'], 400);
        if (strlen($password) < 6) respondJson(['status'=>'error','message'=>'Password must be at least 6 characters.'], 400);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) respondJson(['status'=>'error','message'=>'Invalid email format.'], 400);

        $users = load_users();
        foreach($users as $u){
            if (strcasecmp($u['username'],$username)===0) respondJson(['status'=>'error','message'=>'Username is already taken.'], 409);
            if (strcasecmp($u['email'],$email)===0) respondJson(['status'=>'error','message'=>'Email is already in use.'], 409);
        }
        $users[] = ['id'=>generate_id('u_'), 'username'=>$username, 'email'=>$email, 'password_hash'=>password_hash($password, PASSWORD_DEFAULT), 'phone'=>$phone, 'created_at'=>now_ts(), 'banned'=>false,'ban_reason'=>'', 'subscription'=>['status'=>'none','pending_requests'=>[]], 'api_keys'=>[],'payment_accounts'=>[],'links'=>[]];
        save_users($users);
        respondJson(['status'=>'ok','message'=>'Registration successful.']);
    }
    if ($action === 'login') {
        $userin = trim($_POST['user'] ?? ''); $pass = $_POST['password'] ?? '';
        if (!$userin || !$pass) respondJson(['status'=>'error','message'=>'Missing credentials'], 400);
        $users = load_users(); $found=null;
        foreach($users as $u) if (strcasecmp($u['username'],$userin)===0 || strcasecmp($u['email'],$userin)===0) { $found=$u; break; }
        if (!$found || !password_verify($pass, $found['password_hash'])) respondJson(['status'=>'error','message'=>'Invalid credentials.'], 401);
        if ($found['banned']) respondJson(['status'=>'error','message'=>'Account banned: '.$found['ban_reason']], 403);
        session_regenerate_id(true); $_SESSION['user_id'] = $found['id'];
        respondJson(['status'=>'ok']);
    }

    // --- AUTHENTICATED USER ACTIONS ---
    if (!empty($_SESSION['user_id'])) {
        $users = load_users();
        $user_index = -1;
        foreach ($users as $i => $u) { if ($u['id'] === $_SESSION['user_id']) { $user_index = $i; break; } }
        if ($user_index === -1) { session_unset(); session_destroy(); respondJson(['status'=>'error', 'message'=>'Session invalid.'], 401); }

        switch ($action) {
            case 'logout': session_unset(); session_destroy(); respondJson(['status'=>'ok']);
            case 'edit_profile':
                $username = trim($_POST['username'] ?? ''); $email = strtolower(trim($_POST['email'] ?? '')); $phone = preg_replace('/\D/','', $_POST['phone'] ?? '');
                if (!$username || !$email) respondJson(['status'=>'error','message'=>'Username and email are required.'], 400);
                foreach ($users as $i => $u) {
                    if ($i !== $user_index) {
                        if (strcasecmp($u['username'], $username) === 0) respondJson(['status'=>'error','message'=>'Username is taken.'], 409);
                        if (strcasecmp($u['email'], $email) === 0) respondJson(['status'=>'error','message'=>'Email is in use.'], 409);
                    }
                }
                $users[$user_index]['username'] = $username; $users[$user_index]['email'] = $email; $users[$user_index]['phone'] = $phone;
                save_users($users); respondJson(['status'=>'ok','message'=>'Profile updated successfully.']);
                break;
            case 'change_password':
                $current = $_POST['current_password'] ?? ''; $new = $_POST['new_password'] ?? '';
                if (!$current || !$new || strlen($new) < 6) respondJson(['status'=>'error','message'=>'All fields required, new password must be 6+ characters.'], 400);
                if (password_verify($current, $users[$user_index]['password_hash'])) {
                    $users[$user_index]['password_hash'] = password_hash($new, PASSWORD_DEFAULT);
                    save_users($users); respondJson(['status'=>'ok','message'=>'Password changed successfully.']);
                }
                respondJson(['status'=>'error','message'=>'Incorrect current password.'], 403);
                break;
            case 'save_payment_account':
                $type = $_POST['type'] ?? ''; $number = preg_replace('/\D/','', $_POST['number'] ?? ''); $accRef = trim($_POST['accountReference'] ?? '');
                if (!in_array($type,['paybill','till']) || !$number) respondJson(['status'=>'error','message'=>'Invalid account details.'], 400);
                $users[$user_index]['payment_accounts'] = [['type'=>$type,'number'=>$number,'accountReference'=>$accRef]];
                save_users($users); respondJson(['status'=>'ok']);
                break;
            case 'delete_payment_account': $users[$user_index]['payment_accounts'] = []; save_users($users); respondJson(['status'=>'ok']); break;
            case 'create_link': case 'edit_link':
                $link_id = $_POST['link_id'] ?? null;
                $title = trim($_POST['title'] ?? 'Payment');
                $newLinkData = ['title'=>$title, 'amount' => filter_var($_POST['amount'], FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE), 'min' => filter_var($_POST['min'], FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE), 'max' => filter_var($_POST['max'], FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE), 'logo' => filter_var(trim($_POST['logo'] ?? ''), FILTER_VALIDATE_URL) ? trim($_POST['logo']) : ''];
                if ($action === 'create_link') {
                    $link_id = generate_id('link_');
                    $users[$user_index]['links'][] = array_merge(['id'=>$link_id, 'created_at'=>now_ts()], $newLinkData);
                    $publicUrl = ($_SERVER['REQUEST_SCHEME'] ?? 'http').'://'.$_SERVER['HTTP_HOST'].$_SERVER['PHP_SELF'].'?action=paylink&uid='.$_SESSION['user_id'].'&lid='.$link_id;
                    save_users($users); respondJson(['status'=>'ok','public_url'=>$publicUrl]);
                } else {
                    foreach($users[$user_index]['links'] as &$l) if ($l['id'] === $link_id) { $l = array_merge($l, $newLinkData); save_users($users); respondJson(['status'=>'ok']); }
                    respondJson(['status'=>'error','message'=>'Link not found.'],404);
                }
                break;
            case 'delete_link':
                $link_id = $_POST['link_id'] ?? '';
                if ($link_id) $users[$user_index]['links'] = array_values(array_filter($users[$user_index]['links'], fn($l) => $l['id'] !== $link_id));
                save_users($users); respondJson(['status'=>'ok']);
                break;
            case 'generate_api_key':
                $label = trim($_POST['label'] ?? 'API Key'); if(empty($label)) $label = 'API Key';
                $key = 'sk_'.bin2hex(random_bytes(24));
                $users[$user_index]['api_keys'][]=['key'=>$key,'label'=>$label,'created_at'=>now_ts()];
                save_users($users); respondJson(['status'=>'ok','key'=>$key]);
                break;
            case 'delete_api_key':
                $key = $_POST['key'] ?? '';
                if ($key) $users[$user_index]['api_keys'] = array_values(array_filter($users[$user_index]['api_keys'], fn($k) => $k['key'] !== $key));
                save_users($users); respondJson(['status'=>'ok']);
                break;
            case 'subscribe':
                $pkg = null; foreach($admin_cfg['packages'] as $p) if ($p['id']==intval($_POST['package_id'] ?? 0)) $pkg=$p;
                $phone = preg_replace('/\D/','', $_POST['phone'] ?? '');
                if (!$pkg || !$phone) respondJson(['status'=>'error','message'=>'Package and phone required.'], 400);
                $sub_number = $admin_cfg['subscription_account_number'] ?? '';
                if (!$sub_number) respondJson(['status'=>'error','message'=>'Admin subscription account not configured.'], 500);
                $txType = ($admin_cfg['subscription_account_type'] === 'till') ? 'CustomerBuyGoodsOnline' : 'CustomerPayBillOnline';
                $ref = ($admin_cfg['subscription_account_ref'] ?? 'SUBS').'_'.substr($users[$user_index]['id'], 2, 6);
                $res = daraja_stk_push($phone, floatval($pkg['amount']), $txType, $sub_number, $ref, $admin_cfg);
                if ($res['ok']) {
                    $reqId = generate_id('req_');
                    $users[$user_index]['subscription']['pending_requests'][] = ['id'=>$reqId, 'package_id'=>$pkg['id'], 'package_name'=>$pkg['name'], 'amount'=>$pkg['amount'], 'duration_value'=>$pkg['duration_value'], 'duration_unit'=>$pkg['duration_unit'] ?? 'days', 'phone'=>$phone, 'status'=>'pending', 'created_at'=>now_ts(), 'daraja_checkout'=>$res['data'] ?? null];
                    save_users($users); respondJson(['status'=>'ok','message'=>'STK push sent. Your request is pending admin approval.']);
                }
                respondJson(['status'=>'error','message'=>$res['message'] ?? 'STK push failed.'], 500);
                break;
        }
    }
    
    // --- PUBLIC POST ACTIONS ---
    if ($action === 'pay_from_link') {
        $uid = $_POST['uid'] ?? ''; $lid = $_POST['lid'] ?? ''; $phone = preg_replace('/\D/','', $_POST['phone'] ?? ''); $amount = filter_var($_POST['amount'] ?? 0, FILTER_VALIDATE_FLOAT);
        if (!$uid || !$lid || !$phone || $amount === false || $amount <= 0) respondJson(['status'=>'error','message'=>'Invalid or missing data.'], 400);
        $owner=null; $link=null; foreach(load_users() as $u) if ($u['id']===$uid){ $owner=$u; foreach($u['links'] as $l) if($l['id']===$lid){$link=$l;break;} break;}
        if (!$owner || !$link) respondJson(['status'=>'error','message'=>'Payment link not found.'], 404);
        if ($owner['banned']) respondJson(['status'=>'error','message'=>'This merchant is currently unable to receive payments.'], 403);
        $sub = $owner['subscription']; if (!($sub['status']==='active' && $sub['expires_at'] > now_ts())) respondJson(['status'=>'error','message'=>'This payment link is inactive due to the merchant\'s subscription.'], 403);
        if ($link['amount'] !== null) $amount = $link['amount'];
        if ($link['min'] !== null && $amount < $link['min']) respondJson(['status'=>'error','message'=>'Amount must be at least KES '.number_format($link['min'], 2)], 400);
        if ($link['max'] !== null && $amount > $link['max']) respondJson(['status'=>'error','message'=>'Amount cannot exceed KES '.number_format($link['max'], 2)], 400);
        if (empty($owner['payment_accounts'])) respondJson(['status'=>'error','message'=>'Merchant payment account is not configured.'], 500);
        $pa = $owner['payment_accounts'][0];
        $res = daraja_stk_push($phone, $amount, ($pa['type']==='till' ? 'CustomerBuyGoodsOnline':'CustomerPayBillOnline'), $pa['number'], $pa['accountReference'] ?? 'Payment', $admin_cfg);
        if ($res['ok']) respondJson(['status'=>'ok']);
        respondJson(['status'=>'error','message'=>$res['message'] ?? 'Failed to initiate STK push.'], 500);
    }
    if ($action === 'submit_report') {
    $uid     = $_POST['uid'] ?? '';
    $lid     = $_POST['lid'] ?? '';
    $reason  = trim($_POST['reason'] ?? '');
    $details = trim($_POST['details'] ?? '');
    $contact = trim($_POST['contact'] ?? '');

    if (!$uid || !$lid || $reason === '' || $details === '') {
        respondJson(['status'=>'error','message'=>'Missing required fields.'], 400);
    }

    // Make sure the link actually exists for this owner
    $owner = null; $link = null;
    foreach (load_users() as $u) {
        if ($u['id'] === $uid) { $owner = $u;
            if (!empty($u['links'])) { foreach ($u['links'] as $l) if ($l['id'] === $lid) { $link = $l; break; } }
            break;
        }
    }
    if (!$owner || !$link) respondJson(['status'=>'error','message'=>'Payment link not found.'], 404);

    $reports = load_reports();
    $reports[] = [
        'id'         => generate_id('rpt_'),
        'uid'        => $uid,
        'lid'        => $lid,
        'owner'      => $owner['username'] ?? '',
        'link_title' => $link['title'] ?? '',
        'reason'     => $reason,
        'details'    => $details,
        'contact'    => $contact,
        'ip'         => $_SERVER['REMOTE_ADDR'] ?? '',
        'created_at' => date('Y-m-d H:i:s'),
        'status'     => 'new'
    ];
    save_reports($reports);
    respondJson(['status'=>'ok']);
    }
    if ($action === 'api_stk') {
        $api_key = trim($_POST['api_key'] ?? ''); $phone = preg_replace('/\D/','', $_POST['phone'] ?? ''); $amount = filter_var($_POST['amount'] ?? 0, FILTER_VALIDATE_FLOAT);
        if (!$api_key || !$phone || $amount === false || $amount <= 0) respondJson(['status'=>'error','message'=>'api_key, phone, and a valid amount are required.'], 400);
        $owner = null; foreach(load_users() as $u) foreach($u['api_keys'] as $k) if($k['key']===$api_key){$owner=$u;break 2;}
        if (!$owner) respondJson(['status'=>'error','message'=>'Invalid API key.'], 401);
        if ($owner['banned']) respondJson(['status'=>'error','message'=>'Merchant account is banned.'], 403);
        $sub = $owner['subscription']; if (!($sub['status']==='active' && $sub['expires_at'] > now_ts())) respondJson(['status'=>'error','message'=>'Merchant subscription is inactive.'], 403);
        if (empty($owner['payment_accounts'])) respondJson(['status'=>'error','message'=>'Merchant payment account is not configured.'], 500);
        $pa = $owner['payment_accounts'][0];
        $res = daraja_stk_push($phone, $amount, ($pa['type']==='till' ? 'CustomerBuyGoodsOnline' : 'CustomerPayBillOnline'), $pa['number'], $pa['accountReference'] ?? 'APIPayment', $admin_cfg);
        if ($res['ok']) respondJson(['status'=>'ok','data'=>$res['data']]);
        respondJson(['status'=>'error','message'=>$res['message'] ?? 'STK push failed.'], 500);
    }
}

// --- RENDER HTML ---
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ($action === 'me') {
        if (empty($_SESSION['user_id'])) respondJson(['status'=>'error'], 401);
        $users = load_users();
        foreach($users as $u) if ($u['id'] === $_SESSION['user_id']) {
            if ($u['banned']) { session_unset(); session_destroy(); respondJson(['status'=>'error','message'=>'Account banned: '.$u['ban_reason']], 403); }
            unset($u['password_hash']); respondJson(['status'=>'ok','user'=>$u]);
        }
        respondJson(['status'=>'error','message'=>'User not found'], 404);
    }

    if ($action === 'getConfig') respondJson(array_diff_key($admin_cfg, array_flip(['consumerKey','consumerSecret','passkey'])));
    
    // --- API: return payments for logged-in merchant (used by Transactions tab) ---
    if ($action === 'payments_for_me') {
        if (empty($_SESSION['user_id'])) respondJson(['status'=>'error','message'=>'Not authenticated'], 401);

        $s = @file_get_contents(__DIR__ . '/payments.json');
        $all = @json_decode($s, true);
        if (!is_array($all) || !isset($all['payments'])) $all = ['payments' => []];

        $user_id = (string) $_SESSION['user_id'];
        $filtered = array_values(array_filter($all['payments'], function($p) use ($user_id) {
            $mid = isset($p['merchant_id']) ? (string)$p['merchant_id'] : (isset($p['id']) ? (string)$p['id'] : null);
            return $mid === $user_id;
        }));

        respondJson(['status' => 'ok', 'payments' => $filtered]);
    }

    // RENDER PUBLIC PAYLINK PAGE
    if ($action === 'paylink') {
        $uid = $_GET['uid'] ?? ''; $lid = $_GET['lid'] ?? ''; if (!$uid || !$lid) die("Invalid link.");
        $owner=null; $link=null; foreach(load_users() as $u) if ($u['id']===$uid){ $owner=$u; foreach($u['links'] as $l) if($l['id']===$lid){$link=$l;break;} break;}
        if (!$owner || !$link) die("Link not found.");
        $message = ''; $title = '';
        if ($owner['banned']) { $title = 'Merchant Unavailable'; $message = 'This merchant account has been blocked and cannot receive payments.'; }
        $sub = $owner['subscription']; if (!$message && !($sub['status']==='active' && isset($sub['expires_at']) && $sub['expires_at'] > now_ts())) { $title = 'Link Inactive'; $message = "This link is inactive because the merchant's subscription is not active."; }
        if ($message) { echo "<!doctype html><html><head><title>$title</title><style>body{font-family:sans-serif;display:grid;place-items:center;height:100vh;margin:0;background:#f0f2f5;}div{text-align:center;padding:2rem;border-radius:8px;background:white;box-shadow:0 2px 10px #0000001a;}h2{color:#dc3545;}p{color:#6c757d;}</style></head><body><div><h2>$title</h2><p>$message</p></div></body></html>"; exit; }
        $pageTitle = htmlspecialchars($link['title']); $logoImg = htmlspecialchars($link['logo'] ?? ''); $fixedAmount = $link['amount'] !== null; $min = $link['min']; $max = $link['max']; $footer = htmlspecialchars($admin_cfg['footerText'] ?? '');
    ?>
    <!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= $pageTitle ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root{--primary:#0d9488;--primary-dark:#0f766e;--gray-50:#f8fafc;--gray-100:#f1f5f9;--gray-200:#e2e8f0;--gray-300:#cbd5e1;--gray-500:#64748b;--gray-700:#334155;--gray-900:#0f172a;--radius:12px;}
        *{box-sizing:border-box;margin:0;padding:0}body{font-family:'Inter',sans-serif;background-color:var(--gray-50);color:var(--gray-800);display:flex;justify-content:center;align-items:center;min-height:100vh;padding:20px}
        .card{max-width:450px;width:100%;background:#fff;padding:2.5rem;border-radius:var(--radius);box-shadow:0 10px 30px rgba(0,0,0,0.08);border:1px solid var(--gray-200)}.logo-container{display:flex;gap:1rem;align-items:center;margin-bottom:1.5rem}
        .logo{width:60px;height:60px;border-radius:8px;background-color:var(--primary-light);display:flex;align-items:center;justify-content:center;font-weight:700;color:var(--primary);overflow:hidden;font-size:1.5rem}.logo img{width:100%;height:100%;object-fit:cover}
        h1{font-size:1.5rem;font-weight:600;color:var(--gray-900);margin-bottom:0.25rem}p{color:var(--gray-500);font-size:0.9rem}
        .form-group{margin-bottom:1.25rem}.form-label{display:block;font-size:0.875rem;font-weight:500;color:var(--gray-700);margin-bottom:0.5rem}
        .form-input{width:100%;padding:0.875rem 1rem;border-radius:8px;border:1px solid var(--gray-300);font-size:1rem;transition:all .2s ease;background-color:var(--gray-50)}
        .form-input:focus{outline:0;border-color:var(--primary);background-color:white;box-shadow:0 0 0 3px rgba(13,148,136,.1)}
        .form-input[readonly]{background-color:var(--gray-100)}.amount-info{font-size:.875rem;color:var(--gray-500);margin-top:.5rem}
        .btn{background-color:var(--primary);color:#fff;padding:0.875rem;border-radius:8px;border:0;font-size:1rem;font-weight:600;width:100%;cursor:pointer;transition:all .2s ease}.btn:hover:not(:disabled){background-color:var(--primary-dark)}.btn:disabled{opacity:.7;cursor:not-allowed;}
        .footer{margin-top:1.5rem;color:var(--gray-500);text-align:center;font-size:.875rem}
    </style>
    </head><body>
    <div class="card">
        <div class="logo-container">
            <div class="logo"><?= $logoImg ? "<img src='$logoImg' alt='Logo'>" : strtoupper(substr($owner['username'],0,2)) ?></div>
            <div><h1><?= $pageTitle ?></h1><p>to <?= htmlspecialchars($owner['username']) ?></p></div>
        </div>
        <form id="payForm">
            <div class="form-group">
                <label for="phone">Your M-PESA Phone Number</label>
                <input class="form-input" id="phone" name="phone" placeholder="0712345678" required type="tel">
            </div>
            <div class="form-group">
                <label for="amount">Amount (KES)</label>
                <?php if ($fixedAmount): ?>
                    <input class="form-input" id="amount" name="amount" value="<?= number_format($link['amount'],2,'.','') ?>" readonly>
                <?php else: ?>
                    <input class="form-input" id="amount" name="amount" placeholder="e.g., 100" required type="number" min="<?= $min ?? 1 ?>">
                    <div class="amount-info"><?= $min ? 'Min: '.number_format($min,0) : '' ?><?= $max ? ($min ? ' &middot; ' : '').'Max: '.number_format($max,0) : '' ?></div>
                <?php endif; ?>
            </div>
            <button class="btn" type="submit">Pay KES <?= $fixedAmount ? number_format($link['amount'], 2) : '' ?></button>
        </form>
        <div class="footer">
  <?= $footer ?>
  <div style="margin-top:8px;font-size:.875rem">
    <a href="#" id="reportLink" style="color:var(--primary)">Report a problem with this link</a>
  </div>
</div>
    </div>
    <script>
        const payForm = document.getElementById('payForm');
        const payButton = payForm.querySelector('button');
        const originalButtonText = payButton.textContent;
        <?php if (!$fixedAmount): ?>
            const amountInput = document.getElementById('amount');
            payButton.textContent = 'Pay Now';
            amountInput.addEventListener('input', () => { payButton.textContent = (parseFloat(amountInput.value) || 0) > 0 ? `Pay KES ${parseFloat(amountInput.value).toFixed(2)}` : 'Pay Now'; });
        <?php endif; ?>
        payForm.addEventListener('submit', async function(e){
            e.preventDefault(); payButton.disabled = true; payButton.textContent = 'Processing...';
            const formData = new FormData(this);
            formData.append('action', 'pay_from_link'); formData.append('uid', '<?= htmlspecialchars($uid) ?>'); formData.append('lid', '<?= htmlspecialchars($lid) ?>');
            try {
                const response = await fetch('', { method: 'POST', body: formData });
                const result = await response.json();
                if (!response.ok) throw new Error(result.message);
                Swal.fire({icon:'success',title:'Request Sent!',text:'Please check your phone to enter your M-PESA PIN.',confirmButtonColor:'var(--primary)'});
            } catch (error) { Swal.fire({icon:'error',title:'Payment Failed',text:error.message,confirmButtonColor:'var(--primary)'});
            } finally { payButton.disabled = false; payButton.textContent = originalButtonText; <?php if (!$fixedAmount): ?>amountInput.dispatchEvent(new Event('input'));<?php endif; ?>}
        });
    </script>
    <script>
  // ... your existing payForm code stays unchanged ...

  const reportLink = document.getElementById('reportLink');
  if (reportLink) {
    reportLink.addEventListener('click', async (e) => {
      e.preventDefault();
      const { value: formValues } = await Swal.fire({
        title: 'Report a problem',
        html: `
          <input id="r-reason" class="swal2-input" placeholder="Reason (required)">
          <textarea id="r-details" class="swal2-textarea" placeholder="Describe the issue (required)"></textarea>
          <input id="r-contact" class="swal2-input" placeholder="Your contact (optional)">
        `,
        focusConfirm: false,
        showCancelButton: true,
        preConfirm: () => {
          const reason  = (document.getElementById('r-reason').value || '').trim();
          const details = (document.getElementById('r-details').value || '').trim();
          const contact = (document.getElementById('r-contact').value || '').trim();
          if (!reason || !details) {
            Swal.showValidationMessage('Reason and details are required');
            return false;
          }
          return { reason, details, contact };
        }
      });
      if (!formValues) return;

      try {
        const fd = new FormData();
        fd.append('action','submit_report');
        fd.append('uid','<?= htmlspecialchars($uid) ?>');
        fd.append('lid','<?= htmlspecialchars($lid) ?>');
        fd.append('reason',  formValues.reason);
        fd.append('details', formValues.details);
        fd.append('contact', formValues.contact);
        const resp = await fetch('', { method:'POST', body: fd });
        const json = await resp.json();
        if (!resp.ok || json.status !== 'ok') throw new Error(json.message || 'Failed to send report');
        Swal.fire({ icon:'success', title:'Thank you!', text:'Your report has been sent to the admin.' });
      } catch (err) {
        Swal.fire({ icon:'error', title:'Report failed', text: err.message || 'Unexpected error' });
      }
    });
  }
</script>
    </body></html>
    <?php exit; }

    // RENDER MAIN SPA SHELL
    if ($action === '') {
        $cfg = $admin_cfg;
    ?>
    <!doctype html><html lang="en"><head>
        <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
        <title><?=htmlspecialchars($cfg['logoText'] ?? 'Merchant Portal')?></title>
        <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
        <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
        <style>
            :root {
                --primary: #0d9488; --primary-dark: #0f766e; --primary-light: #ccfbf1; --secondary: #64748b;
                --success: #10b981; --danger: #ef4444; --warning: #f59e0b; --info: #3b82f6; --light: #f8fafc;
                --gray-50: #f8fafc; --gray-100: #f1f5f9; --gray-200: #e2e8f0; --gray-300: #cbd5e1;
                --gray-400: #94a3b8; --gray-500: #64748b; --gray-600: #475569; --gray-700: #334155;
                --gray-800: #1e293b; --gray-900: #0f172a; --radius: 12px; --shadow-sm: 0 1px 2px 0 rgba(0,0,0,.05);
                --shadow: 0 1px 3px 0 rgba(0,0,0,.1), 0 1px 2px -1px rgba(0,0,0,.1);
                --shadow-md: 0 4px 6px -1px rgba(0,0,0,.1), 0 2px 4px -2px rgba(0,0,0,.1);
                --shadow-lg: 0 10px 15px -3px rgba(0,0,0,.1), 0 4px 6px -4px rgba(0,0,0,.1);
                --sidebar-width: 280px;
            }
            *,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
            body{font-family:'Inter',sans-serif;background-color:var(--gray-50);color:var(--gray-800);line-height:1.6;overflow-x:hidden}
            .auth-container{min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px;background-color:var(--gray-100)}
            #authPanel{max-width:450px;width:100%;background:white;border-radius:var(--radius);box-shadow:var(--shadow-lg);overflow:hidden}
            .auth-header{background:var(--primary);color:white;padding:2rem;text-align:center}.auth-header h3{font-size:1.5rem;font-weight:600;margin-bottom:.5rem}.auth-header .small{opacity:.9}
            .auth-tabs{display:flex;background:rgba(255,255,255,.1);border-radius:8px;margin-top:1.5rem;padding:4px}
            .auth-tab{flex:1;padding:.75rem 1rem;border-radius:6px;background:transparent;color:rgba(255,255,255,.8);cursor:pointer;transition:all .3s ease;text-align:center;font-weight:500;border:none}
            .auth-tab.active{background:white;color:var(--primary);box-shadow:var(--shadow-sm)}
            .auth-form{padding:2rem}.form-group{margin-bottom:1.5rem}
            .form-label{display:block;font-size:.875rem;font-weight:500;color:var(--gray-700);margin-bottom:.5rem}
            .form-input{width:100%;padding:.875rem 1rem;border-radius:8px;border:1px solid var(--gray-300);font-size:1rem;transition:all .2s ease;background:var(--gray-50)}
            .form-input:focus{outline:0;border-color:var(--primary);background:white;box-shadow:0 0 0 3px var(--primary-light)}
            .btn{display:inline-flex;align-items:center;justify-content:center;gap:.5rem;padding:.875rem 1.5rem;border-radius:8px;border:none;font-weight:600;cursor:pointer;transition:all .2s ease;text-decoration:none;width:100%;font-size:1rem}
            .btn:disabled{cursor:not-allowed;opacity:.7}
            .btn-primary{background:var(--primary);color:white}.btn-primary:hover:not(:disabled){background:var(--primary-dark);transform:translateY(-2px);box-shadow:var(--shadow-md)}
            .dashboard-layout{display:flex;min-height:100vh}
            .sidebar{width:var(--sidebar-width);background:white;border-right:1px solid var(--gray-200);z-index:1000;position:fixed;height:100vh;display:flex;flex-direction:column;transition:transform .3s ease-in-out}
            .sidebar.hidden{transform:translateX(-100%)}
            .main-wrapper{flex:1;margin-left:var(--sidebar-width);transition:margin-left .3s ease-in-out}.main-wrapper.expanded{margin-left:0}
            .sidebar-header{padding:1.5rem;border-bottom:1px solid var(--gray-200)}.brand{display:flex;align-items:center;gap:1rem}
            .logo{width:45px;height:45px;border-radius:10px;background:var(--primary);display:flex;align-items:center;justify-content:center;color:white;font-weight:700;font-size:1.2rem}
            .brand-text h2{font-weight:600;font-size:1.1rem;color:var(--gray-900);margin-bottom:.1rem}.brand-text .small{font-size:.8rem;color:var(--gray-500)}
            .sidebar-nav{padding:1rem;flex-grow:1}.nav-section{margin-bottom:1.5rem}
            .nav-section-title{padding:0 1rem .75rem;font-size:.75rem;font-weight:600;color:var(--gray-400);text-transform:uppercase;letter-spacing:.05em}
            .nav-item{display:flex;align-items:center;gap:.85rem;padding:.75rem 1rem;color:var(--gray-600);cursor:pointer;transition:all .2s ease;border:none;background:0 0;width:100%;text-align:left;border-radius:8px;font-weight:500}
            .nav-item:hover{background:var(--gray-100);color:var(--gray-900)}
            .nav-item.active{background:var(--primary-light);color:var(--primary-dark);font-weight:600}.nav-icon{width:20px;text-align:center;font-size:.9rem}
            .header{background:white;border-bottom:1px solid var(--gray-200);padding:1rem 1.5rem;display:flex;justify-content:space-between;align-items:center;position:sticky;top:0;z-index:100}
            .header-left,.header-right{display:flex;align-items:center;gap:1.5rem}.mobile-menu-btn{display:none;background:0 0;border:none;font-size:1.25rem;color:var(--gray-600);cursor:pointer;padding:.5rem}
            .page-title{font-size:1.5rem;font-weight:600;color:var(--gray-900)}
            .user-menu{display:flex;align-items:center;gap:.75rem;padding:.5rem;border-radius:8px;cursor:pointer;transition:background-color .2s ease}.user-menu:hover{background:var(--gray-100)}
            .user-avatar{width:38px;height:38px;border-radius:50%;background:var(--primary);display:flex;align-items:center;justify-content:center;color:white;font-weight:600;font-size:.875rem}
            .user-info{display:none}.user-name{font-weight:600;font-size:.875rem;color:var(--gray-900)}.user-role{font-size:.75rem;color:var(--gray-500)}
            .main-content{padding:2rem}.content-section{display:none}.content-section.active{display:block}
            .card{background:white;border-radius:var(--radius);padding:1.5rem;box-shadow:var(--shadow);border:1px solid var(--gray-200);margin-bottom:1.5rem}
            .card-header{display:flex;justify-content:space-between;align-items:center;margin-bottom:1.5rem;padding-bottom:1rem;border-bottom:1px solid var(--gray-200)}
            .card-title{font-size:1.25rem;font-weight:600;color:var(--gray-900)}
            .stats-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:1.5rem;margin-bottom:2rem}
            .stat-card{background:white;border-radius:var(--radius);padding:1.5rem;box-shadow:var(--shadow);border:1px solid var(--gray-200);position:relative;overflow:hidden}
            .stat-card::before{content:'';position:absolute;top:0;left:0;width:4px;height:100%;background-color:var(--primary)}
            .stat-icon{width:50px;height:50px;border-radius:10px;background:var(--primary-light);display:flex;align-items:center;justify-content:center;color:var(--primary);font-size:1.25rem;margin-bottom:1rem}
            .stat-value{font-size:2rem;font-weight:700;color:var(--gray-900);margin-bottom:.25rem}.stat-label{font-size:.875rem;color:var(--gray-500);font-weight:500}
            .account-setup{background:var(--gray-100);border:1px solid var(--gray-200);border-radius:var(--radius);padding:2.5rem;text-align:center;margin-bottom:2rem}
            .setup-icon{width:70px;height:70px;border-radius:50%;background:var(--primary);display:flex;align-items:center;justify-content:center;color:white;font-size:2rem;margin:0 auto 1.5rem}
            .setup-title{font-size:1.5rem;font-weight:600;color:var(--gray-900);margin-bottom:.5rem}.setup-desc{color:var(--gray-600);margin-bottom:1.5rem;max-width:400px;margin-left:auto;margin-right:auto}
            .payment-account-display{background:var(--gray-50);border-radius:var(--radius);padding:1.5rem;border:1px solid var(--gray-200)}
            .account-type-badge{display:inline-block;padding:.25rem .75rem;border-radius:20px;background:var(--primary);color:white;font-size:.75rem;font-weight:600;text-transform:uppercase;margin-bottom:1rem}
            .account-details{display:grid;grid-template-columns:1fr 1fr;gap:1rem;margin-bottom:1.5rem}
            .account-detail{background:white;padding:1rem;border-radius:8px;border:1px solid var(--gray-200)}.detail-label{font-size:.75rem;color:var(--gray-500);font-weight:500;margin-bottom:.25rem;text-transform:uppercase;letter-spacing:.5px}
            .detail-value{font-weight:600;color:var(--gray-900);font-family:monospace;word-break:break-all}
            .list{list-style:none}.list-item{display:flex;justify-content:space-between;align-items:center;padding:1rem 0;border-bottom:1px solid var(--gray-200);transition:all .2s ease}
            .list-item:first-child{padding-top:0}.list-item:hover{background:var(--gray-50);padding-left:1rem;padding-right:1rem;margin-left:-1rem;margin-right:-1rem;border-radius:8px}
            .list-item:last-child{border-bottom:none;padding-bottom:0}.list-content{flex:1;min-width:0}.list-title{font-weight:600;color:var(--gray-900);margin-bottom:.25rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
            .list-subtitle{font-size:.875rem;color:var(--gray-500);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.list-actions{display:flex;gap:.5rem;flex-shrink:0}
            .btn-sm{padding:.5rem 1rem;font-size:.875rem}.btn-icon{width:32px;height:32px}.btn-outline{background:0 0;border:1px solid var(--gray-300);color:var(--gray-700)}
            .btn-outline:hover:not(:disabled){background:var(--gray-100);border-color:var(--gray-400);transform:translateY(0);box-shadow:none}
            .empty-state{text-align:center;padding:4rem 1.5rem;color:var(--gray-500);border:1px dashed var(--gray-300);border-radius:var(--radius)}
            .empty-icon{font-size:3rem;margin-bottom:1rem;color:var(--primary);opacity:.7}.empty-title{font-size:1.25rem;font-weight:600;margin-bottom:.5rem;color:var(--gray-800)}
            .empty-desc{font-size:.9rem;margin-bottom:1.5rem;max-width:450px;margin-left:auto;margin-right:auto}
            .badge{display:inline-block;padding:.25rem .75rem;border-radius:50px;font-size:.75rem;font-weight:600}.badge-success{background-color:#d1fae5;color:#065f46}.badge-warning{background-color:#fef3c7;color:#92400e}
            .badge-danger{background-color:#fee2e2;color:#991b1b}.badge-info{background-color:#dbeafe;color:#1e40af}
            .mobile-overlay{position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,.5);z-index:999;opacity:0;visibility:hidden;transition:opacity .3s ease,visibility .3s ease}
            .mobile-overlay.active{opacity:1;visibility:visible}
            .hidden{display:none!important}.w-full{width:100%}
            @keyframes fadeIn{from{opacity:0;transform:translateY(10px)}to{opacity:1;transform:translateY(0)}}.fade-in{animation:fadeIn .4s ease-out}
            @media(min-width:768px){.user-info{display:flex;flex-direction:column}}
            @media(max-width:768px){.sidebar{transform:translateX(-100%)}.sidebar.mobile-open{transform:translateX(0);box-shadow:var(--shadow-lg)}.main-wrapper{margin-left:0}.mobile-menu-btn{display:block}
            .account-details{grid-template-columns:1fr}.stats-grid{grid-template-columns:1fr}.list-item{flex-direction:column;align-items:flex-start;gap:1rem}.list-actions{align-self:flex-end}
            .auth-container{padding:10px}.auth-form,.auth-header{padding:1.5rem}.page-title{font-size:1.25rem}.main-content{padding:1rem}}
        </style>
    </head><body>
        <!-- AUTHENTICATION PANEL -->
        <div id="authContainer" class="auth-container">
            <div id="authPanel" class="fade-in">
                <div class="auth-header">
                    <h3 id="welcomeTitle">Welcome Back</h3>
                    <p class="small">Sign in to manage your merchant account</p>
                    <div class="auth-tabs">
                        <button class="auth-tab active" id="loginTab">Login</button>
                        <button class="auth-tab" id="registerTab">Register</button>
                    </div>
                </div>
                <div id="loginForm" class="auth-form">
                    <div class="form-group"><label class="form-label" for="loginUser">Username or Email</label><input class="form-input" id="loginUser" placeholder="Enter your username or email"></div>
                    <div class="form-group"><label class="form-label" for="loginPass">Password</label><input class="form-input" id="loginPass" type="password" placeholder="Enter your password"></div>
                    <button class="btn btn-primary" id="loginSubmit"><i class="fas fa-sign-in-alt"></i><span>Sign In</span></button>
                </div>
                <div id="registerForm" class="auth-form hidden">
                    <div class="form-group"><label class="form-label" for="regUser">Username</label><input class="form-input" id="regUser" placeholder="Choose a username"></div>
                    <div class="form-group"><label class="form-label" for="regEmail">Email</label><input class="form-input" id="regEmail" type="email" placeholder="Enter your email"></div>
                    <div class="form-group"><label class="form-label" for="regPass">Password</label><input class="form-input" id="regPass" type="password" placeholder="6+ characters"></div>
                    <div class="form-group"><label class="form-label" for="regPhone">Phone (Optional)</label><input class="form-input" id="regPhone" placeholder="07XXXXXXXX"></div>
                    <button class="btn btn-primary" id="regSubmit"><i class="fas fa-user-plus"></i><span>Create Account</span></button>
                </div>
            </div>
        </div>

        <!-- MAIN DASHBOARD -->
        <div id="dashboard" class="dashboard-layout hidden">
            <div class="mobile-overlay" id="mobileOverlay"></div>
            <aside class="sidebar" id="sidebar">
                <div class="sidebar-header">
                    <div class="brand">
                        <div class="logo" id="sidebarLogo">MP</div>
                        <div class="brand-text">
                            <h2 id="sidebarBrandText"><?=htmlspecialchars($cfg['logoText'] ?? 'Portal')?></h2>
                            <div class="small">Payment Management</div>
                        </div>
                    </div>
                </div>
                <nav class="sidebar-nav">
                    <div class="nav-section"><div class="nav-section-title">Main</div>
                        <button class="nav-item active" data-section="overview"><i class="nav-icon fas fa-home"></i><span>Overview</span></button>
                        <button class="nav-item" data-section="account"><i class="nav-icon fas fa-landmark"></i><span>Payment Account</span></button>
                        <button class="nav-item" data-section="transactions"><i class="nav-icon fa-solid fa-receipt"></i><span>Transactions</span></button>
                        <button class="nav-item" data-section="links"><i class="nav-icon fas fa-link"></i><span>Payment Links</span></button>
                        <button class="nav-item" data-section="keys"><i class="nav-icon fas fa-key"></i><span>API Keys</span></button>
                    </div>
                    <div class="nav-section"><div class="nav-section-title">Account</div>
                        <button class="nav-item" data-section="subscription"><i class="nav-icon fas fa-star"></i><span>Subscription</span></button>
                        <button class="nav-item" id="apiDocsBtn"><i class="nav-icon fas fa-book"></i><span>API Docs</span></button>
                    </div>
                </nav>
            </aside>
            <div class="main-wrapper" id="mainWrapper">
                <header class="header">
                    <div class="header-left">
                        <button class="mobile-menu-btn" id="mobileMenuBtn"><i class="fas fa-bars"></i></button>
                        <h1 class="page-title" id="pageTitle">Overview</h1>
                    </div>
                    <div class="header-right">
                        <div id="kenyaTime" class="text-sm text-muted hidden md:block"></div>
                        <div class="user-menu" id="userMenu">
                            <div class="user-avatar" id="userAvatar">--</div>
                            <div class="user-info">
                                <div class="user-name" id="userName">Loading...</div>
                                <div class="user-role">Merchant</div>
                            </div>
                            <i class="fas fa-chevron-down text-xs ml-1"></i>
                        </div>
                    </div>
                </header>
                <main class="main-content">
                    <!-- Overview Section -->
                    <section id="overviewSection" class="content-section active fade-in">
                        <div class="card mb-4" style="background: var(--primary-light); border-color: var(--primary);">
                            <h2 class="card-title" id="welcome-message">Welcome!</h2>
                            <p class="text-gray-700">Here's a summary of your account. You can manage everything from the sidebar.</p>
                        </div>
                        <div class="stats-grid">
                            <div class="stat-card"><div class="stat-icon"><i class="fas fa-link"></i></div><div class="stat-value" id="linkCount">0</div><div class="stat-label">Payment Links</div></div>
                            <div class="stat-card"><div class="stat-icon"><i class="fas fa-key"></i></div><div class="stat-value" id="keyCount">0</div><div class="stat-label">API Keys</div></div>
                            <div class="stat-card"><div class="stat-icon"><i class="fas fa-star"></i></div><div class="stat-value" id="subStatus">None</div><div class="stat-label">Subscription</div></div>
                        </div>
                        <div class="card"><div class="card-header"><h3 class="card-title">Getting Started</h3></div>
                            <div class="list">
                                <div class="list-item"><div class="list-content"><div class="list-title">1. Setup Payment Account</div><div class="list-subtitle">Configure your Paybill or Till to receive funds</div></div><button class="btn btn-primary btn-sm" data-section-btn="account"><span>Setup Now</span><i class="fas fa-arrow-right"></i></button></div>
                                <div class="list-item"><div class="list-content"><div class="list-title">2. Create Payment Links</div><div class="list-subtitle">Generate shareable links for accepting payments</div></div><button class="btn btn-primary btn-sm" data-section-btn="links"><span>Create Link</span><i class="fas fa-arrow-right"></i></button></div>
                                <div class="list-item"><div class="list-content"><div class="list-title">3. Generate API Keys</div><div class="list-subtitle">Integrate payments into your applications</div></div><button class="btn btn-primary btn-sm" data-section-btn="keys"><span>Generate Key</span><i class="fas fa-arrow-right"></i></button></div>
                            </div>
                        </div>
                    </section>
                    <!-- Other Sections -->
                    <section id="accountSection" class="content-section"><div id="paymentAccountContainer"></div></section>
                    <section id="linksSection" class="content-section"><div class="card"><div class="card-header"><h3 class="card-title">Your Payment Links</h3><button class="btn btn-primary btn-sm" id="btnCreateLink"><i class="fas fa-plus"></i> Create New Link</button></div><div id="linksList"></div></div></section>
                    <section id="keysSection" class="content-section"><div class="card"><div class="card-header"><h3 class="card-title">Your API Keys</h3><button class="btn btn-primary btn-sm" id="btnGenKey"><i class="fas fa-plus"></i> Generate New Key</button></div><div id="keysList"></div></div></section>
                    <!-- Transactions Section -->
                    <section id="transactionsSection" class="content-section"><div class="card"><div class="card-header"><h3 class="card-title">Transactions</h3><div class="card-actions"><button class="btn btn-sm btn-outline" onclick="loadTransactionsSection()">Refresh</button></div></div><div id="transactionsList" class="p-3"><!-- populated by JS --><div class="small text-muted">Loading transactions...</div></div></div></section>
                    <section id="subscriptionSection" class="content-section"><div class="card"><div class="card-header"><h3 class="card-title">Subscription Management</h3></div><div id="subscriptionInfo"></div><button class="btn btn-primary mt-4" id="manageSubBtn"><i class="fas fa-star"></i> Manage Subscription</button></div></section>
                </main>
            </div>
        </div>
    <script>
    // --- GLOBAL STATE & UTILS ---
    let currentUser = null;
    const ajaxPost = async (fd) => { const r = await fetch('', { method: 'POST', body: fd }); const data = await r.json(); if (!r.ok) throw new Error(data.message || 'Request failed'); return data; };
    const ajaxGet = async (q) => { const r = await fetch(q); const data = await r.json(); if (!r.ok) throw new Error(data.message || 'Request failed'); return data; };
    const setButtonLoading = (btn, isLoading, text = 'Loading...') => {
        btn.disabled = isLoading;
        const span = btn.querySelector('span');
        if (isLoading) {
            btn.dataset.originalText = span ? span.textContent : btn.textContent;
            if (span) span.textContent = text; else btn.textContent = text;
        } else {
            const original = btn.dataset.originalText;
            if (span) span.textContent = original; else btn.textContent = original;
        }
    };
    const copyText = (text) => navigator.clipboard.writeText(text).then(() => Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: 'Copied to clipboard', showConfirmButton: false, timer: 2000, timerProgressBar: true }));

    // --- INITIALIZATION ---
    document.addEventListener('DOMContentLoaded', () => {
        loadDashboard();
        initAuthFormListeners();
        initNavListeners();
        setInterval(updateKenyaTime, 1000);
    });

    // --- AUTH & DASHBOARD LOADING ---
    function initAuthFormListeners() {
        document.getElementById('loginTab').addEventListener('click', () => switchAuthTab('login'));
        document.getElementById('registerTab').addEventListener('click', () => switchAuthTab('register'));
        document.getElementById('loginSubmit').addEventListener('click', handleLogin);
        document.getElementById('regSubmit').addEventListener('click', handleRegister);
    }

    function switchAuthTab(tabName) {
        const isLogin = tabName === 'login';
        document.getElementById('loginForm').classList.toggle('hidden', !isLogin);
        document.getElementById('registerForm').classList.toggle('hidden', isLogin);
        document.getElementById('loginTab').classList.toggle('active', isLogin);
        document.getElementById('registerTab').classList.toggle('active', !isLogin);
        document.getElementById('welcomeTitle').textContent = isLogin ? 'Welcome Back' : 'Create Account';
    }

    async function handleLogin(e) {
        const btn = e.currentTarget;
        const user = document.getElementById('loginUser').value.trim(), pass = document.getElementById('loginPass').value;
        if (!user || !pass) return Swal.fire({ icon: 'warning', title: 'Missing Information', text: 'Please enter both username/email and password.' });
        setButtonLoading(btn, true, 'Signing In...');
        const fd = new FormData(); fd.append('action', 'login'); fd.append('user', user); fd.append('password', pass);
        try { await ajaxPost(fd); await loadDashboard(true); } 
        catch (error) { Swal.fire({ icon: 'error', title: 'Login Failed', text: error.message }); } 
        finally { setButtonLoading(btn, false); }
    }

    async function handleRegister(e) {
        const btn = e.currentTarget;
        const fd = new FormData();
        fd.append('action', 'register');
        fd.append('username', document.getElementById('regUser').value.trim());
        fd.append('email', document.getElementById('regEmail').value.trim());
        fd.append('password', document.getElementById('regPass').value);
        fd.append('phone', document.getElementById('regPhone').value.trim());
        if (!fd.get('username') || !fd.get('email') || !fd.get('password')) return Swal.fire({ icon: 'warning', title: 'Missing Information', text: 'Username, Email, and Password are required.' });
        setButtonLoading(btn, true, 'Creating...');
        try {
            await ajaxPost(fd);
            await Swal.fire({ icon: 'success', title: 'Registration Successful!', text: 'Your account has been created. Please log in.' });
            switchAuthTab('login'); document.getElementById('loginUser').value = fd.get('username'); document.getElementById('loginPass').focus();
        } catch (error) { Swal.fire({ icon: 'error', title: 'Registration Failed', text: error.message }); }
        finally { setButtonLoading(btn, false); }
    }

    async function loadDashboard(isLogin = false) {
        try {
            currentUser = (await ajaxGet('?action=me')).user;
            document.getElementById('authContainer').classList.add('hidden');
            document.getElementById('dashboard').classList.remove('hidden');
            if (isLogin) Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: `Welcome back, ${currentUser.username}!`, showConfirmButton: false, timer: 3000, timerProgressBar: true });
            updateUI();
        } catch (error) {
            currentUser = null; document.getElementById('authContainer').classList.remove('hidden'); document.getElementById('dashboard').classList.add('hidden');
        }
    }

    function updateUI() {
        if (!currentUser) return;
        document.getElementById('userName').textContent = currentUser.username;
        document.getElementById('userAvatar').textContent = currentUser.username.substring(0, 2).toUpperCase();
        document.getElementById('sidebarLogo').textContent = currentUser.username.substring(0, 2).toUpperCase();
        document.getElementById('welcome-message').innerHTML = `Welcome back, <strong class="text-primary">${currentUser.username}</strong>!`;
        document.getElementById('linkCount').textContent = currentUser.links?.length || 0;
        document.getElementById('keyCount').textContent = currentUser.api_keys?.length || 0;
        const sub = currentUser.subscription;
        const subStatus = (sub.status === 'active' && sub.expires_at > (Date.now()/1000)) ? 'Active' : (sub.status || 'None');
        document.getElementById('subStatus').textContent = subStatus.charAt(0).toUpperCase() + subStatus.slice(1);
        loadPaymentAccountSection(); loadPaymentLinksSection(); loadTransactionsSection(); loadApiKeysSection(); loadSubscriptionSection();
    }

    // --- NAVIGATION & UI HELPERS ---
    function initNavListeners() {
        const sidebar = document.getElementById('sidebar'), overlay = document.getElementById('mobileOverlay');
        document.getElementById('mobileMenuBtn').addEventListener('click', () => { sidebar.classList.toggle('mobile-open'); overlay.classList.toggle('active'); });
        overlay.addEventListener('click', () => { sidebar.classList.remove('mobile-open'); overlay.classList.remove('active'); });
        document.querySelectorAll('.nav-item[data-section]').forEach(item => item.addEventListener('click', e => switchSection(e.currentTarget.dataset.section)));
        document.querySelectorAll('button[data-section-btn]').forEach(button => button.addEventListener('click', e => switchSection(e.currentTarget.dataset.sectionBtn)));
        document.getElementById('userMenu').addEventListener('click', showUserMenu);
        document.getElementById('apiDocsBtn').addEventListener('click', showApiDocs);
    }
    function switchSection(sectionName) {
        document.querySelectorAll('.nav-item.active').forEach(i => i.classList.remove('active'));
        document.querySelector(`.nav-item[data-section="${sectionName}"]`)?.classList.add('active');
        document.querySelectorAll('.content-section.active').forEach(s => s.classList.remove('active'));
        document.getElementById(`${sectionName}Section`)?.classList.add('active','fade-in');
        const titles={'overview':'Overview','account':'Payment Account','links':'Payment Links','keys':'API Keys','subscription':'Subscription'};
        document.getElementById('pageTitle').textContent = titles[sectionName] || 'Dashboard';
        document.getElementById('sidebar').classList.remove('mobile-open'); document.getElementById('mobileOverlay').classList.remove('active');
    }
    const updateKenyaTime = () => { if(currentUser) document.getElementById('kenyaTime').textContent = `Kenya Time: ${new Date().toLocaleTimeString('en-GB',{timeZone:'Africa/Nairobi'})}`; };
    
    // --- USER MENU & PROFILE ---
    function showUserMenu() {
        Swal.fire({ title: 'Account Actions', showCancelButton: true, showConfirmButton: false, cancelButtonText: 'Close',
            html: `<div class="text-left"><button class="btn btn-outline w-full mb-2" onclick="Swal.close(); editProfile();"><i class="fas fa-edit"></i> Edit Profile</button><button class="btn btn-outline w-full mb-2" onclick="Swal.close(); changePassword();"><i class="fas fa-lock"></i> Change Password</button><button class="btn btn-outline w-full" onclick="Swal.close(); logout();" style="border-color:var(--danger);color:var(--danger);"><i class="fas fa-sign-out-alt"></i> Logout</button></div>`
        });
    }
    async function logout() { const { isConfirmed } = await Swal.fire({ title: 'Logout', text: 'Are you sure?', icon: 'question', showCancelButton: true, confirmButtonText: 'Yes, logout' }); if(isConfirmed) { const fd=new FormData(); fd.append('action','logout'); await ajaxPost(fd); window.location.reload(); } }
    async function editProfile() {
        const { value: formValues } = await Swal.fire({ title: 'Edit Profile',
            html: `<div class="form-group text-left"><label class="form-label">Username</label><input id="swal-username" class="form-input" value="${currentUser.username}"></div><div class="form-group text-left"><label class="form-label">Email</label><input id="swal-email" class="form-input" type="email" value="${currentUser.email}"></div><div class="form-group text-left"><label class="form-label">Phone</label><input id="swal-phone" class="form-input" type="tel" value="${currentUser.phone || ''}"></div>`,
            focusConfirm: false, showCancelButton: true, confirmButtonText: 'Save Changes',
            preConfirm: () => { return { username: document.getElementById('swal-username').value, email: document.getElementById('swal-email').value, phone: document.getElementById('swal-phone').value } }
        });
        if (formValues) {
            const fd = new FormData(); fd.append('action', 'edit_profile');
            Object.keys(formValues).forEach(key => fd.append(key, formValues[key]));
            try { await ajaxPost(fd); await loadDashboard(); Swal.fire('Success!', 'Your profile has been updated.', 'success'); }
            catch (e) { Swal.fire('Error!', e.message, 'error'); }
        }
    }
    async function changePassword() {
        const { value: formValues } = await Swal.fire({ title: 'Change Password',
            html: `<div class="form-group text-left"><label class="form-label">Current Password</label><input id="swal-current" class="form-input" type="password"></div><div class="form-group text-left"><label class="form-label">New Password</label><input id="swal-new" class="form-input" type="password"></div><div class="form-group text-left"><label class="form-label">Confirm New Password</label><input id="swal-confirm" class="form-input" type="password"></div>`,
            focusConfirm: false, showCancelButton: true, confirmButtonText: 'Change Password',
            preConfirm: () => { const newPass = document.getElementById('swal-new').value, confirmPass = document.getElementById('swal-confirm').value; if (newPass !== confirmPass) { Swal.showValidationMessage('New passwords do not match'); return false; } return { current_password: document.getElementById('swal-current').value, new_password: newPass }; }
        });
        if (formValues) {
            const fd = new FormData(); fd.append('action', 'change_password');
            Object.keys(formValues).forEach(key => fd.append(key, formValues[key]));
            try { await ajaxPost(fd); Swal.fire('Success!', 'Your password has been changed.', 'success'); }
            catch (e) { Swal.fire('Error!', e.message, 'error'); }
        }
    }

    // --- FEATURE: PAYMENT ACCOUNT ---
    function loadPaymentAccountSection() {
        const container = document.getElementById('paymentAccountContainer');
        const account = currentUser.payment_accounts?.[0];
        if (!account) { container.innerHTML = `<div class="account-setup"><div class="setup-icon"><i class="fas fa-landmark"></i></div><h3 class="setup-title">Setup Your Payment Account</h3><p class="setup-desc">Configure your Paybill or Till number to start receiving payments.</p><button class="btn btn-primary" onclick="managePaymentAccount(false)"><i class="fas fa-plus"></i> Add Payment Account</button></div>`; } 
        else { container.innerHTML = `<div><div class="card-header"><h3 class="card-title">Your Payment Account</h3></div><div class="payment-account-display"><div class="account-type-badge">${account.type}</div><div class="account-details"><div class="account-detail"><div class="detail-label">Business Number</div><div class="detail-value">${account.number}</div></div><div class="account-detail"><div class="detail-label">Default Reference</div><div class="detail-value">${account.accountReference||'N/A'}</div></div></div><div class="flex gap-2 mt-4"><button class="btn btn-primary btn-sm" onclick="managePaymentAccount(true)"><i class="fas fa-edit"></i> Update Details</button><button class="btn btn-outline btn-sm" onclick="deletePaymentAccount()" style="border-color:var(--danger);color:var(--danger);"><i class="fas fa-trash"></i> Remove</button></div></div></div>`; }
    }
    async function managePaymentAccount(isEdit) {
        const account = isEdit ? currentUser.payment_accounts[0] : {};
        const { value: result } = await Swal.fire({ title: isEdit ? 'Update Account' : 'Add Account',
            html: `<div class="form-group text-left"><label class="form-label">Account Type</label><select id="paType" class="form-input"><option value="paybill" ${account.type==='paybill'?'selected':''}>Paybill</option><option value="till" ${account.type==='till'?'selected':''}>Till Number</option></select></div><div class="form-group text-left"><label class="form-label">Business Number</label><input id="paNumber" class="form-input" value="${account.number||''}" placeholder="e.g. 123456"></div><div class="form-group text-left"><label class="form-label">Default Reference (Optional)</label><input id="paRef" class="form-input" value="${account.accountReference||''}" placeholder="e.g. MyShop"></div>`,
            focusConfirm: false, showCancelButton: true, confirmButtonText: 'Save Account',
            preConfirm: () => { const number = document.getElementById('paNumber').value.trim(); if (!number) { Swal.showValidationMessage('Business number is required.'); return false; } return { type: document.getElementById('paType').value, number, accountReference: document.getElementById('paRef').value.trim() }; }
        });
        if (!result) return;
        const fd = new FormData(); fd.append('action', 'save_payment_account'); Object.keys(result).forEach(key => fd.append(key, result[key]));
        try { await ajaxPost(fd); await loadDashboard(); Swal.fire({icon:'success', title:'Success!', text:`Account ${isEdit?'updated':'saved'}.`}); }
        catch (e) { Swal.fire({ icon:'error', title:'Error', text: e.message }); }
    }
    async function deletePaymentAccount() {
        const { isConfirmed } = await Swal.fire({ title:'Are you sure?', text:"This will remove your payment account.", icon:'warning', showCancelButton:true, confirmButtonColor:'#ef4444', confirmButtonText:'Yes, remove it' });
        if (isConfirmed) {
            try { const fd = new FormData(); fd.append('action', 'delete_payment_account'); await ajaxPost(fd); await loadDashboard(); Swal.fire({icon:'success', title:'Removed!', text:'Payment account removed.'}); }
            catch (e) { Swal.fire({icon:'error', title:'Error', text: e.message}); }
        }
    }
    
    // --- FEATURE: PAYMENT LINKS ---
    function loadPaymentLinksSection() {
        const container = document.getElementById('linksList');
        if (!currentUser.links?.length) { container.innerHTML = `<div class="empty-state"><div class="empty-icon"><i class="fas fa-link"></i></div><h4 class="empty-title">No Payment Links</h4><p class="empty-desc">Create shareable links to accept payments from anyone.</p><button class="btn btn-primary" onclick="manageLink(false)"><i class="fas fa-plus"></i> Create First Link</button></div>`; return; }
        container.innerHTML = `<div class="list">${currentUser.links.map(link => {
            const publicUrl = `${window.location.href.split('?')[0]}?action=paylink&uid=${currentUser.id}&lid=${link.id}`;
            const subtitle = link.amount ? `Fixed: KES ${Number(link.amount).toFixed(2)}` : `Flexible ${link.min?'(min '+link.min+')':''} ${link.max?'(max '+link.max+')':''}`;
            return `<div class="list-item"><div class="list-content"><div class="list-title">${link.title}</div><div class="list-subtitle">${subtitle}</div></div><div class="list-actions"><button class="btn btn-outline btn-sm btn-icon" onclick="copyText('${publicUrl}')" title="Copy Link"><i class="fas fa-copy"></i></button><button class="btn btn-outline btn-sm btn-icon" onclick="manageLink(true, '${link.id}')" title="Edit Link"><i class="fas fa-edit"></i></button><button class="btn btn-outline btn-sm btn-icon" onclick="deleteLink('${link.id}')" title="Delete Link" style="color:var(--danger);"><i class="fas fa-trash"></i></button></div></div>`;
        }).join('')}</div>`;
    }
    // --- FEATURE: Transactions ---
    async function loadTransactionsSection() {
        const container = document.getElementById('transactionsList');
        if (!container) return;

        container.innerHTML = '<div class="small text-muted">Loading transactions...</div>';
        try {
            const data = await ajaxGet('?action=payments_for_me');
            const txns = data.payments || [];
            if (!txns.length) {
                container.innerHTML = '<div class="small text-muted">No transactions found.</div>';
                return;
            }

            // --- calculate stats ---
            const total = txns.length;
            const completed = txns.filter(t => (t.status ?? '').toLowerCase() === 'success' || (t.status ?? '').toLowerCase() === 'completed').length;
            const pending = txns.filter(t => (t.status ?? '').toLowerCase() === 'pending').length;
            const failed = txns.filter(t => (t.status ?? '').toLowerCase() === 'failed' || (t.status ?? '').toLowerCase() === 'error').length;

            // --- build HTML ---
            let html = `
            <!-- Overview Cards (not wrapped in a card) -->
            <div class="stats-grid mb-4">
                <div class="stat-card">
                    <div class="stat-icon"><i class="fas fa-list"></i></div>
                    <div class="stat-value">${total}</div>
                    <div class="stat-label">Total</div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon text-success"><i class="fas fa-check-circle"></i></div>
                    <div class="stat-value">${completed}</div>
                    <div class="stat-label">Completed</div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon text-warning"><i class="fas fa-clock"></i></div>
                    <div class="stat-value">${pending}</div>
                    <div class="stat-label">Pending</div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon text-danger"><i class="fas fa-times-circle"></i></div>
                    <div class="stat-value">${failed}</div>
                    <div class="stat-label">Failed</div>
                </div>
            </div>
            <style>
            .filter-form {
                display: flex;
                flex-wrap: wrap;    /* wrap to new line if too many */
                gap: 1rem;          /* space between inputs */
                align-items: flex-end;
            }

            .filter-form .form-group {
                flex: 0 0 auto;     /* don’t stretch full width */
                max-width: 180px;   /* your desired width */
}
            </style>
            <!-- Filter Card -->
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white">
                    <h5 class="mb-0"><i class="fas fa-filter me-2"></i>Filter Transactions</h5>
                </div>
                <div class="card-body">
                    <form method="GET" class="filter-form row g-3">
                        <div class="col-auto form-group">
                            <label class="form-label fw-semibold">Date From</label>
                            <input type="date" class="form-input" name="date_from">
                        </div>
                        <div class="col-auto form-group">
                            <label class="form-label fw-semibold">Date To</label>
                            <input type="date" class="form-input" name="date_to">
                        </div>
                        <div class="col-auto form-group">
                            <label class="form-label fw-semibold">Status</label>
                            <select class="form-input" name="status">
                                <option value="">All</option>
                                <option value="completed">Completed</option>
                                <option value="pending">Pending</option>
                                <option value="failed">Failed</option>
                            </select>
                        </div>
                        <div class="col-auto form-group">
                            <label class="form-label fw-semibold">Type</label>
                            <select class="form-input" name="type">
                                <option value="">All</option>
                                <option value="incoming">Incoming</option>
                                <option value="outgoing">Outgoing</option>
                            </select>
                        </div>
                        <div class="col-auto form-group" style=" max-width: 200px;">
                            <label class="form-label fw-semibold">Channel</label>
                            <select class="form-input" name="channel_id">
                                <option value="">All</option>
                                <option value="52">Eanflow Global</option>
                                <option value="73">Obama Offering</option>
                                <option value="74">Obama Tithe</option>
                                <option value="53">Tausi Initiative</option>
                                <option value="51">Teddy's Wallet</option>
                            </select>
                        </div>
                        <div class="col-auto form-group" style=" flex: 1 1 auto; min-width: 200px; max-width: 1000px;">
                            <label class="form-label fw-semibold">Search</label>
                            <input type="text" class="form-input" name="search" placeholder="Transaction ID or reference">
                        </div>
                    
                            <button type="submit" class="btn btn-primary me-2">
                                <i class="fas fa-search me-2"></i>Filter
                            </button>
                            <a href="transactions.php" class="btn btn-outline-secondary">
                                <i class="fas fa-times me-2"></i>Clear
                            </a>
                    </form>
                </div>
            </div>

            <!-- Transactions Table Card -->
            <div class="card shadow-sm">
                <div class="card-header bg-white">
                    <h5 class="mb-0"><i class="fas fa-table me-2"></i>All Transactions</h5>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle">
                            <thead class="bg-light">
                                <tr style="font-size: 1.15rem;">
                                    <th class="py-3">Reference</th>
                                    <th class="py-3">Amount</th>
                                    <th class="py-3">Status</th>
                                    <th class="py-3">Txn ID</th>
                                    <th class="py-3">Date</th>
                                </tr>
                            </thead>
                            <tbody>`;


            // --- rows ---
            txns.forEach(t => {
                const ref = t.reference ?? t.id ?? '';
                const amount = (t.amount !== undefined && t.amount !== null) ? Number(t.amount).toLocaleString() : '-';
                const status = (t.status ?? '').toLowerCase();
                const txnId = t.txn_id ?? '-';
                const date = t.created_at ? new Date(t.created_at).toLocaleString() : '-';

                let badgeClass = 'badge bg-secondary';
                let badgeText = status;
                if (status === 'success' || status === 'completed') {
                    badgeClass = 'badge badge-success'; badgeText = 'Completed';
                } else if (status === 'failed' || status === 'error') {
                    badgeClass = 'badge badge-danger'; badgeText = 'Failed';
                } else if (status === 'pending') {
                    badgeClass = 'badge badge-warning text-dark'; badgeText = 'Pending';
                }

                html += `
                <tr style="height:65px;">
                    <td class="fw-semibold">${ref}</td>
                    <td>KSh ${amount}</td>
                    <td><span class="${badgeClass} px-3 py-2">${badgeText}</span></td>
                    <td class="text-monospace">${txnId}</td>
                    <td class="text-muted small">${date}</td>
                </tr>`;
            });

            html += `
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>`;

            container.innerHTML = html;
        } catch (e) {
            console.error('loadTransactionsSection error', e);
            container.innerHTML = '<div class="text-danger small">Failed to load transactions</div>';
        }
    }
    // --- FEATURE: PAYMENT LINKS ---
    document.getElementById('btnCreateLink').addEventListener('click', () => manageLink(false));
    async function manageLink(isEdit, linkId = null) {
        if (!currentUser.payment_accounts?.length) { Swal.fire({icon:'warning', title:'Payment Account Required', text:'Please set up a payment account first.'}).then(()=>switchSection('account')); return; }
        const link = isEdit ? currentUser.links.find(l => l.id === linkId) : {};
        const { value: result } = await Swal.fire({ title: isEdit ? 'Edit Link' : 'Create Link',
            html: `<div class="form-group text-left"><label class="form-label">Title</label><input id="plTitle" class="form-input" value="${link.title||''}" placeholder="e.g. Product Payment"></div><div class="form-group text-left"><label class="form-label">Amount (KES)</label><input id="plAmount" class="form-input" type="number" value="${link.amount||''}" placeholder="Leave blank for any amount"></div><div class="form-group text-left"><label class="form-label">Min Amount</label><input id="plMin" class="form-input" type="number" value="${link.min||''}"></div><div class="form-group text-left"><label class="form-label">Max Amount</label><input id="plMax" class="form-input" type="number" value="${link.max||''}"></div><div class="form-group text-left"><label class="form-label">Logo URL</label><input id="plLogo" class="form-input" value="${link.logo||''}"></div>`,
            focusConfirm: false, showCancelButton: true, confirmButtonText: isEdit ? 'Save Changes' : 'Create Link',
            preConfirm: () => { const title = document.getElementById('plTitle').value.trim(); if (!title) { Swal.showValidationMessage('Title is required.'); return false; } return { title, amount:document.getElementById('plAmount').value, min:document.getElementById('plMin').value, max:document.getElementById('plMax').value, logo:document.getElementById('plLogo').value.trim() }; }
        });
        if (!result) return;
        const fd = new FormData(); fd.append('action', isEdit ? 'edit_link' : 'create_link');
        if (isEdit) fd.append('link_id', linkId);
        Object.keys(result).forEach(key => fd.append(key, result[key]));
        try {
            const response = await ajaxPost(fd);
            await loadDashboard();
            if (isEdit) Swal.fire({icon:'success', title:'Link Updated!'});
            else Swal.fire({icon:'success', title:'Link Created!', html:`<p>Your new link is ready:</p><input class="form-input" value="${response.public_url}" readonly onclick="this.select();copyText(this.value);">`});
        } catch(e) { Swal.fire({icon:'error', title:'Error', text:e.message}); }
    }
    async function deleteLink(linkId) {
        const { isConfirmed } = await Swal.fire({ title:'Delete this link?', text:"This action cannot be undone.", icon:'warning', showCancelButton:true, confirmButtonColor:'#ef4444', confirmButtonText:'Yes, delete it' });
        if(isConfirmed) {
            try { const fd = new FormData(); fd.append('action', 'delete_link'); fd.append('link_id', linkId); await ajaxPost(fd); await loadDashboard(); Swal.fire({icon:'success', title:'Deleted!', text:'Payment link has been deleted.'}); }
            catch (e) { Swal.fire({icon:'error', title:'Error', text: e.message}); }
        }
    }

    // --- FEATURE: API KEYS ---
    function loadApiKeysSection() {
        const container = document.getElementById('keysList');
        if (!currentUser.api_keys?.length) { container.innerHTML = `<div class="empty-state"><div class="empty-icon"><i class="fas fa-key"></i></div><h4 class="empty-title">No API Keys</h4><p class="empty-desc">Generate keys to integrate payments with your applications.</p><button class="btn btn-primary" onclick="generateApiKey()"><i class="fas fa-plus"></i> Generate First Key</button></div>`; return; }
        container.innerHTML = `<div class="list">${currentUser.api_keys.map(key => `<div class="list-item"><div class="list-content"><div class="list-title">${key.label}</div><div class="list-subtitle"><code>${key.key.substring(0,7)}...${key.key.substring(key.key.length - 8)}</code> &middot; Created: ${new Date(key.created_at*1000).toLocaleDateString()}</div></div><div class="list-actions"><button class="btn btn-outline btn-sm btn-icon" onclick="copyText('${key.key}')" title="Copy Key"><i class="fas fa-copy"></i></button><button class="btn btn-outline btn-sm btn-icon" onclick="deleteApiKey('${key.key}')" title="Delete Key" style="color:var(--danger);"><i class="fas fa-trash"></i></button></div></div>`).join('')}</div>`;
    }
    document.getElementById('btnGenKey').addEventListener('click', generateApiKey);
    async function generateApiKey() {
        const { value: label } = await Swal.fire({ title:'New API Key', input:'text', inputLabel:'Enter a label to identify this key', inputPlaceholder:'e.g., Production Server', showCancelButton:true, confirmButtonText:'Generate Key', inputValidator: (v) => !v && 'Please enter a label.' });
        if(label) {
            try { const fd = new FormData(); fd.append('action', 'generate_api_key'); fd.append('label', label); const response = await ajaxPost(fd); await loadDashboard(); Swal.fire({title:'API Key Generated!', icon:'success', html:`<p><strong>Important:</strong> Copy this key now. You will not see it again.</p><input class="form-input" value="${response.key}" readonly onclick="this.select();copyText(this.value);">`}); }
            catch(e) { Swal.fire({icon:'error', title:'Error', text: e.message}); }
        }
    }
    async function deleteApiKey(key) {
        const { isConfirmed } = await Swal.fire({ title:'Delete this API Key?', text:"Any application using this key will be denied access.", icon:'warning', showCancelButton:true, confirmButtonColor:'#ef4444', confirmButtonText:'Yes, delete it' });
        if(isConfirmed) {
            try { const fd = new FormData(); fd.append('action', 'delete_api_key'); fd.append('key', key); await ajaxPost(fd); await loadDashboard(); Swal.fire({icon:'success', title:'Deleted!', text:'API key has been deleted.'}); }
            catch (e) { Swal.fire({icon:'error', title:'Error', text: e.message}); }
        }
    }
    
    // --- FEATURE: SUBSCRIPTION & API DOCS ---
    function loadSubscriptionSection() {
        const sub = currentUser.subscription; let html = '';
        const status = (sub.status === 'active' && sub.expires_at > (Date.now()/1000)) ? 'active' : 'expired';
        const statusColors = {'active':'success', 'expired':'danger'};
        html += `<div class="mb-4 p-4 bg-gray-50 rounded-lg border"><div class="flex items-center justify-between mb-2"><span class="font-semibold text-gray-700">Status:</span><span class="badge badge-${statusColors[status]||'warning'}">${status.charAt(0).toUpperCase()+status.slice(1)}</span></div>`;
        if (sub.expires_at) html += `<div class="flex items-center justify-between"><span class="font-semibold text-gray-700">Expires:</span><span>${new Date(sub.expires_at*1000).toLocaleDateString()}</span></div>`;
        html += `</div>`;
        if (sub.pending_requests?.length) html += `<div class="p-4 bg-blue-50 rounded-lg border border-blue-200"><h4 class="font-semibold text-blue-800 mb-2">Pending Requests</h4><p class="text-sm text-blue-700">You have ${sub.pending_requests.length} request(s) awaiting admin approval.</p></div>`;
        document.getElementById('subscriptionInfo').innerHTML = html;
    }
    document.getElementById('manageSubBtn').addEventListener('click', openSubscribe);
    async function openSubscribe() {
        try {
            const config = await ajaxGet('?action=getConfig');
            if (!config.packages?.length) return Swal.fire({ icon:'info', title:'No Packages Available' });
            let packagesHtml = '<div class="grid gap-3" style="grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));">';
            config.packages.forEach(pkg => { packagesHtml += `<div class="card p-4 border-2 hover:border-primary cursor-pointer" onclick="selectPackage(${pkg.id}, ${pkg.amount}, '${pkg.name}')"><div class="text-center"><h4 class="font-semibold mb-2">${pkg.name}</h4><div class="text-2xl font-bold text-primary mb-2">KES ${pkg.amount}</div><div class="text-sm text-muted mb-3">${pkg.duration_value} ${pkg.duration_unit}</div><div class="btn btn-primary btn-sm w-full">Select Plan</div></div></div>`; });
            packagesHtml += '</div>';
            Swal.fire({ title:'Choose Subscription Plan', html:packagesHtml, width:800, showConfirmButton:false, showCancelButton:true, cancelButtonText:'Close' });
        } catch(e) { Swal.fire({icon:'error', title:'Error', text:e.message}); }
    }
    async function selectPackage(id, amount, name) {
        Swal.close();
        const { value: phone } = await Swal.fire({ title:`Subscribe to ${name}`,
            html: `<div class="text-center mb-4"><div class="text-2xl font-bold text-primary">KES ${amount}</div></div><div class="form-group"><label class="form-label">Phone Number for M-Pesa</label><input id="subPhone" class="form-input" placeholder="07XXXXXXXX" value="${currentUser.phone||''}"></div><p class="text-sm text-muted">An STK push will be sent to this number.</p>`,
            showCancelButton:true, confirmButtonText:'Subscribe',
            preConfirm: () => { const p = document.getElementById('subPhone').value.trim(); if(!/^(?:0|254|)\d{9}$/.test(p.replace(/\s/g, ''))) { Swal.showValidationMessage('Enter a valid Kenyan phone number'); return false; } return p; }
        });
        if(phone) {
            const fd = new FormData(); fd.append('action', 'subscribe'); fd.append('package_id', id); fd.append('phone', phone);
            try { 
                await ajaxPost(fd); 
                await loadDashboard(); 
                Swal.fire({icon:'success', title:'Request Sent', html:`An STK push has been sent to ${phone}.<br>Your request is now pending admin approval.`}); 
            }
            catch (e) { Swal.fire({icon:'error', title:'Error', text:e.message}); }
        }
    }
    async function showApiDocs() {
        try {
            const config = await ajaxGet('?action=getConfig');
            Swal.fire({ title:'API Documentation', width:'80%', html:`<div style="text-align:left;max-height:70vh;overflow-y:auto;padding:1rem;background:var(--gray-50);border-radius:8px;border:1px solid var(--gray-200);">${config.api_docs||'Not available.'}</div>` });
        } catch(e) { Swal.fire({icon:'error', title:'Error', text:e.message}); }
    }
    </script>
    </body></html>
    <?php
    exit; }
}

// Fallback for any other request
respondJson(['status'=>'error','message'=>'Unknown request or action.'], 404);