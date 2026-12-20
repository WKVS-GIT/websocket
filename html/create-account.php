<?php

declare(strict_types=1);

$baseDir = $_SERVER['DOCUMENT_ROOT'];

require_once $baseDir . '/../scripts/rate-limiter/rate-limiter.php';

$limiter = new TokenBucket(
    redis: $redis,
    capacity: 3,
    refillRate: 1,
    refillInterval: 5.0
);

$clientIp = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
$result = $limiter->allow('RATE_LIMITER:TYPE:otl:IP:' . $clientIp);

if (!$result['allowed']) {
    http_response_code(429);
    include __DIR__ . '/error-pages/429.html';
    exit;
}

date_default_timezone_set('Europe/Zurich');
header('Referrer-Policy: no-referrer');

require_once $baseDir . '/../scripts/session_functions.php';
ini_wkvs_session(true);

$token = trim((string) ($_GET['one-time-token'] ?? ''));

if ($token === '') {
    http_response_code(400);
    include __DIR__ . '/../error-pages/400.html';
    exit;
}

require_once $baseDir . '/../scripts/db/db-functions.php';


final class OneTimeLoginService
{
    private string $baseDir;

    public function __construct(string $baseDir)
    {
        $this->baseDir = $baseDir;
    }

    private function openPrivilegedDb(): mysqli
    {
        try {
            global $mysqli;
            $_SESSION['access_granted_db_otl'] = true;
            $dbconnection = require $this->baseDir . '/../scripts/db/db-verbindung-script.php';
            $_SESSION['access_granted_db_otl'] = false;

            if (!($mysqli instanceof mysqli)) {
                throw new RuntimeException('Datenbankverbindung fehlgeschlagen.');
            }

            return $mysqli;
        } catch (Throwable $e) {
            $_SESSION['access_granted_db_otl'] = false;
            throw new RuntimeException('Datenbankverbindung fehlgeschlagen.', 0, $e);
        }
    }

    private function openGuestDb(): mysqli
    {
        try {
            global $guest;
            require $this->baseDir . '/../scripts/db/db-verbindung-script-guest.php';

            if (!($guest instanceof mysqli)) {
                throw new RuntimeException('Gast-Datenbankverbindung fehlgeschlagen.');
            }

            return $guest;
        } catch (Throwable $e) {
            throw new RuntimeException('Gast-Datenbankverbindung fehlgeschlagen.', 0, $e);
        }
    }

    /**
     * @return array{id: int, user_id: int, type: string}
     */
    public function fetchValidToken(string $token): array
    {
        $guest = $this->openGuestDb();
        $tableLinks = 'einmal_links';
        $now = date('Y-m-d H:i:s');

        try {
            $rows = db_select(
                $guest,
                $tableLinks,
                'id, user_id, `type`',
                'url = ? AND expires_at >= ?',
                [$token, $now]
            );
        } catch (Throwable $e) {
            $guest->close();
            throw new RuntimeException('Einmal-Link konnte nicht geprüft werden.', 0, $e);
        }

        $guest->close();

        if (!is_array($rows) || count($rows) !== 1) {
            throw new DomainException('Ungültiger oder abgelaufener Link.');
        }

        return [
            'id' => (int) $rows[0]['id'],
            'user_id' => (int) $rows[0]['user_id'],
            'type' => (string) $rows[0]['type'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchUserInfo(int $userId, string $mode): array
    {
        $guest = $this->openGuestDb();
        $tableUsers = 'users';

        try {
            if ($mode === 'pwreset') {
                $rows = db_select($guest, $tableUsers, 'id, username', 'id = ?', [$userId]);
            } elseif ($mode === 'create_profile') {
                $rows = db_select($guest, $tableUsers, 'id, username, password_hash', 'id = ?', [$userId]);
            } else {
                throw new InvalidArgumentException('Unbekannter Link-Typ.');
            }
        } catch (Throwable $e) {
            $guest->close();
            throw new RuntimeException('Benutzerdaten konnten nicht geladen werden.', 0, $e);
        }

        $guest->close();

        if (!is_array($rows) || count($rows) !== 1) {
            throw new DomainException('Ungültige Benutzerinformationen.');
        }

        return $rows[0];
    }

    private function processPasswordFromPost(): string
    {
        $password = trim((string) ($_POST['password1'] ?? ''));
        $passwordRepeat = trim((string) ($_POST['password2'] ?? ''));

        if ($password === '' || $passwordRepeat === '') {
            throw new InvalidArgumentException('Beide Passwortfelder müssen ausgefüllt sein.');
        }

        if ($password !== $passwordRepeat) {
            throw new InvalidArgumentException('Beide Passwörter müssen identisch sein.');
        }

        if (strlen($password) < 8) {
            throw new InvalidArgumentException('Das Passwort muss mindestens 8 Zeichen lang sein.');
        }

        $hash = password_hash($password, PASSWORD_ARGON2ID);
        if ($hash === false) {
            throw new RuntimeException('Passwort-Hash konnte nicht erstellt werden.');
        }

        return $hash;
    }

    public function completeLoginAndConsumeToken(int $userId, int $tokenDbId): never
    {
        $db = $this->openPrivilegedDb();
        $tableLinks = 'einmal_links';
        $tableUsers = 'users';

        try {
            $db->begin_transaction();

            $deleted = db_delete($db, $tableLinks, ['id' => $tokenDbId]);
            if ($deleted === false) {
                throw new RuntimeException('Einmal-Link konnte nicht entwertet werden.');
            }

            $serverId = db_get_var($db, "SELECT `server_id` FROM `{$tableUsers}` WHERE `id` = ?", [$userId]);

            $db->commit();
        } catch (Throwable $e) {
            try {
                $db->rollback();
            } catch (Throwable) {
                // Ignore rollback failure on broken connection
            }
            $db->close();
            throw new RuntimeException('Anmeldung konnte nicht abgeschlossen werden.', 0, $e);
        }

        $db->close();

        unset(
            $_SESSION['set_new_password_id_user'],
            $_SESSION['set_new_password_granted'],
            $_SESSION['set_new_user_id_user'],
            $_SESSION['set_new_user_granted'],
            $_SESSION['otl_dbid']
        );

        $_SESSION['access_granted'] = true;
        $_SESSION['user_id'] = $userId;
        $_SESSION['lockout_time'] = 0;
        $_SESSION['login_attempts'] = 0;
        $_SESSION['is_admin'] = false;
        $_SESSION['server_id'] = (int) $serverId;

        header('Location: /');
        exit;
    }

    public function resetPassword(int $userId, int $tokenDbId): never
    {
        if (
            empty($_SESSION['set_new_password_id_user']) ||
            empty($_SESSION['set_new_password_granted']) ||
            (int) $_SESSION['set_new_password_id_user'] !== $userId ||
            $_SESSION['set_new_password_granted'] !== true
        ) {
            http_response_code(403);
            exit('Zugriff verweigert.');
        }

        $passwordHash = $this->processPasswordFromPost();
        $db = $this->openPrivilegedDb();
        $tableUsers = 'users';
        $tableLinks = 'einmal_links';

        try {
            $db->begin_transaction();

            $updated = db_update(
                $db,
                $tableUsers,
                [
                    'password_hash' => $passwordHash,
                    'edited_by' => 'otlogin',
                ],
                ['id' => $userId]
            );
            if ($updated === false) {
                throw new RuntimeException('Passwort konnte nicht neu gesetzt werden.');
            }

            $deleted = db_delete($db, $tableLinks, ['id' => $tokenDbId]);
            if ($deleted === false) {
                throw new RuntimeException('Einmal-Link konnte nicht gelöscht werden.');
            }

            $serverId = db_get_var($db, "SELECT `server_id` FROM `{$tableUsers}` WHERE `id` = ?", [$userId]);

            $db->commit();
        } catch (Throwable $e) {
            try {
                $db->rollback();
            } catch (Throwable) {
                // Ignore rollback failure
            }
            $db->close();
            throw new RuntimeException('Passwort-Reset fehlgeschlagen.', 0, $e);
        }

        $db->close();

        unset(
            $_SESSION['set_new_password_id_user'],
            $_SESSION['set_new_password_granted'],
            $_SESSION['otl_dbid']
        );

        $_SESSION['access_granted'] = true;
        $_SESSION['user_id'] = $userId;
        $_SESSION['lockout_time'] = 0;
        $_SESSION['login_attempts'] = 0;
        $_SESSION['is_admin'] = false;
        $_SESSION['server_id'] = (int) $serverId;

        header('Location: /');
        exit;
    }

    public function createUserProfile(int $userId, int $tokenDbId): never
    {
        if (
            empty($_SESSION['set_new_user_id_user']) ||
            empty($_SESSION['set_new_user_granted']) ||
            (int) $_SESSION['set_new_user_id_user'] !== $userId ||
            $_SESSION['set_new_user_granted'] !== true
        ) {
            http_response_code(403);
            exit('Zugriff verweigert.');
        }

        $updateData = [
            'edited_by' => 'otlogin',
            'login_active' => 1,
        ];

        if (isset($_POST['password1']) || isset($_POST['password2'])) {
            $updateData['password_hash'] = $this->processPasswordFromPost();
        }

        if (isset($_POST['username'])) {
            $username = trim((string) $_POST['username']);
            if ($username === '') {
                throw new InvalidArgumentException('Bitte gib einen Benutzernamen ein.');
            }
            $updateData['username'] = $username;
        }

        $db = $this->openPrivilegedDb();
        $tableUsers = 'users';
        $tableLinks = 'einmal_links';

        try {
            $db->begin_transaction();

            $updated = db_update($db, $tableUsers, $updateData, ['id' => $userId]);
            if ($updated === false) {
                throw new RuntimeException('Benutzerprofil konnte nicht aktualisiert werden.');
            }

            $deleted = db_delete($db, $tableLinks, ['id' => $tokenDbId]);
            if ($deleted === false) {
                throw new RuntimeException('Einmal-Link konnte nicht gelöscht werden.');
            }

            $serverId = db_get_var($db, "SELECT `server_id` FROM `{$tableUsers}` WHERE `id` = ?", [$userId]);

            $db->commit();
        } catch (Throwable $e) {
            try {
                $db->rollback();
            } catch (Throwable) {
                // Ignore rollback failure
            }
            $db->close();
            throw new RuntimeException('Kontoerstellung fehlgeschlagen.', 0, $e);
        }

        $db->close();

        unset(
            $_SESSION['set_new_user_id_user'],
            $_SESSION['set_new_user_granted'],
            $_SESSION['otl_dbid']
        );

        $_SESSION['access_granted'] = true;
        $_SESSION['user_id'] = $userId;
        $_SESSION['lockout_time'] = 0;
        $_SESSION['login_attempts'] = 0;
        $_SESSION['is_admin'] = false;
        $_SESSION['server_id'] = (int) $serverId;

        header('Location: /intern/wk-leitung/logindata');
        exit;
    }
}

$service = new OneTimeLoginService($baseDir);
$error = '';
$hasUsername = true;
$hasName = true;
$iduser = 0;

try {
    $linkRecord = $service->fetchValidToken($token);
    $dbid = $linkRecord['id'];
    $iduser = $linkRecord['user_id'];
    $linkType = $linkRecord['type'];

    $_SESSION['otl_dbid'] = $dbid;

    if ($linkType === 'login') {
        $service->completeLoginAndConsumeToken($iduser, $dbid);
    }

    if ($linkType === 'pwreset') {
        $userinfo = $service->fetchUserInfo($iduser, 'pwreset');
        $_SESSION['set_new_password_id_user'] = $iduser;
        $_SESSION['set_new_password_granted'] = true;
        $hasUsername = true;
        $hasName = true;

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['setpasswordbtn'])) {
            $postedUserId = (int) ($_POST['user_id'] ?? 0);
            if ($postedUserId !== $iduser) {
                throw new InvalidArgumentException('Ungültige Benutzer-ID.');
            }
            $service->resetPassword($iduser, $dbid);
        }
    } elseif ($linkType === 'create_profile') {
        $userinfo = $service->fetchUserInfo($iduser, 'create_profile');
        $_SESSION['set_new_user_id_user'] = $iduser;
        $_SESSION['set_new_user_granted'] = true;
        $hasUsername = !empty($userinfo['username']);

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['setpasswordbtn'])) {
            $postedUserId = (int) ($_POST['user_id'] ?? 0);
            if ($postedUserId !== $iduser) {
                throw new InvalidArgumentException('Ungültige Benutzer-ID.');
            }
            $service->createUserProfile($iduser, $dbid);
        }
    } else {
        throw new DomainException('Unbekannter Link-Typ.');
    }
} catch (DomainException $e) {
    http_response_code(400);
    include $baseDir . '/error-pages/400.html';
    exit;
} catch (InvalidArgumentException $e) {
    $error = $e->getMessage();
} catch (Throwable $e) {
    http_response_code(500);
    $error = 'Ein interner Fehler ist aufgetreten. Bitte versuche es später erneut.'. $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" type="svg" href="/files/icon.svg">
    <title>Konto erstellen / Einmal-Login</title>

    <script src="/files/js/jquery/jquery-3.7.1.min.js"></script>
    <link rel="stylesheet" href="/files/css/login.css">
    <link href="/files/fonts/fonts.css" rel="stylesheet">

    <script src="/files/js/custom-msg-display.js"></script>
    <link rel="stylesheet" href="/intern/css/user.css">
</head>
<body class="login">
<section class="page-login">
    <div class="bg-picture-login">
        <img src="/files/bg-login.webp" alt="">
    </div>
    <div class="bg-login">
        <div class="bg-login-form">
            <h1>Konto einrichten</h1>
            <form method="post" class="login-form">
                <?php if (!$hasUsername): ?>
                    <label for="username">Benutzername</label><br>
                    <input type="text" class="access_username" name="username" id="username" placeholder="Benutzername" required><br>
                <?php endif; ?>
                <label for="password1">Neues Passwort eingeben</label><br>
                <div id="div_showpw" class="acess_first_pw">
                    <input type="password" class="access_passcode" name="password1" id="password1" placeholder="Passwort" minlength="8" required>
                    <button type="button" class="togglePassword" aria-label="Passwort anzeigen">
                        <svg class="eyeIcon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                            <circle cx="12" cy="12" r="3"/>
                        </svg>
                    </button>
                </div><br>
                <label for="password2">Neues Passwort wiederholen</label><br>
                <div id="div_showpw">
                    <input type="password" class="access_passcode" name="password2" id="password2" placeholder="Passwort" minlength="8" required>
                    <button type="button" class="togglePassword" aria-label="Passwort anzeigen">
                        <svg class="eyeIcon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                            <circle cx="12" cy="12" r="3"/>
                        </svg>
                    </button>
                </div>
                <input type="hidden" name="user_id" value="<?= (int) $iduser ?>">
                <input type="submit" name="setpasswordbtn" value="Konto aktivieren">
            </form>

            <?php if ($error !== ''): ?>
                <p style="color:red;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
        </div>
    </div>
</section>

<a class="seclog_home_link" href="/"><img src="/files/icon.svg" alt="Startseite"></a>

<script>
const toggleButtons = document.querySelectorAll('.togglePassword');

toggleButtons.forEach((el) => {
    el.addEventListener('click', () => {
        const passwordInput = el.parentElement.querySelector('input');
        const eyeIcon = el.querySelector('.eyeIcon');
        const type = passwordInput.getAttribute('type') === 'password' ? 'text' : 'password';
        passwordInput.setAttribute('type', type);

        if (type === 'password') {
            eyeIcon.innerHTML = '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>';
        } else {
            eyeIcon.innerHTML = '<path d="M17.94 17.94L6.06 6.06"/><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>';
        }
    });
});
</script>
</body>
</html>
