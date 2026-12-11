<?php

header('Content-Type: application/json');

// Recibir confirmación de que un botón fue presionado
$buttonData = json_decode(file_get_contents('php://input'), true);

if (!$buttonData) {
    echo json_encode(['status' => 'error', 'message' => 'No data received']);
    exit;
}

$buttonName = $buttonData['button'] ?? null;
$transactionId = $buttonData['transactionId'] ?? null;
$callbackId = $buttonData['callbackId'] ?? null;

if (!$buttonName || !$transactionId) {
    echo json_encode(['status' => 'error', 'message' => 'Missing parameters']);
    exit;
}

// Crear archivo de log para esta acción
$logDir = __DIR__ . '/../../log';
@mkdir($logDir, 0755, true);

$logFile = $logDir . "/{$transactionId}_button_clicks.json";
$clicks = [];

if (file_exists($logFile)) {
    $clicks = json_decode(file_get_contents($logFile), true) ?? [];
}

// Registrar click del botón
$clicks[] = [
    'button' => $buttonName,
    'timestamp' => time(),
    'datetime' => date('Y-m-d H:i:s'),
    'callback_id' => $callbackId
];

file_put_contents($logFile, json_encode($clicks, JSON_PRETTY_PRINT));

// Responder al cliente
echo json_encode([
    'status' => 'success',
    'message' => "Botón '{$buttonName}' registrado",
    'button' => $buttonName,
    'timestamp' => time()
]);

// Log en consola del servidor
error_log("[" . date('Y-m-d H:i:s') . "] Button clicked: {$buttonName} - Transaction: {$transactionId}");
?>
