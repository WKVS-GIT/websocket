<?php
use phpseclib4\Crypt\PublicKeyLoader;
use phpseclib4\Crypt\RSA;

header('Content-Type: application/json');

if (!isset($baseDir)) {
	$baseDir = $_SERVER['DOCUMENT_ROOT'];
}

require_once $baseDir . '/../scripts/session_functions.php';

ini_wkvs_session();

check_user_access(false);

verify_csrf();

require $baseDir . '/../composer/vendor/autoload.php';
require $baseDir . '/../scripts/db/db-verbindung-script.php';
require $baseDir . '/../scripts/db/db-functions.php';
require $baseDir . '/../scripts/fetch-env-file.php';
require $baseDir . '/../scripts/redis/connect-to-redis.php';

load_env_file('.env.pw-encryption-key');

// Ensure it's a POST request
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$public_pem = $_POST['public_key'] ?? '';

if (empty($public_pem)) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing public key']);
    exit;
}

$hmac_key = bin2hex(random_bytes(32));

try {

    $publicKey = PublicKeyLoader::load($public_pem)
        ->withPadding(RSA::ENCRYPTION_OAEP)
        ->withHash('sha256')
        ->withMGFHash('sha256');

    $secret_assymetric_hmac_key = $publicKey->encrypt(
        $hmac_key
    );

} catch (Throwable $e) {
    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'RSA-Verschluesselung fehlgeschlagen' . $e->getMessage()
    ]);

    exit;
}

$server_id = (int) ($_SESSION['server_id'] ?? -1);

if ($server_id === 0) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Der Admin-Server kann keine Schlüssel erstellen']);
    exit;
} else if ($server_id <= 0 || $server_id > 99999999) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Ungültige Server-ID']);
    exit;
}

function getSecretboxKey(string $b64Key): string
{
    $rawKey = base64_decode(trim($b64Key), true);
    if ($rawKey === false || strlen($rawKey) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new RuntimeException('Invalid encryption key length');
    }
    return $rawKey;
}

function encryptSecret(string $plaintext, string $b64Key): string
{
    $key = getSecretboxKey($b64Key);
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $cipher = sodium_crypto_secretbox($plaintext, $nonce, $key);

    // Store nonce + ciphertext together
    return base64_encode($nonce . $cipher);
}



$encryption_key = $_ENV["PW_ENCRYPTION_KEY"];

$secret_symetric_hmac_key = encryptSecret($hmac_key, $encryption_key);

try {
    $mysqli->begin_transaction();
    db_delete($mysqli, "hmac_keys", ["server_id" => $server_id]);
    db_insert($mysqli, "hmac_keys", ["server_id" => $server_id, "hmac_key" => $secret_symetric_hmac_key]);
    $mysqli->commit();
} catch (mysqli_sql_exception $e) {
    $mysqli->rollback();
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Fehler beim Speichern des Schlüssels']);
    exit;
}

connectToRedis();

$redis->set("HMAC-WEBSOCKET-KEY:$server_id", $secret_symetric_hmac_key);

echo json_encode([
    'success' => true,
    'encrypted_hmac_key' => base64_encode($secret_assymetric_hmac_key)
]);
?>
