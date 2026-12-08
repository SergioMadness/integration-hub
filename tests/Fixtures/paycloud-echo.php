<?php

header('Content-Type: application/json');
if (($_POST['order_id'] ?? null) === 'rejected') {
    http_response_code(422);
    echo json_encode([['message' => 'Payment rejected']], JSON_THROW_ON_ERROR);

    return;
}
echo json_encode(['redirect' => json_encode([$_SERVER['REQUEST_URI'], $_POST], JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR);
