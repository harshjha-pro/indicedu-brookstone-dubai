<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$DB_CONFIG_FILE = __DIR__ . '/db-config.php';
$SQLITE_FILE    = __DIR__ . '/enquiries.db';

function getDatabaseConnection(string $configFile, string $sqliteFile): array {
    if (is_file($configFile)) {
        $cfg = require $configFile;
        if (is_array($cfg) && !empty($cfg['dbname']) && !empty($cfg['username'])) {
            $host = $cfg['host'] ?? 'localhost';
            $port = $cfg['port'] ?? '3306';
            $charset = $cfg['charset'] ?? 'utf8mb4';
            $dsn = "mysql:host={$host};port={$port};dbname={$cfg['dbname']};charset={$charset}";
            $pdo = new PDO($dsn, (string)$cfg['username'], (string)($cfg['password'] ?? ''), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS enquiries (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    enquiry_id VARCHAR(24) NOT NULL UNIQUE,
                    submitted_at DATETIME NOT NULL,
                    full_name VARCHAR(160) NOT NULL,
                    email VARCHAR(190) NOT NULL,
                    phone VARCHAR(40) NOT NULL,
                    city VARCHAR(120) NOT NULL DEFAULT '',
                    intake VARCHAR(40) NOT NULL DEFAULT 'Jan 2027',
                    specialisation VARCHAR(160) NOT NULL DEFAULT '',
                    status VARCHAR(40) NOT NULL DEFAULT 'New',
                    priority VARCHAR(40) NOT NULL DEFAULT 'Medium',
                    source VARCHAR(120) NOT NULL DEFAULT 'Enquiry Page',
                    notes TEXT NOT NULL,
                    ip_address VARCHAR(64) NOT NULL DEFAULT ''
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            return ['pdo' => $pdo, 'driver' => 'mysql'];
        }
    }

    $pdo = new PDO('sqlite:' . $sqliteFile, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS enquiries (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            enquiry_id TEXT NOT NULL UNIQUE,
            submitted_at TEXT NOT NULL,
            full_name TEXT NOT NULL,
            email TEXT NOT NULL,
            phone TEXT NOT NULL,
            city TEXT NOT NULL DEFAULT '',
            intake TEXT NOT NULL DEFAULT 'Jan 2027',
            specialisation TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT 'New',
            priority TEXT NOT NULL DEFAULT 'Medium',
            source TEXT NOT NULL DEFAULT 'Enquiry Page',
            notes TEXT NOT NULL DEFAULT '',
            ip_address TEXT NOT NULL DEFAULT ''
        )
    ");
    return ['pdo' => $pdo, 'driver' => 'sqlite'];
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $dbDriver = is_file($DB_CONFIG_FILE) ? 'mysql' : 'sqlite';
    echo json_encode([
        'ok' => true,
        'backend' => 'php',
        'db_driver' => $dbDriver,
        'pdo_available' => class_exists('PDO'),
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
$city     = trim((string)($payload['city'] ?? ''));
$notes    = trim((string)($payload['notes'] ?? ''));

if ($fullName === '' && $email === '' && $phoneRaw === '' && $city === '' && $notes === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Please share at least one contact detail or note before submitting.']);
    exit;
}

$dt = new DateTime('now', new DateTimeZone('Asia/Kolkata'));
$timestamp = $dt->format('Y-m-d H:i:s');
$enqId = 'BIGS-' . strtoupper(bin2hex(random_bytes(3)));
$intake = trim((string)($payload['intake'] ?? 'Jan 2027')) ?: 'Jan 2027';
$specialisation = trim((string)($payload['specialisation'] ?? ''));
$priority = trim((string)($payload['priority'] ?? 'Medium')) ?: 'Medium';
$source = trim((string)($payload['source'] ?? 'Enquiry Page')) ?: 'Enquiry Page';
$ipAddress = (string)($_SERVER['REMOTE_ADDR'] ?? '');

$dbSaved = false;
$dbDriver = 'none';
$dbError = null;

try {
    $conn = getDatabaseConnection($DB_CONFIG_FILE, $SQLITE_FILE);
    /** @var PDO $pdo */
    $pdo = $conn['pdo'];
    $dbDriver = $conn['driver'];
    $stmt = $pdo->prepare("
        INSERT INTO enquiries (
            enquiry_id, submitted_at, full_name, email, phone, city,
            intake, specialisation, status, priority, source, notes, ip_address
        ) VALUES (
            :enquiry_id, :submitted_at, :full_name, :email, :phone, :city,
            :intake, :specialisation, :status, :priority, :source, :notes, :ip_address
        )
    ");
    $stmt->execute([
        ':enquiry_id'     => $enqId,
        ':submitted_at'   => $timestamp,
        ':full_name'      => $fullName,
        ':email'          => $email,
        ':phone'          => $phoneRaw,
        ':city'           => $city,
        ':intake'         => $intake,
        ':specialisation' => $specialisation,
        ':status'         => 'New',
        ':priority'       => $priority,
        ':source'         => $source,
        ':notes'          => $notes,
        ':ip_address'     => $ipAddress,
    ]);
    $dbSaved = true;
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}

$phoneSafe = preg_match('/^[+=@-]/', $phoneRaw) ? ("'" . $phoneRaw) : $phoneRaw;
$row = [
    $timestamp,
    $enqId,
    $fullName,
    $email,
    $phoneSafe,
    $city,
    $intake,
    $specialisation,
    'New',
    $priority,
    $source,
    $notes,
];

// Write local backup CSV on Hostinger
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

// Optional non-blocking Google Sheet sync (database is primary)
$sheetSynced = false;
if (is_file($SA_FILE)) {
    $sync = appendViaServiceAccount($SA_FILE, $SPREADSHEET_ID, $row);
    $sheetSynced = !empty($sync['ok']);
} elseif ($APPS_SCRIPT_URL !== '') {
    $sync = appendViaAppsScript($APPS_SCRIPT_URL, $payload);
    $sheetSynced = !empty($sync['ok']);
}

if ($dbSaved) {
    echo json_encode([
        'ok'           => true,
        'enquiry_id'   => $enqId,
        'stored_in'    => $dbDriver,
        'sheet_synced' => $sheetSynced,
    ]);
    exit;
}

if ($sheetSynced) {
    echo json_encode([
        'ok'           => true,
        'enquiry_id'   => $enqId,
        'stored_in'    => 'google_sheets',
        'sheet_synced' => true,
    ]);
    exit;
}

http_response_code(500);
echo json_encode([
    'ok'        => false,
    'error'     => 'Database insert failed (' . ($dbError ?? 'unknown') . '). Saved CSV backup: ' . $enqId,
    'backup_id' => $enqId,
]);
