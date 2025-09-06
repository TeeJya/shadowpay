<?php
// admin.php (updated) � immediate package delete, immediate package save (persisted), approve/decline shown only for pending requests.
// Protected by ADMIN_PANEL_PASSWORD.

date_default_timezone_set('Africa/Nairobi');
session_start();

define('ADMIN_PANEL_PASSWORD','Fa4262@#$');
define('USERS_FILE', __DIR__ . '/users.json');
define('ADMIN_CONFIG_FILE', __DIR__ . '/admin_config.json');
define('ENC_KEY', hex2bin('3f1a5b6c7d8e9fa0b1c2d3e4f506172839a4b5c6d7e8f9a0b1c2d3e4f5a6b7c8'));
define('REPORTS_FILE', __DIR__ . '/reports.json');

function load_reports(){ if(!file_exists(REPORTS_FILE)) return []; $s=@file_get_contents(REPORTS_FILE); $a=@json_decode($s,true); return is_array($a)?$a:[]; }
function save_reports($a){ file_put_contents(REPORTS_FILE, json_encode($a, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), LOCK_EX); }
function encryptVal($plain){ $iv=random_bytes(16); $ct=openssl_encrypt($plain,'AES-256-CBC',ENC_KEY,OPENSSL_RAW_DATA,$iv); return base64_encode($iv.$ct); }
function decryptVal($b64){ $data=@base64_decode($b64); if ($data===false||strlen($data)<17) return null; $iv=substr($data,0,16); $ct=substr($data,16); return openssl_decrypt($ct,'AES-256-CBC',ENC_KEY,OPENSSL_RAW_DATA,$iv); }
function load_users(){ if(!file_exists(USERS_FILE)) return []; $s=@file_get_contents(USERS_FILE); $a=@json_decode($s,true); return is_array($a)?$a:[]; }
function save_users($a){ file_put_contents(USERS_FILE, json_encode($a, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), LOCK_EX); }
function load_admin(){ if(!file_exists(ADMIN_CONFIG_FILE)) return []; $s=file_get_contents(ADMIN_CONFIG_FILE); $dec=decryptVal($s); $a=@json_decode($dec,true); return is_array($a)?$a:[]; }
function save_admin($cfg){ file_put_contents(ADMIN_CONFIG_FILE, encryptVal(json_encode($cfg, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)), LOCK_EX); }
function generate_id($p='id'){ return $p.bin2hex(random_bytes(6)); }

// initialize defaults if missing
if (!file_exists(ADMIN_CONFIG_FILE)){
    $defaults = [
        'logoText'=>'Clinshadow Tech',
        'consumerKey'=>'YOUR_CONSUMER_KEY',
        'consumerSecret'=>'YOUR_CONSUMER_SECRET',
        'passkey'=>'YOUR_PASSKEY',
        'storeNumber'=>'6701417',
        'paybillNumber'=>'756756',
        'tillNumber'=>'4697850',
        'accountReference'=>'254701339573',
        'callbackUrl' => (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'example.com') . '/callback.php',
        'environment'=>'sandbox',
        'bgImage'=>'https://images.unsplash.com/photo-1522202176988-66273c2fd55f?q=80&w=1400&auto=format&fit=crop',
        'footerText'=>'� Clinshadow Tech',
        'subscription_account_type'=>'paybill',
        'subscription_account_number'=>'756756',
        'subscription_account_ref'=>'SUBS',
        'api_docs'=>'<p>Use POST to <code>?action=api_stk</code> with <code>api_key</code>, <code>phone</code>, <code>amount</code>.</p>',
        'packages'=>[
            ['id'=>1,'name'=>'Weekly','amount'=>50,'duration_value'=>168,'duration_unit'=>'hours'],
            ['id'=>2,'name'=>'Half month','amount'=>180,'duration_value'=>360,'duration_unit'=>'hours'],
            ['id'=>3,'name'=>'Monthly','amount'=>500,'duration_value'=>720,'duration_unit'=>'hours']
        ]
    ];
    save_admin($defaults);
}

// ---------- Admin login ----------
if (isset($_POST['action']) && $_POST['action']==='admin_login'){
    header('Content-Type:application/json'); $pw = $_POST['password'] ?? '';
    if ($pw === ADMIN_PANEL_PASSWORD){ $_SESSION['is_admin']=true; echo json_encode(['status'=>'ok']); exit; }
    echo json_encode(['status'=>'error','message'=>'Incorrect password']); exit;
}
if (isset($_GET['action']) && $_GET['action']==='admin_logout'){ session_destroy(); header('Location: admin.php'); exit; }

if (empty($_SESSION['is_admin'])){
    // centered login
    ?>
    <!doctype html>
    <html>
    <head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Admin Login</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600&display=swap" rel="stylesheet">
    <style>
      body{margin:0;height:100vh;display:flex;align-items:center;justify-content:center;background:linear-gradient(135deg,#0ea75d22,#0ea75d44);font-family:Inter,system-ui}
      .box{width:420px;background:#fff;padding:28px;border-radius:12px;box-shadow:0 20px 60px rgba(2,6,23,0.12);text-align:center}
      input{width:100%;padding:12px;margin-top:12px;border-radius:8px;border:1px solid #e9eef0}
      button{margin-top:12px;padding:12px 18px;background:#0ea75d;color:#fff;border:0;border-radius:8px;cursor:pointer}
      .logo{font-weight:700;color:#0a6b3f;font-size:20px}
      .small{color:#6b7280;font-size:13px;margin-top:6px}
    </style>
    </head>
    <body>
      <div class="box">
        <div class="logo">Admin Panel - Shadopay</div>
        <div class="small">Enter the admin password to continue</div>
        <form id="loginForm" method="post" onsubmit="return adminLogin(event)">
          <input name="password" id="password" type="password" placeholder="Password">
          <input type="hidden" name="action" value="admin_login">
          <button type="submit">Log in</button>
        </form>
        <div id="msg" style="margin-top:10px;color:#b33"></div>
      </div>
      <script>
        async function adminLogin(e){
          e.preventDefault();
          const pw = document.getElementById('password').value;
          const fd = new FormData(); fd.append('action','admin_login'); fd.append('password', pw);
          const r = await fetch('admin.php', { method:'POST', body: fd }); const j = await r.json();
          if (j.status === 'ok') return window.location.href = 'admin.php';
          document.getElementById('msg').textContent = j.message || 'Login failed';
        }
      </script>
    </body>
    </html>
    <?php
    exit;
}

// ---------- AJAX admin handlers ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type:application/json');
    $action = $_POST['action'];
    $cfg = load_admin(); $users = load_users();

    if ($action === 'save_admin_config') {
        // ordinary fields
        $fields = ['logoText','consumerKey','consumerSecret','passkey','storeNumber','paybillNumber','tillNumber','accountReference','callbackUrl','environment','bgImage','footerText','subscription_account_type','subscription_account_number','subscription_account_ref','api_docs'];
        foreach ($fields as $f) if (isset($_POST[$f])) $cfg[$f] = trim($_POST[$f]);
        // packages JSON
        if (isset($_POST['packages'])) {
            $pk = @json_decode($_POST['packages'], true);
            if (is_array($pk)) $cfg['packages'] = $pk;
        }
        save_admin($cfg);
        echo json_encode(['status'=>'ok']); exit;
    }

    if ($action === 'list_users') {
        $q = strtolower(trim($_POST['q'] ?? ''));
        $res = [];
        foreach ($users as $u) {
            if ($q === '' || stripos($u['username'],$q)!==false || stripos($u['email'],$q)!==false) {
                $copy = $u; unset($copy['password_hash']); $res[] = $copy;
            }
        }
        echo json_encode(['status'=>'ok','users'=>$res]); exit;
    }

    if ($action === 'get_user') {
        $uid = $_POST['uid'] ?? '';
        foreach ($users as $u) if ($u['id'] === $uid) { echo json_encode(['status'=>'ok','user'=>$u]); exit; }
        echo json_encode(['status'=>'error','message'=>'User not found']); exit;
    }

    if ($action === 'ban_user') {
        $uid = $_POST['uid'] ?? ''; $reason = trim($_POST['reason'] ?? 'No reason provided'); $ok=false;
        foreach ($users as &$u) if ($u['id'] === $uid) { $u['banned']=true; $u['ban_reason']=$reason; $ok=true; break; }
        if ($ok) { save_users($users); echo json_encode(['status'=>'ok']); } else echo json_encode(['status'=>'error','message'=>'User not found']); exit;
    }

    if ($action === 'unban_user') {
        $uid = $_POST['uid'] ?? ''; $ok=false;
        foreach ($users as &$u) if ($u['id'] === $uid) { $u['banned']=false; $u['ban_reason']=''; $ok=true; break; }
        if ($ok) { save_users($users); echo json_encode(['status'=>'ok']); } else echo json_encode(['status'=>'error','message'=>'User not found']); exit;
    }

    if ($action === 'admin_subscribe_user') {
        $uid = $_POST['uid'] ?? ''; $pkg_id = intval($_POST['package_id'] ?? 0);
        $pkg = null; foreach ($cfg['packages'] as $p) if ($p['id'] === $pkg_id) { $pkg = $p; break; }
        if (!$pkg) { echo json_encode(['status'=>'error','message'=>'Invalid package']); exit; }
        $ok=false;
        foreach ($users as &$u) if ($u['id'] === $uid) {
            $u['subscription']['status'] = 'active';
            $u['subscription']['package_id'] = $pkg['id'];
            $hours = intval($pkg['duration_value']);
            $u['subscription']['expires_at'] = time() + ($hours * 3600);
            $u['subscription']['pending'] = false;
            if (isset($u['subscription']['pending_requests']) && is_array($u['subscription']['pending_requests'])){
                foreach($u['subscription']['pending_requests'] as &$rq){
                    if ($rq['status'] === 'pending') { $rq['status']='approved'; $rq['admin_action'] = 'manual_admin_subscribe'; $rq['admin_note']='Manually approved by admin'; $rq['admin_at']=time(); }
                }
            }
            $ok=true; break;
        }
        if ($ok) { save_users($users); echo json_encode(['status'=>'ok']); } else echo json_encode(['status'=>'error','message'=>'User not found']); exit;
    }

    if ($action === 'admin_reset_password') {
        $uid = $_POST['uid'] ?? ''; $newpw = $_POST['newpw'] ?? ''; if (!$uid || !$newpw) { echo json_encode(['status'=>'error','message'=>'Missing']); exit; }
        $ok=false; foreach ($users as &$u) if ($u['id'] === $uid) { $u['password_hash'] = password_hash($newpw, PASSWORD_DEFAULT); $ok=true; break; }
        if ($ok) { save_users($users); echo json_encode(['status'=>'ok']); } else echo json_encode(['status'=>'error','message'=>'User not found']); exit;
    }

    if ($action === 'create_package') {
        $name = trim($_POST['name'] ?? '');
        $amount = floatval($_POST['amount'] ?? 0);
        $hours = intval($_POST['hours'] ?? 0);
        if (!$name || $amount <= 0 || $hours <= 0) { echo json_encode(['status'=>'error','message'=>'Invalid input']); exit; }
        $pkgId = intval((microtime(true) * 1000) % 100000000) + rand(1,999);
        if (!isset($cfg['packages']) || !is_array($cfg['packages'])) $cfg['packages'] = [];
        $pkg = ['id'=>$pkgId,'name'=>$name,'amount'=>$amount,'duration_value'=>$hours,'duration_unit'=>'hours'];
        $cfg['packages'][] = $pkg;
        save_admin($cfg);
        echo json_encode(['status'=>'ok','package'=>$pkg]); exit;
    }

    if ($action === 'list_subscription_requests') {
        $requests = [];
        foreach ($users as $u) {
            if (!isset($u['subscription']['pending_requests']) || !is_array($u['subscription']['pending_requests'])) continue;
            foreach ($u['subscription']['pending_requests'] as $rq) {
                if ($rq['status'] === 'pending') {
                    $r = $rq; $r['merchant_id'] = $u['id']; $r['merchant_username'] = $u['username']; $requests[] = $r;
                }
            }
        }
        echo json_encode(['status'=>'ok','requests'=>$requests]); exit;
    }

    if ($action === 'approve_request') {
        $reqId = $_POST['request_id'] ?? ''; $note = trim($_POST['note'] ?? '');
        $ok=false;
        foreach ($users as &$u) {
            if (!isset($u['subscription']['pending_requests']) || !is_array($u['subscription']['pending_requests'])) continue;
            foreach ($u['subscription']['pending_requests'] as &$rq) {
                if ($rq['id'] === $reqId && $rq['status']==='pending') {
                    $rq['status'] = 'approved'; $rq['admin_action'] = 'approved'; $rq['admin_note'] = $note; $rq['admin_at'] = time();
                    $hours = intval($rq['duration_value']);
                    $u['subscription']['status'] = 'active'; $u['subscription']['package_id'] = $rq['package_id'];
                    $u['subscription']['expires_at'] = time() + ($hours * 3600); $u['subscription']['pending'] = false;
                    save_users($users);
                    $ok=true; break 2;
                }
            }
        }
        if ($ok) echo json_encode(['status'=>'ok']); else echo json_encode(['status'=>'error','message'=>'Request not found']); exit;
    }

    if ($action === 'decline_request') {
        $reqId = $_POST['request_id'] ?? ''; $note = trim($_POST['note'] ?? '');
        $ok=false;
        foreach ($users as &$u) {
            if (!isset($u['subscription']['pending_requests']) || !is_array($u['subscription']['pending_requests'])) continue;
            foreach ($u['subscription']['pending_requests'] as &$rq) {
                if ($rq['id'] === $reqId && $rq['status']==='pending') {
                    $rq['status'] = 'declined'; $rq['admin_action'] = 'declined'; $rq['admin_note'] = $note; $rq['admin_at'] = time();
                    $stillPending = false; foreach ($u['subscription']['pending_requests'] as $x) if ($x['status'] === 'pending') { $stillPending = true; break; }
                    if (!$stillPending) $u['subscription']['pending'] = false;
                    save_users($users);
                    $ok=true; break 2;
                }
            }
        }
        if ($ok) echo json_encode(['status'=>'ok']); else echo json_encode(['status'=>'error','message'=>'Request not found']); exit;
    }

    echo json_encode(['status'=>'error','message'=>'Unknown admin action']); exit;
}

// ---------- Render admin UI ----------
$cfg = load_admin();
$users = load_users();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Admin � <?=htmlspecialchars($cfg['logoText'] ?? 'Admin')?></title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<style>
  body{font-family:Inter,system-ui;margin:0;background:#f3f6f5;color:#042;padding:18px}
  .wrap{max-width:1100px;margin:0 auto}
  .top{display:flex;justify-content:space-between;align-items:center}
  .card{background:#fff;padding:14px;border-radius:10px;margin-top:12px;box-shadow:0 8px 20px rgba(2,6,23,0.05)}
  .btn{padding:8px 10px;border-radius:8px;background:#0ea75d;color:#fff;border:0;cursor:pointer}
  input,textarea,select{width:100%;padding:8px;border:1px solid #e6e9ef;border-radius:8px}
  .small{font-size:13px;color:#6b7280}
  .pkg-row{display:flex;gap:8px;align-items:center;margin-bottom:8px}
  .pkg-row input{flex:1}
  .pkg-id{min-width:86px;background:#eef7f0;border-radius:8px;padding:6px 8px;color:#066;display:inline-block}
  .actions button{margin-right:6px}
  @media(max-width:900px){ .wrap{padding:10px} }
</style>
</head>
<body>
<div class="wrap">
  <div class="top">
    <div><h2>Admin Panel � <?=htmlspecialchars($cfg['logoText'] ?? '')?></h2><div class="small">Control center</div></div>
    <div style="display:flex;gap:12px;align-items:center">
      <button id="viewPaymentsBtn" class="btn">View all payments</button>
      <button id="viewMerchantsBtn" class="btn">View all merchants</button>
      <button id="viewRequestsBtn" class="btn">Subscription Requests</button>
      <a href="admin.php?action=admin_logout" style="color:#444">Logout</a>
    </div>
  </div>

  <div class="card">
    <h3>Global Settings</h3>
    <form id="saveCfg">
      <label>Platform Name</label><input name="logoText" value="<?=htmlspecialchars($cfg['logoText'] ?? '')?>">
      <label>Consumer Key</label><input name="consumerKey" value="<?=htmlspecialchars($cfg['consumerKey'] ?? '')?>">
      <label>Consumer Secret</label><input name="consumerSecret" value="<?=htmlspecialchars($cfg['consumerSecret'] ?? '')?>">
      <label>Passkey</label><input name="passkey" value="<?=htmlspecialchars($cfg['passkey'] ?? '')?>">
      <label>Store Number (BusinessShortCode)</label><input name="storeNumber" value="<?=htmlspecialchars($cfg['storeNumber'] ?? '')?>">
      <label>Paybill Number</label><input name="paybillNumber" value="<?=htmlspecialchars($cfg['paybillNumber'] ?? '')?>">
      <label>Till Number</label><input name="tillNumber" value="<?=htmlspecialchars($cfg['tillNumber'] ?? '')?>">
      <label>Platform Account Reference (default)</label><input name="accountReference" value="<?=htmlspecialchars($cfg['accountReference'] ?? '')?>">
      <label>Callback URL</label><input name="callbackUrl" value="<?=htmlspecialchars($cfg['callbackUrl'] ?? '')?>">
      <label>Environment</label><select name="environment"><option value="sandbox" <?=($cfg['environment']??'')==='sandbox'?'selected':''?>>sandbox</option><option value="production" <?=($cfg['environment']??'')==='production'?'selected':''?>>production</option></select>
      <label>Background Image URL</label><input name="bgImage" value="<?=htmlspecialchars($cfg['bgImage'] ?? '')?>">
      <label>Footer Text</label><input name="footerText" value="<?=htmlspecialchars($cfg['footerText'] ?? '')?>">
      <h4>Subscription Account (STK for subscriptions)</h4>
      <label>Type</label><select name="subscription_account_type"><option value="paybill" <?=($cfg['subscription_account_type']??'')==='paybill'?'selected':''?>>Paybill</option><option value="till" <?=($cfg['subscription_account_type']??'')==='till'?'selected':''?>>Till</option></select>
      <label>Account Number</label><input name="subscription_account_number" value="<?=htmlspecialchars($cfg['subscription_account_number'] ?? '')?>">
      <label>Account Reference</label><input name="subscription_account_ref" value="<?=htmlspecialchars($cfg['subscription_account_ref'] ?? '')?>">
      <h4>API Documentation (editable)</h4>
      <textarea name="api_docs" rows="6"><?=htmlspecialchars($cfg['api_docs'] ?? '')?></textarea>
      <h4>Packages (hours only)</h4>
      <div id="packagesList"></div>
      <div style="display:flex;gap:8px;margin-top:8px">
        <button type="button" id="addPkgBtn" class="btn">Add package (hours)</button>
        <button type="button" id="saveCfgBtn" class="btn">Save settings</button>
      </div>
    </form>
  </div>

  <div class="card">
    <h3>Quick user search</h3>
    <div style="display:flex;gap:8px">
      <input id="searchQ" placeholder="Search username or email">
      <button id="searchBtn" class="btn">Search</button>
    </div>
    <div id="usersTable" style="margin-top:12px"></div>
  </div>
  <?php $reports = load_reports(); ?>
<div class="card">
  <h3>User Reports</h3>
  <?php if (empty($reports)): ?>
    <div class="small">No reports yet.</div>
  <?php else: ?>
    <div style="overflow:auto">
      <table style="width:100%; border-collapse:collapse">
        <thead>
          <tr>
            <th style="text-align:left;padding:8px;border-bottom:1px solid #e6e9ef;">Date</th>
            <th style="text-align:left;padding:8px;border-bottom:1px solid #e6e9ef;">Owner</th>
            <th style="text-align:left;padding:8px;border-bottom:1px solid #e6e9ef;">Link Title</th>
            <th style="text-align:left;padding:8px;border-bottom:1px solid #e6e9ef;">Reason</th>
            <th style="text-align:left;padding:8px;border-bottom:1px solid #e6e9ef;">Details</th>
            <th style="text-align:left;padding:8px;border-bottom:1px solid #e6e9ef;">Contact</th>
            <th style="text-align:left;padding:8px;border-bottom:1px solid #e6e9ef;">Status</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach (array_reverse($reports) as $r): ?>
            <tr>
              <td style="padding:8px;border-bottom:1px solid #f0f2f6;white-space:nowrap;"><?= htmlspecialchars($r['created_at'] ?? '') ?></td>
              <td style="padding:8px;border-bottom:1px solid #f0f2f6;"><?= htmlspecialchars($r['owner'] ?? '') ?></td>
              <td style="padding:8px;border-bottom:1px solid #f0f2f6;"><?= htmlspecialchars($r['link_title'] ?? '') ?></td>
              <td style="padding:8px;border-bottom:1px solid #f0f2f6;"><?= htmlspecialchars($r['reason'] ?? '') ?></td>
              <td style="padding:8px;border-bottom:1px solid #f0f2f6;max-width:420px;"><?= nl2br(htmlspecialchars($r['details'] ?? '')) ?></td>
              <td style="padding:8px;border-bottom:1px solid #f0f2f6;"><?= htmlspecialchars($r['contact'] ?? '') ?></td>
              <td style="padding:8px;border-bottom:1px solid #f0f2f6;"><?= htmlspecialchars($r['status'] ?? '') ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>


  <div id="userDetail" class="card" style="display:none"></div>
</div>

<script>
let cfg = <?= json_encode($cfg, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>;
if (!Array.isArray(cfg.packages)) cfg.packages = [];

function escapeHtml(s){ return String(s).replace(/[&<>"']/g, function(m){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]; }); }

// render packages (ID visible). Inline Save persists immediately; Delete persists immediately (no confirm).
function renderPackages(){
  const list = document.getElementById('packagesList'); list.innerHTML = '';
  cfg.packages.forEach((p, idx) => {
    const div = document.createElement('div'); div.className = 'pkg-row';
    div.innerHTML = `
      <div class="pkg-id">ID: ${p.id}</div>
      <input class="pkgName" value="${escapeHtml(p.name)}" placeholder="Name">
      <input class="pkgAmount" value="${p.amount}" placeholder="Amount (KES)" style="width:120px">
      <input class="pkgHours" value="${p.duration_value}" placeholder="Hours" style="width:120px">
      <div style="display:flex;gap:6px">
        <button class="btn savePkg">Save & Persist</button>
        <button class="btn delPkg" style="background:#d03">Delete</button>
      </div>
    `;
    // Save & Persist (immediate)
    div.querySelector('.savePkg').addEventListener('click', async () => {
      const name = div.querySelector('.pkgName').value.trim(); const amount = parseFloat(div.querySelector('.pkgAmount').value) || 0; const hours = parseInt(div.querySelector('.pkgHours').value) || 0;
      if (!name || amount <= 0 || hours <= 0) return Swal.fire('Invalid','Provide name, amount>0 and hours>0','error');
      // update local cfg
      cfg.packages[idx].name = name; cfg.packages[idx].amount = amount; cfg.packages[idx].duration_value = hours;
      // persist via save_admin_config endpoint (send current form values + packages)
      await persistPackages();
      renderPackages();
      Swal.fire('Saved','Package updated and persisted','success');
    });
    // Delete (immediate, no confirm)
    div.querySelector('.delPkg').addEventListener('click', async () => {
      // remove from local cfg
      cfg.packages.splice(idx,1);
      await persistPackages();
      renderPackages();
      Swal.fire('Deleted','Package removed','success');
    });
    list.appendChild(div);
  });
}

// persistPackages: collect admin form fields + packages and POST to save_admin_config
async function persistPackages(){
  const f = document.getElementById('saveCfg');
  const fd = new FormData();
  fd.append('action','save_admin_config');
  const fields = ['logoText','consumerKey','consumerSecret','passkey','storeNumber','paybillNumber','tillNumber','accountReference','callbackUrl','environment','bgImage','footerText','subscription_account_type','subscription_account_number','subscription_account_ref','api_docs'];
  fields.forEach(k => {
    const el = f.elements[k];
    fd.append(k, el ? el.value : (cfg[k] ?? ''));
  });
  fd.append('packages', JSON.stringify(cfg.packages));
  const r = await fetch('admin.php', { method:'POST', body: fd });
  const j = await r.json();
  if (j.status !== 'ok') Swal.fire('Error','Failed to persist packages: '+(j.message||''),'error');
  else {
    // reload cfg from server to ensure consistent ids etc.
    const newCfg = await fetch('admin.php').then(r=>r.text()).catch(()=>null);
    // We can't parse server-side encrypted file from here. But cfg is already updated locally.
  }
}

// add package (server returns id)
document.getElementById('addPkgBtn').addEventListener('click', async ()=>{
  const { value } = await Swal.fire({
    title: 'Add package (hours only)',
    html: '<input id="pkgName" class="swal2-input" placeholder="Package name">' +
          '<input id="pkgAmount" class="swal2-input" placeholder="Amount (KES)">' +
          '<input id="pkgHours" class="swal2-input" placeholder="Duration (hours) e.g. 168">',
    focusConfirm:false,
    preConfirm: ()=> ({ name: document.getElementById('pkgName').value.trim(), amount: document.getElementById('pkgAmount').value.trim(), hours: document.getElementById('pkgHours').value.trim() }),
    showCancelButton:true
  });
  if (!value) return;
  const name = value.name || ''; const amount = parseFloat(value.amount) || 0; const hours = parseInt(value.hours) || 0;
  if (!name || amount <= 0 || hours <= 0) return Swal.fire('Invalid','Provide name, amount>0 and hours>0','error');
  const fd = new FormData(); fd.append('action','create_package'); fd.append('name', name); fd.append('amount', amount); fd.append('hours', hours);
  const res = await fetch('admin.php', { method:'POST', body: fd }); const j = await res.json();
  if (j.status === 'ok'){
    cfg.packages.push(j.package);
    renderPackages();
    Swal.fire('Added','Package added with ID: ' + j.package.id,'success');
  } else Swal.fire('Error', j.message||'Failed','error');
});

// save global settings (collect inline packages values too) - optional button
document.getElementById('saveCfgBtn').addEventListener('click', async ()=>{
  // capture inline edits
  const nodes = document.querySelectorAll('#packagesList .pkg-row');
  const newPkgs = [];
  nodes.forEach((n,i) => {
    const name = n.querySelector('.pkgName').value.trim();
    const amount = parseFloat(n.querySelector('.pkgAmount').value) || 0;
    const hours = parseInt(n.querySelector('.pkgHours').value) || 0;
    const id = cfg.packages[i] && cfg.packages[i].id ? cfg.packages[i].id : Math.floor(Math.random()*100000000);
    if (name && amount > 0 && hours > 0) newPkgs.push({ id:id, name:name, amount:amount, duration_value:hours, duration_unit:'hours' });
  });
  cfg.packages = newPkgs;
  await persistPackages();
  Swal.fire('Saved','Settings saved','success');
});

// search users
document.getElementById('searchBtn').addEventListener('click', async ()=>{
  const q = document.getElementById('searchQ').value.trim(); const fd = new FormData(); fd.append('action','list_users'); fd.append('q', q);
  const r = await fetch('admin.php', { method:'POST', body: fd }); const j = await r.json();
  if (j.status !== 'ok') return Swal.fire('Error','Could not fetch users','error');
  let html = '<table style="width:100%"><tr><th>Username</th><th>Email</th><th>Phone</th><th>Subscription</th><th>Actions</th></tr>';
  j.users.forEach(u => { html += `<tr><td>${escapeHtml(u.username)}</td><td>${escapeHtml(u.email)}</td><td>${escapeHtml(u.phone||'')}</td><td>${escapeHtml(u.subscription.status||'none')}</td><td><button onclick="viewUser('${u.id}')">View</button> <button onclick="banUser('${u.id}')">Ban</button> <button onclick="unbanUser('${u.id}')">Unban</button></td></tr>`; });
  html += '</table>'; document.getElementById('usersTable').innerHTML = html;
});

// view single merchant � shows Approve/Decline buttons only for pending requests
async function viewUser(uid){
  const fd = new FormData(); fd.append('action','get_user'); fd.append('uid', uid);
  const r = await fetch('admin.php', { method:'POST', body: fd }); const j = await r.json();
  if (j.status !== 'ok') return Swal.fire('Error','User not found','error');
  const u = j.user;
  let html = `<h3>${escapeHtml(u.username)}</h3><div>Email: ${escapeHtml(u.email)}</div><div>Phone: ${escapeHtml(u.phone||'')}</div><div>Banned: ${u.banned?('Yes - '+escapeHtml(u.ban_reason)):'No'}</div>`;
  html += `<h4>Subscription</h4><div>Status: ${escapeHtml(u.subscription.status)}</div><div>Expires: ${u.subscription.expires_at?new Date(u.subscription.expires_at*1000).toString():'N/A'}</div>`;
  html += `<h4>Pending Requests</h4>`;
  if (!u.subscription.pending_requests || u.subscription.pending_requests.length===0) html += '<div>No pending requests</div>'; else {
    u.subscription.pending_requests.forEach(rq => {
      html += `<div style="border:1px solid #eee;padding:8px;margin-bottom:6px"><div><span style="font-weight:700">ID:</span> ${rq.id} <span style="margin-left:12px"><strong>Package:</strong> ${escapeHtml(rq.package_name)}</span> <span style="margin-left:12px"><strong>KES</strong> ${rq.amount}</span></div><div style="margin-top:6px"><small>Phone: ${escapeHtml(rq.phone)}</small></div><div style="margin-top:8px">`;
      if (rq.status === 'pending') {
        html += `<button onclick="askApprove('${rq.id}')">Approve</button> <button onclick="askDecline('${rq.id}')">Decline</button>`;
      } else {
        html += `<em>Status: ${escapeHtml(rq.status)}${rq.admin_note?(' � Note: '+escapeHtml(rq.admin_note)):''}</em>`;
      }
      html += `</div></div>`;
    });
  }
  html += `<h4>Payment accounts</h4>`;
  if (!u.payment_accounts || u.payment_accounts.length===0) html += '<div>No payment accounts</div>'; else { u.payment_accounts.forEach(pa => html += `<div>${escapeHtml(pa.type)}: ${escapeHtml(pa.number)} ${pa.accountReference?(' / Ref: '+escapeHtml(pa.accountReference)) : ''}</div>`); }
  html += `<div style="margin-top:12px"><button onclick="adminSubscribe('${u.id}')">Subscribe manually</button> <button onclick="adminResetPwd('${u.id}')">Reset password</button> <button onclick="closeDetail()">Close</button></div>`;
  document.getElementById('userDetail').style.display='block'; document.getElementById('userDetail').innerHTML = html;
}
function closeDetail(){ document.getElementById('userDetail').style.display='none'; }

// ban/unban
async function banUser(uid){
  const { value: reason } = await Swal.fire({ title:'Reason for ban', input:'text', showCancelButton:true });
  if (reason === undefined) return;
  const fd = new FormData(); fd.append('action','ban_user'); fd.append('uid', uid); fd.append('reason', reason || 'No reason provided');
  const r = await fetch('admin.php', { method:'POST', body: fd }); const j = await r.json();
  if (j.status==='ok') Swal.fire('Banned','User banned','success'); else Swal.fire('Error', j.message||'Failed','error');
  document.getElementById('searchBtn').click();
}
async function unbanUser(uid){
  const fd = new FormData(); fd.append('action','unban_user'); fd.append('uid', uid);
  const r = await fetch('admin.php', { method:'POST', body: fd }); const j = await r.json();
  if (j.status==='ok') Swal.fire('Unbanned','User unbanned','success'); else Swal.fire('Error', j.message||'Failed','error');
  document.getElementById('searchBtn').click();
}

// manual subscribe
async function adminSubscribe(uid){
  const pkgId = prompt('Enter package id to subscribe user (see Packages list)'); if (!pkgId) return;
  const fd = new FormData(); fd.append('action','admin_subscribe_user'); fd.append('uid', uid); fd.append('package_id', pkgId);
  const r = await fetch('admin.php', { method:'POST', body: fd }); const j = await r.json();
  if (j.status==='ok') Swal.fire('Subscribed','User subscription activated','success'); else Swal.fire('Error', j.message||'Failed','error');
  document.getElementById('searchBtn').click();
}

// reset password
async function adminResetPwd(uid){
  const pw = prompt('Enter new password'); if (!pw) return;
  const fd = new FormData(); fd.append('action','admin_reset_password'); fd.append('uid', uid); fd.append('newpw', pw);
  const r = await fetch('admin.php', { method:'POST', body: fd }); const j = await r.json();
  if (j.status==='ok') Swal.fire('Reset','Password reset','success'); else Swal.fire('Error', j.message||'Failed','error');
}

document.getElementById('viewPaymentsBtn').addEventListener('click', async ()=>{
    try {
        // Fetch payments JSON (replace with API/DB endpoint if needed)
        let res = await fetch('payments.json');
        let data = await res.json();
        let payments = data.payments || [];

        let searchBox = `<input id="searchPayments" type="text" placeholder="Search by reference, txn_id, status..." style="width:90%;padding:6px;margin-bottom:10px;">`;

        let html = searchBox + `<div id="paymentsList" style="max-height:500px;overflow:auto;text-align:left;">`;

        for (let p of payments) {
            html += `<div style="border:1px solid #eee;padding:8px;margin-bottom:8px">
                        <strong>Merchant:</strong> ${escapeHtml(p.merchant_username || p.merchant_id)}<br>
                        <strong>Reference:</strong> ${p.reference}<br>
                        <strong>Status:</strong> ${p.status}<br>
                        <strong>Amount:</strong> ${p.amount ?? '-'}<br>
                        <strong>Txn ID:</strong> ${p.txn_id}<br>
                        <strong>Description:</strong> ${p.description ?? ''}<br>
                        <strong>Created:</strong> ${p.created_at}
                     </div>`;
        }

        html += `</div>`;

        Swal.fire({
            title: 'All Payments',
            html: html,
            width: 900,
            showConfirmButton: false
        });

        // Simple client-side search filter
        setTimeout(()=>{
            document.getElementById('searchPayments').addEventListener('input', function(){
                let q = this.value.toLowerCase();
                document.querySelectorAll('#paymentsList > div').forEach(div=>{
                    let txt = div.innerText.toLowerCase();
                    div.style.display = txt.includes(q) ? '' : 'none';
                });
            });
        },200);

    } catch(err) {
        Swal.fire('Error','Could not load payments','error');
    }
});

// View all merchants
document.getElementById('viewMerchantsBtn').addEventListener('click', async ()=>{
  const fd = new FormData(); fd.append('action','list_users'); fd.append('q','');
  const r = await fetch('admin.php', { method:'POST', body: fd }); const j = await r.json();
  if (j.status !== 'ok') return Swal.fire('Error','Could not load merchants','error');
  const users = j.users;
  let html = '<div style="max-height:400px;overflow:auto;text-align:left"><table style="width:100%;border-collapse:collapse"><tr><th>User</th><th>Email</th><th>Phone</th><th>Subscription</th><th>Actions</th></tr>';
  users.forEach(u => { html += `<tr style="border-bottom:1px solid #eee"><td>${escapeHtml(u.username)}</td><td>${escapeHtml(u.email)}</td><td>${escapeHtml(u.phone||'')}</td><td>${escapeHtml(u.subscription.status||'none')}</td><td><button onclick="viewUser('${u.id}')">View</button> <button onclick="banUser('${u.id}')">Ban</button> <button onclick="unbanUser('${u.id}')">Unb</button></td></tr>`; });
  html += '</table></div>';
  Swal.fire({ title:'All merchants', html: html, width: 900 });
});

// Subscription Requests modal & handlers
document.getElementById('viewRequestsBtn').addEventListener('click', showRequests);
async function showRequests(){
  const fd = new FormData(); fd.append('action','list_subscription_requests');
  const r = await fetch('admin.php', { method:'POST', body: fd }); const j = await r.json();
  if (j.status !== 'ok') return Swal.fire('Error','Could not load requests','error');
  const reqs = j.requests;
  if (reqs.length === 0) return Swal.fire('No pending requests','There are no subscription requests at the moment','info');
  let html = '<div style="max-height:500px;overflow:auto;text-align:left">';
  reqs.forEach(req => {
    html += `<div id="req-${req.id}" style="border:1px solid #eee;padding:8px;margin-bottom:8px"><strong>Request ID:</strong> ${req.id}<br><strong>Merchant:</strong> ${escapeHtml(req.merchant_username)} (${escapeHtml(req.merchant_id)})<br><strong>Package:</strong> ${escapeHtml(req.package_name)} � KES ${req.amount}<br><strong>Phone:</strong> ${escapeHtml(req.phone)}<br><strong>Created:</strong> ${new Date(req.created_at*1000).toString()}<div style="margin-top:6px"><button onclick="askApprove('${req.id}')">Approve</button> <button onclick="askDecline('${req.id}')">Decline</button></div></div>`;
  });
  html += '</div>';
  Swal.fire({ title:'Subscription requests', html: html, width:900 });
}

// askApprove / askDecline use isConfirmed to avoid unexpected closures; after action we refresh modal view
async function askApprove(requestId){
  const res = await Swal.fire({ title:'Approval note (optional)', input:'text', showCancelButton:true });
  if (!res.isConfirmed) return;
  const note = res.value ?? '';
  const fd = new FormData(); fd.append('action','approve_request'); fd.append('request_id', requestId); fd.append('note', note);
  const r = await fetch('admin.php', { method:'POST', body: fd }); const j = await r.json();
  if (j.status === 'ok') { Swal.fire('Approved','Request approved and subscription activated','success').then(()=> { showRequests(); }); } else Swal.fire('Error', j.message||'Failed','error');
}
async function askDecline(requestId){
  const res = await Swal.fire({ title:'Decline note (optional)', input:'text', showCancelButton:true });
  if (!res.isConfirmed) return;
  const note = res.value ?? '';
  const fd = new FormData(); fd.append('action','decline_request'); fd.append('request_id', requestId); fd.append('note', note);
  const r = await fetch('admin.php', { method:'POST', body: fd }); const j = await r.json();
  if (j.status === 'ok') { Swal.fire('Declined','Request declined','success').then(()=> { showRequests(); }); } else Swal.fire('Error', j.message||'Failed','error');
}

// initial
renderPackages();
document.getElementById('searchBtn').click();

</script>
</body>
</html>
