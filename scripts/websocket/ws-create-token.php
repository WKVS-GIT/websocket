<?php

require_once __DIR__ . '/../session_functions.php';

class getWSToken {
    private $redis;
    private mysqli $db;
    private array $allowed_read_types = ['display', 'audio', 'rankLive'];
    private array $write_accesstypes = ['wk_leitung', 'kampfrichter'];
    private string $requested_accesstype;
    private string $requested_access;
    private bool $authenticated = false;
    private int $server_id;
    private string $user_hmac_hash;
    private array $permissions = [];
    private int $user_timestamp;

    public function __construct(mysqli $db_conn) {
        require_once __DIR__ . '/../redis/connect-to-redis.php';
        require_once __DIR__ . '/../db/db-functions.php';
        require_once __DIR__ . '/../db/db-verbindung-script-guest.php';
        $this->redis = connectToRedisObject();
        $this->db = $db_conn;
    }

    public function getToken(string $json_string): string {
        $data_array = json_decode($json_string, true);

        if (!is_array($data_array)) {
            http_response_code(400);
            throw new Exception("Invalid JSON payload");
        }

        $this->permissions['type'] = trim($data_array['accesstype'] ?? "");
        $this->permissions['access'] = trim($data_array['access'] ?? "");
        $this->server_id = (int) ($data_array['server_id'] ?? 0);
        $this->permissions['server_id'] = $this->server_id;

        $this->authenticated = (bool) ($data_array['authenticated'] ?? false);
        $this->permissions['authenticated'] = $this->authenticated;

        $this->user_hmac_hash = trim($data_array['signature'] ?? "");
        $this->user_timestamp = (int) ($data_array['timestamp'] ?? 0);

        if (abs(time() - $this->user_timestamp) > 20) {
            http_response_code(400);
            throw new Exception("Request too old");
        }

        $hmac_encrypted = $this->fetch_hmac();
        $hmac_decrypted = $this->decrypt_hmac($hmac_encrypted);

        if ($hmac_decrypted === false) {
            http_response_code(500);
            throw new Exception("HMAC decryption failed");
        }

        $server_hmac = $this->generate_server_hmac_hash($hmac_decrypted);

        if (!$this->check_hmac_hash($server_hmac)) {
            http_response_code(400);
            throw new Exception("Content has been tampered with");
        }

        $token = $this->generateToken();
        $this->save_token_redis($token);

        return $token;
    }

    private function generateToken(): string {
        return bin2hex(random_bytes($this->authenticated ? 32 : 16));
    }

    private function save_token_redis(string $key): void {
        $this->redis->set($key, json_encode($this->permissions), ['nx', 'ex' => $this->authenticated ? 10 : 30]);
    }

    private function generate_server_hmac_hash(#[\SensitiveParameter] string $hmac_cleartext): string {
        $payload = $this->permissions['type'] . '|' . $this->permissions['access'] . '|' . $this->server_id . '|' . (int) $this->permissions['authenticated'] . '|' . $this->user_timestamp;
        return hash_hmac('sha256', $payload, $hmac_cleartext);
    }

    private function fetch_hmac(): string {
        $redisKey = 'HMAC-WEBSOCKET-KEY:' . $this->server_id;
        $hmac = $this->redis->get($redisKey);

        if (empty($hmac)) {
            $hmac = db_get_var($this->db, "SELECT `hmac-key` FROM `hmac_keys` WHERE `server_id` = ?", [$this->server_id]);
            if (empty($hmac)) {
                throw new Exception("Server-ID nicht gültig");
            }
            $this->redis->set($redisKey, $hmac);
        }

        return $hmac;
    }

    private function check_hmac_hash(#[\SensitiveParameter] string $server_hmac_hash): bool {
        return hash_equals($server_hmac_hash, $this->user_hmac_hash);
    }

    private function decrypt_hmac(#[\SensitiveParameter] string $hmac): string|false {
        require __DIR__ . '/../fetch-env-file.php';
        load_env_file(".env.pw-encryption-key");

        if (!isset($_ENV['PW_ENCRYPTION_KEY'])) {
            throw new Exception("Encryption key not found in environment");
        }

        $data = base64_decode($hmac, true);
        if ($data === false) {
            return false;
        }

        $iv_length = openssl_cipher_iv_length('aes-256-cbc');
        $iv = substr($data, 0, $iv_length);
        $encrypted = substr($data, $iv_length);

        return openssl_decrypt(
            $encrypted,
            'aes-256-cbc',
            $_ENV['PW_ENCRYPTION_KEY'],
            OPENSSL_RAW_DATA,
            $iv
        );
    }
}
