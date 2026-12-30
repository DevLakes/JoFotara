<?php

// HTTP entry point for WHMCS, Odoo and other systems. Serve over HTTPS only and
// restrict it to their addresses.
//
// JOFOTARA_CLIENTS: {"whmcs": {"token_sha256": "...", "roles": ["issuer", "accountant"]}}

use JBadarneh\JoFotara\Compliance\Http\Gateway;

$engine = require __DIR__.'/bootstrap.php';
$gateway = new Gateway($engine, json_decode(getenv('JOFOTARA_CLIENTS') ?: '{}', true, 8, JSON_THROW_ON_ERROR), fn (Throwable $e) => error_log((string) $e));

[$status, $body] = $gateway->handle(
    $_SERVER['REQUEST_METHOD'],
    (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
    $_SERVER['HTTP_AUTHORIZATION'] ?? null,
    (string) file_get_contents('php://input'),
    $_GET,
);

http_response_code($status);
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
