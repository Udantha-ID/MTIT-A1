<?php
/**
 * Login API (Full Code)
 * - PDO + prepared statements
 * - Supports legacy plaintext passwords ONE TIME then upgrades to bcrypt
 * - Includes a SAFE debug mode you can turn ON/OFF
 */

header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *"); // Restrict in production
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

// Handle preflight
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  http_response_code(200);
  exit;
}

// Only allow POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  echo json_encode(["success" => false, "message" => "Method not allowed."]);
  exit;
}

// -------------------- CONFIG --------------------
define('DB_HOST', 'localhost');
define('DB_NAME', 'explore_holding');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_CHARSET', 'utf8mb4');

// Turn this ON only while testing, then set FALSE
define('DEBUG_MODE', true);

// -------------------- HELPERS --------------------
function respond(bool $success, string $message, array $data = [], int $httpCode = 200): void {
  http_response_code($httpCode);
  echo json_encode(array_merge(["success" => $success, "message" => $message], $data));
  exit;
}

// -------------------- READ INPUT --------------------
$raw  = file_get_contents("php://input");
$body = json_decode($raw, true);

if (!is_array($body) || !isset($body['email'], $body['password'])) {
  respond(false, "Email and password are required.", [
    "received_raw" => DEBUG_MODE ? $raw : null
  ], 400);
}

$email    = trim((string)$body['email']);
$password = (string)$body['password'];

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
  respond(false, "Invalid email format.", [], 422);
}

if (strlen($password) < 6) {
  respond(false, "Password must be at least 6 characters.", [], 422);
}

// -------------------- CONNECT DB --------------------
try {
  $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
  $pdo = new PDO($dsn, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
  ]);
} catch (PDOException $e) {
  respond(false, "Database connection failed. Please try again later.", DEBUG_MODE ? [
    "debug" => "PDO connect error",
  ] : [], 500);
}

// DB check (helps detect wrong database)
$dbCurrent = null;
try {
  $dbCurrent = $pdo->query("SELECT DATABASE() AS db")->fetch()['db'] ?? null;
} catch (Throwable $e) {}

// -------------------- FIND USER --------------------
try {
  $stmt = $pdo->prepare("SELECT id, name, email, password FROM users WHERE email = :email LIMIT 1");
  $stmt->bindParam(':email', $email, PDO::PARAM_STR);
  $stmt->execute();
  $user = $stmt->fetch();
} catch (PDOException $e) {
  respond(false, "An error occurred. Please try again later.", DEBUG_MODE ? [
    "debug" => "Query error",
  ] : [], 500);
}

if (!$user) {
  // generic message to prevent email enumeration
  respond(false, "Invalid credentials.", DEBUG_MODE ? [
    "db_current" => $dbCurrent,
    "email_sent" => $email
  ] : [], 401);
}

// -------------------- VERIFY PASSWORD --------------------
$stored = (string)$user['password'];

// detect bcrypt
$isBcrypt = (strpos($stored, '$2y$') === 0) || (strpos($stored, '$2a$') === 0) || (strpos($stored, '$2b$') === 0);

if ($isBcrypt) {
  // bcrypt verify
  if (!password_verify($password, $stored)) {
    respond(false, "Invalid credentials.", DEBUG_MODE ? [
      "db_current" => $dbCurrent,
      "email_sent" => $email,
      "email_db"   => $user['email'],
      "is_bcrypt"  => true
    ] : [], 401);
  }

  // optional rehash upgrade
  if (password_needs_rehash($stored, PASSWORD_BCRYPT, ['cost' => 12])) {
    try {
      $newHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
      $update  = $pdo->prepare("UPDATE users SET password = :hash WHERE id = :id");
      $update->execute([':hash' => $newHash, ':id' => $user['id']]);
    } catch (Throwable $e) {
      // don't block login
    }
  }
} else {
  // legacy plaintext fallback
  // IMPORTANT: This is only for old records like "123456"
  // After successful login it will upgrade to bcrypt
  if ($password !== $stored) {
    respond(false, "Invalid credentials.", DEBUG_MODE ? [
      "db_current"   => $dbCurrent,
      "email_sent"   => $email,
      "email_db"     => $user['email'],
      "is_bcrypt"    => false,
      "stored_len"   => strlen($stored),
      "stored_show"  => $stored, // REMOVE in production
      "pass_len"     => strlen($password)
    ] : [], 401);
  }

  // upgrade to bcrypt
  try {
    $newHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    $update  = $pdo->prepare("UPDATE users SET password = :hash WHERE id = :id");
    $update->execute([':hash' => $newHash, ':id' => $user['id']]);
  } catch (Throwable $e) {
    // don't block login
  }
}

// -------------------- SUCCESS --------------------
respond(true, "Login successful.", [
  "user" => [
    "id"    => $user['id'],
    "name"  => $user['name'],
    "email" => $user['email'],
  ],
  // TEMP debug info
  "debug" => DEBUG_MODE ? [
    "db_current" => $dbCurrent,
    "is_bcrypt"  => $isBcrypt,
    "stored_len" => strlen((string)$user['password']),
  ] : null
], 200);