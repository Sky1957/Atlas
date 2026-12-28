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

    mail_send($user['email'], 'Essai d’envoi', [
        'title' => 'L’envoi d’e-mails fonctionne',
        'intro' => 'Bonjour ' . $user['name'] . ', ' . APP_NAME . ' peut maintenant envoyer les codes de connexion et de mot de passe oublié.',
        'note' => 'Vous recevez cet essai parce que vous venez de régler l’envoi d’e-mails dans le panel admin.',
    ], $settings);

    $content = MAIL_FILE_PREFIX . json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (@file_put_contents(mail_path(), $content, LOCK_EX) !== strlen($content)) throw new RuntimeException('Impossible d’enregistrer les réglages dans le dossier privé des données.');
    @chmod(mail_path(), 0600);
}

function mail_disconnect(): void
{
    if (is_file(mail_path()) && !@unlink(mail_path())) throw new RuntimeException('Impossible de supprimer les réglages d’e-mail.');
}

/* ---------- Envoi ---------- */
// Contenu d'un e-mail : 'title', 'intro', 'note', et si besoin 'code' (chiffres seuls) avec 'validity'.
// Aucun lien ni image distante : l'adresse du site vient d'un en-tête falsifiable, et une image distante servirait de pisteur.
function mail_text(array $mail): string
{
    $code = isset($mail['code']) ? mail_code_parts($mail['code']) : [];
    return implode("\n\n", array_filter([
        $mail['title'],
        $mail['intro'],
        $code ? 'Votre code : ' . implode(' ', $code) . "\n" . $mail['validity'] : '',
        $mail['note'],
        "-- \n" . 'E-mail automatique envoyé par ' . APP_NAME . '.',
    ]));
}

// 8 chiffres se lisent mieux en deux groupes.
function mail_code_parts(string $code): array
{
    return strlen($code) === 8 ? str_split($code, 4) : [$code];
}

// Tableaux et styles dans les balises : c'est ce que comprennent Outlook et les messageries qui retirent <style>.
function mail_html(array $mail): string
{
    $sans = "font-family:'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
    $code = '';
    if (isset($mail['code'])) {
        // L'écart entre les groupes est une marge, pas une espace : un double-clic copie le code entier.
        $digits = implode('</span><span style="padding-left:14px">', array_map('e', mail_code_parts($mail['code'])));
        $code = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 24px"><tr><td class="box" align="center" bgcolor="#f6f5f1" style="padding:22px 12px 18px;background-color:#f6f5f1;border-radius:10px">'
            . '<div class="code" style="font-family:Consolas,Menlo,\'Courier New\',monospace;font-size:36px;line-height:44px;font-weight:bold;letter-spacing:4px;color:#1d2330;white-space:nowrap;-webkit-user-select:all;user-select:all"><span>' . $digits . '</span></div>'
            . '<div class="soft" style="' . $sans . 'font-size:14px;line-height:20px;color:#5a6172;padding-top:6px">' . e($mail['validity']) . '</div></td></tr></table>';
    }
    // Le dégradé d'une seule couleur empêche Gmail d'éclaircir le bandeau en mode sombre.
    return '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light dark"><meta name="supported-color-schemes" content="light dark"><meta name="format-detection" content="telephone=no"><title>' . e($mail['title']) . '</title>'
        . '<style>:root{color-scheme:light dark}@media (max-width:480px){.pad{padding-left:22px!important;padding-right:22px!important}}@media (prefers-color-scheme:dark){.page,.box{background-color:#12161f!important}.card{background-color:#1d2330!important}.title,.text{color:#f6f5f1!important}.code{color:#f2a541!important}.soft{color:#aeb5c4!important}}</style></head>'
        . '<body class="page" style="margin:0;padding:0;background-color:#f6f5f1">'
        . '<table role="presentation" class="page" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#f6f5f1" style="background-color:#f6f5f1"><tr><td align="center" style="padding:28px 12px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:520px">'
        . '<tr><td class="pad" bgcolor="#1d2330" style="padding:22px 36px;background-color:#1d2330;background-image:linear-gradient(#1d2330,#1d2330);border-bottom:4px solid #f2a541;border-radius:14px 14px 0 0"><img src="cid:logo" width="140" height="38" alt="' . e(strtoupper(APP_NAME)) . '" style="display:block;border:0;color:#f6f5f1;font-family:Georgia,serif;font-size:26px;line-height:38px;letter-spacing:3px"></td></tr>'
        . '<tr><td class="card pad" bgcolor="#ffffff" style="padding:32px 36px 30px;background-color:#ffffff;border-radius:0 0 14px 14px">'
        . '<h1 class="title" style="margin:0 0 12px;font-family:Georgia,\'Times New Roman\',serif;font-size:25px;line-height:32px;font-weight:normal;color:#1d2330">' . e($mail['title']) . '</h1>'
        . '<p class="text" style="margin:0 0 24px;' . $sans . 'font-size:16px;line-height:25px;color:#1d2330">' . e($mail['intro']) . '</p>'
        . $code
        . '<p class="soft" style="margin:0;' . $sans . 'font-size:14px;line-height:22px;color:#5a6172">' . e($mail['note']) . '</p></td></tr>'
        . '<tr><td class="soft" align="center" style="padding:18px 12px 0;' . $sans . 'font-size:12px;line-height:18px;color:#5a6172">E-mail automatique envoyé par ' . e(APP_NAME) . '.</td></tr>'
        . '</table></td></tr></table></body></html>';
}

// Lève une RuntimeException au message affichable si l'e-mail n'est pas accepté par le serveur.
function mail_send(string $to, string $subject, array $mail, ?array $settings = null): void
{
    $settings ??= mail_settings();
    if (!$settings) throw new RuntimeException('L’envoi d’e-mails n’est pas réglé.');
    if (!valid_email($to)) throw new RuntimeException('L’adresse du destinataire est invalide.');
    $encode = static fn(string $value): string => '=?UTF-8?B?' . base64_encode($value) . '?=';
    $domain = substr((string)strrchr($settings['from'], '@'), 1);
    $part = static fn(string $headers, string $content): string => $headers . "\r\nContent-Transfer-Encoding: base64\r\n\r\n" . rtrim(chunk_split(base64_encode($content), 76, "\r\n"));
    $join = static function (string $type, array $parts): string {
        $boundary = 'atlas-' . bin2hex(random_bytes(12));
        return 'Content-Type: multipart/' . $type . '; boundary="' . $boundary . "\"\r\n\r\n--" . $boundary . "\r\n" . implode("\r\n--" . $boundary . "\r\n", $parts) . "\r\n--" . $boundary . '--';
    };
    $html = $part('Content-Type: text/html; charset=utf-8', mail_html($mail));
    // Logo joint à l'e-mail ; s'il manque, son texte de remplacement s'affiche.
    $logo = @file_get_contents(__DIR__ . '/../assets/logo-email.png');
    if ($logo !== false) $html = $join('related; type="text/html"', [$html, $part("Content-Type: image/png; name=\"logo.png\"\r\nContent-ID: <logo>\r\nContent-Disposition: inline; filename=\"logo.png\"", $logo)]);
    $message = implode("\r\n", [
        'Date: ' . date('r'),
        'From: ' . $encode($settings['from_name']) . ' <' . $settings['from'] . '>',
        'To: <' . $to . '>',
        'Subject: ' . $encode($subject . ' · ' . APP_NAME),
        'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $domain . '>',
        'Auto-Submitted: auto-generated',
        'MIME-Version: 1.0',
        $join('alternative', [$part('Content-Type: text/plain; charset=utf-8', mail_text($mail) . "\n"), $html]),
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
