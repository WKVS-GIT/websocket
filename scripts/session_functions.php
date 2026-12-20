<?php

function deleteSession() {
    $_SESSION = array();

    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }

    session_destroy();
}

function ini_wkvs_session(bool $set_csrf = false, bool $regenerate = false) {

    if (session_status() === PHP_SESSION_NONE) {
        session_name('wkvs_websocket_cookie');

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);


        session_start();
    }

    if ($regenerate) {
        session_regenerate_id(true);
    }
    if ($set_csrf && !isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(64));
    }
}

function verify_csrf() {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = $_POST['csrf_token'] ?? '';
        if (!hash_equals($_SESSION['csrf_token'], $token)) {
            http_response_code(403);
            die("Access Denied: Invalid CSRF Token.");
        }
    } else {
        http_response_code(405);
        die("Access Denied: Invalid Request Type.");
    }
}

function verify_delete_csrf($_DELETE) {
    if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
        $token = $_DELETE['csrf_token'] ?? '';
        if (!hash_equals($_SESSION['csrf_token'], $token)) {
            http_response_code(403);
            die("Access Denied: Invalid CSRF Token.");
        }
    } else {
        http_response_code(405);
        die("Access Denied: Invalid Request Type.");
    }
}

function check_user_access(bool $needs_admin, bool $return = false, bool $display = false) {

    $is_admin = $needs_admin ? (bool) $_SESSION["is_admin"] ?? false : true;
    $accessKey = "access_granted";
    $idKey = "user_id";

    $hasAccess = (bool) ($_SESSION[$accessKey] ?? false);
    $hasValidId = isset($_SESSION[$idKey]) && intval($_SESSION[$idKey]) > 0;

    if (!$hasAccess || !$hasValidId || !$is_admin) {
        if ($return) {
            return false;
        } else {
            if ($display) {
                http_response_code(401);
                include __DIR__ . "/../html/error-pages/400.html";
                exit;
            } else {
                http_response_code(401);
                die("Access Denied");
            }
        }
    }

    if ($return) {
        return true;
    }
}
