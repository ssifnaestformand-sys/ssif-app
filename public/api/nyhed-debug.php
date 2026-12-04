<?php
/**
 * MIDLERTIDIG debug — SLET EFTER BRUG
 * Tester WP-credentials og returnerer hvad WP svarer.
 * Kræver Firebase ID-token (trænere kun).
 */
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Authorization');
require_once __DIR__ . '/_auth.php';
set_cors_headers();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

trainer_auth(); // autentificer træneren — kast 401 hvis ugyldig token

$wpUser = getenv('WP_USERNAME') ?: '(tom)';
$wpPass = getenv('WP_APPLICATION_PASSWORD') ?: '(tom)';
$wpAuth = 'Basic ' . base64_encode("{$wpUser}:{$wpPass}");

// Test 1: hent den autentificerede WP-bruger
$wpBase = rtrim(getenv('WP_BASE_URL') ?: 'https://sejssvejbaek-if.dk/wp-json/wp/v2', '/');
$raw = @file_get_contents($wpBase . '/users/me', false, stream_context_create(['http' => [
    'method'        => 'GET',
    'header'        => "Authorization: {$wpAuth}\r\n",
    'timeout'       => 15,
    'ignore_errors' => true,
]]));
$wpMe = $raw ? json_decode($raw, true) : null;

echo json_encode([
    'wp_username_laengde' => mb_strlen($wpUser),
    'wp_pass_laengde'     => mb_strlen($wpPass),
    'wp_username_start'   => mb_substr($wpUser, 0, 3) . '…',
    'wp_me_id'            => $wpMe['id']             ?? null,
    'wp_me_name'          => $wpMe['name']           ?? null,
    'wp_me_roles'         => $wpMe['roles']          ?? null,
    'wp_me_caps_post'     => $wpMe['capabilities']['publish_posts'] ?? null,
    'wp_error_code'       => $wpMe['code']           ?? null,
    'wp_error_msg'        => $wpMe['message']        ?? null,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
