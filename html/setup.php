<?php

use Dotenv\Dotenv;

$baseDir = $_SERVER["DOCUMENT_ROOT"];

$lock_file = $baseDir . "/../config/setup.lock";

if (file_exists($lock_file)) {;
    require $baseDir . "/error-pages/400.html";
    exit;
}

require_once $baseDir . "/../scripts/session_functions.php";

ini_wkvs_session(false);

$is_authenticated = $_SESSION["root_authenticated"] ?? false;

if (!$is_authenticated) {
    require_once $baseDir . '/../scripts/rate-limiter/rate-limiter.php';

    $limiter = new TokenBucket(
        redis: $redis,
        capacity: 6,
        refillRate: 2,
        refillInterval: 20.0
    );

    $result = $limiter->allow('RATE_LIMITER:TYPE:setup:IP:'. $_SERVER['REMOTE_ADDR']);

    if (!$result['allowed']) {
        http_response_code(429);
        include $baseDir . "/error-pages/429.html";
        exit;
    }
}

require $baseDir . "/../scripts/db/db-functions.php";

function checkRootPassword(
    #[\SensitiveParameter] string $user_password,
    string $baseDir,
) {
    require $baseDir . "/../composer/vendor/autoload.php";

    $envFile = realpath($baseDir . "/../config/.env.root.setup");

    if ($envFile === false) {
        http_response_code(500);
        echo json_encode([
            "success" => false,
            "message" => "Environment file not found",
        ]);
        exit();
    }

    try {
        $envDir = dirname($envFile);

        $dotenv = Dotenv::createImmutable($envDir, ".env.root.setup");

        $dotenv->load();
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode([
            "success" => false,
            "message" => "Dotenv error",
        ]);
    }

    if (!isset($_ENV["HASHED_PASSWORD"])) {
        return false;
    }

    $pw_match = password_verify($user_password, $_ENV["HASHED_PASSWORD"]);

    if ($pw_match) {
        $_SESSION["root_authenticated"] = true;
        header("Location: /setup.php");
        exit;
    }

    return $pw_match;
}

class submit_setup
{
    public const MIN_PASSWORD_LENGTH = 8;

    private string $base_dir;
    private mysqli $db_conn;
    private int $min_password_length = self::MIN_PASSWORD_LENGTH;
    private array $post_data;
    private bool $status = false;
    private string $error_msg;

    function __construct(private string $baseDir) {
        $this->base_dir = $baseDir;
        $this->db_connect();
    }

    public function submit(array $raw_post_data): void
    {
        try {
            $this->fetch_submit_data($raw_post_data);
            $this->submit_data_to_db();
            $this->make_lockfile();

            $this->status = true;

        } catch (RuntimeException $e) {
            $this->safe_rollback();
            $this->status = false;
            $this->error_msg = $e->getMessage();
            return;
        } catch (Throwable $e) {
            $this->safe_rollback();
            $this->status = false;
            $this->error_msg = $e->getMessage();
            return;
        }
    }

    private function safe_rollback(): void {
        if (isset($this->db_conn) && $this->db_conn) {
            @$this->db_conn->rollback();
        }
    }

    public function get_status(): bool {
        return $this->status;
    }

    public function get_error(): string {
        return $this->error_msg;
    }

    private function db_connect(): void
    {
        $envFile = realpath($this->base_dir . "/../config/.env.db-wkvs-user");

        if ($envFile === false) {
            throw new RuntimeException("Datei für Datenbankzugang existiert nicht");
        }

        try {
            $envDir = dirname($envFile);

            $dotenv = Dotenv::createImmutable($envDir, ".env.db-wkvs-user");

            $dotenv->load();
        } catch (Throwable $e) {
            throw new RuntimeException("Fehler beim Lesen des Datenbankzuganges");
        }

        if (
            !isset($_ENV["DB_HOST"]) ||
            !isset($_ENV["DB_NAME"]) ||
            !isset($_ENV["DB_USER"]) ||
            !isset($_ENV["DB_PASSWORD"]) ||
            !isset($_ENV["DB_PORT"])
        ) {
            throw new RuntimeException("Datenbankzugang nicht möglich: Korrumpiertes .env-File");
        }

        $this->db_conn = @new mysqli(
            $_ENV["DB_HOST"],
            $_ENV["DB_USER"],
            $_ENV["DB_PASSWORD"],
            $_ENV["DB_NAME"],
            $_ENV["DB_PORT"],
        );
        if ($this->db_conn->connect_error) {
            throw new RuntimeException("Datenbankzugang nicht möglich: Verbindung nicht möglich");
        }

        $this->db_conn->set_charset("utf8");
    }

    private function fetch_submit_data(array $raw_post_data): void
    {
        $vereine = [];
        foreach ((array)($raw_post_data["setup_field_vereine"] ?? []) as $vereinName) {
            $vereinName = trim(htmlspecialchars((string)$vereinName));
            if ($vereinName === "") continue;
            $vereine[mb_strtolower($vereinName)] = $vereinName;
        }

        $this->post_data = [
            "ws_name" => trim((string)($raw_post_data["setup_field_ws_name"] ?? "")),
            "admin_username" => trim((string)($raw_post_data["setup_field_username"] ?? "")),
            "admin_password_1" => trim((string)($raw_post_data["setup_field_passwort_1"] ?? "")),
            "admin_password_2" => trim((string)($raw_post_data["setup_field_passwort_2"] ?? "")),
        ];
    }

    private function create_admin_user(): void
    {
        $this->check_passwords();

        $user = 9999;
        $login_active = 1;
        $is_admin = 1;
        $server_id = 0;

        $plain_password = $this->post_data['admin_password_1'];

        $hashed_password = password_hash($plain_password, PASSWORD_ARGON2ID);

        $stmt = $this->db_conn->prepare("INSERT INTO `users`
            (username, password_hash, server_id, is_admin, edited_by, login_active)
            VALUES (?, ?, ?, ?, ?, ?)");

        if (!$stmt) {
            throw new RuntimeException("Datenbankfehler beim Erstellen des Admin-Benutzers. (prepare)");
        }

        $stmt->bind_param(
            "ssiiii",
            $this->post_data["admin_username"],
            $hashed_password,
            $server_id,
            $is_admin,
            $user,
            $login_active
        );
        if (!$stmt->execute()) {
            throw new RuntimeException("Datenbankfehler beim Erstellen des Admin-Benutzers. (execute)");
        }
    }

    private function check_passwords(): void
    {
        if ($this->post_data["admin_password_1"] !== $this->post_data["admin_password_2"]) {
            throw new RuntimeException("Die angegebenen Passwörter sind unterschiedlich");
        }
        if (strlen($this->post_data["admin_password_1"]) < $this->min_password_length) {
            throw new RuntimeException("Das Passwort muss mindestens " . $this->min_password_length . " Zeichen enthalten");
        }
    }

    private function submit_data_to_db(): array
    {
        $this->db_conn->begin_transaction();

        $variables = [
            "ws_name" => $this->post_data["ws_name"]
        ];

        try {
            $this->create_admin_user();

            foreach ($variables as $key => $val) {
                db_update_variable($this->db_conn, 'variables', [$key, $val]);
            }

            $this->db_conn->commit();
            return ["success" => true];
        } catch (mysqli_sql_exception $e) {
            $this->db_conn->rollback();
            throw new RuntimeException("Fehler beim Speichern in der Datenbank" . $e);
        }
    }

    private function make_lockfile(): void
    {
        $configDir = realpath($this->base_dir . "/../config");

        if ($configDir === false) {
            $configDir = $this->base_dir . "/../config";
        }

        if (!is_dir($configDir)) {
            if (!mkdir($configDir, 0755, true) && !is_dir($configDir)) {
                throw new RuntimeException("Das Konfigurationsverzeichnis konnte nicht erstellt werden.");
            }
        }

        $lockFile = $configDir . "/setup.lock";

        $lockData = json_encode([
            "locked_at" => date("Y-m-d H:i:s"),
            "status" => "setup_completed"
        ], JSON_PRETTY_PRINT);

        if (file_put_contents($lockFile, $lockData) === false) {
            throw new RuntimeException("Die Sperrdatei (Lockfile) konnte nicht erstellt werden.");
        }
    }
}

if (isset($_POST["submit_root_password"])) {
    $pw_match = checkRootPassword($_POST["submit_root_password"], $baseDir);
}

$error_message = '';

if (isset($_POST["submit_config"])) {
    $submitter = new submit_setup($baseDir);
    $submitter->submit($_POST);
    if ($submitter->get_status()) {
        header("Location: /");
        exit;
    }
    $error_message = $submitter->get_error();
}

$is_https = isset($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] != "off";
?>

<!DOCTYPE html>
<html lang="de">

<head>
  <meta charset="utf-8">
  <title>Setup</title>
  <link rel="icon" type="svg" href="/files/icon.svg">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link href="/files/fonts/fonts.css" rel="stylesheet">
  <script src="/files/js/jquery/jquery-3.7.1.min.js"></script>
  <script src="/files/js/custom-msg-display.js"></script>
  <link rel="stylesheet" href="/files/css/custom-msg-display.css">

  <style>
    /* Global layout & typography */
    body {
      font-family: sans-serif;
    }

    .bg-section {
      display: flex;
      justify-content: center;
      align-items: center;
      min-height: 80vh;
      box-sizing: border-box;
    }

    /* Cards & Containers */
    .setup-card {
      width: 100%;
      max-width: 360px;
      padding: 24px;
      background-color: #ffffff;
      border: 1px solid #cccccc;
      border-radius: 4px;
      box-sizing: border-box;
    }

    .setup-card-wide {
      width: 100%;
      max-width: 700px;
      padding: 24px;
      background-color: #ffffff;
      border: 1px solid #cccccc;
      border-radius: 4px;
      box-sizing: border-box;
      text-align: center;
      display: flex;
      flex-direction: column;
      align-items: center;
      gap: 16px;
    }

    .setup-box {
      width: 90%;
      padding: 10px;
      text-align: left;
      background-color: #f9f9f9;
      border: 1px solid #cccccc;
      border-radius: 4px;
      box-sizing: border-box;
      font-size: 14px;
      color: #333333;
      display: flex;
      flex-direction: column;
      gap: 12px;
    }

    .header-center {
      width: 100%;
      text-align: center;
      display: flex;
      flex-direction: column;
      align-items: center;
    }

    /* Typography & Headings */
    .title-main {
      font-size: 20px;
      font-weight: 600;
      color: #333333;
      margin: 0 0 8px 0;
      text-align: center;
    }

    .title-sub {
      font-size: 20px;
      font-weight: 600;
      color: #333333;
      margin: 0 0 8px 0;
    }

    .heading-section {
      font-size: 16px;
      font-weight: 600;
      color: #333333;
      margin: 0 0 4px 0;
    }

    .text-desc {
      color: #666666;
      font-size: 14px;
      margin: 0 0 16px 0;
    }

    .text-desc-inline {
      color: #666666;
      font-size: 14px;
      margin: 0;
    }

    .text-margin-sm {
      margin: 4px 0;
    }

    /* Alerts */
    .alert-error {
      padding: 8px;
      margin-bottom: 16px;
      background-color: #fce8e6;
      border: 1px solid #f5c2c7;
      color: #c53929;
      border-radius: 4px;
      font-size: 14px;
      text-align: center;
    }

    /* Form Elements */
    .form-group {
      margin-bottom: 16px;
    }

    .form-label {
      display: block;
      font-size: 14px;
      color: #666666;
      margin-bottom: 6px;
    }

    .form-input {
      width: 100%;
      padding: 8px 10px;
      font-size: 14px;
      border: 1px solid #cccccc;
      border-radius: 4px;
      box-sizing: border-box;
      outline: none;
    }

    .form-input-mt {
      width: 100%;
      padding: 8px 10px;
      font-size: 14px;
      border: 1px solid #cccccc;
      border-radius: 4px;
      box-sizing: border-box;
      outline: none;
      margin-top: 6px;
    }

    .form-input.field-invalid,
    .form-input-mt.field-invalid,
    #importPresetInput.field-invalid {
      border-color: #c53929;
      background-color: #fce8e6;
    }

    .verein-row {
      position: relative;
      display: flex;
      align-items: center;
    }

    .verein-row .form-input-mt {
      padding-right: 38px;
    }

    .btn-remove-verein {
      position: absolute;
      right: 10px;
      top: calc(50% + 3px);
      transform: translateY(-50%);
      background: none;
      border: none;
      cursor: pointer;
      padding: 4px;
      line-height: 0;
      color: #666666;
    }

    .btn-remove-verein:hover {
      color: #c53929;
    }

    .btn-primary {
      width: 100%;
      padding: 10px;
      background-color: #0066cc;
      color: #ffffff;
      border: none;
      border-radius: 4px;
      font-size: 14px;
      font-weight: 600;
      cursor: pointer;
    }

    /* Checkbox & Toggles */
    .checkbox {
      display: flex;
      align-items: center;
      justify-content: center;
      width: max-content;
      cursor: pointer;
      user-select: none;
    }

    .checkbox input {
      position: absolute;
      width: 1px;
      height: 1px;
      opacity: 0;
      pointer-events: none;
    }

    .checkbox-ui {
      position: relative;
      display: inline-flex;
      width: 42px;
      height: 24px;
      flex: 0 0 auto;
      background: #fff;
      border: 1px solid color-mix(in srgb, #fff 80%, #000);
      border-radius: 999px;
      transition:
        background-color 180ms ease,
        border-color 180ms ease,
        box-shadow 180ms ease;
    }

    .checkbox-ui::after {
      content: "";
      position: absolute;
      top: 50%;
      left: 3px;
      width: 18px;
      height: 18px;
      background: #fff;
      border-radius: 50%;
      box-shadow: 0 2px 7px rgba(15, 23, 42, 0.22);
      transform: translateY(-50%);
      transition: transform 180ms ease;
    }

    .checkbox input:checked+.checkbox-ui {
      background: #0066cc;
      border-color: #0066cc;
    }

    .checkbox input:checked+.checkbox-ui::after {
      transform: translate(18px, -50%);
    }

    .checkbox-label-style {
      display: flex;
      gap: 6px;
      font-size: 14px;
      color: #666666;
      margin-bottom: 6px;
    }

    .label-warning {
      color: #eb0000;
      font-size: 10px;
    }

    .toggle-pw {
      position: relative;
      display: flex;
      align-items: center;
    }

    .toggle-pw button {
      position: absolute;
      right: 10px;
      background: none;
      border: none;
      cursor: pointer;
      padding: 0;
      top: 11px;
    }

    .hidden {
      display: none !important;
    }
  </style>
</head>

<body>

  <div class="bg-section">
    <?php if (!$is_authenticated): ?>
      <div class="setup-card">
        <h2 class="title-main">Setup Anmeldung</h2>
        <p class="text-desc">Bitte geben sie hier das Passwort ein, welches sie im Instalationsskript erhalten haben.</p>

        <?php if (isset($pw_match) && !$pw_match): ?>
          <div class="alert-error">
            Passwort inkorrekt.
          </div>
        <?php endif; ?>
        <form method="POST" action="">
          <div class="form-group">
            <label for="submit_root_password" class="form-label">Root Passwort</label>
            <input type="password" name="submit_root_password" id="submit_root_password" required class="form-input">
          </div>
          <button type="submit" class="btn-primary">
            Login
          </button>
        </form>
      </div>
    <?php else: ?>

        <form method="POST" id="config-form" action="" enctype="multipart/form-data">
          <div class="setup-card-wide">
            <div class="header-center">
              <h2 class="title-sub">Setup</h2>
              <p class="text-desc-inline">Im folgenden werden grundlegende Einstellungen für diese Installation des WebSockets für WKVS vorgenommen</p>
            </div>

            <!-- Wettkampf Section -->
            <div class="setup-box">
              <h4 class="heading-section">WebSocket</h4>
              <label for="setup_field_wk_name" class="form-label">Name der Webseite<br>
                <input type="text" name="setup_field_wk_name" id="setup_field"
                       value="<?= htmlspecialchars($_POST['setup_field_ws_name'] ?? '') ?>"
                       required class="form-input-mt">
              </label>
            </div>

            <!-- Administrator Section -->
            <div id="configAdminDiv" class="setup-box">
              <h4 class="heading-section">Administrator erstellen</h4>
              <?php if (!$is_https): ?>
                <span class="label-warning">Die aktuelle Verbindung nutzt das unverschlüsselte http-Protokoll. Alle angegebenen Daten können bei der Übermittlung durch Dritte im Klartext ausgelesen werden.<br>! Nutzen Sie http nur in lokalen Netzwerken mit entsprechender Firewall !</span>
              <?php endif; ?>
              <label for="setup_field_username" class="form-label">Benutzername<br>
                <input type="text" name="setup_field_username" id="setup_field_username"
                       value="<?= htmlspecialchars($_POST['setup_field_username'] ?? '') ?>"
                       required class="form-input-mt" autocomplete="username">
              </label>
              <label for="setup_field_passwort_1" class="form-label">Passwort<br>
                <div class="toggle-pw">
                  <input type="password" name="setup_field_passwort_1" id="setup_field_passwort_1" required class="form-input-mt" autocomplete="new-password">
                  <button type="button" class="togglePassword">
                    <svg id="eyeIcon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                        <circle cx="12" cy="12" r="3"/>
                    </svg>
                  </button>
                </div>
              </label>
              <label for="setup_field_passwort_2" class="form-label">Passwort wiederholen<br>
                <div class="toggle-pw">
                    <input type="password" name="setup_field_passwort_2" id="setup_field_passwort_2" required class="form-input-mt" autocomplete="new-password">
                    <button type="button" class="togglePassword">
                        <svg id="eyeIcon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                            <circle cx="12" cy="12" r="3"/>
                        </svg>
                    </button>
                </div>
              </label>
            </div>

            <!-- Error Message Display -->
            <?php if (!empty($error_message)): ?>
              <div class="setup-box">
                <span class="label-warning"><?= htmlspecialchars($error_message) ?></span>
              </div>
            <?php endif; ?>

            <!-- Submit Button -->
            <div class="setup-box">
              <button type="submit" class="btn-primary" id="submit-config" name="submit_config">Konfiguration abschliessen</button>
            </div>
          </div>
        </form>
      <script>

        const minPasswordLength = <?= submit_setup::MIN_PASSWORD_LENGTH ?>;

        function isFieldValid($field) {
          const val = ($field.val() || "").trim();

          if (val === "") return false;

          if ($field.attr('id') === 'setup_field_passwort_1') {
            if (val.length < minPasswordLength) return false;
          }

          if ($field.attr('id') === 'setup_field_passwort_2') {
            if (val !== $("#setup_field_passwort_1").val().trim()) return false;
          }

          if ($field.attr('id') === 'setup_field_rechnungenIban') {
            if (val.replace(/\s+/g, "").length < 12) return false;
          }

          return true;
        }

        function validateField($field) {
          const valid = isFieldValid($field);
          $field.toggleClass('field-invalid', !valid);
          return valid;
        }

        function validateForm() {
          let allValid = true;
          let hasEmpty = false;
          let hasShortPw = false;

          $('#config-form').find('input[required]').each(function() {
            const $field = $(this);

            if (!validateField($field)) {
              allValid = false;
              if (($field.val() || "").trim() === "") hasEmpty = true;
              else if ($field.attr('id') === 'setup_field_passwort_1') hasShortPw = true;
            }
          });

          if (!allValid) {
            const msg = hasEmpty
              ? "Bitte füllen Sie alle Felder aus."
              : (hasShortPw
                ? `Das Passwort muss mindestens ${minPasswordLength} Zeichen enthalten.`
                : "Die angegebenen Passwörter sind unterschiedlich");
            displayMsg(0, msg);
            return false;
          }

          return true;
        }

        // Live-Highlight: Felder werden bereits bei Eingabe validiert
        $('#config-form').on('input change', 'input[required]', function() {
          const $field = $(this);

          if (!validateField($field)) return;

          // Das zweite Passwort hängt vom ersten ab und wird mit-geprüft
          if ($field.attr('id') === 'setup_field_passwort_1') {
            validateField($("#setup_field_passwort_2"));
          }
        });

        $('#submit-config').on('click', async function (e) {
          e.preventDefault();

          const $form = $('#config-form');

          if (!validateForm()) return;

          if ($('input[name="submit_config"]').length === 0) {
              $form.append('<input type="hidden" name="submit_config" value="1">');
          }

          $form.submit();
        });

        $('.togglePassword').on('click', function() {
          const passwordInput = $(this).siblings('input[type="password"], input[type="text"]');
          const eyeIcon = $(this).find('#eyeIcon');

          const type = passwordInput.attr('type') === 'password' ? 'text' : 'password';
          passwordInput.attr('type', type);

          if (type === 'password') {
            eyeIcon.html('<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>');
          } else {
            eyeIcon.html('<path d="M17.94 17.94L6.06 6.06"/><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>');
          }
        });
      </script>
    <?php endif; ?>
  </div>
</body>

</html>
