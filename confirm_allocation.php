<?php
/**
 * confirm_allocation.php
 * Confirms/validates an hr.leave.allocation in Odoo 19 via JSON-RPC.
 * Usage : php confirm_allocation.php <allocation_id>
 */

function odoo_call($url, $service, $method, $args) {
    $data = [
        'jsonrpc' => '2.0',
        'method'  => 'call',
        'params'  => [
            'service' => $service,
            'method'  => $method,
            'args'    => $args,
        ],
        'id' => mt_rand(),
    ];

    $ch = curl_init("$url/jsonrpc");
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    $response = curl_exec($ch);

    if ($response === false) {
        throw new Exception('cURL Error: ' . curl_error($ch));
    }
    curl_close($ch);

    $result = json_decode($response, true);
    if (isset($result['error'])) {
        $msg = $result['error']['data']['message'] ?? json_encode($result['error']);
        throw new Exception($msg);
    }
    return $result['result'];
}

// ==================== CONFIG — بدل هادو ====================
$url      = 'http://localhost:8069';
$db       = 'database1';
$username = 'admin';
$password = 'CHANGE_ME'; // <-- Odoo admin password
// =============================================================

$allocation_id = isset($argv[1]) ? intval($argv[1]) : 0;

if (!$allocation_id) {
    die("Usage: php confirm_allocation.php <allocation_id>\n");
}

try {
    $uid = odoo_call($url, 'common', 'authenticate', [$db, $username, $password, []]);
    if (!$uid) {
        die("Authentication failed. Check username/password.\n");
    }
    echo "Connected (uid=$uid)\n";

    try {
        // Approach 1: standard validation method
        odoo_call($url, 'object', 'execute_kw', [
            $db, $uid, $password,
            'hr.leave.allocation', 'action_validate',
            [[$allocation_id]],
        ]);
        echo "Allocation $allocation_id confirmed via action_validate.\n";
    } catch (Exception $e) {
        echo "action_validate failed (" . $e->getMessage() . ")\n";
        echo "Forcing the state directly...\n";

        // Approach 2 (fallback): force the state if method is missing/renamed
        odoo_call($url, 'object', 'execute_kw', [
            $db, $uid, $password,
            'hr.leave.allocation', 'write',
            [[$allocation_id], ['state' => 'validate']],
        ]);
        echo "Allocation $allocation_id confirmed via write(state=validate).\n";
    }
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
    exit(1);
}