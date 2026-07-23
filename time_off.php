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

// Technical admin account: used ONLY to create the allocation,
// because a normal "Employee" account never has "create" rights on
// hr.leave.allocation in Odoo (this is a deliberate Odoo restriction, not a bug).
$admin_login = "dihimanas51@gmail.com";
$admin_pass  = "anasdihim992004A";
$admin_uid_cache_file = sys_get_temp_dir() . '/odoo_admin_uid.cache';
$admin_uid_cache_ttl  = 86400; // 24h

// ==========================================
// JSON-RPC client (same logic as the other portal pages)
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
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TCP_KEEPALIVE  => 1,
            CURLOPT_TCP_KEEPIDLE   => 60,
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

function getAdminUid($url, $db, $login, $pass, $cacheFile, $ttl) {
    if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < $ttl) {
        $cached = (int) file_get_contents($cacheFile);
        if ($cached > 0) return $cached;
    }
    $res = odooCall($url, 'common', 'authenticate', [$db, $login, $pass, []]);
    $adminUid = $res['result'] ?? null;
    if (!$adminUid) return null;
    file_put_contents($cacheFile, (string) $adminUid, LOCK_EX);
    return $adminUid;
}

// ---- Find the employee record linked to THIS logged-in account (never another) ----
$empRes = execKw($url, $db, $uid, $pass, 'hr.employee', 'search_read',
    [[['user_id', '=', $uid]]], ['fields' => ['id', 'name'], 'limit' => 1]);

$employee  = null;
$pageError = null;
if (isset($empRes['error'])) {
    $pageError = $empRes['error'];
} elseif (!empty($empRes['result'])) {
    $employee = $empRes['result'][0];
}

// ---- Leave types (needed for the page AND for POST validation) ----
$leaveTypes = [];
if ($employee && !$pageError) {
    $typesRes   = execKw($url, $db, $uid, $pass, 'hr.leave.type', 'search_read', [[]], ['fields' => ['id', 'name']]);
    $leaveTypes = $typesRes['result'] ?? [];
}

// ---- Compute allocated / taken / remaining per type for THIS employee ----
// Reused for display (GET) AND before creating a leave request (POST),
// to apply the rule "the leave must cover EXACTLY the remaining balance,
// no less, no more" [see note below — this rule was later corrected].
function computeBalances($url, $db, $uid, $pass, $empId, $leaveTypes) {
    $balances = [];
    foreach ($leaveTypes as $t) {
        $balances[$t['id']] = ['name' => $t['name'], 'alloue' => 0, 'pris' => 0];
    }

    $allocRes = execKw($url, $db, $uid, $pass, 'hr.leave.allocation', 'search_read',
        [[['employee_id', '=', $empId]]],
        ['fields' => ['id', 'holiday_status_id', 'number_of_days', 'state'], 'order' => 'id desc']);
    $allocations = $allocRes['result'] ?? [];
    foreach ($allocations as $a) {
        $typeId = $a['holiday_status_id'][0] ?? 0;
        if ($a['state'] === 'validate' && isset($balances[$typeId])) {
            $balances[$typeId]['alloue'] += $a['number_of_days'];
        }
    }

    $leaveRes = execKw($url, $db, $uid, $pass, 'hr.leave', 'search_read',
        [[['employee_id', '=', $empId]]],
        ['fields' => ['id', 'holiday_status_id', 'date_from', 'date_to', 'number_of_days', 'state', 'name'], 'order' => 'id desc']);
    $leaves = $leaveRes['result'] ?? [];
    foreach ($leaves as $l) {
        $typeId = $l['holiday_status_id'][0] ?? 0;
        if ($l['state'] === 'validate' && isset($balances[$typeId])) {
            $balances[$typeId]['pris'] += $l['number_of_days'];
        }
    }

    foreach ($balances as $id => $b) {
        $balances[$id]['restant'] = $b['alloue'] - $b['pris'];
    }

    return ['balances' => $balances, 'allocations' => $allocations, 'leaves' => $leaves];
}

// ==========================================
// AJAX ACTIONS (POST)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');

    if (!$employee) {
        echo json_encode(['success' => false, 'message' => "No employee record linked to this account."]);
        exit;
    }

    $action = $_POST['action'] ?? '';

    // ---- Create an allocation (day balance) ----
    if ($action === 'create_allocation') {
        $holiday_status_id = (int) ($_POST['holiday_status_id'] ?? 0);
        $number_of_days     = (float) str_replace(',', '.', $_POST['number_of_days'] ?? '0');

        if ($holiday_status_id <= 0 || $number_of_days <= 0) {
            echo json_encode(['success' => false, 'message' => 'Leave type and number of days are required.']);
            exit;
        }

        $adminUid = getAdminUid($url, $db, $admin_login, $admin_pass, $admin_uid_cache_file, $admin_uid_cache_ttl);
        if (!$adminUid) {
            echo json_encode(['success' => false, 'message' => "Technical error: admin account unavailable."]);
            exit;
        }

        // SECURITY: employee_id ALWAYS comes from $employee['id'], resolved
        // via THIS account's session (line ~55). Never a value sent by the
        // form. An employee can therefore NEVER create an allocation for
        // someone else, even by tampering with the request.
        $createRes = execKw($url, $db, $adminUid, $admin_pass, 'hr.leave.allocation', 'create', [[
            'employee_id'       => $employee['id'],
            'holiday_status_id' => $holiday_status_id,
            'number_of_days'    => $number_of_days,
            'name'              => "Allocation request - " . $employee['name'],
        ]]);

        if (isset($createRes['error'])) {
            echo json_encode(['success' => false, 'message' => 'Odoo error: ' . $createRes['error']]);
            exit;
        }

        // No automatic validation: the allocation remains pending
        // (draft/confirm). admin.php must validate/refuse it,
        // exactly like leave requests and expenses.
        echo json_encode(['success' => true, 'message' => "Allocation request sent, pending HR validation."]);
        exit;
    }

    // ---- Create a leave request ----
    if ($action === 'create_leave') {
        $holiday_status_id = (int) ($_POST['holiday_status_id'] ?? 0);
        $date_from = trim($_POST['date_from'] ?? '');
        $date_to   = trim($_POST['date_to'] ?? '');
        $desc      = trim($_POST['description'] ?? '');

        if ($holiday_status_id <= 0 || $date_from === '' || $date_to === '') {
            echo json_encode(['success' => false, 'message' => 'Please fill in all required fields.']);
            exit;
        }

        // Date validation (defense in depth: already blocked in JS,
        // but the front end alone is never trusted).
        $fromTs = strtotime($date_from);
        $toTs   = strtotime($date_to);
        if ($fromTs === false || $toTs === false) {
            echo json_encode(['success' => false, 'message' => 'Invalid dates.']);
            exit;
        }
        if ($fromTs > $toTs) {
            echo json_encode(['success' => false, 'message' => 'The "From" date must be earlier than or equal to the "To" date.']);
            exit;
        }

        // ---- Number of requested days (BUG fixed) ----
        // Before: we didn't compute anything ourselves, we re-read the
        // "number_of_days" field returned by Odoo AFTER creation. For the
        // period 12/07/2026 -> 10/08/2026 (30 days), Odoo returned "1"
        // because of the employee's working-calendar configuration
        // (resource.calendar) on the Odoo side — an Odoo config issue,
        // not a PHP calculation issue.
        // We now compute a reliable number of CALENDAR days ourselves,
        // independent of that config, counting both bounds inclusive
        // (12/07 -> 10/08 = 30 days).
        $requestedDays = (int) round(($toTs - $fromTs) / 86400) + 1;

        // ---- CORRECTED business rule ----
        // As in Odoo: an employee is never required to use up their entire
        // balance. The only rule is: requested_days <= available_balance.
        // (Before: we required requested_days == available_balance, which
        // is wrong and doesn't match how Odoo actually works.)
        $bres    = computeBalances($url, $db, $uid, $pass, $employee['id'], $leaveTypes);
        $restant = $bres['balances'][$holiday_status_id]['restant'] ?? 0;

        if ($restant <= 0) {
            echo json_encode(['success' => false, 'message' => "You have no available balance for this leave type. Request an allocation first."]);
            exit;
        }

        // NOTE: $requestedDays here is a raw CALENDAR-day count (used only
        // as an early sanity check). It is NOT the number Odoo will
        // actually store, because hr.leave.date_from/date_to (and
        // number_of_days) are ALWAYS computed by Odoo from
        // request_date_from/request_date_to + the employee's
        // resource.calendar (working days/hours) — any date_from/date_to
        // we send ourselves is silently ignored and overwritten. So a
        // period of, say, 6 calendar days can legitimately become "4 days"
        // once weekends/non-working hours are excluded. We only reject
        // here for an obviously oversized request; the real, authoritative
        // check happens AFTER creation using the value Odoo actually saved.
        if ($requestedDays > $restant * 7) {
            echo json_encode(['success' => false, 'message' =>
                "This period ($requestedDays day(s)) is far larger than your available balance ($restant day(s))."
            ]);
            exit;
        }

        // An employee is normally allowed to create THEIR OWN leave
        // request: so we use their own session credentials.
        //
        // ---- FIX: false "overlap" conflict (2026-07-22 bug) ----
        // Root cause: hr.leave.date_from/date_to are computed fields
        // derived from request_date_from/request_date_to + the employee's
        // resource.calendar. When request_date_from/request_date_to were
        // not sent, Odoo fell back to a default (today) for them, and the
        // recompute then silently overwrote date_from/date_to to today —
        // colliding with an existing approved leave for today
        // ("already booked..." error).
        // Fix: we now always send request_date_from/request_date_to (the
        // fields Odoo's own UI fills in). We no longer send date_from/
        // date_to ourselves: Odoo ignores/overwrites them anyway (they are
        // always recomputed from request_date_from + the calendar), so
        // sending them added no value and was misleading to read back.
        // NOTE: this still assumes the employee's resource.calendar
        // (Employees -> employee -> Work Information -> Working Schedule)
        // covers the requested days (e.g. Mon-Fri). If that calendar is
        // still misconfigured, double-check it there too.
        $createRes = execKw($url, $db, $uid, $pass, 'hr.leave', 'create', [[
            'employee_id'        => $employee['id'],
            'holiday_status_id'  => $holiday_status_id,
            'request_date_from'  => $date_from,
            'request_date_to'    => $date_to,
            'name'               => $desc !== '' ? $desc : 'Leave request',
        ]]);

        if (isset($createRes['error'])) {
            echo json_encode(['success' => false, 'message' => 'Odoo error: ' . $createRes['error']]);
            exit;
        }

        $newLeaveId = $createRes['result'][0] ?? $createRes['result'] ?? null;

        // ---- Read back what Odoo actually stored (the authoritative values) ----
        $realDays = $requestedDays; // fallback if the read-back fails
        if ($newLeaveId) {
            $checkRes = execKw($url, $db, $uid, $pass, 'hr.leave', 'search_read',
                [[['id', '=', (int) $newLeaveId]]], ['fields' => ['number_of_days'], 'limit' => 1]);
            if (!isset($checkRes['error']) && !empty($checkRes['result'])) {
                $realDays = $checkRes['result'][0]['number_of_days'];
            }

            // Odoo's own working-day count can differ from our earlier
            // calendar-day estimate. If it turns out to exceed the real
            // balance, cancel the request we just created rather than
            // leaving an invalid one behind.
            if ($realDays > $restant) {
                execKw($url, $db, $uid, $pass, 'hr.leave', 'unlink', [[(int) $newLeaveId]]);
                echo json_encode(['success' => false, 'message' =>
                    "This period represents $realDays working day(s), but your available balance for this type is $restant day(s). " .
                    "You cannot request more days than your balance."
                ]);
                exit;
            }
        }

        echo json_encode(['success' => true, 'message' => "Leave request sent ($realDays day(s))."]);
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Unknown action.']);
    exit;
}

// ==========================================
// PAGE LOAD (GET)
// ==========================================
$balances           = []; // [type_id => ['name'=>, 'alloue'=>, 'pris'=>, 'restant'=>]]
$history            = [];
$allocationsHistory = [];

if ($employee && !$pageError) {
    $bres               = computeBalances($url, $db, $uid, $pass, $employee['id'], $leaveTypes);
    $balances           = $bres['balances'];
    $allocationsHistory = $bres['allocations'];
    $history            = $bres['leaves'];
}

function leaveStateBadge($state) {
    $map = [
        'draft' => ['Draft', 'gray'], 'confirm' => ['Pending', 'orange'],
        'validate1' => ['Approval 1', 'orange'], 'validate' => ['Validated', 'green'],
        'refuse' => ['Refused', 'red'],
    ];
    return $map[$state] ?? [$state, 'gray'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Time Off</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<style>
:root {
  --bg: #0c0a10; --panel: #15121b; --panel-2: #1c1824;
  --purple: #8b5cf6; --purple-light: #a78bfa; --purple-dark: #5b21b6;
  --text: #e9e6f0; --text-dim: #9a93ac; --border: #2a2433;
  --green: #34d399; --orange: #fbbf24; --red: #f87171; --gray: #9ca3af;
}
* { box-sizing: border-box; }
body {
  margin: 0; background: radial-gradient(circle at top left, #1a1425 0%, var(--bg) 55%);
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

.container { max-width: 1100px; margin: 0 auto; padding: 32px 24px 60px; }
.page-header { display:flex; justify-content: space-between; align-items:flex-end; margin-bottom: 26px; flex-wrap: wrap; gap: 14px; }
.page-header h1 { margin: 0 0 4px; font-size: 26px; }
.page-header p { margin: 0; color: var(--text-dim); font-size: 14px; }
.header-actions { display:flex; gap: 10px; }

.btn-outline {
  background: transparent; border: 1px solid var(--border); color: var(--purple-light);
  padding: 10px 18px; border-radius: 10px; font-size: 14px; cursor: pointer; text-decoration:none;
  display:inline-flex; align-items:center; gap:6px;
}
.btn-outline:hover { border-color: var(--purple); }
.btn-primary {
  background: linear-gradient(135deg, var(--purple), var(--purple-dark));
  color: #fff; border: none; padding: 11px 20px; border-radius: 10px;
  font-size: 14px; font-weight: 600; cursor: pointer;
  box-shadow: 0 4px 14px rgba(139,92,246,0.35);
}

.error-box {
  background: rgba(248,113,113,0.08); border: 1px solid var(--red);
  color: var(--red); padding: 14px 18px; border-radius: 10px; margin-bottom: 20px; font-size: 14px;
}

.balances-grid {
  display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
  gap: 16px; margin-bottom: 34px;
}
.balance-card {
  background: var(--panel); border: 1px solid var(--border); border-radius: 14px; padding: 18px 20px;
}
.balance-card h3 { margin: 0 0 10px; font-size: 14px; color: var(--text); }
.balance-card .num { font-size: 28px; font-weight: 700; color: var(--purple-light); }
.balance-card .num small { font-size: 13px; color: var(--text-dim); font-weight:400; }
.balance-card .detail { margin-top: 8px; font-size: 12px; color: var(--text-dim); }

.section-title { font-size: 16px; margin: 0 0 14px; font-weight: 600; }

table { width: 100%; border-collapse: collapse; background: var(--panel); border-radius: 14px; overflow: hidden; margin-bottom: 30px; }
thead th {
  text-align: left; font-size: 12px; text-transform: uppercase; letter-spacing: .04em;
  color: var(--text-dim); padding: 12px 16px; border-bottom: 1px solid var(--border);
}
tbody td { padding: 14px 16px; font-size: 14px; border-bottom: 1px solid var(--border); }
tbody tr:last-child td { border-bottom: none; }

.badge { display: inline-block; padding: 4px 10px; border-radius: 20px; font-size: 12px; font-weight: 600; }
.badge-gray   { background: rgba(156,163,175,0.15); color: var(--gray); }
.badge-orange { background: rgba(251,191,36,0.15); color: var(--orange); }
.badge-green  { background: rgba(52,211,153,0.15); color: var(--green); }
.badge-red    { background: rgba(248,113,113,0.15); color: var(--red); }

.empty-state { text-align: center; padding: 30px 20px; color: var(--text-dim); background: var(--panel); border-radius: 14px; margin-bottom: 30px; }

/* Modal */
.modal-overlay {
  display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.6);
  align-items: center; justify-content: center; z-index: 100; padding: 20px;
}
.modal-overlay.open { display: flex; }
.modal-box {
  background: var(--panel); border: 1px solid var(--border); border-radius: 16px;
  padding: 28px; max-width: 460px; width: 100%;
}
.modal-box h2 { margin: 0 0 6px; font-size: 20px; }
.modal-box .sub { color: var(--text-dim); font-size: 13px; margin-bottom: 20px; }
.field { margin-bottom: 16px; }
.field label { display: block; font-size: 13px; color: var(--text-dim); margin-bottom: 6px; }
.field input, .field select, .field textarea, .field .readonly-value {
  width: 100%; padding: 11px 14px; border-radius: 9px; border: 1px solid var(--border);
  background: var(--panel-2); color: var(--text); font-size: 14px; font-family: inherit;
}
.field .readonly-value { color: var(--purple-light); font-weight: 600; }
.field-hint { font-size: 12px; color: var(--purple-light); margin-top: 6px; min-height: 16px; }
.date-display { cursor: pointer; }

.calendar-popup {
  position: absolute; z-index: 200; display: none;
  background: var(--panel-2); border: 1px solid var(--border); border-radius: 12px;
  padding: 14px; width: 260px; box-shadow: 0 10px 30px rgba(0,0,0,0.5);
}
.calendar-popup.open { display: block; }
.cal-header { display:flex; align-items:center; justify-content:space-between; margin-bottom:10px; }
.cal-title { font-size: 14px; font-weight:600; color: var(--text); }
.cal-nav { background: transparent; border: 1px solid var(--border); color: var(--purple-light); width:28px; height:28px; border-radius:8px; cursor:pointer; font-size:16px; line-height:1; }
.cal-nav:hover { border-color: var(--purple); color: var(--text); }
.cal-weekdays { display:grid; grid-template-columns: repeat(7,1fr); text-align:center; font-size:11px; color: var(--text-dim); margin-bottom:6px; }
.cal-days { display:grid; grid-template-columns: repeat(7,1fr); gap:4px; }
.cal-day { background: transparent; border:none; color: var(--text); padding:7px 0; border-radius:8px; cursor:pointer; font-size:13px; font-family:inherit; }
.cal-day:hover:not(:disabled) { background: rgba(139,92,246,0.22); }
.cal-day.selected { background: var(--purple); color:#fff; font-weight:600; }
.cal-day:disabled { color: var(--text-dim); opacity:.35; cursor:not-allowed; }
.modal-actions { display:flex; gap: 10px; justify-content:flex-end; margin-top: 6px; }
.btn-cancel {
  background: transparent; border: 1px solid var(--border); color: var(--text-dim);
  padding: 11px 20px; border-radius: 10px; font-size: 14px; cursor: pointer;
}
.form-msg { font-size: 13px; margin-top: 12px; }
.form-msg.error { color: var(--red); }
.form-msg.success { color: var(--green); }
</style>
</head>
<body>

<div class="topbar">
  <div class="brand"><span class="dot"></span> Time Off</div>
  <a class="back-link" href="dashboard.php">&larr; Back to dashboard</a>
</div>

<div class="container">
  <div class="page-header">
    <div>
      <h1>My Time Off<?= $employee ? ' — ' . htmlspecialchars($employee['name']) : '' ?></h1>
      <p>Track your balances and leave requests connected to Odoo</p>
    </div>
    <div class="header-actions">
      <button class="btn-outline" onclick="openModal('allocationModal')">📊 New allocation</button>
      <button class="btn-primary" onclick="openModal('leaveModal')">+ New request</button>
    </div>
  </div>

  <?php if ($pageError): ?>
    <div class="error-box">⚠️ <?= htmlspecialchars($pageError) ?></div>
  <?php elseif (!$employee): ?>
    <div class="error-box">⚠️ No Odoo employee record is linked to this user account.</div>
  <?php else: ?>

  <div class="balances-grid">
    <?php foreach ($balances as $b): ?>
      <div class="balance-card">
        <h3><?= htmlspecialchars($b['name']) ?></h3>
        <div class="num"><?= $b['restant'] ?> <small>days remaining</small></div>
        <div class="detail">Allocated: <?= $b['alloue'] ?> · Taken: <?= $b['pris'] ?></div>
      </div>
    <?php endforeach; ?>
  </div>

  <div class="section-title">Request History</div>
  <?php if (empty($history)): ?>
    <div class="empty-state">No leave requests yet.</div>
  <?php else: ?>
    <table>
      <thead><tr><th>Type</th><th>Description</th><th>From</th><th>To</th><th>Days</th><th>Status</th></tr></thead>
      <tbody>
        <?php foreach ($history as $l): [$label, $color] = leaveStateBadge($l['state']); ?>
        <tr>
          <td><?= htmlspecialchars($l['holiday_status_id'][1] ?? '') ?></td>
          <td><?= htmlspecialchars($l['name'] ?? '') ?></td>
          <td><?= htmlspecialchars($l['date_from']) ?></td>
          <td><?= htmlspecialchars($l['date_to']) ?></td>
          <td><?= $l['number_of_days'] ?></td>
          <td><span class="badge badge-<?= $color ?>"><?= htmlspecialchars($label) ?></span></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

  <div class="section-title">My Allocations</div>
  <?php if (empty($allocationsHistory)): ?>
    <div class="empty-state">No allocations requested yet.</div>
  <?php else: ?>
    <table>
      <thead><tr><th>Type</th><th>Days Requested</th><th>Status</th></tr></thead>
      <tbody>
        <?php foreach ($allocationsHistory as $a): [$label, $color] = leaveStateBadge($a['state']); ?>
        <tr>
          <td><?= htmlspecialchars($a['holiday_status_id'][1] ?? '') ?></td>
          <td><?= $a['number_of_days'] ?></td>
          <td><span class="badge badge-<?= $color ?>"><?= htmlspecialchars($label) ?></span></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

  <?php endif; ?>
</div>

<!-- ==================== MODAL: New allocation ==================== -->
<div class="modal-overlay" id="allocationModal">
  <div class="modal-box">
    <h2>New Allocation</h2>
    <div class="sub">Request a day balance for a leave type (subject to HR validation).</div>

    <div class="field">
      <label>Employee</label>
      <!-- Read-only: NEVER a choice of another employee. -->
      <div class="readonly-value"><?= htmlspecialchars($employee['name'] ?? '') ?></div>
    </div>

    <form id="allocationForm">
      <div class="field">
        <label>Leave Type</label>
        <select name="holiday_status_id" required>
          <option value="">— Choose —</option>
          <?php foreach ($leaveTypes as $t): ?>
            <option value="<?= $t['id'] ?>"><?= htmlspecialchars($t['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label>Number of Days</label>
        <input type="number" step="0.5" min="0.5" name="number_of_days" required>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn-cancel" onclick="closeModal('allocationModal')">Close</button>
        <button type="submit" class="btn-primary">Create Allocation</button>
      </div>
      <div id="allocationMsg" class="form-msg"></div>
    </form>
  </div>
</div>

<!-- ==================== MODAL: New leave request ==================== -->
<div class="modal-overlay" id="leaveModal">
  <div class="modal-box">
    <h2>New Leave Request</h2>
    <form id="leaveForm">
      <div class="field">
        <label>Leave Type</label>
        <select name="holiday_status_id" id="leaveTypeSelect" required>
          <option value="">— Choose —</option>
          <?php foreach ($leaveTypes as $t): ?>
            <option value="<?= $t['id'] ?>" data-restant="<?= $balances[$t['id']]['restant'] ?? 0 ?>"><?= htmlspecialchars($t['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <div class="field-hint" id="leaveTypeHint"></div>
      </div>
      <div class="field">
        <label>From</label>
        <input type="text" id="dateFromDisplay" class="date-display" readonly autocomplete="off" placeholder="dd/mm/yyyy">
        <input type="hidden" name="date_from" id="dateFrom" required>
      </div>
      <div class="field">
        <label>To</label>
        <input type="text" id="dateToDisplay" class="date-display" readonly autocomplete="off" placeholder="dd/mm/yyyy">
        <input type="hidden" name="date_to" id="dateTo" required>
      </div>
      <div class="field">
        <label>Description (optional)</label>
        <textarea name="description" rows="3" placeholder="Reason for the request..."></textarea>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn-cancel" onclick="closeModal('leaveModal')">Cancel</button>
        <button type="submit" class="btn-primary">Send</button>
      </div>
      <div id="leaveMsg" class="form-msg"></div>
    </form>
  </div>
</div>

<script>
function openModal(id) { document.getElementById(id).classList.add('open'); }
function closeModal(id) { document.getElementById(id).classList.remove('open'); }

// ---- Custom calendar (month view, click a day) ----
// Replaces the native browser calendar, which isn't reliable everywhere: here we
// control everything, the user can ONLY click a day, never type.
function pad2(n) { return n.toString().padStart(2, '0'); }
function toIso(y, m, d) { return `${y}-${pad2(m + 1)}-${pad2(d)}`; }
function isoToDisplay(iso) {
  if (!iso) return '';
  const [y, m, d] = iso.split('-');
  return `${d}/${m}/${y}`;
}

const calendarPopup = document.createElement('div');
calendarPopup.className = 'calendar-popup';
calendarPopup.innerHTML = `
  <div class="cal-header">
    <button type="button" class="cal-nav" data-dir="-1">&lsaquo;</button>
    <span class="cal-title"></span>
    <button type="button" class="cal-nav" data-dir="1">&rsaquo;</button>
  </div>
  <div class="cal-weekdays"><span>Mo</span><span>Tu</span><span>We</span><span>Th</span><span>Fr</span><span>Sa</span><span>Su</span></div>
  <div class="cal-days"></div>
`;
document.body.appendChild(calendarPopup);

const calState = { viewYear: 0, viewMonth: 0, minIso: null, selectedIso: null, onSelect: null };
const MONTH_NAMES = ['January','February','March','April','May','June','July','August','September','October','November','December'];

function renderCalendar() {
  calendarPopup.querySelector('.cal-title').textContent = `${MONTH_NAMES[calState.viewMonth]} ${calState.viewYear}`;
  const daysEl = calendarPopup.querySelector('.cal-days');
  daysEl.innerHTML = '';

  const firstDay = new Date(calState.viewYear, calState.viewMonth, 1);
  let startOffset = firstDay.getDay() - 1; // week starts on Monday
  if (startOffset < 0) startOffset = 6;
  const daysInMonth = new Date(calState.viewYear, calState.viewMonth + 1, 0).getDate();

  for (let i = 0; i < startOffset; i++) daysEl.appendChild(document.createElement('span'));

  for (let d = 1; d <= daysInMonth; d++) {
    const iso = toIso(calState.viewYear, calState.viewMonth, d);
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.textContent = d;
    btn.className = 'cal-day';
    if (calState.minIso && iso < calState.minIso) btn.disabled = true;
    if (iso === calState.selectedIso) btn.classList.add('selected');
    btn.addEventListener('click', function () {
      calState.onSelect(iso);
      hideCalendar();
    });
    daysEl.appendChild(btn);
  }
}

function showCalendar(anchorEl, { minIso, currentIso, onSelect }) {
  calState.minIso      = minIso || null;
  calState.selectedIso = currentIso || null;
  calState.onSelect     = onSelect;

  const base = currentIso ? new Date(currentIso) : (minIso ? new Date(minIso) : new Date());
  calState.viewYear  = base.getFullYear();
  calState.viewMonth = base.getMonth();
  renderCalendar();

  const rect = anchorEl.getBoundingClientRect();
  calendarPopup.style.top  = (window.scrollY + rect.bottom + 6) + 'px';
  calendarPopup.style.left = (window.scrollX + rect.left) + 'px';
  calendarPopup.classList.add('open');
}
function hideCalendar() { calendarPopup.classList.remove('open'); }

calendarPopup.querySelectorAll('.cal-nav').forEach(function (btn) {
  btn.addEventListener('click', function (e) {
    e.stopPropagation();
    calState.viewMonth += parseInt(btn.dataset.dir, 10);
    if (calState.viewMonth < 0)  { calState.viewMonth = 11; calState.viewYear--; }
    if (calState.viewMonth > 11) { calState.viewMonth = 0;  calState.viewYear++; }
    renderCalendar();
  });
});
calendarPopup.addEventListener('click', function (e) { e.stopPropagation(); });
document.addEventListener('click', function (e) {
  if (!e.target.classList.contains('date-display')) hideCalendar();
});

function bindDateField(displayId, hiddenId, minIsoGetter, onChanged) {
  const display = document.getElementById(displayId);
  const hidden  = document.getElementById(hiddenId);
  if (!display || !hidden) return;
  display.addEventListener('click', function (e) {
    e.stopPropagation();
    showCalendar(display, {
      minIso: minIsoGetter ? minIsoGetter() : null,
      currentIso: hidden.value,
      onSelect: function (iso) {
        hidden.value = iso;
        display.value = isoToDisplay(iso);
        if (onChanged) onChanged(iso);
      }
    });
  });
}

function updateLeaveHint() {
  const opt = leaveTypeSelect.selectedOptions[0];
  const restant = opt ? parseFloat(opt.dataset.restant || '0') : 0;

  if (!opt || !opt.value) { leaveTypeHint.textContent = ''; return; }

  const fromIso = document.getElementById('dateFrom').value;
  const toIso   = document.getElementById('dateTo').value;

  if (fromIso && toIso) {
    // Preview of the number of calendar days (same calculation as on the PHP side).
    const days = Math.round((new Date(toIso) - new Date(fromIso)) / 86400000) + 1;
    if (days > restant) {
      leaveTypeHint.textContent = `⚠️ ${days} day(s) selected, but available balance: ${restant} day(s). Shorten the period.`;
    } else {
      leaveTypeHint.textContent = `${days} day(s) selected — available balance: ${restant} day(s).`;
    }
  } else {
    leaveTypeHint.textContent = `Available balance: ${restant} day(s) — you may request up to this many days (no need to use it all).`;
  }
}

bindDateField('dateFromDisplay', 'dateFrom', null, function (iso) {
  // If "To" was before the new "From" date, clear it.
  const dateTo = document.getElementById('dateTo');
  const dateToDisplay = document.getElementById('dateToDisplay');
  if (dateTo.value && dateTo.value < iso) {
    dateTo.value = '';
    dateToDisplay.value = '';
  }
  updateLeaveHint();
});
bindDateField('dateToDisplay', 'dateTo', function () {
  return document.getElementById('dateFrom').value || null;
}, function () { updateLeaveHint(); });

// ---- Show the remaining balance for the selected leave type (+ live preview) ----
const leaveTypeSelect = document.getElementById('leaveTypeSelect');
const leaveTypeHint   = document.getElementById('leaveTypeHint');
if (leaveTypeSelect && leaveTypeHint) {
  leaveTypeSelect.addEventListener('change', updateLeaveHint);
}

function bindForm(formId, msgId, action) {
  const form = document.getElementById(formId);
  if (!form) return;
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    const msg = document.getElementById(msgId);

    // Front-end date validation before any server call
    if (formId === 'leaveForm') {
      const from = form.querySelector('#dateFrom').value;
      const to   = form.querySelector('#dateTo').value;
      if (from && to && from > to) {
        msg.textContent = 'The "From" date must be earlier than or equal to the "To" date.';
        msg.className = 'form-msg error';
        return;
      }
    }

    msg.textContent = 'Sending...';
    msg.className = 'form-msg';

    const fd = new FormData(form);
    fd.append('action', action);

    fetch('time_off.php', { method: 'POST', body: fd })
      .then(r => r.json())
      .then(data => {
        msg.textContent = data.message;
        msg.className = 'form-msg ' + (data.success ? 'success' : 'error');
        if (data.success) {
          setTimeout(() => window.location.reload(), 900);
        }
      })
      .catch(() => {
        msg.textContent = 'Network error, please try again.';
        msg.className = 'form-msg error';
      });
  });
}

bindForm('allocationForm', 'allocationMsg', 'create_allocation');
bindForm('leaveForm', 'leaveMsg', 'create_leave');
</script>

</body>
</html>