<?php

function parse_input_to_delete() {
    global $_DELETE;
    $_DELETE = [];

    if ($_SERVER['REQUEST_METHOD'] !== 'DELETE') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Method not allowed']);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($contentType, 'application/json') !== false) {
        $_DELETE = json_decode($rawInput, true) ?? [];
    } else {
        parse_str($rawInput, $_DELETE);
    }
}