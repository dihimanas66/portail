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
// Client JSON-RPC (même logique que dashboard.php / time_off.php)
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
        return ['error' => 'Erreur réseau Odoo : ' . curl_error($ch)];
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

// ==========================================
// ACTION AJAX : création de la dépense + upload justificatif
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_expense') {
    header('Content-Type: application/json');

    $empRes = execKw($url, $db, $uid, $pass, 'hr.employee', 'search_read',
        [[['user_id', '=', $uid]]], ['fields' => ['id'], 'limit' => 1]);

    if (isset($empRes['error']) || empty($empRes['result'])) {
        echo json_encode(['success' => false, 'message' => "Impossible de retrouver la fiche employé liée à ce compte."]);
        exit;
    }
    $employee_id = $empRes['result'][0]['id'];

    $name         = trim($_POST['name'] ?? '');
    $total_amount = (float) str_replace(',', '.', $_POST['total_amount'] ?? '0');
    $date         = trim($_POST['date'] ?? date('Y-m-d'));
    $product_id   = (int) ($_POST['product_id'] ?? 0);

    if ($name === '' || $total_amount <= 0) {
        echo json_encode(['success' => false, 'message' => 'Merci de remplir la description et un montant valide.']);
        exit;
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
        echo json_encode(['success' => false, 'message' => 'Erreur Odoo : ' . $createRes['error']]);
        exit;
    }

    $expense_id = $createRes['result'];

    // Upload du justificatif (optionnel) via ir.attachment
    if (isset($_FILES['receipt']) && $_FILES['receipt']['error'] === UPLOAD_ERR_OK) {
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
            echo json_encode(['success' => true, 'message' => 'Dépense créée, mais le justificatif n\'a pas pu être joint : ' . $attRes['error']]);
            exit;
        }
    }

    echo json_encode(['success' => true, 'message' => 'Dépense envoyée avec succès.']);
    exit;
}

// ==========================================
// CHARGEMENT DE LA PAGE (GET)
// ==========================================
$pageError = null;
$employee  = null;
$categories = [];

$empRes = execKw($url, $db, $uid, $pass, 'hr.employee', 'search_read',
    [[['user_id', '=', $uid]]], ['fields' => ['id', 'name'], 'limit' => 1]);

if (isset($empRes['error'])) {
    $pageError = $empRes['error'];
} elseif (!empty($empRes['result'])) {
    $employee = $empRes['result'][0];

    $catRes = execKw($url, $db, $uid, $pass, 'product.product', 'search_read',
        [[['can_be_expensed', '=', true]]], ['fields' => ['id', 'name']]);
    $categories = $catRes['result'] ?? [];
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Nouvelle dépense</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<style>
:root {
  --bg: #0c0a10; --panel: #15121b; --panel-2: #1c1824;
  --purple: #8b5cf6; --purple-light: #a78bfa; --purple-dark: #5b21b6;
  --text: #e9e6f0; --text-dim: #9a93ac; --border: #2a2433;
  --green: #34d399; --orange: #fbbf24; --red: #f87171;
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
.page-header h1 { margin: 0 0 4px; font-size: 24px; }
.page-header p { margin: 0 0 28px; color: var(--text-dim); font-size: 14px; }

.error-box {
  background: rgba(248,113,113,0.08); border: 1px solid var(--red);
  color: var(--red); padding: 14px 18px; border-radius: 10px; margin-bottom: 20px; font-size: 14px;
}

.form-card {
  background: var(--panel); border: 1px solid var(--border); border-radius: 16px; padding: 28px;
}
.field { margin-bottom: 18px; }
.field label { display: block; font-size: 13px; color: var(--text-dim); margin-bottom: 6px; }
.field select, .field input, .field textarea {
  width: 100%; padding: 11px 14px; border-radius: 9px; border: 1px solid var(--border);
  background: var(--panel-2); color: var(--text); font-size: 14px; font-family: inherit;
}
.field select:focus, .field input:focus, .field textarea:focus { outline: none; border-color: var(--purple); }

.dropzone {
  border: 1.5px dashed var(--border); border-radius: 10px; padding: 22px;
  text-align: center; color: var(--text-dim); font-size: 13px; cursor: pointer;
  transition: border-color .2s;
}
.dropzone:hover { border-color: var(--purple); }
.dropzone .filename { margin-top: 8px; color: var(--purple-light); font-weight: 600; }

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
  <div class="brand"><span class="dot"></span> Nouvelle dépense</div>
  <a class="back-link" href="dashboard.php">&larr; Retour au dashboard</a>
</div>

<div class="container">
  <div class="page-header">
    <h1>Soumettre une dépense</h1>
    <p>Remplissez les informations et joignez votre justificatif</p>
  </div>

  <?php if ($pageError): ?>
    <div class="error-box">⚠️ <?= htmlspecialchars($pageError) ?></div>
  <?php elseif (!$employee): ?>
    <div class="error-box">⚠️ Aucune fiche employé Odoo n'est liée à ce compte utilisateur.</div>
  <?php else: ?>

  <div class="form-card">
    <form id="expenseForm" enctype="multipart/form-data">
      <div class="field">
        <label>Description</label>
        <input type="text" name="name" placeholder="Ex : Taxi client, Repas d'affaires..." required>
      </div>

      <?php if (!empty($categories)): ?>
      <div class="field">
        <label>Catégorie</label>
        <select name="product_id">
          <option value="">— Aucune catégorie —</option>
          <?php foreach ($categories as $c): ?>
            <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <?php endif; ?>

      <div class="field">
        <label>Montant (MAD)</label>
        <input type="number" step="0.01" min="0.01" name="total_amount" placeholder="0.00" required>
      </div>

      <div class="field">
        <label>Date</label>
        <input type="date" name="date" value="<?= date('Y-m-d') ?>" required>
      </div>

      <div class="field">
        <label>Justificatif (facultatif)</label>
        <div class="dropzone" onclick="document.getElementById('receiptInput').click()">
          📎 Cliquez pour choisir un fichier (image ou PDF)
          <div class="filename" id="fileName"></div>
        </div>
        <input type="file" id="receiptInput" name="receipt" accept="image/*,application/pdf" style="display:none">
      </div>

      <button type="submit" class="btn-primary">Envoyer la dépense</button>
      <div id="formMsg" class="form-msg"></div>
    </form>
  </div>

  <?php endif; ?>
</div>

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
    msg.textContent = 'Envoi en cours...';
    msg.className = 'form-msg';

    const fd = new FormData(form);
    fd.append('action', 'create_expense');

    fetch('new_expense.php', { method: 'POST', body: fd })
      .then(r => r.json())
      .then(data => {
        msg.textContent = data.message;
        msg.className = data.success ? 'form-msg success' : 'form-msg error';
        if (data.success) {
          form.reset();
          document.getElementById('fileName').textContent = '';
          setTimeout(() => window.location.href = 'expenses_history.php', 1000);
        }
      })
      .catch(() => {
        msg.textContent = 'Erreur réseau, réessayez.';
        msg.className = 'form-msg error';
      });
  });
}
</script>

</body>
</html>
