<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode([
        'ok' => true,
        'backend' => 'php',
        'has_service_account' => is_file(__DIR__ . '/service-account.json'),
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$SPREADSHEET_ID = '1PMsCPgg7ddb5Od8zzVsIEoje_6eicTNNLx2AcLHiyBc';
$SA_FILE = __DIR__ . '/service-account.json';
$APPS_SCRIPT_URL = 'https://script.google.com/macros/s/AKfycbxoUuXFj--fx0Leh863OPpypjCfOWOMk3OCmN5cwIgMxzC1WtPhGGrMeFlwV6wGiLKC/exec';

$raw = file_get_contents('php://input');
$payload = json_decode($raw ?: '{}', true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid JSON payload']);
    exit;
}

$fullName = trim((string)($payload['full_name'] ?? ''));
$email    = trim((string)($payload['email'] ?? ''));
$phoneRaw = trim((string)($payload['phone'] ?? ''));

if ($fullName === '' || $email === '' || $phoneRaw === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Missing required fields: full_name, email, phone']);
    exit;
}

$dt = new DateTime('now', new DateTimeZone('Asia/Kolkata'));
$timestamp = $dt->format('Y-m-d H:i:s');
$enqId = 'BIGS-' . strtoupper(bin2hex(random_bytes(3)));
$phoneSafe = preg_match('/^[+=@-]/', $phoneRaw) ? ("'" . $phoneRaw) : $phoneRaw;

$row = [
    $timestamp,
    $enqId,
    $fullName,
    $email,
    $phoneSafe,
    trim((string)($payload['city'] ?? '')),
    trim((string)($payload['intake'] ?? 'Jan 2027')) ?: 'Jan 2027',
    trim((string)($payload['specialisation'] ?? '')),
    'New',
    trim((string)($payload['priority'] ?? 'Medium')) ?: 'Medium',
    trim((string)($payload['source'] ?? 'Enquiry Page')) ?: 'Enquiry Page',
    trim((string)($payload['notes'] ?? '')),
];

// Always write local backup CSV on Hostinger
$csvFile = __DIR__ . '/enquiries.csv';
if (($fp = fopen($csvFile, 'ab')) !== false) {
    if (flock($fp, LOCK_EX)) {
        fputcsv($fp, $row);
        flock($fp, LOCK_UN);
    }
    fclose($fp);
}

function base64url(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function appendViaServiceAccount(string $saPath, string $sheetId, array $row): array {
    $sa = json_decode((string)file_get_contents($saPath), true);
    if (!$sa || empty($sa['client_email']) || empty($sa['private_key'])) {
        return ['ok' => false, 'error' => 'Invalid service-account.json'];
    }
    $now = time();
    $header = base64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $claims = base64url(json_encode([
        'iss'   => $sa['client_email'],
        'scope' => 'https://www.googleapis.com/auth/spreadsheets',
        'aud'   => 'https://oauth2.googleapis.com/token',
        'exp'   => $now + 3600,
        'iat'   => $now,
    ]));
    $signingInput = $header . '.' . $claims;
    if (!openssl_sign($signingInput, $sig, $sa['private_key'], OPENSSL_ALGO_SHA256)) {
        return ['ok' => false, 'error' => 'OpenSSL signing failed'];
    }
    $jwt = $signingInput . '.' . base64url($sig);

    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $jwt,
        ]),
        CURLOPT_TIMEOUT        => 15,
    ]);
    $tokRaw = curl_exec($ch);
    $tokCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $tok = json_decode((string)$tokRaw, true);
    if ($tokCode >= 400 || empty($tok['access_token'])) {
        return ['ok' => false, 'error' => 'OAuth token exchange failed: ' . ($tok['error_description'] ?? $tokRaw)];
    }

    $appendUrl = "https://sheets.googleapis.com/v4/spreadsheets/{$sheetId}/values/" . rawurlencode('Enquiries!A1') . ':append?valueInputOption=USER_ENTERED';
    $ch2 = curl_init($appendUrl);
    curl_setopt_array($ch2, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $tok['access_token'],
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode(['values' => [$row]]),
        CURLOPT_TIMEOUT        => 15,
    ]);
    $resRaw = curl_exec($ch2);
    $resCode = curl_getinfo($ch2, CURLINFO_HTTP_CODE);
    curl_close($ch2);
    if ($resCode >= 400) {
        return ['ok' => false, 'error' => "Sheets API HTTP {$resCode}: {$resRaw}"];
    }
    return ['ok' => true];
}

function appendViaAppsScript(string $url, array $payload): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: text/plain;charset=utf-8'],
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_TIMEOUT        => 15,
    ]);
    $resRaw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $decoded = json_decode((string)$resRaw, true);
    if ($code === 200 && is_array($decoded) && !empty($decoded['ok'])) {
        return ['ok' => true, 'enquiry_id' => $decoded['enquiry_id'] ?? null];
    }
    return ['ok' => false, 'error' => "Apps Script HTTP {$code}"];
}

if (is_file($SA_FILE)) {
    $sync = appendViaServiceAccount($SA_FILE, $SPREADSHEET_ID, $row);
    if ($sync['ok']) {
        echo json_encode(['ok' => true, 'enquiry_id' => $enqId]);
        exit;
    }
    http_response_code(502);
    echo json_encode(['ok' => false, 'error' => $sync['error'], 'backup_id' => $enqId]);
    exit;
}

if ($APPS_SCRIPT_URL !== '') {
    $sync = appendViaAppsScript($APPS_SCRIPT_URL, $payload);
    if ($sync['ok']) {
        echo json_encode(['ok' => true, 'enquiry_id' => $sync['enquiry_id'] ?: $enqId]);
        exit;
    }
}

http_response_code(503);
echo json_encode([
    'ok' => false,
    'error' => 'Saved backup locally (' . $enqId . '), waiting for api/service-account.json or active Apps Script deployment to sync to Google Sheets.',
    'backup_id' => $enqId,
]);
