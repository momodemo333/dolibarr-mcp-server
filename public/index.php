<?php

declare(strict_types=1);

/*
 * Standalone HTTP entry point, for running this server on your own machine or
 * behind your own reverse proxy. It is not used by the Dolibarr modules that
 * embed the package (they have their own authenticated endpoint).
 *
 * Every request must carry "Authorization: Bearer <MCP_HTTP_TOKEN>". Without
 * MCP_HTTP_TOKEN in the environment (or .env), the endpoint refuses to serve:
 * an unauthenticated MCP endpoint would hand the Dolibarr API key of the .env
 * to anyone who can reach it.
 *
 * The Dolibarr URL always comes from DOLIBARR_URL: a URL taken from a request
 * header would let any caller point the server, and the API key it sends, at
 * another host. The API key may come from the X-Dolibarr-Api-Key header (one
 * key per caller) or from DOLIBARR_API_KEY.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use DolibarrMcp\Bootstrap;
use DolibarrMcp\Config\ConnectionConfig;

function mcp_http_refuse(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    if ($status === 401) {
        header('WWW-Authenticate: Bearer');
    }
    echo json_encode([
        'jsonrpc' => '2.0',
        'id' => null,
        'error' => ['code' => -32600, 'message' => $message],
    ]);
}

Bootstrap::loadEnv();

$expectedToken = (string) getenv('MCP_HTTP_TOKEN');
if (strlen($expectedToken) < 32) {
    mcp_http_refuse(503, 'HTTP transport disabled: set MCP_HTTP_TOKEN (at least 32 characters) in the environment or .env.');
    return;
}

$headers = function_exists('getallheaders') ? array_change_key_case(getallheaders(), CASE_LOWER) : [];
$authorization = (string) ($headers['authorization'] ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
$given = preg_match('/^Bearer\s+(\S+)$/i', $authorization, $m) === 1 ? $m[1] : '';
if ($given === '' || !hash_equals($expectedToken, $given)) {
    mcp_http_refuse(401, 'Unauthorized.');
    return;
}

$url = (string) getenv('DOLIBARR_URL');
$apiKey = (string) ($headers['x-dolibarr-api-key'] ?? '');
if ($apiKey === '') {
    $apiKey = (string) getenv('DOLIBARR_API_KEY');
}
if ($url === '' || $apiKey === '') {
    mcp_http_refuse(503, 'Server not configured: set DOLIBARR_URL and DOLIBARR_API_KEY.');
    return;
}

try {
    Bootstrap::emit(Bootstrap::handleHttpRequest(null, null, new ConnectionConfig($url, $apiKey)));
} catch (\Throwable $e) {
    // Details stay in the server log: an exception message can carry paths
    // or upstream responses.
    error_log('[dolibarr-mcp-server] ' . $e->getMessage());
    mcp_http_refuse(400, 'Request failed.');
}
