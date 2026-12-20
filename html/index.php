<?php

$baseDir = $_SERVER['DOCUMENT_ROOT'];

require_once $baseDir . '/../scripts/session_functions.php';

ini_wkvs_session(true);

$csrf_token = $_SESSION['csrf_token'] ?? '';

if (!check_user_access(false, true)) {
    require $baseDir . '/../scripts/login/login.php';
    exit;
}

if (isset($_POST['abmelden'])) {
    deleteSession();
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

$is_admin = check_user_access(true, true);

require_once $baseDir . '/../scripts/db/db-functions.php';

require $baseDir . '/../scripts/db/db-verbindung-script.php';

$current_server_id = (int) ($_SESSION['server_id'] ?? 0);
$current_user_id = (int) ($_SESSION['user_id'] ?? 0);

if ($is_admin) {
    $stmt = $mysqli->prepare("
        SELECT
            es.id AS server_id,
            (hk.hmac_key IS NOT NULL AND hk.hmac_key <> '' AND hk.hmac_key <> '0') AS has_valid_key,
            hk.created_at AS key_created_at,
            u.username,
            u.login_active,
            es.name AS server_name
        FROM external_servers AS es
        LEFT JOIN users AS u
            ON u.server_id = es.id
        LEFT JOIN hmac_keys AS hk
            ON hk.server_id = es.id
        WHERE es.`id` != 0
        ORDER BY es.id ASC
    ");
    $stmt->execute();
} else {
    $stmt = $mysqli->prepare("
        SELECT
            es.id AS server_id,
            (hk.hmac_key IS NOT NULL AND hk.hmac_key <> '' AND hk.hmac_key <> '0') AS has_valid_key,
            hk.created_at AS key_created_at,
            u.username,
            u.login_active,
            es.name AS server_name
        FROM external_servers AS es
        LEFT JOIN users AS u
            ON u.server_id = es.id
        LEFT JOIN hmac_keys AS hk
            ON hk.server_id = es.id
        WHERE es.`id` != 0
          AND (es.id = ? OR u.id = ?)
        ORDER BY es.id ASC
    ");
    $stmt->bind_param("ii", $current_server_id, $current_user_id);
    $stmt->execute();
}

$result = $stmt->get_result();
$active_servers_db = $result->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$active_servers = array_column($active_servers_db, null, "server_id");
?>
<!DOCTYPE html>
<html lang="de">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" type="svg" href="/files/icon.svg">
    <title>Server verwalten</title>

    <link rel="stylesheet" href="/files/css/main.css">
    <link rel="stylesheet" href="/files/css/sidebar.css">
    <link rel="stylesheet" href="/files/css/custom-msg-display.css">
    <link href="/files/fonts/fonts.css" rel="stylesheet">
    <script src="/files/js/jquery/jquery-3.7.1.min.js"></script>
    <script src="/files/js/custom-msg-display.js"></script>
</head>
<body>
    <main>
        <section class="bgSection">
            <div class="headerDiv">
                <div class="headingPanelDiv">
                    <h2 class="headingPanel"><?= $is_admin ? 'WebSocket Zugänge verwalten' : 'WKVS WebSocket (Live-Syncronisation)' ?></h2>
                </div>

                <form method="POST" action="" class="abmelden-form"><input class="abmeldenbutton" type="submit" href="?logout=1" name="abmelden" value="Abmelden"></form>
            </div>

            <section class="dashboardGrid">
                <section class="containerSection">
                    <?php if ($is_admin): ?>
                        <div class="server-header-bar">
                            <h3 class="containerHeading" style="margin: 0;">Server</h3>
                            <button class="blackBtn" type="button" id="openServerWizardBtn">Server hinzufügen</button>
                        </div>
                    <?php endif; ?>

                    <div>
                        <h3><?= $is_admin ? 'Aktive Server' : 'Meine WebSocket Verbindungsdaten' ?></h3>
                        <?php if ($is_admin): ?>
                        <table id="keysTable" class="wkvsTabelle">
                            <thead>
                                <tr>
                                    <th>Server-Name</th>
                                    <th>Server-ID</th>
                                    <th>Benutzer</th>
                                    <th>Status</th>
                                    <th>HMAC-Key Status</th>
                                    <th>HMAC-Key Geändert</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($active_servers)): ?>
                                    <tr id="emptyRow">
                                        <td colspan="7">Keine aktiven Server vorhanden.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($active_servers as $server_id => $active_server): ?>
                                        <?php
                                            $hasKey = !empty($active_server['has_valid_key']);
                                            $keyCreatedAt = $active_server['key_created_at'] ?? '';
                                        ?>
                                        <tr data-server-id="<?= (int) $server_id ?>">
                                            <td><?= htmlspecialchars($active_server['server_name'] ?? '') ?></td>
                                            <td><?= htmlspecialchars(str_pad((string) (int) $server_id, 8, '0', STR_PAD_LEFT), ENT_QUOTES, 'UTF-8') ?></td>
                                            <td><?= htmlspecialchars($active_server['username'] ?? '-') ?></td>
                                            <td><?= ((bool) ($active_server['username'] ?? false)) ? 'Login aktiv' : 'Link ausgestellt' ?></td>
                                            <td class="key-status-cell"><?= $hasKey ? 'Aktiv' : 'Kein Key' ?></td>
                                            <td class="key-created-cell"><?= $hasKey && $keyCreatedAt ? htmlspecialchars($keyCreatedAt) : '-' ?></td>
                                            <td>
                                                <div class="action-row">
                                                    <button type="button" class="btn-revoke deleteBtn" data-id="<?= (int) $server_id ?>">
                                                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22"
                                                            viewBox="0 0 24 24" fill="none" stroke="currentcolor"
                                                            stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                                            <polyline points="3 6 5 6 21 6"></polyline>
                                                            <path
                                                                d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2">
                                                            </path>
                                                            <line x1="10" y1="11" x2="10" y2="17"></line>
                                                            <line x1="14" y1="11" x2="14" y2="17"></line>
                                                        </svg>
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php else:
                        $user_server_id = array_key_first($active_servers) ?? '';
                        $user_server = $active_servers[$user_server_id] ?? [];

                        $hasKey = !empty($user_server['has_valid_key']);
                        $keyCreatedAt = $user_server['key_created_at'] ?? '';
                    ?>
                        <table class="user-table">
                            <tbody>
                                <tr>
                                    <th>WebSocket-Adresse</th>
                                    <td id="ws-adress-td"></td>
                                </tr>
                                <tr>
                                    <th>Token-API-Adresse</th>
                                    <td id="api-adress-td"></td>
                                </tr>
                                <tr>
                                    <th>Signaturschlüssel</th>
                                    <td>
                                        <button type="button" class="blackBtn btn-request-hmac" data-id="<?= (int) $user_server_id ?>">
                                            <?= $hasKey ? 'Signaturschlüssel neu erstellen' : 'Signaturschlüssel erstellen' ?>
                                        </button>
                                    </td>
                                </tr>
                                <tr>
                                    <th>Server-ID</th>
                                    <td><?= htmlspecialchars(str_pad((string) (int) $user_server_id, 8, '0', STR_PAD_LEFT), ENT_QUOTES, 'UTF-8') ?></td>
                                </tr>
                                <tr>
                                    <th>Verbindung verschlüsseln<br>(WSS / HTTPS)</th>
                                    <td id="secure-conn"></td>
                                </tr>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </section>
            </section>
        </section>
    </main>

    <?php if ($is_admin): ?>
    <!-- Multi-Step Server & User Setup Popup (Admin only) -->
    <div class="wizard-backdrop" id="serverSetupWizard" role="dialog" aria-modal="true" aria-labelledby="wizardTitle">
        <div class="wizard-modal">
            <div class="wizard-progress-track">
                <div class="wizard-progress-bar" id="wizardProgressBar"></div>
            </div>

            <div class="wizard-header">
                <div>
                    <h3 id="wizardTitle">Server hinzufügen</h3>
                    <div class="wizard-step-label" id="wizardStepLabel">Schritt 1 von 3</div>
                </div>
                <button type="button" class="wizard-close" id="wizardCloseBtn" aria-label="Schliessen">&times;</button>
            </div>

            <div class="wizard-body">
                <!-- Step 1: Server Settings -->
                <div class="wizard-step is-active" data-step="1">
                    <p>Gib die Einstellungen für den neuen Server ein:</p>
                    <div class="wizard-field">
                        <label for="new-server-name">Name des Servers:</label>
                        <input type="text" id="new-server-name" name="new-server-name" required placeholder="z.B. Verein XYZ">
                    </div>
                    <div class="wizard-field">
                        <label for="server-id-new">Server-ID (maximal 8-Stellig):</label>
                        <input type="number" id="server-id-new" name="server-id-new" required min="1" max="99999999" step="1" placeholder="z.B. 12345678">
                    </div>
                    <div class="wizard-error" id="step1Error"></div>
                </div>

                <!-- Step 2: User Setup Mode -->
                <div class="wizard-step" data-step="2">
                    <div class="wizard-summary-box">
                        Server: <strong id="summaryServerName">-</strong> (ID: <strong id="summaryServerId">-</strong>)
                    </div>

                    <p>Für diesen Server muss ein Benutzer angelegt werden. Wähle eine Einrichtungsmethode:</p>

                    <div class="wizard-mode-options">
                        <label class="wizard-mode-card">
                            <input type="radio" name="userSetupMode" value="complete" checked>
                            <div>
                                <strong>Komplettes Setup</strong>
                                <div style="font-size: 0.85rem; color: #555;">Benutzername und Passwort (mind. 8 Zeichen) direkt festlegen.</div>
                            </div>
                        </label>

                        <label class="wizard-mode-card">
                            <input type="radio" name="userSetupMode" value="one_time_link">
                            <div>
                                <strong>Einmaliger Setup-Link</strong>
                                <div style="font-size: 0.85rem; color: #555;">Backend generiert einen Einmal-Link mit Ablaufzeit (&lt; 15 Tage).</div>
                            </div>
                        </label>
                    </div>

                    <div id="completeSetupFields">
                        <div class="wizard-field">
                            <label for="setupUsername">Benutzername</label>
                            <input type="text" id="setupUsername" name="setup_username" placeholder="z.B. admin_verein">
                        </div>
                        <div class="wizard-field">
                            <label for="setupPassword">Passwort (mindestens 8 Zeichen)</label>
                            <input type="password" id="setupPassword" name="setup_password" minlength="8" placeholder="Mindestens 8 Zeichen">
                        </div>
                    </div>

                    <div id="oneTimeLinkFields" style="display: none;">
                        <div class="wizard-field">
                            <label for="linkExpiresInDays">Link gültig in Tagen (Maximal 14 Tage)</label>
                            <input type="number" id="linkExpiresInDays" name="link_expires_in_days" min="1" max="14" step="1" placeholder="z.B. 7">
                        </div>
                    </div>

                    <div class="wizard-error" id="step2Error"></div>
                </div>

                <!-- Step 3: Result / One-Time Link -->
                <div class="wizard-step" data-step="3">
                    <div id="step3Loading">Server und Benutzer werden gespeichert...</div>
                    <div id="step3Result" style="display: none;">
                        <p id="step3Message"></p>
                        <div id="oneTimeUrlContainer" style="display: none;">
                            <label for="generatedSetupUrl" style="font-weight: 600; display: block;">Einmaliger Setup-Link:</label>
                            <div class="wizard-link-box">
                                <input type="text" id="generatedSetupUrl" readonly>
                                <button type="button" class="wizard-btn" id="copySetupUrlBtn">Kopieren</button>
                            </div>
                        </div>
                    </div>
                    <div class="wizard-error" id="step3Error"></div>
                </div>
            </div>

            <div class="wizard-footer">
                <button type="button" class="wizard-btn" id="wizardPrevBtn" style="display: none;">Zurück</button>
                <button type="button" class="wizard-btn wizard-btn-primary" id="wizardNextBtn">Weiter</button>
                <button type="button" class="wizard-btn wizard-btn-primary" id="wizardSubmitBtn" style="display: none;">Server &amp; Benutzer erstellen</button>
                <button type="button" class="wizard-btn wizard-btn-primary" id="wizardDoneBtn" style="display: none;">Fertig</button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- HMAC-Key Request & One-Time Display Popup (User) -->
    <div class="wizard-backdrop" id="hmacKeyModal" role="dialog" aria-modal="true" aria-labelledby="hmacModalTitle">
        <div class="wizard-modal">
            <div class="wizard-header">
                <div>
                    <h3 id="hmacModalTitle">Signaturschlüssel anfordern</h3>
                    <div class="wizard-step-label">Server-ID: <span id="hmacTargetServerId">-</span></div>
                </div>
                <button type="button" class="wizard-close" id="hmacModalCloseBtn" aria-label="Schliessen">&times;</button>
            </div>

            <div class="wizard-body">
                <div id="hmacRequestView">
                    <p><b>Was ist ein Signaturschlüssel?</b><br>
                    Ein Signaturschlüssel wird verwendet um zu prüfen, ob die Anfrage von einem vertrauenswürdigen Server kommt.<br>Bitte teilen Sie diesen Schlüssel nicht.</p>
                    <p class="infoOverwriteKey<?= empty($active_servers[$_SESSION['server_id'] ?? 0]['has_valid_key'] ?? '') ? " hidden" : "" ?>"><strong>Wichtig:</strong> Dieser Schlüssel wird nur einmal angezeigt. Bitte sofort kopieren und sicher speichern — nach dem Schliessen ist er nicht mehr einsehbar.</p>
                </div>

                <div id="hmacOnceView" style="display: none;">
                    <p><strong>Wichtig:</strong> Dieser Schlüssel wird nur einmal angezeigt. Bitte sofort kopieren und sicher speichern — nach dem Schliessen ist er nicht mehr einsehbar.</p>
                    <div class="key-display-box" id="generatedHmacKeyBox"></div>
                    <button type="button" class="wizard-btn" id="copyHmacKeyBtn">Schlüssel kopieren</button>
                </div>
            </div>

            <div class="wizard-footer">
                <button type="button" class="wizard-btn wizard-btn-primary" id="submitHmacRequestBtn">Schlüssel generieren</button>
                <button type="button" class="wizard-btn wizard-btn-primary" id="closeHmacOnceBtn" style="display: none;">Verstanden &amp; schließen</button>
            </div>
        </div>
    </div>

    <script>
        $(document).ready(function() {
            const csrfToken = "<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>";
            const isAdmin = <?= $is_admin ? 'true' : 'false' ?>;
            const apiEndpoint = "/scripts/ajax-handle.php";
            const keygenEndpoint = "/scripts/generate-hmac-key.php";
            const apiVersion = "v1";

            function getOriginInfo() {
              const loc = window.location;

              return {
                host:       loc.host,
                hostname:   loc.hostname,
                isSecure:   loc.protocol === 'https:',
                port:       loc.port || null,
                protocol:   loc.protocol,
              };
            }

            const requestInfo = getOriginInfo();

            const httpProtocol = requestInfo.isSecure ? 'https' : 'http';
            const apiHost = (requestInfo.hostname === "localhost") ? 'wkvs-websocket-nginx' : requestInfo.hostname;
            const apiPort = (requestInfo.port === null) ? '' : `:${requestInfo.port}`;

            const apiUrl = `${httpProtocol}://${apiHost}${apiPort}/api/${apiVersion}/fetch-ws-token.php`;
            const wsUrl = `${requestInfo.hostname}${apiPort}/websocket`;
            const secConn = requestInfo.isSecure ? 'Ja' : 'Nein';

            $('#ws-adress-td').text(wsUrl);
            $('#api-adress-td').text(apiUrl);
            $('#secure-conn').text(secConn);

            function showNotice(message, type) {
                if (typeof displayInfo === 'function') {
                    displayInfo(message);
                } else {
                    alert(message);
                }
            }

            // --- User HMAC-Key Request & One-Time Display ---
            let activeHmacServerId = null;

            $('main').on('click', '.btn-request-hmac', function() {
                activeHmacServerId = $(this).data('id');
                $('#hmacTargetServerId').text(String(activeHmacServerId).padStart(8, '0'));
                $('#hmacPublicKeyInput').val('');
                $('#hmacRequestError').hide().text('');
                $('#generatedHmacKeyBox').text('');
                $('#hmacOnceView').hide();
                $('#hmacRequestView').show();
                $('#submitHmacRequestBtn').show().prop('disabled', false);
                $('#closeHmacOnceBtn').hide();
                $('#hmacKeyModal').addClass('is-open');
            });

            function arrayBufferToPem(buffer, label) {
                const bytes = new Uint8Array(buffer);
                let binary = '';
                for (let i = 0; i < bytes.byteLength; i++) {
                    binary += String.fromCharCode(bytes[i]);
                }
                const base64 = window.btoa(binary).match(/.{1,64}/g).join('\n');
                return `-----BEGIN ${label}-----\n${base64}\n-----END ${label}-----`;
            }

            function base64ToArrayBuffer(base64) {

                const binary = atob(base64);

                const bytes = new Uint8Array(binary.length);

                for (let i = 0; i < binary.length; i++) {
                    bytes[i] = binary.charCodeAt(i);
                }

                return bytes.buffer;
            }

            $('#submitHmacRequestBtn').on('click', async function () {

                if (!$('.infoOverwriteKey').hasClass('hidden') && ! await displayConfirmImportant("<b>!! DIESE AKTION NIE WÄHREND EINES LAUFENDEN WETTKAMPFES VERWENDEN !!</b><br>Diese Aktion überschreibt den alten Signaturschlüssel, dieser verliert seine Gültigkeit und ist nicht mehr einsetzbar.</br>Diese Aktion ist unumkehrbar.", "NEUEN-SIGNATURSCHLUESSEL-GENERIEREN")) {
                  return;
                }

                const $button = $(this);
                const $error = $('#hmacRequestError');

                $error.hide().text('');

                if (!window.crypto?.subtle) {
                    $error.text(
                        'Browser-Keygen benötigt HTTPS oder localhost.'
                    ).show();
                    return;
                }

                $button.prop('disabled', true);

                try {

                    // 1. Generate RSA key pair
                    const keyPair = await window.crypto.subtle.generateKey(
                        {
                            name: 'RSA-OAEP',
                            modulusLength: 2048,
                            publicExponent: new Uint8Array([1, 0, 1]),
                            hash: 'SHA-256'
                        },
                        true,
                        ['encrypt', 'decrypt']
                    );

                    // 2. Export public key
                    const spki = await window.crypto.subtle.exportKey(
                        'spki',
                        keyPair.publicKey
                    );

                    const publicKey = arrayBufferToPem(
                        spki,
                        'PUBLIC KEY'
                    );

                    // 3. Request encrypted HMAC key from server
                    const response = await $.ajax({
                        url: keygenEndpoint,
                        method: 'POST',
                        dataType: 'json',
                        data: {
                            server_id: activeHmacServerId,
                            public_key: publicKey,
                            csrf_token: csrfToken
                        }
                    });

                    if (!response?.encrypted_hmac_key) {
                        throw new Error(
                            response?.message ||
                            response?.error ||
                            'Server hat keinen verschlüsselten Signaturschlüssel zurückgegeben.'
                        );
                    }

                    // 4. Decode Base64 encrypted key
                    const encryptedBytes = base64ToArrayBuffer(
                        response.encrypted_hmac_key
                    );

                    // 5. Decrypt HMAC key with browser private key
                    const decryptedBuffer = await window.crypto.subtle.decrypt(
                        {
                            name: 'RSA-OAEP'
                        },
                        keyPair.privateKey,
                        encryptedBytes
                    );

                    // 6. Convert decrypted bytes to text
                    const hmacKey = new TextDecoder().decode(
                        decryptedBuffer
                    );

                    // 7. Display decrypted HMAC key
                    $('#generatedHmacKeyBox').text(hmacKey);

                    $('#hmacRequestView').hide();
                    $('#hmacOnceView').show();

                    $button.hide();
                    $('#closeHmacOnceBtn').show();

                    const $row = $(
                        `#keysTable tr[data-server-id="${activeHmacServerId}"]`
                    );

                    $row.find('.key-status-cell')
                        .text('Aktiv');

                    $row.find('.key-created-cell')
                        .text(
                            response.created_at ||
                            new Date().toISOString()
                                .slice(0, 19)
                                .replace('T', ' ')
                        );

                    $row.find('.btn-request-hmac')
                        .text('Signaturschlüssel neu anfordern');

                    $('.infoOverwriteKey').removeClass('hidden');

                    displayInfo(
                        'Signaturschlüssel erfolgreich generiert und entschlüsselt.',
                        'Bitte sichern Sie den Schlüssel jetzt. Er ist in Zukunft nicht mehr aufrufbar!'
                    );

                } catch (err) {

                    console.error('Signaturschlüssel Keygen Error:', err);

                    const msg =
                        err.responseJSON?.message ||
                        err.responseJSON?.error ||
                        err.message ||
                        'Fehler beim Generieren des Signaturschlüssels.';

                    $error.text(msg).show();

                } finally {

                    $button.prop('disabled', false);

                }

            });

            $('#copyHmacKeyBtn').on('click', function() {
                const keyText = $('#generatedHmacKeyBox').text();
                if (!keyText) return;
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(keyText).then(function() {
                        showNotice('Signaturschlüssel in die Zwischenablage kopiert.', 'success');
                    });
                } else {
                    const temp = $('<textarea>').val(keyText).appendTo('body').select();
                    document.execCommand('copy');
                    temp.remove();
                    showNotice('Signaturschlüssel in die Zwischenablage kopiert.', 'success');
                }
            });

            function closeHmacModal() {
                // Wipe displayed key immediately so it cannot be re-read
                $('#generatedHmacKeyBox').text('');
                $('#hmacKeyModal').removeClass('is-open');
            }

            $('#closeHmacOnceBtn, #hmacModalCloseBtn').on('click', closeHmacModal);

            // --- Admin-Only Server Wizard & Delete ---
            if (isAdmin) {
                let currentStep = 1;
                const totalSteps = 3;
                let draftServer = { name: '', id: '' };
                let createdServerCache = null;

                function clearWizardErrors() {
                    $('.wizard-error').hide().text('');
                }

                function showFieldError($el, msg) {
                    $el.text(msg).show();
                }

                function validateServerInputs() {
                    const name = $('#new-server-name').val().trim();
                    const rawId = String($('#server-id-new').val()).trim();
                    const idNum = Number(rawId);

                    if (!name) {
                        return { valid: false, message: 'Bitte gib einen Server-Namen ein.' };
                    }
                    if (!/^\d+$/.test(rawId) || !Number.isInteger(idNum) || idNum < 1 || idNum > 99999999) {
                        return { valid: false, message: 'Bitte gib eine gültige Server-ID (Zahl zwischen 1 und 99999999) ein.' };
                    }

                    return { valid: true, name: name, id: String(idNum) };
                }

                function validateUserStep() {
                    const mode = $('input[name="userSetupMode"]:checked').val();

                    if (mode === 'complete') {
                        const username = $('#setupUsername').val().trim();
                        const password = $('#setupPassword').val();

                        if (!username) {
                            return { valid: false, message: 'Bitte gib einen Benutzernamen ein.' };
                        }
                        if (!password || password.length < 8) {
                            return { valid: false, message: 'Das Passwort muss mindestens 8 Zeichen lang sein.' };
                        }

                        return {
                            valid: true,
                            payload: {
                                userCreateType: 'admin',
                                username: username,
                                password: password
                            }
                        };
                    }

                    if (mode === 'one_time_link') {
                        const rawDays = String($('#linkExpiresInDays').val()).trim();
                        const days = Number(rawDays);

                        if (!/^-?\d+$/.test(rawDays) || !Number.isInteger(days) || days < 1 || days >= 15) {
                            return {
                                valid: false,
                                message: 'Bitte gib für die Gültigkeitsdauer eine Zahl zwischen 1 und 14 (< 15) ein.'
                            };
                        }

                        return {
                            valid: true,
                            payload: {
                                userCreateType: 'link',
                                expiresInDays: days
                            }
                        };
                    }

                    return { valid: false, message: 'Ungültige Auswahl für die Benutzereinrichtung.' };
                }

                function updateWizardUI() {
                    clearWizardErrors();
                    $('.wizard-step').removeClass('is-active');
                    $(`.wizard-step[data-step="${currentStep}"]`).addClass('is-active');

                    const progressPercent = (currentStep / totalSteps) * 100;
                    $('#wizardProgressBar').css('width', `${progressPercent}%`);

                    const titles = {
                        1: 'Server hinzufügen',
                        2: 'Benutzer einrichten',
                        3: 'Abschluss'
                    };
                    $('#wizardTitle').text(titles[currentStep] || 'Server hinzufügen');
                    $('#wizardStepLabel').text(`Schritt ${currentStep} von ${totalSteps}`);

                    $('#wizardPrevBtn').toggle(currentStep === 2);
                    $('#wizardNextBtn').toggle(currentStep === 1);
                    $('#wizardSubmitBtn').toggle(currentStep === 2).prop('disabled', false);
                    $('#wizardDoneBtn').toggle(currentStep === 3);
                    $('#wizardCloseBtn').prop('disabled', false);
                }

                function openWizard() {
                    draftServer = { name: '', id: '' };
                    createdServerCache = null;
                    currentStep = 1;

                    $('#new-server-name').val('');
                    $('#server-id-new').val('');
                    $('#summaryServerName').text('-');
                    $('#summaryServerId').text('-');

                    $('input[name="userSetupMode"][value="complete"]').prop('checked', true);
                    $('#completeSetupFields').show();
                    $('#oneTimeLinkFields').hide();
                    $('#setupUsername').val('');
                    $('#setupPassword').val('');
                    $('#linkExpiresInDays').val('');

                    $('#step3Loading').show();
                    $('#step3Result').hide();
                    $('#oneTimeUrlContainer').hide();
                    $('#generatedSetupUrl').val('');

                    updateWizardUI();
                    $('#serverSetupWizard').addClass('is-open');
                    setTimeout(function() {
                        $('#new-server-name').trigger('focus');
                    }, 20);
                }

                function closeWizard() {
                    $('#serverSetupWizard').removeClass('is-open');
                    if (createdServerCache) {
                        const s = createdServerCache;
                        $('#emptyRow').remove();
                        $(`tr[data-server-id="${s.serverId}"]`).remove();
                        $('#keysTable tbody').append(`
                            <tr data-server-id="${s.serverId}">
                                <td>${$('<div>').text(s.serverName).html()}</td>
                                <td>${String(s.serverId).padStart(8, '0')}</td>
                                <td>${$('<div>').text(s.username || '-').html()}</td>
                                <td>${$('<div>').text(s.statusText || 'Aktiv').html()}</td>
                                <td class="key-status-cell">Kein Key</td>
                                <td class="key-created-cell">-</td>
                                <td>
                                    <div class="action-row">
                                      <button type="button" class="btn-revoke deleteBtn" data-id="<?= (int) $server_id ?>">
                                          <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22"
                                              viewBox="0 0 24 24" fill="none" stroke="currentcolor"
                                              stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                              <polyline points="3 6 5 6 21 6"></polyline>
                                              <path
                                                  d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2">
                                              </path>
                                              <line x1="10" y1="11" x2="10" y2="17"></line>
                                              <line x1="14" y1="11" x2="14" y2="17"></line>
                                          </svg>
                                      </button>
                                    </div>
                                </td>
                            </tr>
                        `);
                        createdServerCache = null;
                    }
                }

                $('#openServerWizardBtn').on('click', openWizard);

                $('input[name="userSetupMode"]').on('change', function() {
                    clearWizardErrors();
                    if ($(this).val() === 'one_time_link') {
                        $('#completeSetupFields').hide();
                        $('#oneTimeLinkFields').show();
                    } else {
                        $('#oneTimeLinkFields').hide();
                        $('#completeSetupFields').show();
                    }
                });

                $('#wizardNextBtn').on('click', function() {
                    clearWizardErrors();
                    if (currentStep === 1) {
                        const serverCheck = validateServerInputs();
                        if (!serverCheck.valid) {
                            showFieldError($('#step1Error'), serverCheck.message);
                            return;
                        }
                        draftServer = { name: serverCheck.name, id: serverCheck.id };
                        $('#summaryServerName').text(draftServer.name);
                        $('#summaryServerId').text(draftServer.id);
                        currentStep = 2;
                        updateWizardUI();
                    }
                });

                $('#wizardPrevBtn').on('click', function() {
                    clearWizardErrors();
                    if (currentStep === 2) {
                        currentStep = 1;
                        updateWizardUI();
                    }
                });

                $('#wizardSubmitBtn').on('click', function() {
                    clearWizardErrors();
                    const serverCheck = validateServerInputs();
                    if (!serverCheck.valid) {
                        showFieldError($('#step2Error'), serverCheck.message);
                        return;
                    }

                    const userCheck = validateUserStep();
                    if (!userCheck.valid) {
                        showFieldError($('#step2Error'), userCheck.message);
                        return;
                    }

                    currentStep = 3;
                    updateWizardUI();
                    $('#step3Loading').show();
                    $('#step3Result').hide();
                    $('#wizardSubmitBtn, #wizardPrevBtn, #wizardCloseBtn').prop('disabled', true);

                    const requestData = Object.assign({
                        operation: 'new',
                        serverName: serverCheck.name,
                        serverId: serverCheck.id,
                        csrf_token: csrfToken
                    }, userCheck.payload);

                    $.ajax({
                        url: apiEndpoint,
                        method: 'POST',
                        dataType: 'json',
                        data: requestData,
                        success: function(response) {
                            $('#step3Loading').hide();
                            $('#wizardCloseBtn').prop('disabled', false);

                            if (response && response.success) {
                                const setupUrl = response.url || response.setup_url || response.link || '';
                                const isLinkMode = userCheck.payload.userCreateType === 'link';

                                createdServerCache = {
                                    serverName: serverCheck.name,
                                    serverId: serverCheck.id,
                                    username: response.username || userCheck.payload.username || (isLinkMode ? 'Ausstehend (Link)' : '-'),
                                    statusText: isLinkMode ? 'Setup-Link offen' : 'Login aktiv'
                                };

                                $('#step3Result').show();
                                $('#step3Message').text(response.message || 'Server und Benutzer wurden erfolgreich angelegt.');

                                if (isLinkMode && setupUrl) {
                                    $('#generatedSetupUrl').val(`${window.location.origin}/create-account?one-time-token=${encodeURIComponent(setupUrl)}`);
                                    $('#oneTimeUrlContainer').show();
                                }

                                showNotice(response.message || 'Erfolgreich gespeichert.', 'success');
                            } else {
                                showFieldError($('#step3Error'), (response && response.message) || 'Fehler beim Erstellen von Server und Benutzer.');
                            }
                        },
                        error: function(xhr) {
                            $('#step3Loading').hide();
                            $('#wizardCloseBtn').prop('disabled', false);
                            const msg = xhr.responseJSON?.message || 'Serverfehler aufgetreten.';
                            showFieldError($('#step3Error'), msg);
                        }
                    });
                });

                $('#copySetupUrlBtn').on('click', function() {
                    const urlVal = $('#generatedSetupUrl').val();
                    if (!urlVal) return;

                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        navigator.clipboard.writeText(urlVal).then(function() {
                            displayMsg(1, 'Link in die Zwischenablage kopiert.');
                        });
                    } else {
                        const inputEl = document.getElementById('generatedSetupUrl');
                        inputEl.select();
                        document.execCommand('copy');
                        displayMsg(1, 'Link in die Zwischenablage kopiert.');
                    }
                });

                $('#wizardDoneBtn, #wizardCloseBtn').on('click', closeWizard);

                $('#keysTable').on('click', '.btn-revoke', async function() {
                    const serverId = $(this).data('id');
                    if (! await displayConfirm(`Möchtest du den Key für Server-ID ${serverId} wirklich widerrufen?`)) {
                        return;
                    }

                    $.ajax({
                        url: apiEndpoint,
                        method: 'POST',
                        dataType: 'json',
                        data: {
                            operation: 'delete',
                            serverId: serverId,
                            csrf_token: csrfToken
                        },
                        success: function(response) {
                            if (response.success) {
                                $(`tr[data-server-id="${serverId}"]`).remove();
                                if ($('#keysTable tbody tr').length === 0) {
                                    $('#keysTable tbody').append('<tr id="emptyRow"><td colspan="7">Keine aktiven Server vorhanden.</td></tr>');
                                }
                                displayInfo("Hinweis", response.message || 'Server gelöscht.');
                            } else {
                                displayInfo("Fehler", response.message || 'Fehler beim Löschen.');
                            }
                        },
                        error: function(xhr) {
                            const msg = xhr.responseJSON?.message || 'Serverfehler aufgetreten.';
                            displayInfo("Fehler", msg);
                        }
                    });
                });
            }
        });
    </script>
</body>
</html>
