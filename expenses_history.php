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

function expenseStateBadge($state) {
    $map = [
        'draft'     => ['Draft',    'gray'],
        'reported'  => ['Submitted','orange'],
        'submitted' => ['Submitted','orange'],
        'approved'  => ['Approved', 'green'],
        'done'      => ['Paid',     'blue'],
        'refused'   => ['Refused',  'red'],
    ];
    return $map[$state] ?? [$state, 'gray'];
}

$pageError = null;
$employee  = null;
$expenses  = [];
$totalAll  = 0;

$empRes = execKw($url, $db, $uid, $pass, 'hr.employee', 'search_read',
    [[['user_id', '=', $uid]]], ['fields' => ['id', 'name'], 'limit' => 1]);

if (isset($empRes['error'])) {
    $pageError = $empRes['error'];
} elseif (!empty($empRes['result'])) {
    $employee = $empRes['result'][0];

    $domain = [['employee_id', '=', $employee['id']]];

    // Optional filter by status via ?state=xxx
    $stateFilter = $_GET['state'] ?? '';
    if ($stateFilter !== '') {
        $domain[] = ['state', '=', $stateFilter];
    }

    $expRes = execKw($url, $db, $uid, $pass, 'hr.expense', 'search_read',
        [$domain],
        ['fields' => ['name', 'total_amount', 'date', 'state'], 'order' => 'date desc']);

    $expenses = $expRes['result'] ?? [];

    foreach ($expenses as $e) {
        $totalAll += $e['total_amount'];
    }
}

$stateOptions = [
    ''          => 'All statuses',
    'draft'     => 'Draft',
    'reported'  => 'Submitted',
    'approved'  => 'Approved',
    'done'      => 'Paid',
    'refused'   => 'Refused',
];
$currentState = $_GET['state'] ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Expense History</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<style>
:root {
  --bg: #0c0a10; --panel: #15121b; --panel-2: #1c1824;
  --purple: #8b5cf6; --purple-light: #a78bfa; --purple-dark: #5b21b6;
  --text: #e9e6f0; --text-dim: #9a93ac; --border: #2a2433;
  --green: #34d399; --orange: #fbbf24; --red: #f87171; --blue: #60a5fa; --gray: #9ca3af;
}
* { box-sizing: border-box; }
body {
  margin: 0;
  background: radial-gradient(circle at top left, #1a1425 0%, var(--bg) 55%);
  color: var(--text); font-family: 'Segoe UI', system-ui, sans-serif; min-height: 100vh;
}
.topbar {
  display: flex; align-items: center; justify-content: space-between;
  padding: 18px 32px; border-bottom: 1px solid var(--border);
  background: rgba(21,18,27,0.7); backdrop-filter: blur(6px);
  position: sticky; top: 0; z-index: 10;
}
.brand { display: flex; align-items: center; gap: 10px; font-weight: 700; font-size: 18px; }
.brand span.dot { width: 10px; height: 10px; border-radius: 50%; background: var(--purple); box-shadow: 0 0 10px var(--purple); }
.back-link {
  color: var(--text-dim); text-decoration: none; font-size: 14px;
  padding: 8px 14px; border: 1px solid var(--border); border-radius: 8px; transition: .2s;
}
.back-link:hover { color: var(--text); border-color: var(--purple); }

.container { max-width: 1000px; margin: 0 auto; padding: 28px 24px 60px; }
.page-header { display:flex; justify-content: space-between; align-items:flex-end; margin-bottom: 24px; flex-wrap: wrap; gap: 12px; }
.page-header h1 { margin: 0 0 4px; font-size: 24px; }
.page-header p { margin: 0; color: var(--text-dim); font-size: 14px; }

.error-box {
  background: rgba(248,113,113,0.08); border: 1px solid var(--red);
  color: var(--red); padding: 14px 18px; border-radius: 10px; margin-bottom: 20px; font-size: 14px;
}

.toolbar { display:flex; justify-content: space-between; align-items:center; margin-bottom: 18px; flex-wrap: wrap; gap: 12px; }
.toolbar select {
  padding: 9px 14px; border-radius: 8px; border: 1px solid var(--border);
  background: var(--panel-2); color: var(--text); font-size: 13px;
}
.total-chip {
  background: var(--panel); border: 1px solid var(--border); border-radius: 10px;
  padding: 10px 18px; font-size: 13px; color: var(--text-dim);
}
.total-chip strong { color: var(--purple-light); font-size: 16px; }

table { width: 100%; border-collapse: collapse; background: var(--panel); border-radius: 14px; overflow: hidden; }
thead th {
  text-align: left; font-size: 12px; text-transform: uppercase; letter-spacing: .04em;
  color: var(--text-dim); padding: 12px 16px; border-bottom: 1px solid var(--border);
}
tbody td { padding: 14px 16px; font-size: 14px; border-bottom: 1px solid var(--border); }
tbody tr:last-child td { border-bottom: none; }
tbody tr { cursor: pointer; }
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
  <div class="brand"><span class="dot"></span> Expense History</div>
  <a class="back-link" href="dashboard.php">&larr; Back to dashboard</a>
</div>

<div class="container">
  <div class="page-header">
    <div>
      <h1>My Expenses<?= $employee ? ' — ' . htmlspecialchars($employee['name']) : '' ?></h1>
      <p>View all your submitted expense reports</p>
    </div>
    <a href="ajouter_unedepense.php" class="back-link" style="border-color: var(--purple); color: var(--purple-light);">+ New Expense</a>
  </div>

  <?php if ($pageError): ?>
    <div class="error-box">⚠️ <?= htmlspecialchars($pageError) ?></div>
  <?php elseif (!$employee): ?>
    <div class="error-box">⚠️ No Odoo employee record is linked to this user account.</div>
  <?php else: ?>

    <div class="toolbar">
      <form method="get">
        <select name="state" onchange="this.form.submit()">
          <?php foreach ($stateOptions as $val => $label): ?>
            <option value="<?= $val ?>" <?= $currentState === $val ? 'selected' : '' ?>><?= $label ?></option>
          <?php endforeach; ?>
        </select>
      </form>
      <div class="total-chip">Total shown: <strong><?= number_format($totalAll, 2) ?> MAD</strong></div>
    </div>

    <?php if (empty($expenses)): ?>
      <div class="empty-state">No expenses found for this filter.</div>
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
            <tr onclick="window.location.href='ajouter_unedepense.php?id=<?= (int) $e['id'] ?>'">
              <td><?= htmlspecialchars($e['name']) ?></td>
              <td><?= htmlspecialchars($e['date'] ?: '—') ?></td>
              <td><?= number_format($e['total_amount'], 2) ?> MAD</td>
              <td><span class="badge badge-<?= $color ?>"><?= htmlspecialchars($label) ?></span></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>

  <?php endif; ?>
</div>

</body>
</html>