<?php
session_start();

if (!isset($_SESSION['odoo_uid']) || !isset($_SESSION['odoo_pass'])) {
    header('Location: login.html');
    exit;
}

$url  = "http://localhost:8069";
$db   = "database1";
$uid  = $_SESSION['odoo_uid'];
$pass = $_SESSION['odoo_pass'];

// ==========================================
// JSON-RPC client (same logic as time_off.php / login)
// ==========================================
function odooCall($url, $service, $method, $args) {
    static $ch = null;

    if ($ch === null) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => rtrim($url, '/') . '/jsonrpc',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TCP_KEEPALIVE  => 1,
            CURLOPT_TCP_KEEPIDLE   => 60,
        ]);
    }

    $payload = json_encode([
        "jsonrpc" => "2.0",
        "method"  => "call",
        "params"  => [
            "service" => $service,
            "method"  => $method,
            "args"    => $args
        ],
        "id" => mt_rand()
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

// ==========================================
// Logout
// ==========================================
if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: login.html');
    exit;
}

// ==========================================
// Fetch employee + recent expenses
// ==========================================
$pageError = null;
$employee  = null;
$expenses  = [];
$totalAmount = 0;

$empRes = execKw($url, $db, $uid, $pass, 'hr.employee', 'search_read',
    [[['user_id', '=', $uid]]], ['fields' => ['id', 'name'], 'limit' => 1]);

if (isset($empRes['error'])) {
    $pageError = $empRes['error'];
} elseif (!empty($empRes['result'])) {
    $employee = $empRes['result'][0];

    $expRes = execKw($url, $db, $uid, $pass, 'hr.expense', 'search_read',
        [[['employee_id', '=', $employee['id']]]],
        ['fields' => ['name', 'total_amount', 'date', 'state'], 'order' => 'date desc', 'limit' => 5]);

    $expenses = $expRes['result'] ?? [];

    foreach ($expenses as $e) {
        $totalAmount += $e['total_amount'];
    }
}

$employeeName = $_SESSION['employee_name'] ?? ($employee['name'] ?? $_SESSION['employee_work_email'] ?? 'Employee');

function expenseStateBadge($state) {
    $map = [
        'draft'      => ['Draft',   'gray'],
        'reported'   => ['Submitted',     'orange'],
        'submitted'  => ['Submitted',     'orange'],
        'approved'   => ['Approved',   'green'],
        'done'       => ['Paid',       'blue'],
        'refused'    => ['Refused',     'red'],
    ];
    return $map[$state] ?? [$state, 'gray'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Dashboard — Employee Portal</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<style>
:root {
  --bg: #0c0a10;
  --panel: #15121b;
  --panel-2: #1c1824;
  --purple: #8b5cf6;
  --purple-light: #a78bfa;
  --purple-dark: #5b21b6;
  --text: #e9e6f0;
  --text-dim: #9a93ac;
  --border: #2a2433;
  --green: #34d399;
  --orange: #fbbf24;
  --red: #f87171;
  --blue: #60a5fa;
  --gray: #9ca3af;
}
* { box-sizing: border-box; }
body {
  margin: 0;
  background: radial-gradient(circle at top left, #1a1425 0%, var(--bg) 55%);
  color: var(--text);
  font-family: 'Segoe UI', system-ui, sans-serif;
  min-height: 100vh;
}
.topbar {
  display: flex; align-items: center; justify-content: space-between;
  padding: 18px 32px; border-bottom: 1px solid var(--border);
  background: rgba(21,18,27,0.7); backdrop-filter: blur(6px);
  position: sticky; top: 0; z-index: 10;
}
.brand { display: flex; align-items: center; gap: 10px; font-weight: 700; font-size: 18px; }
.brand span.dot { width: 10px; height: 10px; border-radius: 50%; background: var(--purple); box-shadow: 0 0 10px var(--purple); }
.user-chip { display:flex; align-items:center; gap:12px; }
.user-chip .name { font-size: 14px; color: var(--text-dim); }
.logout-link {
  color: var(--text-dim); text-decoration: none; font-size: 13px;
  padding: 8px 14px; border: 1px solid var(--border); border-radius: 8px; transition: .2s;
}
.logout-link:hover { color: var(--red); border-color: var(--red); }

.container { max-width: 1100px; margin: 0 auto; padding: 32px 24px 60px; }
.welcome h1 { margin: 0 0 4px; font-size: 26px; }
.welcome p { margin: 0 0 30px; color: var(--text-dim); font-size: 14px; }

.error-box {
  background: rgba(248,113,113,0.08); border: 1px solid var(--red);
  color: var(--red); padding: 14px 18px; border-radius: 10px; margin-bottom: 20px; font-size: 14px;
}

/* Quick actions */
.actions-grid {
  display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
  gap: 16px; margin-bottom: 36px;
}
.action-card {
  background: var(--panel); border: 1px solid var(--border); border-radius: 14px;
  padding: 22px; text-decoration: none; color: var(--text);
  transition: transform .15s ease, border-color .15s ease;
  position: relative; overflow: hidden;
}
.action-card::before {
  content: ""; position: absolute; top: 0; left: 0; right: 0; height: 3px;
  background: linear-gradient(90deg, var(--purple), var(--purple-light));
  opacity: 0; transition: opacity .15s ease;
}
.action-card:hover { transform: translateY(-3px); border-color: var(--purple); }
.action-card:hover::before { opacity: 1; }
.action-card .icon { font-size: 26px; margin-bottom: 10px; display:block; }
.action-card h3 { margin: 0 0 6px; font-size: 16px; }
.action-card p { margin: 0; font-size: 13px; color: var(--text-dim); }

.section-title {
  font-size: 16px; margin: 0 0 14px; color: var(--text); font-weight: 600;
  display: flex; justify-content: space-between; align-items:center;
}
.section-title a { font-size: 13px; color: var(--purple-light); text-decoration: none; }

table { width: 100%; border-collapse: collapse; background: var(--panel); border-radius: 14px; overflow: hidden; }
thead th {
  text-align: left; font-size: 12px; text-transform: uppercase; letter-spacing: .04em;
  color: var(--text-dim); padding: 12px 16px; border-bottom: 1px solid var(--border);
}
tbody td { padding: 14px 16px; font-size: 14px; border-bottom: 1px solid var(--border); }
tbody tr:last-child td { border-bottom: none; }
tbody tr:hover { background: var(--panel-2); }

.badge { display: inline-block; padding: 4px 10px; border-radius: 20px; font-size: 12px; font-weight: 600; }
.badge-gray   { background: rgba(156,163,175,0.15); color: var(--gray); }
.badge-orange { background: rgba(251,191,36,0.15); color: var(--orange); }
.badge-green  { background: rgba(52,211,153,0.15); color: var(--green); }
.badge-red    { background: rgba(248,113,113,0.15); color: var(--red); }
.badge-blue   { background: rgba(96,165,250,0.15); color: var(--blue); }

.empty-state { text-align: center; padding: 40px 20px; color: var(--text-dim); background: var(--panel); border-radius: 14px; }
</style>
</head>
<body>

<div class="topbar">
  <div class="brand"><span class="dot"></span> Employee Portal</div>
  <div class="user-chip">
    <span class="name"><?= htmlspecialchars($employeeName) ?></span>
    <a class="logout-link" href="?logout=1">Logout</a>
  </div>
</div>

<div class="container">
  <div class="welcome">
    <h1>Hello, <?= htmlspecialchars($employeeName) ?> 👋</h1>
    <p>Here's an overview of your portal: expenses and time off</p>
  </div>

  <?php if ($pageError): ?>
    <div class="error-box">⚠️ <?= htmlspecialchars($pageError) ?></div>
  <?php endif; ?>

  <div class="actions-grid">
    <a href="ajouter_unedepense.php" class="action-card">
      <span class="icon">🧾</span>
      <h3>New Expense</h3>
      <p>Submit an expense report</p>
    </a>

    <a href="time_off.php" class="action-card">
      <span class="icon">🗓️</span>
      <h3>Time Off</h3>
      <p>View your balances and request time off</p>
    </a>

    <a href="expenses_history.php" class="action-card">
      <span class="icon">📊</span>
      <h3>Expense History</h3>
      <p>All your expense reports</p>
    </a>
  </div>

  <div class="section-title">
    <span>Recent Expenses</span>
    <a href="expenses_history.php">View all →</a>
  </div>

  <?php if (empty($expenses)): ?>
    <div class="empty-state">No expenses recorded yet.</div>
  <?php else: ?>
    <table>
      <thead>
        <tr>
          <th>Description</th>
          <th>Date</th>
          <th>Amount</th>
          <th>Status</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($expenses as $e): ?>
          <?php [$label, $color] = expenseStateBadge($e['state']); ?>
          <tr>
            <td><?= htmlspecialchars($e['name']) ?></td>
            <td><?= htmlspecialchars($e['date'] ?: '—') ?></td>
            <td><?= number_format($e['total_amount'], 2) ?> MAD</td>
            <td><span class="badge badge-<?= $color ?>"><?= htmlspecialchars($label) ?></span></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

</div>
</body>
</html>