<?php
session_start();
header('Content-Type: application/json');

$url = "http://localhost:8069";
$db  = "database1";

// Compte technique admin
$admin_login = "dihimanas51@gmail.com";
$admin_pass  = "anasdihim992004A";

// Fichier de cache pour l'UID admin (évite de ré-authentifier à chaque requête)
$admin_uid_cache_file = sys_get_temp_dir() . '/odoo_admin_uid.cache';
$admin_uid_cache_ttl  = 86400; // 24h

// ==========================================
// Client JSON-RPC léger avec cURL + keep-alive
// (remplace PhpXmlRpc : moins d'overhead CPU/mémoire,
//  parsing JSON natif PHP au lieu du parsing XML)
// ==========================================
function odooJsonRpc($url, $service, $method, $args) {
    static $ch = null; // curl handle réutilisé -> connexion TCP gardée ouverte (keep-alive)

    if ($ch === null) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => rtrim($url, '/') . '/jsonrpc',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT        => 8,      // évite d'attendre indéfiniment si Odoo rame
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TCP_KEEPALIVE  => 1,       // garde la connexion TCP ouverte
            CURLOPT_TCP_KEEPIDLE   => 60,
            CURLOPT_FORBID_REUSE   => false,
            CURLOPT_FRESH_CONNECT  => false,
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
        sendJson(false, "Erreur réseau Odoo : " . curl_error($ch));
    }

    $decoded = json_decode($raw, true);

    if (isset($decoded['error'])) {
        $msg = $decoded['error']['data']['message'] ?? $decoded['error']['message'] ?? 'Erreur inconnue';
        sendJson(false, "Erreur Odoo : " . $msg);
    }

    return $decoded['result'] ?? null;
}

// ==========================================
// Répond en JSON et coupe l'exécution.
// C'est le JS côté login.html qui décide quoi faire :
// - success = true  -> il redirige lui-même vers dashboard.php / admin.php
// - success = false -> il affiche "message" DANS la même page,
//   il n'y a jamais de navigation/redirection PHP en cas d'erreur.
// ==========================================
function sendJson($success, $message, $redirect = null) {
    echo json_encode([
        'success'  => $success,
        'message'  => $message,
        'redirect' => $redirect,
    ]);
    exit;
}

// ==========================================
// Récupère (avec cache) l'UID du compte admin technique
// ==========================================
function getAdminUid($url, $db, $admin_login, $admin_pass, $cache_file, $ttl) {
    if (is_file($cache_file) && (time() - filemtime($cache_file)) < $ttl) {
        $cached = (int) file_get_contents($cache_file);
        if ($cached > 0) return $cached;
    }

    $admin_uid = odooJsonRpc($url, 'common', 'authenticate', [$db, $admin_login, $admin_pass, []]);

    if (!$admin_uid) {
        sendJson(false, "Erreur technique : compte admin invalide.");
    }

    file_put_contents($cache_file, (string) $admin_uid, LOCK_EX);
    return $admin_uid;
}

// ==========================================
// Traitement du formulaire
// ==========================================
if ($_SERVER["REQUEST_METHOD"] == "POST") {

    $nom = trim($_POST['nom'] ?? '');
    $mdp = trim($_POST['mdp'] ?? '');

    // ==========================================
    // VALIDATION : n9bel ghir email, machi n'importe quel nom
    // ==========================================
    if (!filter_var($nom, FILTER_VALIDATE_EMAIL)) {
        sendJson(false, "Veuillez entrer une adresse email valide.");
    }

    // ====================================================
    // CHEMIN RAPIDE : login = work_email dans la plupart des installs.
    // -> Cas normal (login correct) = 1 SEUL appel réseau, en JSON-RPC.
    // ====================================================
    $fast_uid = odooJsonRpc($url, 'common', 'authenticate', [$db, $nom, $mdp, []]);

    if ($fast_uid) {
        $_SESSION['odoo_uid']            = $fast_uid;
        $_SESSION['odoo_nom']            = $nom;
        $_SESSION['odoo_pass']           = $mdp;
        $_SESSION['employee_work_email'] = $nom;
        $_SESSION['employee_name']       = null; // chargé paresseusement par dashboard.php

        // Le compte admin technique est redirigé vers l'espace admin,
        // les autres employés vers leur dashboard normal.
        $isAdmin = (strcasecmp($nom, $admin_login) === 0);
        $_SESSION['is_admin'] = $isAdmin;

        sendJson(true, "Connexion réussie.", $isAdmin ? "admin.php" : "dashboard.php");
    }

    // ====================================================
    // CHEMIN LENT (fallback) : uniquement si login != email.
    // ====================================================
    $admin_uid = getAdminUid($url, $db, $admin_login, $admin_pass, $admin_uid_cache_file, $admin_uid_cache_ttl);

    $users = odooJsonRpc($url, 'object', 'execute_kw', [
        $db, $admin_uid, $admin_pass,
        'res.users', 'search_read',
        [[['employee_id.work_email', '=', $nom]]],
        ['fields' => ['login', 'name', 'employee_id'], 'limit' => 1]
    ]);

    if (empty($users)) {
        sendJson(false, "Aucun employé trouvé avec cet email.");
    }

    $user = $users[0];
    $login = $user['login'];
    $employee_id_value = $user['employee_id'];

    if (!is_array($employee_id_value)) {
        sendJson(false, "Cet employé n'a pas de compte utilisateur lié.");
    }

    $employee_display_name = $employee_id_value[1];

    $uid = odooJsonRpc($url, 'common', 'authenticate', [$db, $login, $mdp, []]);

    if (!$uid) {
        sendJson(false, "Email ou mot de passe incorrect !");
    }

    $_SESSION['odoo_uid']            = $uid;
    $_SESSION['odoo_nom']            = $nom;
    $_SESSION['odoo_pass']           = $mdp;
    $_SESSION['employee_name']       = $employee_display_name;
    $_SESSION['employee_work_email'] = $nom;

    $isAdmin = (strcasecmp($nom, $admin_login) === 0);
    $_SESSION['is_admin'] = $isAdmin;

    sendJson(true, "Connexion réussie.", $isAdmin ? "admin.php" : "dashboard.php");

} else {
    sendJson(false, "Requête invalide.");
}