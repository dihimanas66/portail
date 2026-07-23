<?php
/**
 * admin_notifications.php
 *
 * Compteurs synchronisés avec admin.php.
 * Les états draft sont inclus car les employés créent directement
 * leurs congés/dépenses via PHP.
 */

header('Content-Type: application/json');

$url      = "http://localhost:8069";
$db       = "database1";
$username = "dihimanas51@gmail.com";
$password = "anasdihim992004A";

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
        ]);
    }

    $payload = json_encode([
        'jsonrpc' => '2.0',
        'method'  => 'call',
        'params'  => [
            'service' => $service,
            'method'  => $method,
            'args'    => $args,
        ],
        'id' => mt_rand(),
    ]);

    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);

    $raw = curl_exec($ch);

    if ($raw === false) {
        return ['error' => curl_error($ch)];
    }

    $decoded = json_decode($raw, true);

    if (isset($decoded['error'])) {
        return [
            'error' => $decoded['error']['data']['message']
                ?? $decoded['error']['message']
                ?? 'Erreur Odoo'
        ];
    }

    return ['result' => $decoded['result'] ?? null];
}

function execKw($url, $db, $uid, $pass, $model, $method, $args = [], $kwargs = null) {
    $params = [$db, $uid, $pass, $model, $method, $args];

    if ($kwargs !== null) {
        $params[] = $kwargs;
    }

    return odooCall($url, 'object', 'execute_kw', $params);
}

$auth = odooCall(
    $url,
    'common',
    'authenticate',
    [$db, $username, $password, []]
);

if (isset($auth['error']) || empty($auth['result'])) {
    echo json_encode([
        'success' => false,
        'message' => 'Authentification admin échouée.'
    ]);
    exit;
}

$uid = (int)$auth['result'];

$pendingLeaves = execKw(
    $url,
    $db,
    $uid,
    $password,
    'hr.leave',
    'search_count',
    [[['state', 'in', ['draft', 'confirm', 'validate1']]]]
);

$pendingExpenses = execKw(
    $url,
    $db,
    $uid,
    $password,
    'hr.expense',
    'search_count',
    [[['state', 'in', ['draft', 'reported', 'submitted']]]]
);

if (isset($pendingLeaves['error']) || isset($pendingExpenses['error'])) {
    echo json_encode([
        'success' => false,
        'message' => $pendingLeaves['error']
            ?? $pendingExpenses['error']
            ?? 'Erreur Odoo'
    ]);
    exit;
}

$leaves = (int)($pendingLeaves['result'] ?? 0);
$expenses = (int)($pendingExpenses['result'] ?? 0);

echo json_encode([
    'success'  => true,
    'leaves'   => $leaves,
    'expenses' => $expenses,
    'total'    => $leaves + $expenses,
]);
