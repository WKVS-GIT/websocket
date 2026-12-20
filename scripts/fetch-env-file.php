<?php
use Dotenv\Dotenv;

function load_env_file($filename) {
    global $_ENV;
    $envFile = realpath(__DIR__ . '/../config/' . $filename);

    if ($envFile === false) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => "Environment file not found"
        ]);
        exit;
    }

    try {
        $envDir = dirname($envFile);

        $dotenv = Dotenv::createImmutable($envDir, $filename);

        $dotenv->load();
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => "Dotenv error"
        ]);
    }
}
