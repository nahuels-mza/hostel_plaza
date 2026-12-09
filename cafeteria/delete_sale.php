<?php
require __DIR__ . '/helpers.php';
hp_cafeteria_require_admin_json();

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
    exit;
}

$input = hp_cafeteria_json_input();
$saleId = (string)($input['sale_id'] ?? '');

if ($saleId === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid_request']);
    exit;
}

// La venta vive en el archivo diario de su fecha; no sabemos cuál sin buscar,
// así que recorremos los archivos de ventas hasta encontrarla. Cada archivo se
// lockea mientras se lee y se reescribe, igual que el resto de la cafetería.
foreach (glob(hp_cafeteria_path('sales/ventas_*.json')) ?: [] as $file) {
    $fh = fopen($file, 'c+');
    if (!$fh) {
        continue;
    }
    flock($fh, LOCK_EX);
    $sales = json_decode(stream_get_contents($fh), true);
    if (!is_array($sales)) {
        flock($fh, LOCK_UN);
        fclose($fh);
        continue;
    }

    $filtered = array_values(array_filter($sales, fn($s) => ($s['id'] ?? '') !== $saleId));
    if (count($filtered) !== count($sales)) {
        hp_cafeteria_save_json_locked($fh, $filtered);
        echo json_encode(['ok' => true]);
        exit;
    }

    flock($fh, LOCK_UN);
    fclose($fh);
}

http_response_code(404);
echo json_encode(['ok' => false, 'error' => 'sale_not_found']);
