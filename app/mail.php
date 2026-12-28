<?php
declare(strict_types=1);
if (!defined('ATLAS_ROUTE')) { http_response_code(404); exit; } // Page ouverte seulement par router.php.
require_once __DIR__ . '/../functions.php';

// Envoi d'e-mails par un serveur SMTP (voir README, « E-mails »).
// Le mot de passe SMTP est un secret : il reste dans le dossier privé des données et n'est jamais réaffiché.

const MAIL_FILE_PREFIX = "<?php exit; ?>\n";
const MAIL_ENCRYPTIONS = ['tls' => 'STARTTLS (port 587)', 'ssl' => 'SSL/TLS (port 465)', 'none' => 'Aucun chiffrement'];

/* ---------- Réglages ---------- */
function mail_path(): string
{
    return dirname(DB_PATH) . DIRECTORY_SEPARATOR . 'mail-config.php';
}

function mail_settings(): ?array
{
    if (!is_file(mail_path())) return null;
    $settings = json_decode(substr((string)file_get_contents(mail_path()), strlen(MAIL_FILE_PREFIX)), true);
    return is_array($settings) && !empty($settings['host']) && !empty($settings['from']) ? $settings : null;
}

function mail_host_is_local(string $host): bool
{
    return in_array(strtolower($host), ['localhost', '127.0.0.1'], true);
}

// Contrôle la saisie, envoie un e-mail d'essai, puis enregistre seulement si l'essai est parti.
function mail_connect(array $user): void
{
    $encryption = post_string('encryption', 10);
    $settings = [
        'host' => strtolower(post_string('host', 253)),
        'port' => post_int('port'),
        'encryption' => $encryption,
        'user' => post_string('smtp_user', 190),
        'password' => post_secret('smtp_password', 500),
        'from' => strtolower(post_string('from', 190)),
        'from_name' => preg_replace('/[\x00-\x1F\x7F]/', '', post_string('from_name', 80)) ?: APP_NAME,
    ];
    if (!preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $settings['host'])) throw new RuntimeException('Le serveur SMTP doit ressembler à smtp.exemple.fr, sans http:// ni port.');
    if (!isset(MAIL_ENCRYPTIONS[$encryption])) throw new RuntimeException('Choisissez un type de chiffrement.');
    if ($settings['port'] < 1 || $settings['port'] > 65535) throw new RuntimeException('Le port est invalide.');
    if (!valid_email($settings['from'])) throw new RuntimeException('L’adresse d’expédition est invalide.');
    if ($settings['user'] !== '' && $settings['password'] === '') {
        // Le mot de passe enregistré ne doit servir que pour le serveur et l'identifiant auxquels il était destiné.
        $saved = mail_settings();
        if (!$saved || [$saved['host'], $saved['user']] !== [$settings['host'], $settings['user']]) throw new RuntimeException('Indiquez le mot de passe SMTP.');
        $settings['password'] = $saved['password'];
    }
    if ($settings['user'] === '') $settings['password'] = '';
    if ($settings['user'] !== '' && $encryption === 'none' && !mail_host_is_local($settings['host'])) throw new RuntimeException('Sans chiffrement, le mot de passe SMTP passerait en clair sur internet. Choisissez STARTTLS ou SSL/TLS.');

    mail_send($user['email'], 'Essai d’envoi', "Bonjour " . $user['name'] . ",\n\nCet e-mail confirme que " . APP_NAME . " peut envoyer des e-mails.", $settings);

    $content = MAIL_FILE_PREFIX . json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (@file_put_contents(mail_path(), $content, LOCK_EX) !== strlen($content)) throw new RuntimeException('Impossible d’enregistrer les réglages dans le dossier privé des données.');
    @chmod(mail_path(), 0600);
}

function mail_disconnect(): void
{
    if (is_file(mail_path()) && !@unlink(mail_path())) throw new RuntimeException('Impossible de supprimer les réglages d’e-mail.');
}

/* ---------- Envoi ---------- */
// Lève une RuntimeException au message affichable si l'e-mail n'est pas accepté par le serveur.
function mail_send(string $to, string $subject, string $text, ?array $settings = null): void
{
    $settings ??= mail_settings();
    if (!$settings) throw new RuntimeException('L’envoi d’e-mails n’est pas réglé.');
    if (!valid_email($to)) throw new RuntimeException('L’adresse du destinataire est invalide.');
    $encode = static fn(string $value): string => '=?UTF-8?B?' . base64_encode($value) . '?=';
    $domain = substr((string)strrchr($settings['from'], '@'), 1);
    $message = implode("\r\n", [
        'Date: ' . date('r'),
        'From: ' . $encode($settings['from_name']) . ' <' . $settings['from'] . '>',
        'To: <' . $to . '>',
        'Subject: ' . $encode($subject . ' · ' . APP_NAME),
        'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $domain . '>',
        'Auto-Submitted: auto-generated',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=utf-8',
        'Content-Transfer-Encoding: base64',
        '',
        rtrim(chunk_split(base64_encode($text . "\n"), 76, "\r\n")),
    ]);
    smtp_deliver($settings, $to, $message);
}

function smtp_deliver(array $settings, string $to, string $message): void
{
    if ($settings['encryption'] !== 'none' && !extension_loaded('openssl')) throw new RuntimeException('L’extension PHP openssl doit être activée pour envoyer des e-mails.');
    $deadline = microtime(true) + 20;
    $context = stream_context_create(['ssl' => ['peer_name' => $settings['host'], 'verify_peer' => true, 'verify_peer_name' => true]]);
    $socket = @stream_socket_client(($settings['encryption'] === 'ssl' ? 'ssl://' : 'tcp://') . $settings['host'] . ':' . (int)$settings['port'], $code, $error, 8, STREAM_CLIENT_CONNECT, $context);
    if (!$socket) {
        atlas_debug_log(new RuntimeException('SMTP : ' . ($error ?: (error_get_last()['message'] ?? 'connexion impossible'))));
        throw new RuntimeException('Impossible de joindre ' . $settings['host'] . ' sur le port ' . (int)$settings['port'] . '. Vérifiez le serveur, le port et le chiffrement. Certains hébergeurs bloquent aussi l’envoi d’e-mails.');
    }
    // Envoie une commande et rend la réponse ; $expected = premiers chiffres acceptés.
    $talk = static function (?string $command, string $expected, string $problem) use ($socket, $deadline): string {
        if ($command !== null) fwrite($socket, $command . "\r\n");
        $reply = '';
        do {
            stream_set_timeout($socket, max(1, (int)ceil($deadline - microtime(true))));
            $line = fgets($socket, 2048);
            if ($line === false || microtime(true) > $deadline) throw new RuntimeException('Le serveur SMTP ne répond pas correctement. Vérifiez le port et le chiffrement.');
            $reply .= $line;
        } while (($line[3] ?? '') === '-' && strlen($reply) < 65536);
        if (!str_starts_with($line, $expected)) throw new RuntimeException($problem . ' Réponse du serveur : ' . text_substr(trim((string)preg_replace('/[^\x20-\x7E]+/', ' ', $line)), 0, 200));
        return $reply;
    };
    try {
        $name = preg_match('/^[A-Za-z0-9.-]+$/', (string)gethostname()) ? gethostname() : 'localhost';
        $talk(null, '220', 'Le serveur SMTP refuse la connexion.');
        $features = $talk('EHLO ' . $name, '250', 'Le serveur SMTP refuse la connexion.');
        if ($settings['encryption'] === 'tls') {
            $talk('STARTTLS', '220', 'Ce serveur n’accepte pas STARTTLS.');
            if (@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== true) throw new RuntimeException('La connexion chiffrée a échoué : le certificat du serveur SMTP est refusé.');
            $features = $talk('EHLO ' . $name, '250', 'Le serveur SMTP refuse la connexion.');
        }
        if ($settings['user'] !== '') {
            $refused = 'Identifiant ou mot de passe SMTP refusé.';
            if (preg_match('/^250[ -]AUTH\b.*\bPLAIN\b/mi', $features)) {
                $talk('AUTH PLAIN ' . base64_encode("\0" . $settings['user'] . "\0" . $settings['password']), '235', $refused);
            } else {
                $talk('AUTH LOGIN', '334', $refused);
                $talk(base64_encode($settings['user']), '334', $refused);
                $talk(base64_encode($settings['password']), '235', $refused);
            }
        }
        $talk('MAIL FROM:<' . $settings['from'] . '>', '250', 'Le serveur refuse l’adresse d’expédition.');
        $talk('RCPT TO:<' . $to . '>', '25', 'Le serveur refuse le destinataire.');
        $talk('DATA', '354', 'Le serveur refuse le message.');
        $talk($message . "\r\n.", '250', 'Le serveur refuse le message.');
        @fwrite($socket, "QUIT\r\n");
    } finally {
        fclose($socket);
    }
}

/* ---------- Panel admin ---------- */
function mail_admin_section(array $user): void
{
    $settings = mail_settings();
    $value = static fn(string $key, string $default = ''): string => old($key, (string)($settings[['smtp_user' => 'user'][$key] ?? $key] ?? $default));
    $encryption = $value('encryption', 'tls');
    $hidden = static fn(string $action): string => '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '"><input type="hidden" name="action" value="' . $action . '">';
    $actionUrl = e(route_url('action'));
    ?>
        <div class="adm-grid">
            <article class="adm-card adm-update adm-span-2">
                <div class="adm-card-head"><div><h2><?= $settings ? 'Envoi d’e-mails actif' : 'Régler l’envoi d’e-mails' ?></h2><p><?= $settings ? 'Atlas envoie ses e-mails depuis ' . e($settings['from']) . '.' : 'Atlas a besoin d’un serveur SMTP pour envoyer les codes de connexion.' ?></p></div></div>
                <form class="admin-form" method="post" action="<?= $actionUrl ?>"><?= $hidden('save_mail') ?>
                    <div class="admin-form-grid">
                        <label>Serveur SMTP<input name="host" required maxlength="253" value="<?= $value('host') ?>" placeholder="smtp.exemple.fr" autocomplete="off"></label>
                        <label>Port<input name="port" type="number" required min="1" max="65535" value="<?= $value('port', '587') ?>"></label>
                        <label>Chiffrement<select name="encryption"><?php foreach (MAIL_ENCRYPTIONS as $key => $label): ?><option value="<?= e($key) ?>" <?= $encryption === $key ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
                        <label>Identifiant<input name="smtp_user" maxlength="190" value="<?= $value('smtp_user') ?>" autocomplete="off"></label>
                        <label>Mot de passe SMTP<input name="smtp_password" type="password" maxlength="500" autocomplete="new-password"><?php if ($settings && $settings['password'] !== ''): ?><small>Laissez vide pour garder l’actuel.</small><?php endif; ?></label>
                        <label>Adresse d’expédition<input name="from" type="email" required maxlength="190" value="<?= $value('from') ?>" placeholder="atlas@exemple.fr" autocomplete="off"></label>
                        <label>Nom affiché<input name="from_name" maxlength="80" value="<?= $value('from_name', APP_NAME) ?>" autocomplete="off"></label>
                    </div>
                    <button class="button primary" type="submit">Envoyer un essai et enregistrer</button>
                    <p class="adm-muted">L’essai part vers <?= e($user['email']) ?>. Les réglages sont enregistrés seulement si le serveur l’accepte.</p>
                </form>
                <?php if ($settings): ?><form method="post" action="<?= $actionUrl ?>" data-confirm="Arrêter l’envoi d’e-mails ? Les comptes qui reçoivent leur code par e-mail se connecteront avec leur mot de passe seul, sans A2F."><?= $hidden('disconnect_mail') ?><button class="button danger" type="submit">Arrêter l’envoi d’e-mails</button></form><?php endif; ?>
            </article>
            <article class="adm-card">
                <div class="adm-card-head"><div><h2>Où trouver ces réglages ?</h2></div></div>
                <ul class="adm-checks">
                    <li class="is-ok"><b>Chez votre fournisseur d’e-mail</b><small>Cherchez « SMTP » dans son aide</small></li>
                    <li class="is-ok"><b>Avec Gmail</b><small>smtp.gmail.com, port 587, STARTTLS, et un « mot de passe d’application » créé dans votre compte Google</small></li>
                </ul>
            </article>
        </div>
    <?php
    clear_old();
}
