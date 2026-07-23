<?php
// Security: if the file contains a BOM or a PHP warning before this point,
// we clear any already-emitted output so we never break the JSON sent to JS.
if (ob_get_level()) { ob_end_clean(); }
ob_start();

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
            CURLOPT_TIMEOUT        => 15,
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

// Always sends clean JSON: clears the buffer (BOM, PHP warnings, etc.)
// before writing the response, so JS-side parsing is never broken.
function jsonResponse($data) {
    while (ob_get_level()) { ob_end_clean(); }
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

function expenseStateBadge($state) {
    $map = [
        'draft'     => ['Draft', 'gray'],
        'reported'  => ['Submitted',   'orange'],
        'submitted' => ['Submitted',   'orange'],
        'approved'  => ['Approved', 'green'],
        'done'      => ['Paid',     'blue'],
        'refused'   => ['Refused',   'red'],
    ];
    return $map[$state] ?? [$state, 'gray'];
}

// ==========================================
// AJAX ACTION: expense creation + receipt upload
// (creation mode only, not view mode)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_expense') {
    header('Content-Type: application/json');

    $empRes = execKw($url, $db, $uid, $pass, 'hr.employee', 'search_read',
        [[['user_id', '=', $uid]]], ['fields' => ['id'], 'limit' => 1]);

    if (isset($empRes['error']) || empty($empRes['result'])) {
        jsonResponse(['success' => false, 'message' => "Unable to find the employee record linked to this account."]);
    }
    $employee_id = $empRes['result'][0]['id'];

    $name         = trim($_POST['name'] ?? '');
    $total_amount = (float) str_replace(',', '.', $_POST['total_amount'] ?? '0');
    $date         = trim($_POST['date'] ?? date('Y-m-d'));
    $product_id   = (int) ($_POST['product_id'] ?? 0);
    $note         = trim($_POST['note'] ?? '');

    if ($name === '' || $total_amount <= 0) {
        jsonResponse(['success' => false, 'message' => 'Please fill in the description and a valid amount.']);
    }

    // The note is now required
    if ($note === '') {
        jsonResponse(['success' => false, 'message' => 'The note is required.']);
    }

    // The receipt is now required
    if (!isset($_FILES['receipt']) || $_FILES['receipt']['error'] !== UPLOAD_ERR_OK) {
        jsonResponse(['success' => false, 'message' => 'The receipt is required.']);
    }

    $vals = [
        'employee_id'  => $employee_id,
        'name'         => $name,
        'total_amount' => $total_amount,
        'date'         => $date,
    ];
    if ($product_id > 0) {
        $vals['product_id'] = $product_id;
    }

    $createRes = execKw($url, $db, $uid, $pass, 'hr.expense', 'create', [$vals]);

    if (isset($createRes['error'])) {
        jsonResponse(['success' => false, 'message' => 'Odoo error: ' . $createRes['error']]);
    }

    $expense_id = $createRes['result'];

    // Saves the note as an internal comment (chatter) — works
    // on all Odoo versions since hr.expense inherits mail.thread.
    execKw($url, $db, $uid, $pass, 'hr.expense', 'message_post',
        [[$expense_id]], ['body' => nl2br(htmlspecialchars($note))]);
    // Any error here is intentionally ignored:
    // the expense is already created, the note is secondary.

    $tmpPath  = $_FILES['receipt']['tmp_name'];
    $fileName = $_FILES['receipt']['name'];
    $fileData = file_get_contents($tmpPath);
    $base64   = base64_encode($fileData);

    $finfo    = finfo_open(FILEINFO_MIME_TYPE);
    $mimetype = finfo_file($finfo, $tmpPath) ?: 'application/octet-stream';
    finfo_close($finfo);

    $attRes = execKw($url, $db, $uid, $pass, 'ir.attachment', 'create', [[
        'name'      => $fileName,
        'datas'     => $base64,
        'res_model' => 'hr.expense',
        'res_id'    => $expense_id,
        'mimetype'  => $mimetype,
    ]]);

    if (isset($attRes['error'])) {
        jsonResponse(['success' => true, 'message' => 'Expense created, but the receipt could not be attached: ' . $attRes['error']]);
    }

    jsonResponse(['success' => true, 'message' => 'Expense submitted successfully.']);
}

// ==========================================
// PAGE LOAD (GET)
// ==========================================
$pageError  = null;
$employee   = null;
$categories = [];

$viewId   = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$viewMode = $viewId > 0;

$viewExpense    = null;
$viewAttachments = [];
$viewNote = '';

$empRes = execKw($url, $db, $uid, $pass, 'hr.employee', 'search_read',
    [[['user_id', '=', $uid]]], ['fields' => ['id', 'name'], 'limit' => 1]);

if (isset($empRes['error'])) {
    $pageError = $empRes['error'];
} elseif (!empty($empRes['result'])) {
    $employee = $empRes['result'][0];

    if ($viewMode) {
        // View mode: we only load the requested expense,
        // and only if it actually belongs to this employee (security).
        $expRes = execKw($url, $db, $uid, $pass, 'hr.expense', 'search_read',
            [[['id', '=', $viewId], ['employee_id', '=', $employee['id']]]],
            ['fields' => ['name', 'total_amount', 'date', 'state', 'product_id'], 'limit' => 1]);

        if (isset($expRes['error'])) {
            $pageError = $expRes['error'];
        } elseif (empty($expRes['result'])) {
            $pageError = "Expense not found or you don't have access to this expense.";
        } else {
            $viewExpense = $expRes['result'][0];

            $attRes = execKw($url, $db, $uid, $pass, 'ir.attachment', 'search_read',
                [[['res_model', '=', 'hr.expense'], ['res_id', '=', $viewId]]],
                ['fields' => ['name', 'mimetype', 'datas']]);
            $viewAttachments = $attRes['result'] ?? [];

            $noteRes = execKw($url, $db, $uid, $pass, 'mail.message', 'search_read',
                [[['res_id', '=', $viewId], ['model', '=', 'hr.expense'], ['message_type', '=', 'comment']]],
                ['fields' => ['body'], 'order' => 'id desc', 'limit' => 1]);
            $viewNote = '';
            if (!empty($noteRes['result'])) {
                $viewNote = trim(strip_tags($noteRes['result'][0]['body']));
            }
        }
    } else {
        // Creation mode: we need the expense categories
        $catRes = execKw($url, $db, $uid, $pass, 'product.product', 'search_read',
            [[['can_be_expensed', '=', true]]], ['fields' => ['id', 'name']]);
        $categories = $catRes['result'] ?? [];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title><?= $viewMode ? 'Expense Detail' : 'New Expense' ?></title>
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

.container { max-width: 640px; margin: 0 auto; padding: 40px 24px 60px; }
.page-header { display:flex; justify-content: space-between; align-items:flex-start; margin-bottom: 28px; flex-wrap: wrap; gap: 12px; }
.page-header h1 { margin: 0 0 4px; font-size: 24px; }
.page-header p { margin: 0; color: var(--text-dim); font-size: 14px; }

.error-box {
  background: rgba(248,113,113,0.08); border: 1px solid var(--red);
  color: var(--red); padding: 14px 18px; border-radius: 10px; margin-bottom: 20px; font-size: 14px;
}

.form-card {
  background: var(--panel); border: 1px solid var(--border); border-radius: 16px; padding: 28px;
}
.field { margin-bottom: 18px; }
.field label { display: block; font-size: 13px; color: var(--text-dim); margin-bottom: 6px; }
.field label .required-star { color: var(--red); margin-left: 3px; }
.field select, .field input, .field textarea {
  width: 100%; padding: 11px 14px; border-radius: 9px; border: 1px solid var(--border);
  background: var(--panel-2); color: var(--text); font-size: 14px; font-family: inherit;
}
.field select:focus, .field input:focus, .field textarea:focus { outline: none; border-color: var(--purple); }
.field select[disabled], .field input[disabled] {
  opacity: 0.75; cursor: not-allowed; background: #17141d;
}

.badge { display: inline-block; padding: 5px 12px; border-radius: 20px; font-size: 13px; font-weight: 600; }
.badge-gray   { background: rgba(156,163,175,0.15); color: var(--gray); }
.badge-orange { background: rgba(251,191,36,0.15); color: var(--orange); }
.badge-green  { background: rgba(52,211,153,0.15); color: var(--green); }
.badge-red    { background: rgba(248,113,113,0.15); color: var(--red); }
.badge-blue   { background: rgba(96,165,250,0.15); color: var(--blue); }

.dropzone {
  border: 1.5px dashed var(--border); border-radius: 10px; padding: 22px;
  text-align: center; color: var(--text-dim); font-size: 13px; cursor: pointer;
  transition: border-color .2s;
}
.dropzone:hover { border-color: var(--purple); }
.dropzone .filename { margin-top: 8px; color: var(--purple-light); font-weight: 600; }

.attachment-box {
  border: 1px solid var(--border); border-radius: 10px; padding: 16px;
  background: var(--panel-2); display: flex; align-items: center; gap: 12px;
}
.attachment-box img { max-width: 60px; max-height: 60px; border-radius: 6px; }
.attachment-box a { color: var(--purple-light); text-decoration: none; font-size: 14px; font-weight: 600; }
.attachment-box a:hover { text-decoration: underline; }
.no-attachment { color: var(--text-dim); font-size: 13px; font-style: italic; }

.btn-primary {
  background: linear-gradient(135deg, var(--purple), var(--purple-dark));
  color: #fff; border: none; padding: 13px 22px; border-radius: 10px;
  font-size: 14px; font-weight: 600; cursor: pointer; width: 100%;
  box-shadow: 0 4px 14px rgba(139,92,246,0.35); margin-top: 6px;
}
.form-msg { font-size: 13px; margin-top: 14px; text-align: center; }
.form-msg.error { color: var(--red); }
.form-msg.success { color: var(--green); }
</style>
</head>
<body>

<div class="topbar">
  <div class="brand"><span class="dot"></span> <?= $viewMode ? 'Expense Detail' : 'New Expense' ?></div>
  <a class="back-link" href="<?= $viewMode ? 'expenses_history.php' : 'dashboard.php' ?>">&larr; Back</a>
</div>

<div class="container">

  <?php if ($pageError): ?>
    <div class="error-box">⚠️ <?= htmlspecialchars($pageError) ?></div>

  <?php elseif (!$employee): ?>
    <div class="error-box">⚠️ No Odoo employee record is linked to this user account.</div>

  <?php elseif ($viewMode): ?>
    <?php
      [$label, $color] = expenseStateBadge($viewExpense['state']);
      $productName = is_array($viewExpense['product_id']) ? $viewExpense['product_id'][1] : '';
    ?>
    <div class="page-header">
      <div>
        <h1>Expense Detail</h1>
        <p>Read-only view</p>
      </div>
      <span class="badge badge-<?= $color ?>"><?= htmlspecialchars($label) ?></span>
    </div>

    <div class="form-card">
      <div class="field">
        <label>Description</label>
        <input type="text" value="<?= htmlspecialchars($viewExpense['name']) ?>" disabled>
      </div>

      <?php if ($productName): ?>
      <div class="field">
        <label>Category</label>
        <input type="text" value="<?= htmlspecialchars($productName) ?>" disabled>
      </div>
      <?php endif; ?>

      <div class="field">
        <label>Amount (MAD)</label>
        <input type="text" value="<?= number_format($viewExpense['total_amount'], 2) ?>" disabled>
      </div>

      <div class="field">
        <label>Date</label>
        <input type="text" value="<?= htmlspecialchars($viewExpense['date'] ?: '—') ?>" disabled>
      </div>

      <div class="field">
        <label>Note</label>
        <?php if ($viewNote !== ''): ?>
          <textarea rows="3" disabled><?= htmlspecialchars($viewNote) ?></textarea>
        <?php else: ?>
          <div class="no-attachment">No note added</div>
        <?php endif; ?>
      </div>

      <div class="field">
        <label>Receipt</label>
        <?php if (!empty($viewAttachments)): ?>
          <?php foreach ($viewAttachments as $att): ?>
            <div class="attachment-box" style="margin-bottom:8px;">
              <?php if (strpos($att['mimetype'], 'image/') === 0): ?>
                <img src="data:<?= htmlspecialchars($att['mimetype']) ?>;base64,<?= $att['datas'] ?>" alt="receipt">
              <?php else: ?>
                📄
              <?php endif; ?>
              <a href="data:<?= htmlspecialchars($att['mimetype']) ?>;base64,<?= $att['datas'] ?>" download="<?= htmlspecialchars($att['name']) ?>">
                <?= htmlspecialchars($att['name']) ?>
              </a>
            </div>
          <?php endforeach; ?>
        <?php else: ?>
          <div class="no-attachment">No receipt attached</div>
        <?php endif; ?>
      </div>
    </div>

  <?php else: ?>
    <div class="page-header">
      <div>
        <h1>Submit an Expense</h1>
        <p>Fill in the details and attach your receipt</p>
      </div>
    </div>

    <div class="form-card">
      <form id="expenseForm" enctype="multipart/form-data">
        <div class="field">
          <label>Description</label>
          <input type="text" name="name" placeholder="E.g.: Client taxi, Business meal..." required>
        </div>

        <?php if (!empty($categories)): ?>
        <div class="field">
          <label>Category</label>
          <select name="product_id">
            <option value="">— No category —</option>
            <?php foreach ($categories as $c): ?>
              <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <?php endif; ?>

        <div class="field">
          <label>Amount (MAD)</label>
          <input type="number" step="0.01" min="0.01" name="total_amount" placeholder="0.00" required>
        </div>

        <div class="field">
          <label>Date</label>
          <input type="date" name="date" value="<?= date('Y-m-d') ?>" required>
        </div>

        <div class="field">
          <label>Note<span class="required-star">*</span></label>
          <textarea name="note" rows="3" placeholder="Add a remark or additional detail..." required></textarea>
        </div>

        <div class="field">
          <label>Receipt<span class="required-star">*</span></label>
          <div class="dropzone" onclick="document.getElementById('receiptInput').click()">
            📎 Click to choose a file (image or PDF)
            <div class="filename" id="fileName"></div>
          </div>
          <input type="file" id="receiptInput" name="receipt" accept="image/*,application/pdf" style="display:none" required>
        </div>

        <button type="submit" class="btn-primary">Submit Expense</button>
        <div id="formMsg" class="form-msg"></div>
      </form>
    </div>
  <?php endif; ?>

</div>

<?php if (!$viewMode): ?>
<script>
const receiptInput = document.getElementById('receiptInput');
if (receiptInput) {
  receiptInput.addEventListener('change', function () {
    document.getElementById('fileName').textContent = this.files.length ? this.files[0].name : '';
  });
}

const form = document.getElementById('expenseForm');
if (form) {
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    const msg = document.getElementById('formMsg');

    // Manual validation: e.preventDefault() prevents native HTML5
    // validation from blocking the submit, so we redo it by hand.
    const noteField = form.querySelector('[name="note"]');
    const fileField = document.getElementById('receiptInput');

    if (!noteField.value.trim()) {
      msg.textContent = 'The note is required.';
      msg.className = 'form-msg error';
      noteField.focus();
      return;
    }

    if (!fileField.files.length) {
      msg.textContent = 'The receipt is required.';
      msg.className = 'form-msg error';
      return;
    }

    msg.textContent = 'Sending...';
    msg.className = 'form-msg';

    const fd = new FormData(form);
    fd.append('action', 'create_expense');

    fetch('ajouter_unedepense.php', { method: 'POST', body: fd })
      .then(r => r.text())
      .then(raw => {
        // Cleans up any stray BOM or whitespace before the JSON
        const cleaned = raw.replace(/^\uFEFF/, '').trim();
        let data;
        try {
          data = JSON.parse(cleaned);
        } catch (parseErr) {
          console.error('Non-JSON server response received:', raw);
          msg.textContent = 'Unexpected server error. Open the console (F12) for details.';
          msg.className = 'form-msg error';
          return;
        }
        msg.textContent = data.message;
        msg.className = data.success ? 'form-msg success' : 'form-msg error';
        if (data.success) {
          form.reset();
          document.getElementById('fileName').textContent = '';
          setTimeout(() => window.location.href = 'expenses_history.php', 1000);
        }
      })
      .catch(err => {
        console.error('Network error:', err);
        msg.textContent = 'Network error, please try again.';
        msg.className = 'form-msg error';
      });
  });
}
</script>
<?php endif; ?>

</body>
</html>