<?php
session_start();

// ==================== SECURITY ====================
// Only the account logged in via login.php AND marked as admin can
// access this page.
if (!isset($_SESSION['odoo_uid']) || empty($_SESSION['is_admin'])) {
    header('Location: login.html');
    exit;
}

/**
 * admin.php
 * Single admin page: per-employee view grouping their time off (hr.leave)
 * AND their expenses (hr.expense), with validate/refuse actions.
 *
 * OPTIMIZATIONS (page slow on Validate/Refuse click):
 * 1) The click no longer reloads the whole page: the action is sent via AJAX
 *    (see the "AJAX" block at the top), the row is updated in JS.
 *    Before: every click = new navigation = re-downloads EVERYTHING
 *    (employees + time off + expenses + counters) from Odoo.
 * 2) Removed the hr.employee.search_read call: the employee's name
 *    is already provided for free by Odoo in the relational field
 *    employee_id = [id, "Name"] of each leave/expense record.
 *    That call (26 employees) was serving no purpose.
 * 3) In the "pending" view (default), the bell counters are
 *    derived from the already-loaded lists instead of making 2 extra
 *    search_count calls.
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
        $msg = $decoded['error']['data']['message'] ?? $decoded['error']['message'] ?? 'Erreur inconnue';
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

// ---- State helper: tries the "business" method, otherwise forces the state ----
function changeState($url, $db, $uid, $pass, $model, $id, $method, $fallbackState) {
    $res = execKw($url, $db, $uid, $pass, $model, $method, [[$id]]);
    if (isset($res['error'])) {
        $res = execKw($url, $db, $uid, $pass, $model, 'write', [[$id], ['state' => $fallbackState]]);
    }
    return $res;
}

// ==========================================
// AJAX BLOCK: processes ONLY the action, without reloading
// the rest of the page (main speed gain).
// ==========================================
if (isset($_GET['ajax']) && $_GET['ajax'] === '1' && isset($_GET['action'], $_GET['id'], $_GET['model'])) {
    header('Content-Type: application/json');

    $id    = (int) $_GET['id'];
    $model = $_GET['model'];
    $r     = ['error' => 'Unknown model.'];

    if ($model === 'leave') {
        $r = $_GET['action'] === 'validate'
            ? changeState($url, $db, $uid, $password, 'hr.leave', $id, 'action_validate', 'validate')
            : changeState($url, $db, $uid, $password, 'hr.leave', $id, 'action_refuse', 'refuse');
    } elseif ($model === 'expense') {
        $newState = $_GET['action'] === 'validate' ? 'approved' : 'refused';
        $r = execKw($url, $db, $uid, $password, 'hr.expense', 'write', [[$id], ['state' => $newState]]);
    }

    if (isset($r['error'])) {
        echo json_encode(['success' => false, 'message' => $r['error']]);
    } else {
        $newLabel = $_GET['action'] === 'validate'
            ? ($model === 'leave' ? 'Validated' : 'Approved')
            : ($model === 'leave' ? 'Refused' : 'Refused');
        $newBadge = $_GET['action'] === 'validate'
            ? ($model === 'leave' ? 'validate' : 'approved')
            : ($model === 'leave' ? 'refuse' : 'refused');
        echo json_encode(['success' => true, 'message' => "Request #$id updated.", 'label' => $newLabel, 'badge' => $newBadge]);
    }
    exit;
}

$message = '';
$errors  = [];

// ==================== DATA ====================
$show_all = isset($_GET['filter']) && $_GET['filter'] === 'all';

// ---- Time off ----
$leaveDomain = $show_all ? [] : [['state', 'in', ['draft', 'confirm', 'validate1']]];
$leaveRes = execKw($url, $db, $uid, $password, 'hr.leave', 'search_read', [$leaveDomain], [
    'fields' => ['id', 'employee_id', 'holiday_status_id', 'date_from', 'date_to', 'number_of_days', 'state'],
    'order'  => 'id desc',
]);
$leaves = $leaveRes['result'] ?? [];
if (isset($leaveRes['error'])) $errors[] = $leaveRes['error'];

// ---- Expenses ----
$expenseDomain = $show_all ? [] : [['state', 'in', ['draft', 'reported', 'submitted']]];
$expenseRes = execKw($url, $db, $uid, $password, 'hr.expense', 'search_read', [$expenseDomain], [
    'fields' => ['id', 'employee_id', 'name', 'total_amount', 'currency_id', 'date', 'state'],
    'order'  => 'id desc',
]);
$expenses = $expenseRes['result'] ?? [];
if (isset($expenseRes['error'])) $errors[] = $expenseRes['error'];

// ---- Grouping by employee (the name comes directly from employee_id[1],
// no need for a separate hr.employee.search_read call) ----
$leavesByEmployee   = [];
$expensesByEmployee = [];
$employeeNames      = []; // [empId => name], built on the fly

foreach ($leaves as $l) {
    $empId = $l['employee_id'][0] ?? 0;
    $leavesByEmployee[$empId][] = $l;
    $employeeNames[$empId] = $l['employee_id'][1] ?? '?';
}
foreach ($expenses as $e) {
    $empId = $e['employee_id'][0] ?? 0;
    $expensesByEmployee[$empId][] = $e;
    $employeeNames[$empId] = $e['employee_id'][1] ?? '?';
}
// Sort employees by name for a stable display
asort($employeeNames);

// ---- Counters for the bell ----
if ($show_all) {
    // In the "all" view, the lists don't reflect only pending
    // requests: 2 dedicated calls are needed for the real counter.
    $pendingLeavesRes     = execKw($url, $db, $uid, $password, 'hr.leave', 'search_count', [[['state', 'in', ['draft', 'confirm', 'validate1']]]]);
    $pendingExpensesRes   = execKw($url, $db, $uid, $password, 'hr.expense', 'search_count', [[['state', 'in', ['draft', 'reported', 'submitted']]]]);
    $pendingLeavesCount   = $pendingLeavesRes['result'] ?? 0;
    $pendingExpensesCount = $pendingExpensesRes['result'] ?? 0;
} else {
    // In the "pending" view (default), $leaves/$expenses are ALREADY
    // filtered on pending states: no extra call needed.
    $pendingLeavesCount   = count($leaves);
    $pendingExpensesCount = count($expenses);
}
$pendingTotalCount = $pendingLeavesCount + $pendingExpensesCount;

$leave_labels = [
    'draft' => 'Draft', 'confirm' => 'To validate', 'validate1' => 'Approval 1',
    'validate' => 'Validated', 'refuse' => 'Refused',
];
$expense_labels = [
    'draft' => 'To submit / Draft', 'reported' => 'Submitted', 'submitted' => 'Submitted',
    'approved' => 'Approved', 'done' => 'Paid', 'refused' => 'Refused',
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Admin — Per-Employee Validations</title>
<style>
  * { box-sizing: border-box; margin:0; padding:0; }
  body { font-family:'Segoe UI', Arial, sans-serif; background:#121014; color:#eee; padding:30px 40px; }
  h1 { color:#b980f0; margin-bottom:20px; }
  h2.emp-name { color:#eee; font-size:19px; display:flex; align-items:center; gap:10px; }
  h3.section-title { color:#a892c4; font-size:13px; text-transform:uppercase; letter-spacing:.5px; margin:18px 0 8px; }
  .filter-bar { margin-bottom:20px; }
  .filter-link { color:#a892c4; font-size:13px; text-decoration:none; padding:8px 16px; border-radius:10px; background:#1c1720; border:1px solid #2e2138; }
  .filter-link.active { background:#8e44ad; border-color:#8e44ad; color:#fff; }
  table { width:100%; border-collapse:collapse; margin-bottom:6px; background:#1c1720; border-radius:14px; overflow:hidden; }
  th, td { padding:10px 14px; border-bottom:1px solid #2e2138; text-align:left; font-size:13px; }
  th { color:#a892c4; text-transform:uppercase; font-size:11px; letter-spacing:.5px; }
  .badge { padding:4px 12px; border-radius:20px; font-size:12px; font-weight:bold; color:#121014; white-space:nowrap; display:inline-block; }
  .b-confirm, .b-validate1, .b-reported, .b-submitted { background:#f39c12; }
  .b-validate, .b-approved, .b-done { background:#2ecc71; }
  .b-refuse, .b-refused { background:#e74c3c; }
  .b-draft { background:#7f8c8d; }
  .btn { padding:6px 12px; border-radius:8px; border:none; text-decoration:none; color:#fff; margin-right:6px; font-size:13px; display:inline-block; cursor:pointer; font-family:inherit; }
  .btn-validate { background:#8e44ad; }
  .btn-refuse { background:#a13030; }
  .btn:disabled { opacity:.5; cursor:wait; }
  .msg { padding:12px; background:#2ecc71; color:#121014; border-radius:10px; margin-bottom:15px; font-weight:bold; }
  .err { padding:12px; background:#e74c3c; border-radius:10px; margin-bottom:10px; }
  .empty-note { color:#6b6478; font-size:13px; padding:10px 2px 4px; }

  .topbar-actions { display:flex; align-items:center; gap:14px; }
  .logout-link {
    color:#a892c4; text-decoration:none; font-size:13px;
    padding:8px 14px; border:1px solid #2e2138; border-radius:8px; transition:.2s;
  }
  .logout-link:hover { color:#fff; border-color:#e74c3c; }

  .employee-card {
    background:#17131c; border:1px solid #2e2138; border-radius:16px;
    padding:20px 22px; margin-bottom:22px;
  }
  .avatar {
    width:34px; height:34px; border-radius:50%; background:#8e44ad;
    display:flex; align-items:center; justify-content:center; font-size:14px; font-weight:bold; color:#fff;
    flex-shrink:0;
  }

  .topbar { display:flex; align-items:center; justify-content:space-between; margin-bottom:10px; }
  .bell-wrap { position:relative; cursor:pointer; user-select:none; }
  .bell-wrap .bell-icon { font-size:26px; }
  .bell-count {
    position:absolute; top:-6px; right:-10px; background:#e74c3c; color:#fff;
    border-radius:50%; min-width:20px; height:20px; font-size:12px; font-weight:bold;
    display:flex; align-items:center; justify-content:center; padding:0 4px;
    box-shadow:0 0 0 2px #121014;
  }
  .bell-count.zero { display:none; }
  .bell-wrap.ring { animation: ringshake 0.6s ease-in-out; }
  @keyframes ringshake {
    0%, 100% { transform: rotate(0deg); }
    20% { transform: rotate(-15deg); }
    40% { transform: rotate(12deg); }
    60% { transform: rotate(-8deg); }
    80% { transform: rotate(5deg); }
  }
</style>
</head>
<body>

<div class="topbar">
  <h1>💼 Admin — Per-Employee Validations</h1>
  <div class="topbar-actions">
    <div class="bell-wrap" id="bellWrap" title="Pending requests">
      <span class="bell-icon">🔔</span>
      <span class="bell-count <?= $pendingTotalCount === 0 ? 'zero' : '' ?>" id="bellCount"><?= $pendingTotalCount ?></span>
    </div>
    <a class="logout-link" href="rh.php" style="margin-right:4px;">📊 Allocations</a>
    <a class="logout-link" href="dashboard.php?logout=1">Logout</a>
  </div>
</div>

<div id="topMsg">
<?php if ($message): ?><div class="msg"><?= htmlspecialchars($message) ?></div><?php endif; ?>
<?php foreach ($errors as $err): ?>
  <div class="err">⚠️ <?= htmlspecialchars($err) ?></div>
<?php endforeach; ?>
</div>

<div class="filter-bar">
  <a href="?" class="filter-link <?= !$show_all ? 'active' : '' ?>">Pending only</a>
  <a href="?filter=all" class="filter-link <?= $show_all ? 'active' : '' ?>">Show all</a>
</div>

<?php if (empty($employeeNames)): ?>
  <div class="empty-note">No <?= $show_all ? '' : 'pending ' ?>requests.</div>
<?php endif; ?>

<?php foreach ($employeeNames as $empId => $empName):
    $empLeaves   = $leavesByEmployee[$empId] ?? [];
    $empExpenses = $expensesByEmployee[$empId] ?? [];
    $initials    = strtoupper(substr(trim($empName), 0, 1));
?>
<div class="employee-card">
  <h2 class="emp-name"><span class="avatar"><?= htmlspecialchars($initials) ?></span> <?= htmlspecialchars($empName) ?></h2>

  <?php if (!empty($empLeaves)): ?>
  <h3 class="section-title">🗓️ Time Off</h3>
    <table>
      <tr><th>#</th><th>Type</th><th>From</th><th>To</th><th>Days</th><th>Status</th><th>Action</th></tr>
      <?php foreach ($empLeaves as $l): ?>
      <tr data-row-id="leave-<?= $l['id'] ?>">
        <td><?= $l['id'] ?></td>
        <td><?= htmlspecialchars($l['holiday_status_id'][1] ?? '') ?></td>
        <td><?= htmlspecialchars($l['date_from']) ?></td>
        <td><?= htmlspecialchars($l['date_to']) ?></td>
        <td><?= $l['number_of_days'] ?></td>
        <td class="statut-cell"><span class="badge b-<?= $l['state'] ?>"><?= $leave_labels[$l['state']] ?? $l['state'] ?></span></td>
        <td class="action-cell">
          <?php if (in_array($l['state'], ['draft', 'confirm', 'validate1'])): ?>
            <button class="btn btn-validate" onclick="doAction(this,'leave',<?= $l['id'] ?>,'validate')">Validate</button>
            <button class="btn btn-refuse" onclick="doAction(this,'leave',<?= $l['id'] ?>,'refuse')">Refuse</button>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>

  <?php if (!empty($empExpenses)): ?>
  <h3 class="section-title">💳 Expenses</h3>
    <table>
      <tr><th>#</th><th>Description</th><th>Amount</th><th>Date</th><th>Status</th><th>Action</th></tr>
      <?php foreach ($empExpenses as $e): ?>
      <tr data-row-id="expense-<?= $e['id'] ?>">
        <td><?= $e['id'] ?></td>
        <td><?= htmlspecialchars($e['name']) ?></td>
        <td><?= number_format($e['total_amount'], 2, ',', ' ') ?> <?= htmlspecialchars($e['currency_id'][1] ?? '') ?></td>
        <td><?= htmlspecialchars($e['date']) ?></td>
        <td class="statut-cell"><span class="badge b-<?= $e['state'] ?>"><?= $expense_labels[$e['state']] ?? $e['state'] ?></span></td>
        <td class="action-cell">
          <?php if (in_array($e['state'], ['draft', 'reported', 'submitted'])): ?>
            <button class="btn btn-validate" onclick="doAction(this,'expense',<?= $e['id'] ?>,'validate')">Validate</button>
            <button class="btn btn-refuse" onclick="doAction(this,'expense',<?= $e['id'] ?>,'refuse')">Refuse</button>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>
<?php endforeach; ?>

<script>
// ==================== AJAX ACTION (Validate / Refuse) ====================
// No more page reload: only the affected row is updated.
function doAction(btn, model, id, action) {
  const row = document.querySelector(`tr[data-row-id="${model}-${id}"]`);
  const actionCell = row.querySelector('.action-cell');
  const statutCell = row.querySelector('.statut-cell');
  row.querySelectorAll('button').forEach(b => b.disabled = true);

  fetch(`admin.php?ajax=1&action=${action}&model=${model}&id=${id}`)
    .then(r => r.json())
    .then(data => {
      if (!data.success) {
        alert('Error: ' + data.message);
        row.querySelectorAll('button').forEach(b => b.disabled = false);
        return;
      }
      statutCell.innerHTML = `<span class="badge b-${data.badge}">${data.label}</span>`;
      actionCell.innerHTML = '';
      // Decrements the bell locally (avoids waiting for the next poll)
      const bellCount = document.getElementById('bellCount');
      const current = parseInt(bellCount.textContent, 10) || 0;
      const next = Math.max(0, current - 1);
      bellCount.textContent = next;
      bellCount.classList.toggle('zero', next === 0);
    })
    .catch(() => {
      alert('Network error, please try again.');
      row.querySelectorAll('button').forEach(b => b.disabled = false);
    });
}

// ==================== LIVE NOTIFICATIONS ====================
let lastKnownTotal = <?= (int) $pendingTotalCount ?>;

if ('Notification' in window && Notification.permission === 'default') {
    document.getElementById('bellWrap').addEventListener('click', function () {
        Notification.requestPermission();
    }, { once: true });
}

function refreshPendingCounts() {
    fetch('admin_notifications.php')
        .then(r => r.json())
        .then(data => {
            if (!data || data.success !== true) return;
            const total = data.total;
            document.getElementById('bellCount').textContent = total;
            document.getElementById('bellCount').classList.toggle('zero', total === 0);
            if (total > lastKnownTotal) {
                const bell = document.getElementById('bellWrap');
                bell.classList.remove('ring');
                void bell.offsetWidth;
                bell.classList.add('ring');
                if ('Notification' in window && Notification.permission === 'granted') {
                    new Notification('New request to validate', {
                        body: `${total} pending request(s) (time off + expenses).`,
                        icon: undefined
                    });
                }
            }
            lastKnownTotal = total;
        })
        .catch(() => {});
}

setInterval(refreshPendingCounts, 20000);
</script>

</body>
</html>