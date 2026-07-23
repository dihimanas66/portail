<?php
/**
 * grant_hr_access.php
 * -----------------------------------------------------------------------
 * Donne le groupe Odoo "Time Off / Officer: Manage all requests"
 * (hr_holidays.group_hr_holidays_user) à un utilisateur, via XML-RPC.
 *
 * Ce groupe permet de créer/valider des allocations (hr.leave.allocation)
 * et des types de congé (hr.leave.type) — nécessaire pour ton bouton
 * "Allocations" dans time_off.php.
 *
 * Usage :
 *   php grant_hr_access.php <login_odoo>
 *
 * IMPORTANT :
 *   - Renseigne un compte ADMIN Odoo ci-dessous (ODOO_ADMIN_LOGIN / PASS).
 *     Ce script se connecte avec CE compte admin, pas avec le compte de
 *     l'employé, car il faut les droits admin pour modifier les groupes.
 *   - Ne mets jamais ce fichier dans un dossier accessible depuis le
 *     navigateur (il contient un mot de passe admin). Garde-le en local,
 *     exécuté uniquement en ligne de commande.
 * -----------------------------------------------------------------------
 */

// ==========================================
// CONFIGURATION - à adapter
// ==========================================
$url   = "http://localhost:8069";
$db    = "database1";

$ODOO_ADMIN_LOGIN = "admin";          // <-- ton login admin Odoo
$ODOO_ADMIN_PASS  = "admin";          // <-- ton mot de passe admin Odoo

$GROUP_MODULE = "hr_holidays";
$GROUP_XMLID  = "group_hr_holidays_user"; // Officer: Manage all requests

// ==========================================
// Args
// ==========================================
if ($argc < 2) {
    fwrite(STDERR, "Usage: php grant_hr_access.php <login_odoo>\n");
    exit(1);
}
$target_login = $argv[1];

// ==========================================
// Client JSON-RPC minimal
// ==========================================
function odooCall($url, $service, $method, $args) {
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => rtrim($url, '/') . '/jsonrpc',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT        => 15,
    ]);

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
    curl_close($ch);

    if ($raw === false) {
        return ['error' => 'Erreur réseau Odoo'];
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
// 1. Authentification admin
// ==========================================
$authRes = odooCall($url, 'common', 'login', [$db, $ODOO_ADMIN_LOGIN, $ODOO_ADMIN_PASS]);
if (isset($authRes['error']) || empty($authRes['result'])) {
    fwrite(STDERR, "Echec authentification admin : " . ($authRes['error'] ?? 'uid invalide') . "\n");
    exit(1);
}
$admin_uid = $authRes['result'];
echo "Connecté en admin (uid=$admin_uid).\n";

// ==========================================
// 2. Résoudre l'ID réel du groupe via ir.model.data
// ==========================================
$dataRes = execKw($url, $db, $admin_uid, $ODOO_ADMIN_PASS, 'ir.model.data', 'search_read',
    [[['module', '=', $GROUP_MODULE], ['name', '=', $GROUP_XMLID]]],
    ['fields' => ['res_id'], 'limit' => 1]
);
if (isset($dataRes['error']) || empty($dataRes['result'])) {
    fwrite(STDERR, "Impossible de trouver le groupe $GROUP_MODULE.$GROUP_XMLID : " . ($dataRes['error'] ?? 'introuvable') . "\n");
    exit(1);
}
$group_id = $dataRes['result'][0]['res_id'];
echo "Groupe trouvé (res.groups id=$group_id).\n";

// ==========================================
// 3. Trouver l'utilisateur cible par son login
// ==========================================
$userRes = execKw($url, $db, $admin_uid, $ODOO_ADMIN_PASS, 'res.users', 'search_read',
    [[['login', '=', $target_login]]],
    ['fields' => ['id', 'name'], 'limit' => 1]
);
if (isset($userRes['error']) || empty($userRes['result'])) {
    fwrite(STDERR, "Utilisateur introuvable pour le login '$target_login'.\n");
    exit(1);
}
$user_id   = $userRes['result'][0]['id'];
$user_name = $userRes['result'][0]['name'];
echo "Utilisateur trouvé : $user_name (id=$user_id).\n";

// ==========================================
// 4. Ajouter le groupe à l'utilisateur
//    (4, group_id) = commande Odoo "link" sur un champ many2many
// ==========================================
$writeRes = execKw($url, $db, $admin_uid, $ODOO_ADMIN_PASS, 'res.users', 'write',
    [[$user_id], ['group_ids' => [[4, $group_id]]]]
);

if (isset($writeRes['error'])) {
    fwrite(STDERR, "Erreur lors de l'ajout du groupe : " . $writeRes['error'] . "\n");
    exit(1);
}

echo "OK : '$user_name' ($target_login) a maintenant les droits Time Off Officer.\n";
exit(0);