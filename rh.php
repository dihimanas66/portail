<?php
session_start();

// ==================== SECURITY ====================
// Same guard as admin.php: only a logged-in account marked is_admin
// can validate/refuse allocations. Without this, anyone who knows
// the URL could validate leave balances in place of HR.
if (!isset($_SESSION['odoo_uid']) || empty($_SESSION['is_admin'])) {
    header('Location: login.html');
    exit;
}

/**
 * rh.php
 * Step 1 of the leave workflow: employees create an allocation
 * request from time_off.php (state = draft/confirm, pending).
 * This page lets HR VALIDATE or REFUSE these allocations.
 * Once validated, the employee has a balance and can submit a leave
 * request (hr.leave) via time_off.php, which is then validated/refused
 * in admin.php (step 2, already in place).
 */

// ==================== CONFIG ====================
$url      = "http://localhost:8069";
$db       = "database1";
$username = "dihimanas51@gmail.com";
$password = "anasdihim992004A";
// ==================================================

function odooCall($url, $service, $method, $args) {
    static $ch = null;
    if ($ch === null) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => rtrim($url, '/') . '/jsonrpc',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
    }
    $payload = json_encode([
        "jsonrpc" => "2.0",
        "method"  => "call",
        "params"  => ["service" => $service, "method" => $method, "args" => $args],
        "id"      => mt_rand(),
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    $raw = curl_exec($ch);
    if ($raw === false) {
        return ['error' => 'Odoo network error: ' . curl_error($ch)];
    }
    $decoded = json_decode($raw, true);
    if (isset($decoded['error'])) {
        $msg = $decoded['error']['data']['message'] ?? $decoded['error']['message'] ?? 'Unknown error';
        return ['error' => $msg];
    }
    return ['result' => $decoded['result'] ?? null];
}

function execKw($url, $db, $uid, $pass, $model, $method, $args = [], $kwargs = null) {
    $params = [$db, $uid, $pass, $model, $method, $args];
    if ($kwargs !== null) $params[] = $kwargs;
    return odooCall($url, 'object', 'execute_kw', $params);
}

// ---- Admin authentication ----
$authRes = odooCall($url, 'common', 'authenticate', [$db, $username, $password, []]);
if (isset($authRes['error']) || empty($authRes['result'])) {
    die("Admin authentication failed: " . ($authRes['error'] ?? 'empty uid'));
}
$uid = $authRes['result'];

// ---- Change an allocation's state: business method, else fallback to write ----
function changeAllocState($url, $db, $uid, $pass, $id, $method, $fallbackState) {
    $res = execKw($url, $db, $uid, $pass, 'hr.leave.allocation', $method, [[$id]]);
    if (isset($res['error'])) {
        $res = execKw($url, $db, $uid, $pass, 'hr.leave.allocation', 'write', [[$id], ['state' => $fallbackState]]);
    }
    return $res;
}

$message = '';
$errors  = [];

// ==================== ACTIONS ====================
if (isset($_GET['action'], $_GET['id'])) {
    $id = (int) $_GET['id'];

    if ($_GET['action'] === 'validate') {
        $r = changeAllocState($url, $db, $uid, $password, $id, 'action_validate', 'validate');
    } else {
        $r = changeAllocState($url, $db, $uid, $password, $id, 'action_refuse', 'refuse');
    }

    if (isset($r['error'])) {
        $errors[] = $r['error'];
    } else {
        $message = "Allocation #$id updated.";
    }
}

// ==================== DATA ====================
$show_all = isset($_GET['filter']) && $_GET['filter'] === 'all';

$allocDomain = $show_all ? [] : [['state', 'in', ['draft', 'confirm', 'validate1']]];
$allocRes = execKw($url, $db, $uid, $password, 'hr.leave.allocation', 'search_read', [$allocDomain], [
    'fields' => ['id', 'employee_id', 'holiday_status_id', 'number_of_days', 'state', 'name'],
    'order'  => 'id desc',
]);
$allocations = $allocRes['result'] ?? [];
if (isset($allocRes['error'])) $errors[] = $allocRes['error'];

// ---- Counter for the bell icon ----
$pendingRes   = execKw($url, $db, $uid, $password, 'hr.leave.allocation', 'search_count', [[['state', 'in', ['draft', 'confirm', 'validate1']]]]);
$pendingCount = $pendingRes['result'] ?? 0;

$alloc_labels = [
    'draft' => 'Draft', 'confirm' => 'To validate', 'validate1' => 'Approval 1',
    'validate' => 'Validated', 'refuse' => 'Refused',
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>HR — Allocation Validation</title>
<style>
  * { box-sizing: border-box; margin:0; padding:0; }
  body { font-family:'Segoe UI', Arial, sans-serif; background:#121014; color:#eee; padding:30px 40px; }
  h1 { color:#b980f0; margin-bottom:20px; }
  .filter-bar { margin-bottom:20px; }
  .filter-link { color:#a892c4; font-size:13px; text-decoration:none; padding:8px 16px; border-radius:10px; background:#1c1720; border:1px solid #2e2138; }
  .filter-link.active { background:#8e44ad; border-color:#8e44ad; color:#fff; }
  table { width:100%; border-collapse:collapse; margin-bottom:6px; background:#1c1720; border-radius:14px; overflow:hidden; }
  th, td { padding:10px 14px; border-bottom:1px solid #2e2138; text-align:left; font-size:13px; }
  th { color:#a892c4; text-transform:uppercase; font-size:11px; letter-spacing:.5px; }
  .badge { padding:4px 12px; border-radius:20px; font-size:12px; font-weight:bold; color:#121014; white-space:nowrap; }
  .b-confirm, .b-validate1 { background:#f39c12; }
  .b-validate { background:#2ecc71; }
  .b-refuse { background:#e74c3c; }
  .b-draft { background:#7f8c8d; }
  a.btn { padding:6px 12px; border-radius:8px; text-decoration:none; color:#fff; margin-right:6px; font-size:13px; display:inline-block; }
  .btn-validate { background:#8e44ad; }
  .btn-refuse { background:#a13030; }
  .msg { padding:12px; background:#2ecc71; color:#121014; border-radius:10px; margin-bottom:15px; font-weight:bold; }
  .err { padding:12px; background:#e74c3c; border-radius:10px; margin-bottom:10px; }
  .empty-note { color:#6b6478; font-size:13px; padding:10px 2px 4px; }

  .topbar { display:flex; align-items:center; justify-content:space-between; margin-bottom:10px; }
  .topbar-actions { display:flex; align-items:center; gap:14px; }
  .nav-link {
    color:#a892c4; text-decoration:none; font-size:13px;
    padding:8px 14px; border:1px solid #2e2138; border-radius:8px; transition:.2s;
  }
  .nav-link:hover { color:#fff; border-color:#8e44ad; }
  .logout-link:hover { color:#fff; border-color:#e74c3c; }
</style>
</head>
<body>

<div class="topbar">
  <h1>📊 HR — Leave Allocation Validation</h1>
  <div class="topbar-actions">
    <a class="nav-link" href="admin.php">← Leaves &amp; Expenses</a>
    <a class="nav-link logout-link" href="dashboard.php?logout=1">Log out</a>
  </div>
</div>

<?php if ($message): ?><div class="msg"><?= htmlspecialchars($message) ?></div><?php endif; ?>
<?php foreach ($errors as $err): ?>
  <div class="err">⚠️ <?= htmlspecialchars($err) ?></div>
<?php endforeach; ?>

<div class="filter-bar">
  <a href="?" class="filter-link <?= !$show_all ? 'active' : '' ?>">Pending only (<?= (int) $pendingCount ?>)</a>
  <a href="?filter=all" class="filter-link <?= $show_all ? 'active' : '' ?>">Show all</a>
</div>

<?php if (empty($allocations)): ?>
  <div class="empty-note">No allocation requests <?= $show_all ? '' : 'pending' ?>.</div>
<?php else: ?>
  <table>
    <tr><th>#</th><th>Employee</th><th>Leave Type</th><th>Days</th><th>Status</th><th>Action</th></tr>
    <?php foreach ($allocations as $a): ?>
    <tr>
      <td><?= $a['id'] ?></td>
      <td><?= htmlspecialchars($a['employee_id'][1] ?? '') ?></td>
      <td><?= htmlspecialchars($a['holiday_status_id'][1] ?? '') ?></td>
      <td><?= $a['number_of_days'] ?></td>
      <td><span class="badge b-<?= $a['state'] ?>"><?= $alloc_labels[$a['state']] ?? $a['state'] ?></span></td>
      <td>
        <?php if (in_array($a['state'], ['draft', 'confirm', 'validate1'])): ?>
          <a class="btn btn-validate" href="?filter=<?= $show_all ? 'all' : '' ?>&action=validate&id=<?= $a['id'] ?>">Validate</a>
          <a class="btn btn-refuse" href="?filter=<?= $show_all ? 'all' : '' ?>&action=refuse&id=<?= $a['id'] ?>">Refuse</a>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
<?php endif; ?>

</body>
</html>