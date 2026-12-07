<?php

// Loopback fixture for the Streamable HTTP client. Exercise the legacy handshake and SSE replies.
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer fixture-token') {
    http_response_code(401);

    return;
}
if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
    http_response_code(204);

    return;
}
$request = json_decode(file_get_contents('php://input'), true);
$method = $request['method'];
$id = $request['id'] ?? null;
header('Content-Type: application/json');
if ($method === 'server/discover') {
    echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Unsupported']]);

    return;
}
if ($method === 'initialize') {
    header('Mcp-Session-Id: fixture');
    $result = ['protocolVersion' => '2025-11-25', 'serverInfo' => ['name' => 'fixture', 'version' => '1'],
        'capabilities' => ['tools' => (object) []]];
} elseif (($_SERVER['HTTP_MCP_SESSION_ID'] ?? '') !== 'fixture') {
    http_response_code(400);

    return;
} elseif ($method === 'notifications/initialized') {
    http_response_code(202);

    return;
} elseif ($method === 'tools/list') {
    $second = isset($request['params']['cursor']);
    $result = ['tools' => [['name' => $second ? 'lookup' : 'ping', 'description' => 'Lookup tool',
        'inputSchema' => ['type' => 'object', 'properties' => ['email' => ['type' => 'string']]]]]];
    if (! $second) {
        $result['nextCursor'] = 'page-2';
    }
} elseif ($method === 'tools/call') {
    $result = ['content' => [['type' => 'text', 'text' => 'found']], 'structuredContent' => $request['params']['arguments'],
        'isError' => $request['params']['name'] !== 'lookup'];
    header('Content-Type: text/event-stream');
    echo 'data: '.json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result])."\n\n";

    return;
} else {
    http_response_code(400);

    return;
}
echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
