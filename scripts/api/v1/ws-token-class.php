<?php

declare(strict_types=1);

final class WsTokenVerifierV1
{
    private Redis $redis;
    private mysqli $db;
    private string $baseDir;
    private string $encryptionKeyB64;
    private int $maxSkewSeconds;
    private int $nonceTtlSeconds;
    private array $allowedReadAccesstype = ['display', 'audio', 'rankLive', 'wkvs-discovery'];
    private array $allowedWkLeitungAccess = ['displaycontrol', 'einstellungen'];

    public function __construct(
        Redis $redis,
        mysqli $db,
        string $baseDir,
        int $maxSkewSeconds = 30,
        int $nonceTtlSeconds = 70
    ) {
        $this->redis = $redis;
        $this->db = $db;
        $this->baseDir = rtrim($baseDir, '/\\');
        $this->encryptionKeyB64 = $this->loadEncryptionKeyFromEnv();
        $this->maxSkewSeconds = max(1, $maxSkewSeconds);
        $this->nonceTtlSeconds = max($this->maxSkewSeconds * 2 + 10, $nonceTtlSeconds);
    }

    /**
     * Verifies a signed token request and issues a short-lived WebSocket token in Redis.
     *
     * @param array<string, mixed> $requestData
     * @return array{access_token: string, expires_in: int, permission: array<string, mixed>}
     */
    public function verifyAndIssueToken(array $requestData): array
    {
        $accesstype = trim((string) ($requestData['accesstype'] ?? ''));
        $access = trim((string) ($requestData['access'] ?? ''));
        $serverIdRaw = $requestData['server-id'] ?? '';
        $authenticatedFlag = $this->normalizeBoolFlag($requestData['authenticated'] ?? false);
        $timestampRaw = $requestData['timestamp'] ?? null;
        $nonce = trim((string) ($requestData['nonce'] ?? ''));
        $signature = trim((string) ($requestData['signature'] ?? ''));

        if ($accesstype === '' || $access === '' || $nonce === '' || $signature === '') {
            throw new InvalidArgumentException('Missing required request fields.');
        }

        if (filter_var($serverIdRaw, FILTER_VALIDATE_INT) === false) {
            throw new InvalidArgumentException('Invalid server ID format.');
        }
        $serverIdInt = (int) $serverIdRaw;

        if ($serverIdInt < 0 || $serverIdInt > 1000000) {
            throw new DomainException('Server ID out of allowed range.');
        }
        $serverId = (string) $serverIdInt;

        if (!ctype_digit((string) $timestampRaw)) {
            throw new InvalidArgumentException('Invalid timestamp format.');
        }
        $timestamp = (int) $timestampRaw;

        // 1. Check timestamp window first so expired requests never touch Redis
        $now = time();
        if (abs($now - $timestamp) > $this->maxSkewSeconds) {
            throw new DomainException('Request timestamp outside allowed window.');
        }

        // 2. Reject replayed nonces atomically in Redis (1 round-trip)
        $nonceKey = sprintf('hmac:ws:nonce:%s:%s', $serverId, $nonce);
        $isNewNonce = $this->redis->set($nonceKey, '1', ['nx', 'ex' => $this->nonceTtlSeconds]);
        if ($isNewNonce !== true) {
            throw new DomainException('Duplicate nonce (replay rejected).');
        }

        // 3. Fetch & decrypt server HMAC key, then verify signature in constant time
        $hmacCleartextKey = $this->fetchHmacKey($serverIdInt);

        try {
            $payload = implode('|', [
                $accesstype,
                $access,
                $serverId,
                $authenticatedFlag ? '1' : '0',
                (string) $timestamp,
                $nonce,
            ]);

            // throw new DomainException($hmacCleartextKey);

            $expectedSignature = hash_hmac('sha256', $payload, $hmacCleartextKey);

            if (!hash_equals($expectedSignature, $signature)) {
                throw new DomainException('Invalid HMAC signature.');
            }
        } finally {
            sodium_memzero($hmacCleartextKey);
        }

        // 4. Validate requested permission scope
        $permission = $this->resolvePermission($accesstype, $access, $serverId, $authenticatedFlag);

        // 5. Store short-lived WebSocket session token in Redis
        $ttlSeconds = $permission['authenticated'] ? 10 : 30;
        $wsToken = bin2hex(random_bytes(16));
        $redisKey = 'ws:token:' . $wsToken;

        $stored = $this->redis->set(
            $redisKey,
            json_encode($permission, JSON_THROW_ON_ERROR),
            ['nx', 'ex' => $ttlSeconds]
        );

        if ($stored !== true) {
            throw new RuntimeException('Failed to store WebSocket token in Redis.');
        }

        return [
            'access_token' => $wsToken,
            'expires_in' => $ttlSeconds
        ];
    }

    private function loadEncryptionKeyFromEnv(): string
    {
        require_once $this->baseDir . '/../scripts/fetch-env-file.php';
        load_env_file('.env.pw-encryption-key');

        $key = $_ENV['PW_ENCRYPTION_KEY'] ?? '';
        if (!is_string($key) || $key === '') {
            throw new RuntimeException('PW_ENCRYPTION_KEY not found in environment.');
        }

        return $key;
    }

    private function fetchHmacKey(int $serverId): string
    {
        $cacheKey = "HMAC-WEBSOCKET-KEY:{$serverId}";
        $cached = $this->redis->get($cacheKey);

        if (is_string($cached) && $cached !== '') {
            return $this->decryptSecret($cached, $this->encryptionKeyB64);
        }

        $stmt = $this->db->prepare('SELECT `hmac_key` FROM `hmac_keys` WHERE `server_id` = ? LIMIT 1');
        if ($stmt === false) {
            throw new RuntimeException('Failed to prepare HMAC key query.');
        }

        $stmt->bind_param('i', $serverId);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $stmt->close();

        $encryptedKey = $row['hmac_key'] ?? '';
        if (!is_string($encryptedKey) || $encryptedKey === '') {
            throw new InvalidArgumentException("Dieser Server existiert nicht");
        }

        $this->redis->set($cacheKey, $encryptedKey, ['ex' => 300]);

        return $this->decryptSecret($encryptedKey, $this->encryptionKeyB64);
    }

    private function decryptSecret(string $encodedPayload, #[\SensitiveParameter] string $b64Key): string
    {
        $key = function_exists('getSecretboxKey')
            ? getSecretboxKey($b64Key)
            : $this->decodeSecretboxKey($b64Key);

        $decoded = base64_decode($encodedPayload, true);
        if (
            $decoded === false
            || strlen($decoded) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES
        ) {
            sodium_memzero($key);
            throw new RuntimeException('Invalid encrypted HMAC key payload.');
        }

        $nonce = substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        $plaintext = sodium_crypto_secretbox_open($cipher, $nonce, $key);
        sodium_memzero($key);

        if ($plaintext === false) {
            throw new RuntimeException('Failed to decrypt HMAC key.');
        }

        return $plaintext;
    }

    private function decodeSecretboxKey(#[\SensitiveParameter] string $b64Key): string
    {
        $raw = base64_decode($b64Key, true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('Invalid secretbox encryption key.');
        }

        return $raw;
    }

    private function normalizeBoolFlag(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        $str = strtolower(trim((string) $value));
        return in_array($str, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * @return array{type: string, access: string, wk_id: string, authenticated: bool}
     */
    private function resolvePermission(
        string $accesstype,
        string $access,
        string $serverId,
        bool $authenticatedFlag
    ): array {
        if ($accesstype === 'kampfrichter') {
            if (!$authenticatedFlag) {
                throw new DomainException('Unauthenticated kampfrichter request.');
            }
            return [
                'type' => 'kampfrichter',
                'access' => $access,
                'server_id' => $serverId,
                'authenticated' => true,
            ];
        }

        if ($accesstype === 'wk_leitung') {
            if (!$authenticatedFlag || !in_array($access, $this->allowedWkLeitungAccess, true)) {
                throw new DomainException('Unauthorized wk_leitung scope.');
            }
            return [
                'type' => 'wk_leitung',
                'access' => $access,
                'server_id' => $serverId,
                'authenticated' => true,
            ];
        }

        if (!in_array($accesstype, $this->allowedReadAccesstype, true)) {
            throw new DomainException('Unsupported read access scope.');
        }

        return [
            'type' => $accesstype,
            'access' => $access,
            'server_id' => $serverId,
            'authenticated' => false,
        ];
    }
}
