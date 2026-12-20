<?php
declare(strict_types=1);

$baseDir = $_SERVER['DOCUMENT_ROOT'];

header('Content-Type: application/json; charset=utf-8');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
        exit;
    }

    require $baseDir . '/../scripts/api/v1/ws-token-class.php';
    require $baseDir . '/../scripts/redis/connect-to-redis.php';
    require $baseDir . '/../scripts/db/db-verbindung-script-guest.php';
    require $baseDir . '/../scripts/db/db-functions.php';

    $redis = connectToRedisObject();

    $verifier = new WsTokenVerifierV1(
        redis: $redis,
        db: $guest,
        baseDir: $baseDir,
        maxSkewSeconds: 30,
        nonceTtlSeconds: 70
    );

    $issued = $verifier->verifyAndIssueToken(
        requestData: $_POST
    );

    http_response_code(200);
    echo json_encode([
        'access_token' => $issued['access_token'],
        'expires_in' => $issued['expires_in']
    ]);
} catch (InvalidArgumentException | DomainException $e) {
    http_response_code(403);
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('WS token verification error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Internal server error']);
}
