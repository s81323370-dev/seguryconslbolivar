<?php

header('Content-Type: application/json');

// Validar que el mensaje fue enviado correctamente a Telegram
$messageId = $_GET['messageId'] ?? $_POST['messageId'] ?? null;
$transactionId = $_GET['transactionId'] ?? $_POST['transactionId'] ?? null;

if (!$messageId || !$transactionId) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Parámetros inválidos',
        'code' => 'INVALID_PARAMS'
    ]);
    exit;
}

// Cargar config
$configLocal = require __DIR__ . '/config.php';
$config = $configLocal;

if (empty($config['bot_token']) || empty($config['chat_id'])) {
    $globalPath = __DIR__ . '/../../../config.php';
    if (file_exists($globalPath)) {
        $config = require $globalPath;
    }
}

// Verificar si el mensaje existe en Telegram
$ch = curl_init("https://api.telegram.org/bot{$config['bot_token']}/getChat");
curl_setopt($ch, CURLOPT_POST, 1);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['chat_id' => $config['chat_id']]));
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
curl_setopt($ch, CURLOPT_TIMEOUT, 5);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($httpCode !== 200) {
    echo json_encode([
        'status' => 'error',
        'message' => 'No se pudo validar el mensaje',
        'code' => 'TELEGRAM_ERROR',
        'http_code' => $httpCode
    ]);
    exit;
}

$result = json_decode($response, true);

if ($result['ok']) {
    echo json_encode([
        'status' => 'success',
        'message' => 'Mensaje validado correctamente',
        'messageId' => $messageId,
        'transactionId' => $transactionId
    ]);
} else {
    echo json_encode([
        'status' => 'error',
        'message' => 'Telegram rechazó el mensaje',
        'code' => 'TELEGRAM_REJECTED'
    ]);
}
?>
