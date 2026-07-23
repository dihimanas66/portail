<?php
session_start();

// ==========================================
// ETAPE 0 : Vérification de la session
// ==========================================
if (!isset($_SESSION['odoo_uid']) || !isset($_SESSION['odoo_pass'])) {
    header("Location: login.html");
    exit;
}

// ==========================================
// ETAPE 0-bis : Vérification de l'id de la dépense dans l'URL
// ==========================================
if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    header("Location: dashboard.php?id=" . $_SESSION['odoo_uid']);
    exit;
}

$expense_id = (int) $_GET['id'];

$url = "http://localhost:8069";
$db  = "database1";

$uid  = $_SESSION['odoo_uid'];
$pass = $_SESSION['odoo_pass'];

$employee_name       = $_SESSION['employee_name'] ?? '';
$employee_work_email = $_SESSION['employee_work_email'] ?? '';
$employee_job_title  = $_SESSION['employee_job_title'] ?? '';

$employee_display_name = $employee_work_email !== ''
    ? explode('@', $employee_work_email)[0]
    : '';

require __DIR__ . '/vendor/autoload.php';

use PhpXmlRpc\Client;
use PhpXmlRpc\Request;
use PhpXmlRpc\Value;

$object = new Client($url . "/xmlrpc/2/object");

// ==========================================
// Fonction utilitaire : exécuter un appel execute_kw
// (identique à celle utilisée dans dashboard.php)
// ==========================================
function callOdoo($object, $db, $uid, $pass, $model, $method, $args_array, $kwargs_struct = []) {
    $params = [
        new Value($db, 'string'),
        new Value($uid, 'int'),
        new Value($pass, 'string'),
        new Value($model, 'string'),
        new Value($method, 'string'),
        $args_array
    ];

    if (!empty($kwargs_struct)) {
        $params[] = new Value($kwargs_struct, 'struct');
    }

    $request  = new Request('execute_kw', $params);
    $response = $object->send($request);

    if ($response->faultCode()) {
        die("Erreur XML-RPC (" . htmlspecialchars($model) . "." . htmlspecialchars($method) . ") : "
            . htmlspecialchars($response->faultString()));
    }

    return $response->value();
}

// ==========================================
// Helper : lit un champ Many2one Odoo -> [id, "nom"] ou false
// et renvoie ['id' => int|null, 'name' => string]
// ==========================================
function readMany2one($struct, $field) {
    $value = $struct->structMem($field);
    if ($value->kindOf() === 'array') {
        return [
            'id'   => (int) $value->arrayMem(0)->scalarval(),
            'name' => $value->arrayMem(1)->scalarval(),
        ];
    }
    return ['id' => null, 'name' => '—'];
}

// Helper : lit un champ texte simple, avec valeur par défaut si absent/false
function readScalar($struct, $field, $default = '') {
    $value = $struct->structMem($field);
    if ($value->kindOf() === 'boolean' && $value->scalarval() === false) {
        return $default;
    }
    return $value->scalarval();
}

// ==========================================
// SECURITE : on filtre directement sur l'id ET sur
// employee_id.user_id afin qu'un employé ne puisse pas
// consulter la dépense d'un autre en changeant l'id dans l'URL.
// ==========================================
$search_args = new Value([
    new Value([
        new Value([
            new Value('id', 'string'),
            new Value('=', 'string'),
            new Value($expense_id, 'int')
        ], 'array'),
        new Value([
            new Value('employee_id.user_id', 'string'),
            new Value('=', 'string'),
            new Value($uid, 'int')
        ], 'array')
    ], 'array')
], 'array');

// Liste des champs demandés à Odoo.
// NOTE : le champ 'reference' n'existe pas sur hr.expense dans cette
// version d'Odoo (erreur "Invalid field 'reference'"), il a donc été
// retiré. Si un autre champ pose le même problème un jour, retirez-le
// simplement de ce tableau.
$kwargs = [
    'fields' => new Value([
        new Value('id', 'string'),
        new Value('name', 'string'),             // Description de la dépense
        new Value('employee_id', 'string'),       // Many2one
        new Value('product_id', 'string'),        // Many2one -> catégorie
        new Value('total_amount', 'string'),
        new Value('currency_id', 'string'),        // Many2one
        new Value('date', 'string'),
        new Value('state', 'string'),
        new Value('payment_mode', 'string'),
        new Value('description', 'string'),        // Notes complémentaires
    ], 'array'),
    'limit' => new Value(1, 'int'),
];

$result_value = callOdoo($object, $db, $uid, $pass, 'hr.expense', 'search_read', $search_args, $kwargs);

// Si aucune dépense ne correspond (id inexistant OU appartenant à un
// autre employé), on renvoie proprement vers le dashboard.
if ($result_value->count() === 0) {
    header("Location: dashboard.php?id=" . $uid);
    exit;
}

$row = $result_value->arrayMem(0);

$exp_name        = readScalar($row, 'name');
$exp_employee    = readMany2one($row, 'employee_id');
$exp_category    = readMany2one($row, 'product_id');
$exp_total       = (float) readScalar($row, 'total_amount', 0);
$exp_currency    = readMany2one($row, 'currency_id');
$exp_date        = readScalar($row, 'date', '—');
$exp_state       = readScalar($row, 'state', 'draft');
$exp_payment     = readScalar($row, 'payment_mode', '—');
$exp_notes       = readScalar($row, 'description', '');

// Libellés lisibles pour le mode de paiement
$payment_labels = [
    'own_account'    => 'Payé par l\'employé',
    'company_account' => 'Payé par l\'entreprise',
];
$exp_payment_label = $payment_labels[$exp_payment] ?? $exp_payment;

// Mêmes libellés / couleurs de statut que sur le dashboard,
// pour garder une cohérence visuelle totale entre les deux pages.
$state_labels = [
    'draft'    => 'À soumettre',
    'reported' => 'Soumise',
    'approved' => 'Approuvée',
    'done'     => 'Payée',
    'refused'  => 'Refusée',
];

$state_colors = [
    'draft'    => '#7f8c8d',
    'reported' => '#f39c12',
    'approved' => '#8e44ad',
    'done'     => '#2ecc71',
    'refused'  => '#e74c3c',
];

// Petites icônes (emoji) pour illustrer chaque bloc d'information,
// choix volontairement simple pour rester 100% HTML/CSS (pas de
// dépendance à une librairie d'icônes externe).
$state_icons = [
    'draft'    => '📝',
    'reported' => '📤',
    'approved' => '✅',
    'done'     => '💰',
    'refused'  => '❌',
];
$exp_state_icon = $state_icons[$exp_state] ?? '📄';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Dépense - <?= htmlspecialchars($exp_name) ?></title>
<style>
    * { box-sizing: border-box; margin: 0; padding: 0; }

    body {
        font-family: 'Segoe UI', Arial, sans-serif;
        background: #121014;
        color: #eee;
        min-height: 100vh;
    }

    /* ===== HEADER (identique au dashboard) ===== */
    header {
        background: linear-gradient(90deg, #1c1720, #241a2e);
        padding: 20px 40px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        border-bottom: 1px solid #3a2a4a;
    }

    header .brand {
        font-size: 20px;
        font-weight: bold;
        color: #b980f0;
        letter-spacing: 0.5px;
    }

    header .user-info {
        text-align: right;
    }

    header .user-info .name {
        font-weight: bold;
        color: #fff;
        font-size: 15px;
    }

    header .user-info .job {
        font-size: 12px;
        color: #a892c4;
    }

    header a.logout {
        margin-left: 20px;
        background: #3a2a4a;
        color: #eee;
        text-decoration: none;
        padding: 8px 16px;
        border-radius: 8px;
        font-size: 13px;
        transition: background 0.2s;
    }

    header a.logout:hover {
        background: #8e44ad;
    }

    /* ===== CONTAINER ===== */
    .container {
        padding: 30px 40px;
        max-width: 1100px;
        margin: 0 auto;
    }

    /* ===== BARRE DU HAUT : retour + titre ===== */
    .top-bar {
        display: flex;
        align-items: center;
        gap: 16px;
        margin-bottom: 24px;
    }

    .btn-back {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        background: #1c1720;
        border: 1px solid #2e2138;
        color: #eee;
        text-decoration: none;
        padding: 10px 18px;
        border-radius: 10px;
        font-size: 14px;
        transition: background 0.2s, border-color 0.2s;
    }

    .btn-back:hover {
        background: #241a2e;
        border-color: #8e44ad;
    }

    .top-bar h1 {
        font-size: 22px;
        color: #fff;
    }

    /* ===== CARTE PRINCIPALE (façon "en-tête de formulaire" Odoo) ===== */
    .main-card {
        background: linear-gradient(135deg, #1c1720, #241a2e);
        border: 1px solid #2e2138;
        border-radius: 16px;
        padding: 30px;
        margin-bottom: 24px;
        position: relative;
        overflow: hidden;
    }

    .main-card::before {
        content: "";
        position: absolute;
        top: 0; left: 0;
        width: 6px; height: 100%;
        background: #8e44ad;
    }

    .main-card-top {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        flex-wrap: wrap;
        gap: 16px;
        margin-bottom: 20px;
    }

    .expense-title {
        font-size: 24px;
        font-weight: bold;
        color: #fff;
        margin-bottom: 6px;
    }

    .expense-subtitle {
        color: #a892c4;
        font-size: 14px;
    }

    .badge-state {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 8px 18px;
        border-radius: 20px;
        font-size: 13px;
        font-weight: bold;
        color: #121014;
        white-space: nowrap;
    }

    .main-amount {
        font-size: 38px;
        font-weight: bold;
        color: #fff;
    }

    .main-amount span.currency {
        font-size: 18px;
        color: #a892c4;
        margin-left: 8px;
    }

    /* ===== GRILLE DE CARTES SECONDAIRES ===== */
    .cards-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
        gap: 18px;
        margin-bottom: 24px;
    }

    .info-card {
        background: #1c1720;
        border: 1px solid #2e2138;
        border-radius: 14px;
        padding: 22px;
    }

    .info-card .card-title {
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 13px;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        color: #a892c4;
        margin-bottom: 16px;
        font-weight: bold;
    }

    .info-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 8px 0;
        border-bottom: 1px solid #241a2e;
        font-size: 14px;
    }

    .info-row:last-child {
        border-bottom: none;
    }

    .info-row .label {
        color: #a892c4;
    }

    .info-row .value {
        color: #eee;
        font-weight: 600;
        text-align: right;
    }

    /* ===== BLOC NOTES ===== */
    .notes-card {
        background: #1c1720;
        border: 1px solid #2e2138;
        border-radius: 14px;
        padding: 22px;
    }

    .notes-card .card-title {
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 13px;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        color: #a892c4;
        margin-bottom: 12px;
        font-weight: bold;
    }

    .notes-content {
        font-size: 14px;
        line-height: 1.6;
        color: #eee;
        white-space: pre-wrap;
    }

    .notes-empty {
        color: #6b5b7a;
        font-style: italic;
        font-size: 14px;
    }

    /* ===== RESPONSIVE ===== */
    @media (max-width: 640px) {
        .container { padding: 20px; }
        .main-card { padding: 20px; }
        .main-amount { font-size: 30px; }
        .main-card-top { flex-direction: column; }
    }
</style>
</head>
<body>

<header>
    <div class="brand">💼 Portail Employé</div>
    <div style="display:flex; align-items:center;">
        <div class="user-info">
            <div class="name"><?= htmlspecialchars($employee_name) ?></div>
            <div class="job"><?= htmlspecialchars($employee_job_title) ?></div>
        </div>
        <a href="logout.php" class="logout">Logout</a>
    </div>
</header>

<div class="container">

    <!-- ===== BARRE RETOUR ===== -->
    <div class="top-bar">
        <a href="dashboard.php?id=<?= (int) $uid ?>" class="btn-back">&larr; Retour au dashboard</a>
        <h1>Détail de la dépense</h1>
    </div>

    <!-- ===== CARTE PRINCIPALE ===== -->
    <div class="main-card">
        <div class="main-card-top">
            <div>
                <div class="expense-title"><?= htmlspecialchars($exp_name) ?></div>
                <div class="expense-subtitle">Réf. dépense #<?= (int) $expense_id ?></div>
            </div>
            <span class="badge-state" style="background:<?= $state_colors[$exp_state] ?? '#7f8c8d' ?>;">
                <?= $exp_state_icon ?> <?= $state_labels[$exp_state] ?? htmlspecialchars($exp_state) ?>
            </span>
        </div>

        <div class="main-amount">
            <?= number_format($exp_total, 2, ',', ' ') ?>
            <span class="currency"><?= htmlspecialchars($exp_currency['name']) ?></span>
        </div>
    </div>

    <!-- ===== CARTES SECONDAIRES ===== -->
    <div class="cards-grid">

        <!-- Bloc Employé -->
        <div class="info-card">
            <div class="card-title">👤 Employé</div>
            <div class="info-row">
                <span class="label">Nom</span>
                <span class="value"><?= htmlspecialchars($exp_employee['name']) ?></span>
            </div>
            <div class="info-row">
                <span class="label">Email</span>
                <span class="value"><?= htmlspecialchars($employee_work_email) ?></span>
            </div>
        </div>

        <!-- Bloc Catégorie & montant -->
        <div class="info-card">
            <div class="card-title">🏷️ Catégorie &amp; montant</div>
            <div class="info-row">
                <span class="label">Catégorie</span>
                <span class="value"><?= htmlspecialchars($exp_category['name']) ?></span>
            </div>
            <div class="info-row">
                <span class="label">Total</span>
                <span class="value"><?= number_format($exp_total, 2, ',', ' ') ?> <?= htmlspecialchars($exp_currency['name']) ?></span>
            </div>
        </div>

        <!-- Bloc Dates & paiement -->
        <div class="info-card">
            <div class="card-title">📅 Dates &amp; paiement</div>
            <div class="info-row">
                <span class="label">Date</span>
                <span class="value"><?= htmlspecialchars($exp_date) ?></span>
            </div>
            <div class="info-row">
                <span class="label">Mode de paiement</span>
                <span class="value"><?= htmlspecialchars($exp_payment_label) ?></span>
            </div>
            <div class="info-row">
                <span class="label">ID Odoo</span>
                <span class="value">#<?= (int) $expense_id ?></span>
            </div>
        </div>

    </div>

    <!-- ===== BLOC NOTES / DESCRIPTION ===== -->
    <div class="notes-card">
        <div class="card-title">🗒️ Notes</div>
        <?php if ($exp_notes !== ''): ?>
            <div class="notes-content"><?= nl2br(htmlspecialchars($exp_notes)) ?></div>
        <?php else: ?>
            <div class="notes-empty">Aucune note supplémentaire pour cette dépense.</div>
        <?php endif; ?>
    </div>

</div>
</body>
</html>