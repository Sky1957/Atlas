<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';

// Mises à jour depuis les releases GitHub du dépôt ATLAS_REPO (voir README, « Publier une mise à jour »).

const UPDATE_CHECK_SECONDS = 12 * 3600;
const UPDATE_MAX_BYTES = 100 * 1024 * 1024;
const UPDATE_BACKUPS_KEPT = 3;

function update_private_dir(): string
{
    return dirname(DB_PATH);
}

function update_configured(): bool
{
    return (bool)preg_match('#^[A-Za-z0-9-]+/[A-Za-z0-9._-]+$#', ATLAS_REPO);
}

// Raison pour laquelle cette installation ne peut pas se mettre à jour seule, ou chaîne vide.
function update_blocker(): string
{
    if (!update_configured()) return 'Le dépôt GitHub n’est pas encore renseigné : complétez ATLAS_REPO dans config.php.';
    if (file_exists(__DIR__ . '/.git')) return 'Ce dossier est un dépôt Git : utilisez « git pull » pour ne pas écraser votre travail.';
    $missing = array_filter(['curl', 'openssl', 'zip', 'tokenizer'], static fn(string $name): bool => !extension_loaded($name));
    if ($missing) return 'Extension(s) PHP à activer : ' . implode(', ', $missing) . '.';
    if (DB_PATH !== DB_PATH_DEFAULT && !is_file(LOCAL_CONFIG_PATH)) return 'DB_PATH a été modifié dans config.php, qui sera remplacé : déplacez ce réglage dans data/local.php (voir README).';
    return '';
}

// GET vers GitHub. Avec $toFile, le corps est écrit dans ce fichier et la fonction renvoie ''.
function update_http_get(string $url, int $timeout, ?string $toFile = null): string
{
    if (!extension_loaded('curl')) throw new RuntimeException('L’extension PHP curl doit être activée.');
    $headers = ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28'];
    if (GITHUB_TOKEN !== '') $headers[] = 'Authorization: Bearer ' . GITHUB_TOKEN;
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_USERAGENT => 'Atlas-Updater',
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_NOPROGRESS => false,
        CURLOPT_PROGRESSFUNCTION => static fn($handle, $total, $received): int => $received > UPDATE_MAX_BYTES ? 1 : 0,
    ]);
    // PHP pour Windows n'embarque pas de certificats : utiliser ceux du système.
    if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) curl_setopt($curl, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
    $file = null;
    if ($toFile !== null) {
        $file = @fopen($toFile, 'wb');
        if (!$file) throw new RuntimeException('Impossible d’écrire dans le dossier privé des données.');
        curl_setopt($curl, CURLOPT_FILE, $file);
    } else {
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    }
    $body = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    if ($file && !fclose($file)) $body = false;
    if ($body === false) throw new RuntimeException('GitHub est injoignable' . ($error !== '' ? ' (' . $error . ')' : '') . '.');
    if ($status === 404) throw new RuntimeException('Aucune version publiée sur ' . ATLAS_REPO . ', ou dépôt privé sans jeton valide.');
    if ($status === 401) throw new RuntimeException('Le jeton GitHub est refusé ou expiré.');
    if ($status === 403 || $status === 429) throw new RuntimeException('GitHub refuse la demande (trop de vérifications, ou jeton sans accès). Réessayez dans une heure.');
    if ($status !== 200) throw new RuntimeException('GitHub a répondu avec l’erreur ' . $status . '.');
    return $toFile === null ? (string)$body : '';
}

function update_fetch_release(): array
{
    $data = json_decode(update_http_get('https://api.github.com/repos/' . ATLAS_REPO . '/releases/latest', 8), true);
    $tag = is_array($data) ? (string)($data['tag_name'] ?? '') : '';
    if (!preg_match('/^v?(\d+\.\d+\.\d+)$/', $tag, $match)) throw new RuntimeException('Le tag de la dernière version doit ressembler à v1.2.0.');
    return [
        'version' => $match[1],
        'tag' => $tag,
        'notes' => text_substr((string)($data['body'] ?? ''), 0, 5000),
        'published_at' => (string)($data['published_at'] ?? ''),
    ];
}

// Versions publiées, de la plus récente à la plus ancienne, pour l'historique du panel admin.
// shortcut: les 100 dernières releases seulement (une page de l'API), à paginer si Atlas en publie davantage.
function update_fetch_history(): array
{
    $releases = json_decode(update_http_get('https://api.github.com/repos/' . ATLAS_REPO . '/releases?per_page=100', 8), true);
    $history = [];
    foreach (is_array($releases) ? $releases : [] as $release) {
        // Des tags ont déjà été publiés avec un V majuscule : l'historique les accepte.
        if (!empty($release['draft']) || !empty($release['prerelease']) || !preg_match('/^v?(\d+\.\d+\.\d+)$/i', (string)($release['tag_name'] ?? ''), $match)) continue;
        $history[$match[1]] ??= ['version' => $match[1], 'notes' => text_substr((string)($release['body'] ?? ''), 0, 5000), 'published_at' => (string)($release['published_at'] ?? '')];
    }
    uksort($history, static fn(string $a, string $b): int => version_compare($b, $a));
    return array_values($history);
}

// Mise en forme d'un texte de release : titres, listes, gras, code et liens https. Tout le reste est échappé.
function update_notes_html(string $notes): string
{
    $inline = static function (string $text): string {
        $html = '';
        foreach (preg_split('/`([^`]+)`/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $index => $part) {
            $part = e($part);
            $html .= $index % 2 ? '<code>' . $part . '</code>' : preg_replace(
                ['/\*\*(.+?)\*\*/', '#\[([^\[\]]+)\]\((https://[^\s()<>]+)\)#'],
                ['<strong>$1</strong>', '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>'],
                $part
            );
        }
        return $html;
    };
    $html = '';
    $open = '';
    $switch = static function (string $tag) use (&$html, &$open): void {
        if ($open === $tag) return;
        $html .= ($open !== '' ? '</' . $open . '>' : '') . ($tag !== '' ? '<' . $tag . '>' : '');
        $open = $tag;
    };
    foreach (preg_split('/\R/', $notes) ?: [] as $line) {
        $line = trim($line);
        // Le titre « # Atlas v1.2.3 » répète le numéro déjà affiché.
        if (preg_match('/^#+\s*Atlas v?\d+\.\d+\.\d+$/i', $line)) continue;
        if ($line === '') {
            if ($open === 'p') $switch('');
        } elseif (preg_match('/^#{1,6}\s+(.+)$/', $line, $match)) {
            $switch('');
            $html .= '<h4>' . $inline($match[1]) . '</h4>';
        } elseif (preg_match('/^(?:([-*+])|\d+[.)])\s+(.+)$/', $line, $match)) {
            $switch($match[1] !== '' ? 'ul' : 'ol');
            $html .= '<li>' . $inline($match[2]) . '</li>';
        } else {
            $html .= $open === 'p' ? '<br>' : '';
            $switch('p');
            $html .= $inline($line);
        }
    }
    $switch('');
    return $html;
}

// Dernier état connu ; interroge GitHub si $force ou si la vérification date de plus de 12 h.
// $cached : ne lit que le dernier état, sans jamais attendre GitHub.
function update_state(bool $force = false, bool $cached = false): array
{
    $path = update_private_dir() . DIRECTORY_SEPARATOR . 'update.json';
    $state = is_file($path) ? json_decode((string)@file_get_contents($path), true) : null;
    if (!is_array($state) || ($state['repo'] ?? '') !== ATLAS_REPO) $state = ['repo' => ATLAS_REPO, 'checked_at' => 0, 'release' => null, 'error' => ''];
    if (!$cached && update_configured() && ($force || !isset($state['history']) || time() - (int)$state['checked_at'] > UPDATE_CHECK_SECONDS)) {
        $state['error'] = '';
        try {
            $state['release'] = update_fetch_release();
            try {
                $state['history'] = update_fetch_history();
            } catch (RuntimeException) {
                // L'ancien historique reste affiché : il ne doit pas empêcher une mise à jour.
            }
        } catch (RuntimeException $exception) {
            $state['error'] = $exception->getMessage();
        }
        $state['history'] ??= [];
        $state['checked_at'] = time();
        @file_put_contents($path, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
    }
    $state['available'] = is_array($state['release']) && version_compare($state['release']['version'], APP_VERSION, '>');
    return $state;
}

// Lit et contrôle l'archive : [chemin relatif => contenu]. Rien n'est écrit tant que tout n'est pas valide.
function update_read_archive(string $zipPath, string $version): array
{
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) throw new RuntimeException('L’archive téléchargée est illisible.');
    $files = [];
    $size = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string)$zip->getNameIndex($i);
        // GitHub place tout dans un dossier racine « depot-commit/ ».
        $relative = explode('/', $name, 2)[1] ?? '';
        if ($relative === '' || str_ends_with($relative, '/')) continue;
        if (preg_match('#(^|/)\.\.?(/|$)|//|^/|[\\\\:\x00-\x1F]#', $relative)) throw new RuntimeException('L’archive contient un chemin interdit.');
        // Les données et les fichiers propres au dépôt ne sont jamais touchés.
        if (preg_match('#^(?:data|tests|_sauvegarde[^/]*)/#i', $relative)) continue;
        if ($relative[0] === '.' && $relative !== '.htaccess') continue;
        if (in_array($relative, OBSOLETE_FILES, true)) continue;
        $size += (int)($zip->statIndex($i)['size'] ?? 0);
        if ($size > UPDATE_MAX_BYTES) throw new RuntimeException('L’archive est trop volumineuse.');
        $content = $zip->getFromIndex($i);
        if ($content === false) throw new RuntimeException('L’archive téléchargée est abîmée.');
        if (str_ends_with($relative, '.php')) {
            try {
                token_get_all($content, TOKEN_PARSE);
            } catch (ParseError $error) {
                throw new RuntimeException('La nouvelle version contient une erreur PHP dans ' . $relative . ' (ligne ' . $error->getLine() . ').');
            }
        }
        $files[$relative] = $content;
    }
    $zip->close();
    // Les versions déjà installées exigent aussi ces cinq fichiers à la racine : ne pas les déplacer.
    foreach (['index.php', 'config.php', 'db.php', 'functions.php', 'update.php'] as $required) {
        if (!isset($files[$required])) throw new RuntimeException('L’archive ne contient pas ' . $required . ' à la racine du dépôt.');
    }
    if (!preg_match('/^const APP_VERSION = \'([^\']+)\';/m', $files['config.php'], $match) || $match[1] !== $version) {
        throw new RuntimeException('La release annonce ' . $version . ' mais son config.php indique ' . ($match[1] ?? 'aucune version') . '. Corrigez APP_VERSION puis republiez.');
    }
    return $files;
}

function update_remove_dir(string $dir): void
{
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
        $path = $dir . DIRECTORY_SEPARATOR . $entry;
        is_dir($path) && !is_link($path) ? update_remove_dir($path) : @unlink($path);
    }
    @rmdir($dir);
}

function update_write_file(string $path, string $content): void
{
    $directory = dirname($path);
    if (!is_dir($directory) && !@mkdir($directory, 0755, true)) throw new RuntimeException('Impossible de créer le dossier ' . basename($directory) . '.');
    $temporary = $path . '.atlas-new';
    $written = @file_put_contents($temporary, $content) === strlen($content);
    if ($written && is_file($path)) @chmod($temporary, fileperms($path) & 0777);
    // Sous Windows, rename() peut échouer si le fichier est ouvert : on recopie alors son contenu.
    $replaced = $written && (@rename($temporary, $path) || @copy($temporary, $path));
    if (is_file($temporary)) @unlink($temporary);
    if (!$replaced) {
        throw new RuntimeException('Impossible de remplacer ' . basename($path) . '.');
    }
    if (function_exists('opcache_invalidate')) @opcache_invalidate($path, true);
}

// Sauvegarde puis remplace les fichiers ; tout est remis en place si une écriture échoue.
// Un fichier retiré du dépôt reste sur le serveur tant qu'il n'est pas dans OBSOLETE_FILES (config.php).
function update_apply(array $files, string $root): string
{
    $changed = array_filter($files, static fn(string $content, string $relative): bool => !is_file($root . '/' . $relative) || file_get_contents($root . '/' . $relative) !== $content, ARRAY_FILTER_USE_BOTH);
    foreach (array_keys($changed) as $relative) {
        $target = $root . '/' . $relative;
        $parent = dirname($target);
        while (!is_dir($parent)) $parent = dirname($parent);
        if (!is_writable($parent) || (is_file($target) && !is_writable($target))) throw new RuntimeException('PHP n’a pas le droit de modifier ' . $relative . '. Rien n’a été changé.');
    }

    $backupRoot = update_private_dir() . DIRECTORY_SEPARATOR . 'backups';
    $backup = $backupRoot . DIRECTORY_SEPARATOR . 'atlas-' . date('Ymd-His') . '-v' . APP_VERSION;
    if (!@mkdir($backup, 0750, true)) throw new RuntimeException('Impossible de créer la sauvegarde. Rien n’a été changé.');
    if (db_driver() === 'sqlite') db()->exec('VACUUM INTO ' . db()->quote($backup . DIRECTORY_SEPARATOR . 'atlas.sqlite'));
    foreach (array_keys($changed) as $relative) {
        if (!is_file($root . '/' . $relative)) continue;
        $copy = $backup . '/fichiers/' . $relative;
        if ((!is_dir(dirname($copy)) && !@mkdir(dirname($copy), 0750, true)) || !@copy($root . '/' . $relative, $copy)) throw new RuntimeException('La sauvegarde a échoué. Rien n’a été changé.');
    }

    $done = [];
    try {
        foreach ($changed as $relative => $content) {
            update_write_file($root . '/' . $relative, $content);
            $done[] = $relative;
        }
    } catch (RuntimeException $exception) {
        foreach ($done as $relative) {
            $copy = $backup . '/fichiers/' . $relative;
            if (is_file($copy)) update_write_file($root . '/' . $relative, (string)file_get_contents($copy)); else @unlink($root . '/' . $relative);
        }
        throw new RuntimeException($exception->getMessage() . ' L’ancienne version a été remise en place.');
    }

    $backups = glob($backupRoot . DIRECTORY_SEPARATOR . 'atlas-*', GLOB_ONLYDIR) ?: [];
    foreach (array_slice($backups, 0, -UPDATE_BACKUPS_KEPT) as $old) update_remove_dir($old);
    return basename($backup);
}

// Range les OBSOLETE_FILES avec la dernière sauvegarde, pour qu'un retour en arrière les retrouve.
function update_remove_obsolete(string $root): void
{
    // Une mise à jour en cours peut encore être annulée : attendre qu'elle soit finie.
    $lock = @fopen(update_private_dir() . DIRECTORY_SEPARATOR . 'update.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return;
    $present = array_filter(OBSOLETE_FILES, static fn(string $file): bool => is_file($root . '/' . $file));
    $backupRoot = update_private_dir() . DIRECTORY_SEPARATOR . 'backups';
    $backups = glob($backupRoot . DIRECTORY_SEPARATOR . 'atlas-*', GLOB_ONLYDIR) ?: [];
    $target = $backups ? end($backups) . '/fichiers' : '';
    // Ne jamais écraser un fichier déjà sauvegardé.
    if ($target === '' || array_filter($present, static fn(string $file): bool => is_file($target . '/' . $file))) $target = $backupRoot . DIRECTORY_SEPARATOR . 'atlas-' . date('Ymd-His') . '-anciens/fichiers';
    if (is_dir($target) || @mkdir($target, 0750, true)) {
        foreach ($present as $file) {
            if (@rename($root . '/' . $file, $target . '/' . $file) && function_exists('opcache_invalidate')) @opcache_invalidate($root . '/' . $file, true);
        }
    }
    flock($lock, LOCK_UN);
    fclose($lock);
}

// Installe la dernière release et renvoie sa version.
function update_install(): string
{
    if (($blocker = update_blocker()) !== '') throw new RuntimeException($blocker);
    @set_time_limit(300);
    ignore_user_abort(true);
    $lock = @fopen(update_private_dir() . DIRECTORY_SEPARATOR . 'update.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('Une mise à jour est déjà en cours.');
    $archive = update_private_dir() . DIRECTORY_SEPARATOR . 'update.zip';
    try {
        $state = update_state(true);
        if ($state['error'] !== '') throw new RuntimeException($state['error']);
        if (!$state['available']) throw new RuntimeException('Atlas est déjà à jour.');
        $release = $state['release'];
        update_http_get('https://api.github.com/repos/' . ATLAS_REPO . '/zipball/' . rawurlencode($release['tag']), 120, $archive);
        update_apply(update_read_archive($archive, $release['version']), __DIR__);
        return $release['version'];
    } finally {
        if (is_file($archive)) @unlink($archive);
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
