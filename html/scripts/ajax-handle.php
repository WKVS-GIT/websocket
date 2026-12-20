<?php
header('Content-Type: application/json');

if (!isset($baseDir)) {
	$baseDir = $_SERVER['DOCUMENT_ROOT'];
}

require_once $baseDir . '/../scripts/session_functions.php';

ini_wkvs_session();

check_user_access(true);

verify_csrf();

require $baseDir . '/../scripts/db/db-verbindung-script.php';
require $baseDir . '/../scripts/db/db-functions.php';

class UserActions {

    private $db_conn;
    private array $post_data;
    private int $editor_id;
    private int $new_user_id;
    private bool $is_link = true;
    private int $server_id;

    public function __construct(mysqli $mysqli) {
        $this->db_conn = $mysqli;
        $this->editor_id = (int) ($_SESSION['user_id'] ?? 0);
    }

    public function handle(array $post_data) : array {
        try {
            $this->db_conn->begin_transaction();
            $this->post_data = $post_data;

            $operation = trim($this->post_data['operation'] ?? '');
            $this->is_link = trim($this->post_data['userCreateType'] ?? '') === "link";
            $this->server_id = (int) ($this->post_data['serverId'] ?? 0);

            if (!in_array($operation, ['new', 'delete'])) {
                throw new Exception("Ungültige Operation");
            }

            $this->check_input($operation === 'new');

            if ($operation === 'new') {
                $this->create_server();
                $this->create_user();
                $otl = [];
                if ($this->is_link) {
                    $otl = $this->create_otl();
                }
                $this->db_conn->commit();
                return array_merge(['success' => true], $otl, ["userId" => $this->new_user_id]);
            }

            if ($operation === 'delete') {
                $this->delete_server();
                $this->db_conn->commit();
                return ['success' => true];
            }

            $this->db_conn->commit();
            return ['success' => true];
        } catch (Throwable $e) {
            $this->db_conn->rollback();
            return [
                'success' => false,
                'message' => $e->getMessage()
            ];
        }
    }

    private function check_input(bool $new = false): void {
        if ($this->server_id <= 0 || $this->server_id > 99999999) {
            throw new Exception("Server-ID nicht 8-Stellig");
        }

        if (!$new) return;

        if (empty(trim($this->post_data['serverName'] ?? ''))) {
            throw new Exception("Keinen Server Namen angegeben");
        }

        $allowed_user_create_types = ["link", "admin"];

        $user_create_type = trim($this->post_data['userCreateType'] ?? '');

        if (!in_array($user_create_type, $allowed_user_create_types, true)) {
            throw new Exception("Ungütige Konfigurationsoption des Benutzers");
        }

        if (!$this->is_link) {
            $username_new_user = trim($this->post_data['username'] ?? '');
            $plain_password_new_user = trim($this->post_data['password'] ?? '');

            if ($username_new_user === '' || strlen($plain_password_new_user) < 8) {
                throw new Exception("Ungültiger Benutzername oder Passwort zu kurz (mind. 8 Zeichen)");
            }
        }
    }

    private function create_server(): void {
        $server_name = trim($this->post_data['serverName'] ?? '');
        $res = db_insert($this->db_conn, 'external_servers', ["id" => $this->server_id, "name" => $server_name]);
        if ($res === false) {
            throw new Exception("Diese Server-ID existiert bereits");
        }
    }

    private function create_user(): void {
        if ($this->is_link) {
            $id_new_user = db_insert($this->db_conn, "users", [
                'server_id' => $this->server_id,
                'login_active' => 0,
                'edited_by' => $this->editor_id
            ]);
        } else {
            $username_new_user = trim($this->post_data['username'] ?? '');
            $plain_password_new_user = trim($this->post_data['password'] ?? '');

            $hash_password_new_user = password_hash($plain_password_new_user, PASSWORD_ARGON2ID);

            $id_new_user = db_insert($this->db_conn, "users", [
                'password_hash' => $hash_password_new_user,
                'username' => $username_new_user,
                'server_id' => $this->server_id,
                'login_active' => 1,
                'edited_by' => $this->editor_id
            ]);
        }

        if (!$id_new_user) {
            throw new Exception("Benutzer konnte nicht erstellt werden");
        }

        $this->new_user_id = (int) $id_new_user;
    }

    private function create_otl(): array {

        $expires_in_days = (int) ($this->post_data['expiresInDays'] ?? 0);

        if ($expires_in_days < 1 || $expires_in_days > 14) {
            throw new Exception("Ungültige Anzahl Tage bis Ablauf: ". $expires_in_days);
        }

        if (!db_check_var($this->db_conn, 'users', '`id` = ?', [$this->new_user_id])) {
            throw new Exception("Benutzer existiert nicht, Link konnte nicht erstellt werden");
        }

        $timestamp = strtotime('+'. $expires_in_days .' days');

        $link_expires_at = date("Y-m-d H:i:s", $timestamp);

            db_delete($this->db_conn, 'einmal_links', ['user_id' => $this->new_user_id]);
            $otl_id = db_insert($this->db_conn, 'einmal_links', ['user_id' => $this->new_user_id, 'type' => "create_profile", 'expires_at' => $link_expires_at]);

        if (!$otl_id) {
            throw new Exception("Fehler beim Erstellen des Link");
        }

        $url = db_get_var($this->db_conn, "SELECT `url` FROM `einmal_links` WHERE id = ? LIMIT 1", [$otl_id]);

        if (empty($url)) {
            throw new Exception("Fehler beim Abrufen des Link");
        }

        return ['url' => $url, 'link_expires_at' => $link_expires_at];
    }

    private function delete_server(): void {
        if ($this->server_id === 0) {
            throw new Exception("Pseudo-Server kann nicht gelöscht werden");
        }
        $deleted = db_delete($this->db_conn, 'external_servers', ['id' => $this->server_id]);
        if (!$deleted) {
            throw new Exception("Server konnte nicht gelöscht werden");
        }
    }
}

$userActions = new UserActions($mysqli);
$res = $userActions->handle($_POST);
http_response_code($res['success'] ? 200 : 500);
echo json_encode($res);
