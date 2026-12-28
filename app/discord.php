<?php
declare(strict_types=1);
if (!defined('ATLAS_ROUTE')) { http_response_code(404); exit; } // Page ouverte seulement par router.php.
require_once __DIR__ . '/../functions.php';

// Envoi des tableaux et de l'activité vers un salon Discord, par webhook (voir README, « Discord »).
// L'adresse du webhook est un secret : elle reste dans le dossier privé des données et n'est jamais réaffichée.

defined('DISCORD_API') || define('DISCORD_API', 'https://discord.com/api/v10');
const DISCORD_FILE_PREFIX = "<?php exit; ?>\n";
const DISCORD_CALLS_PER_FLUSH = 5;
const DISCORD_GROUP_SECONDS = 300;
const DISCORD_READ_ACTIONS = ['read_notifications', 'get_card', 'get_whiteboard', 'save_whiteboard', 'upload_whiteboard_image', 'toggle_star', 'set_list_pref', 'toggle_theme', 'save_theme', 'color_workspace', 'switch_workspace', ...TWOFA_ACTIONS];

/* ---------- Réglages et état ---------- */
function discord_path(): string
{
    return dirname(DB_PATH) . DIRECTORY_SEPARATOR . 'discord-config.php';
}

function discord_state(): ?array
{
    if (!is_file(discord_path())) return null;
    $state = json_decode(substr((string)file_get_contents(discord_path()), strlen(DISCORD_FILE_PREFIX)), true);
    return is_array($state) && !empty($state['webhook']) ? $state : null;
}

function discord_save_state(array $state): void
{
    $content = DISCORD_FILE_PREFIX . json_encode($state, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (@file_put_contents(discord_path(), $content, LOCK_EX) !== strlen($content)) throw new RuntimeException('Impossible d’enregistrer les réglages Discord dans le dossier privé des données.');
    @chmod(discord_path(), 0600);
}

// Une seule requête à la fois parle à Discord, sinon un message partirait en double. Renvoie false si le verrou est pris et $wait est faux.
function discord_locked(callable $work, bool $wait = true): bool
{
    $lock = @fopen(dirname(DB_PATH) . DIRECTORY_SEPARATOR . 'discord.lock', 'c');
    if (!$lock) throw new RuntimeException('Le dossier privé des données n’est pas accessible en écriture.');
    try {
        if (!flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) return false;
        $work();
        return true;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

// « identifiant/jeton » d'une adresse de webhook Discord, ou null. L'hôte n'est jamais repris de la saisie.
function discord_parse_webhook(string $url): ?string
{
    return preg_match('#^https://(?:(?:ptb|canary)\.)?discord(?:app)?\.com/api/(?:v\d{1,2}/)?webhooks/(\d{15,22}/[A-Za-z0-9_-]{40,120})/?$#', trim($url), $match) ? $match[1] : null;
}

/* ---------- Appels à Discord ---------- */
// Renvoie le code HTTP (0 si Discord est injoignable) et place la réponse dans $data.
function discord_http(string $method, string $path, ?array $payload = null, ?array &$data = null): int
{
    if (!extension_loaded('curl')) throw new RuntimeException('L’extension PHP curl doit être activée.');
    $curl = curl_init(DISCORD_API . '/webhooks/' . $path);
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_USERAGENT => 'Atlas',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    // PHP pour Windows n'embarque pas de certificats : utiliser ceux du système.
    if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) curl_setopt($curl, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
    if ($payload !== null) {
        // Aucun titre de carte ne doit pouvoir notifier @everyone.
        $payload['allowed_mentions'] = ['parse' => []];
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
    $body = curl_exec($curl);
    $decoded = is_string($body) ? json_decode($body, true) : null;
    $data = is_array($decoded) ? $decoded : [];
    return $body === false ? 0 : (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
}

// Appel pendant un envoi : met à jour l'état en cas de pause ou de webhook supprimé.
function discord_call(array &$state, string $method, string $path, ?array $payload = null, ?array &$data = null): int
{
    $status = discord_http($method, $state['webhook'] . $path, $payload, $data);
    if ($status >= 200 && $status < 300) {
        $state['error'] = '';
    } elseif ($status === 429) {
        $state['retry_at'] = time() + max(1, min(3600, (int)ceil((float)($data['retry_after'] ?? 30))));
    } elseif ($status === 401 || ($status === 404 && (int)($data['code'] ?? 0) === 10015)) {
        $state['disabled'] = true;
        $state['error'] = 'Ce webhook n’existe plus sur Discord. Créez-en un autre et collez son adresse ci-dessous.';
    } elseif ($status === 0 || $status >= 500) {
        $state['retry_at'] = time() + 60;
        $state['error'] = 'Discord est injoignable pour l’instant. Atlas réessaiera tout seul.';
    } elseif ($status !== 404) {
        atlas_debug_log(new RuntimeException('Discord a refusé un message (HTTP ' . $status . ') : ' . text_substr((string)json_encode($data), 0, 500)));
    }
    return $status;
}

function discord_paused(array $state): bool
{
    return !empty($state['disabled']) || (int)($state['retry_at'] ?? 0) > time();
}

/* ---------- Mise en forme ---------- */
function discord_text(string $text, int $max): string
{
    $text = trim((string)preg_replace('/\s+/u', ' ', $text));
    if (text_length($text) > $max) $text = text_substr($text, 0, $max - 1) . '…';
    return (string)preg_replace('/([\\\\*_~`|>#\[\]()<])/', '\\\\$1', $text);
}

function discord_link(array $state, int $projectId, int $taskId = 0): string
{
    return ($state['origin'] ?? '') === '' ? '' : $state['origin'] . route_url('', ['project' => $projectId], $taskId ? 'card-' . $taskId : '');
}

function discord_color(?string $color): int
{
    return (int)hexdec(substr(display_color($color), 1));
}

function discord_card_link(array $state, int $projectId, int $taskId, string $title, int $max): string
{
    $card = '**' . discord_text($title, $max) . '**';
    $url = $taskId ? discord_link($state, $projectId, $taskId) : '';
    return $url === '' ? $card : '[' . $card . '](' . $url . ')';
}

function discord_card_line(array $task, array $names, ?array $linkState): string
{
    $due = card_due_state($task);
    $done = (int)$task['completed'] === 1;
    $line = ($done ? '✅ ' : '▫️ ') . discord_card_link($linkState ?? [], (int)$task['project_id'], (int)$task['id'], (string)$task['title'], 70);
    if ($due !== 'none') $line .= ' · ' . ($due === 'done' ? '✅' : ($due === 'overdue' && !$done ? '⚠️' : '📅')) . ' ' . ($task['start_date'] ? format_date($task['start_date']) . ' → ' : '') . format_date($task['due_date']);
    elseif ($task['start_date']) $line .= ' · 📅 dès le ' . format_date($task['start_date']);
    if ((int)$task['check_total'] > 0) $line .= ' · ☑️ ' . (int)$task['check_done'] . '/' . (int)$task['check_total'];
    $members = array_intersect_key($names, array_flip($task['member_ids']));
    if ($members) $line .= ' · 👤 ' . discord_text(implode(', ', $members), 40);
    return $line;
}

// Les cartes d'une liste, coupées à $room caractères.
function discord_list_value(array $cards, array $names, ?array $linkState, int $room, bool &$cut): string
{
    $value = '';
    foreach ($cards as $position => $task) {
        $line = discord_card_line($task, $names, $linkState) . "\n";
        if (text_length($value . $line) > $room - 30) { $cut = true; return $value . '*… et ' . (count($cards) - $position) . ' de plus*'; }
        $value .= $line;
    }
    return $value;
}

// Le message d'un tableau : son avancement, puis chaque liste qui contient des cartes.
// Discord limite un message à 25 blocs, 1024 caractères par bloc et 6000 au total.
function discord_board_embed(array $project, array $state): array
{
    $projectId = (int)$project['id'];
    $names = array_column(project_members($projectId), 'name', 'id');
    $cards = [];
    foreach (project_tasks($projectId) as $task) $cards[(int)$task['list_id']][] = $task;
    $lists = project_lists($projectId);
    $filled = array_values(array_filter($lists, static fn(array $list): bool => isset($cards[(int)$list['id']])));
    $empty = array_filter($lists, static fn(array $list): bool => !isset($cards[(int)$list['id']]));
    $shown = array_slice($filled, 0, count($filled) > 25 ? 24 : 25);
    $room = min(950, intdiv(4500, max(1, count($shown))) - 60);
    $total = $done = 0;
    foreach ($filled as $list) {
        $total += count($cards[(int)$list['id']]);
        $done += count(array_filter($cards[(int)$list['id']], static fn(array $task): bool => (int)$task['completed'] === 1));
    }
    // Les liens prennent de la place : sans eux si une liste ne tient pas en entier.
    foreach ([$state, null] as $linkState) {
        $cut = false;
        $fields = [];
        foreach ($shown as $list) {
            $listCards = $cards[(int)$list['id']];
            $fields[] = ['name' => text_substr($list['name'], 0, 45) . ' · ' . count($listCards), 'value' => discord_list_value($listCards, $names, $linkState, $room, $cut), 'inline' => false];
        }
        if (!$cut) break;
    }
    if (count($filled) > count($shown)) $fields[] = ['name' => '…', 'value' => (count($filled) - count($shown)) . ' autres listes', 'inline' => false];
    $description = discord_text((string)$project['description'], 250);
    $steps = $total ? intdiv($done * 10, $total) : 0;
    $progress = $total ? str_repeat('🟩', $steps) . str_repeat('⬜', 10 - $steps) . ' **' . intdiv($done * 100, $total) . ' %** · ' . $done . ' carte' . ($done > 1 ? 's' : '') . ' sur ' . $total . ' terminée' . ($done > 1 ? 's' : '') : 'Aucune carte pour l’instant.';
    if ($empty && $total) $progress .= "\n*Listes vides : " . discord_text(implode(', ', array_column($empty, 'name')), 200) . '*';
    $embed = ['title' => '📋 ' . discord_text($project['name'], 120), 'description' => ltrim($description . "\n\n" . $progress), 'color' => discord_color($project['color']), 'fields' => $fields, 'footer' => ['text' => 'Mis à jour']];
    if (($url = discord_link($state, $projectId)) !== '') $embed['url'] = $url;
    return $embed;
}

/* ---------- Activité ---------- */
function discord_cursors(): array
{
    $cursors = [];
    foreach (['card_events', 'comments', 'audit_logs'] as $table) $cursors[$table] = (int)db()->query('SELECT COALESCE(MAX(id), 0) FROM ' . $table)->fetchColumn();
    return $cursors;
}

// Activité enregistrée par Atlas depuis le dernier envoi, de la plus ancienne à la plus récente.
function discord_new_activity(array $cursors): array
{
    $queries = [
        'card_events' => "SELECT e.id, e.created_at, e.text, '' AS entity_type, u.name AS author, t.id AS task_id, t.title, p.id AS project_id, p.name AS project_name, p.color FROM card_events e JOIN tasks t ON t.id = e.task_id JOIN projects p ON p.id = t.project_id LEFT JOIN users u ON u.id = e.user_id WHERE e.id > ? ORDER BY e.id LIMIT 20",
        'comments' => "SELECT c.id, c.created_at, c.body AS text, '' AS entity_type, u.name AS author, t.id AS task_id, t.title, p.id AS project_id, p.name AS project_name, p.color FROM comments c JOIN tasks t ON t.id = c.task_id JOIN projects p ON p.id = t.project_id LEFT JOIN users u ON u.id = c.user_id WHERE c.id > ? ORDER BY c.id LIMIT 20",
        'audit_logs' => "SELECT a.id, a.created_at, a.action AS text, a.entity_type, u.name AS author, 0 AS task_id, l.name AS title, p.id AS project_id, p.name AS project_name, p.color, p.status FROM audit_logs a LEFT JOIN lists l ON a.entity_type = 'list' AND l.id = a.entity_id JOIN projects p ON p.id = CASE WHEN a.entity_type = 'list' THEN l.project_id ELSE a.entity_id END LEFT JOIN users u ON u.id = a.user_id WHERE a.id > ? AND a.entity_type IN ('list', 'project') ORDER BY a.id LIMIT 20",
    ];
    $rows = [];
    foreach ($queries as $source => $sql) {
        $stmt = db()->prepare($sql);
        $stmt->execute([$cursors[$source]]);
        foreach ($stmt->fetchAll() as $row) $rows[] = ['source' => $source] + $row;
    }
    usort($rows, static fn(array $a, array $b): int => [$a['created_at'], $a['source'], (int)$a['id']] <=> [$b['created_at'], $b['source'], (int)$b['id']]);
    return $rows;
}

// Pictogramme d'une ligne d'activité, choisi d'après son verbe (les noms entre « » sont ignorés).
function discord_icon(string $text): string
{
    $text = (string)preg_replace('/« .*? »/u', '', $text);
    foreach ([
        '^a déplacé' => '➡️', '^a copié' => '📄', '^a supprimé' => '🗑️', 'étiquette' => '🏷️', 'le fichier' => '📎', 'couverture' => '🖼️',
        '^a rouvert|non terminée' => '↩️', '^a (terminé|marqué)' => '✅', 'échéance|le début' => '📅',
        '^a utilisé|automatisations' => '⚡', '^a (archivé|restauré|réactivé)' => '📦',
        '^a (rejoint|quitté|confié)|(de|à) cette carte|personne|membre' => '👤', '^a (ajouté|créé)' => '➕',
    ] as $pattern => $icon) if (preg_match('/' . $pattern . '/u', $text)) return $icon;
    return '✏️';
}

function discord_activity_line(array $row, array $state): string
{
    $author = ' **' . discord_text($row['author'] ?? 'Ancien membre', 60) . '** ';
    if ($row['source'] === 'comments') return '💬' . $author . "a commenté\n> " . discord_text($row['text'], 400);
    $text = $row['text'];
    if ($row['source'] === 'audit_logs') {
        $list = ' la liste « ' . $row['title'] . ' »';
        $texts = [
            'list' => ['create' => 'a ajouté' . $list, 'rename' => 'a renommé une liste en « ' . $row['title'] . ' »', 'move' => 'a déplacé' . $list, 'archive' => 'a archivé' . $list, 'restore' => 'a restauré' . $list],
            'project' => ['create' => 'a créé ce tableau', 'update' => 'a modifié ce tableau', 'archive' => 'a archivé ce tableau', 'toggle_status' => $row['status'] === 'active' ? 'a réactivé ce tableau' : 'a archivé ce tableau', 'automation' => 'a modifié les automatisations', 'labels' => 'a modifié les étiquettes du tableau', 'add_member' => 'a ajouté un membre au tableau', 'remove_member' => 'a retiré un membre du tableau'],
        ];
        $text = $texts[$row['entity_type']][$row['text']] ?? '';
        if ($text === '') return '';
    }
    return discord_icon($text) . $author . preg_replace('/« (.+?) »/u', '**$1**', discord_text($text, 300));
}

// Envoie l'activité en attente, un bloc par carte. Le curseur n'avance qu'après un envoi réussi : rien n'est perdu si Discord est en panne.
function discord_send_activity(array &$state): void
{
    for ($batch = 0; $batch < 3; $batch++) {
        $cursors = $state['cursors'];
        $embeds = [];
        $length = 0;
        $pending = $state['pending'] ?? [];
        $items = array_merge($pending, discord_new_activity($cursors));
        if (!$items) return;
        $hasComment = false;
        // Une liste entière déplacée, copiée ou archivée : une ligne pour toutes ses cartes, au lieu d'un bloc par carte.
        $bulkKey = static fn(array $row): string => ($row['source'] ?? '') === 'card_events' && str_contains($row['text'], 'cette carte') ? $row['project_id'] . '|' . $row['author'] . '|' . $row['text'] : '';
        $bulk = array_filter(array_count_values(array_map($bulkKey, $items)), static fn(int $count): bool => $count > 3);
        unset($bulk['']);
        $announced = [];
        foreach ($items as $row) {
            $projectId = (int)$row['project_id'];
            $taskId = (int)($row['task_id'] ?? 0);
            $same = $bulkKey($row);
            if (isset($bulk[$same])) {
                if (isset($announced[$same])) { $cursors[$row['source']] = (int)$row['id']; continue; }
                $announced[$same] = true;
                $taskId = 0;
                $row['text'] = str_replace('cette carte', $bulk[$same] . ' cartes', $row['text']);
            }
            $key = $projectId . '-' . $taskId;
            $line = in_array($projectId, $state['excluded'], true) ? '' : ($row['line'] ?? discord_activity_line($row, $state));
            if ($line !== '') {
                $length += text_length($line) + 1 + (isset($embeds[$key]) ? 0 : 200);
                if ($length > 5000 || (!isset($embeds[$key]) && count($embeds) === 10)) break;
                if (!isset($embeds[$key])) {
                    $embeds[$key] = ['author' => ['name' => text_substr($row['project_name'], 0, 60)], 'color' => discord_color($row['color']), 'description' => ''];
                    if ($taskId) {
                        $embeds[$key]['title'] = discord_text($row['title'], 120);
                        if (($url = discord_link($state, $projectId, $taskId)) !== '') $embeds[$key]['url'] = $url;
                    }
                }
                if (text_length($embeds[$key]['description'] . $line) > 3900) break;
                $embeds[$key]['description'] .= $line . "\n";
                $hasComment = $hasComment || ($row['source'] ?? '') === 'comments';
            }
            if (isset($row['line'])) array_shift($pending); else $cursors[$row['source']] = (int)$row['id'];
        }
        if ($embeds) {
            discord_post_activity($state, $embeds, $hasComment);
            if (discord_paused($state)) return;
        }
        $state['cursors'] = $cursors;
        $state['pending'] = $pending;
        discord_save_state($state);
    }
}

// Plusieurs changements de suite sur une carte complètent le même message. Un commentaire ouvre toujours un nouveau message, pour qu'il se voie.
function discord_post_activity(array &$state, array $embeds, bool $hasComment): void
{
    $key = count($embeds) === 1 ? (string)array_key_first($embeds) : '';
    $last = $state['last'] ?? null;
    if ($key !== '' && !$hasComment && $last && $last['key'] === $key && time() - $last['at'] < DISCORD_GROUP_SECONDS) {
        $merged = $embeds[$key];
        foreach (explode("\n", rtrim($merged['description'])) as $line) if (!str_ends_with("\n" . $last['text'], "\n" . $line . "\n")) $last['text'] .= $line . "\n";
        $merged['description'] = $last['text'];
        if (text_length($last['text']) < 1500) {
            $status = discord_call($state, 'PATCH', '/messages/' . rawurlencode($last['id']), ['embeds' => [$merged + ['timestamp' => gmdate('c')]]]);
            if ($status !== 404) {
                if ($status >= 200 && $status < 300) $state['last'] = ['at' => time()] + $last;
                return;
            }
        }
    }
    $payload = array_map(static fn(array $embed): array => $embed + ['timestamp' => gmdate('c')], array_values($embeds));
    $status = discord_call($state, 'POST', '?wait=true', ['username' => APP_NAME, 'embeds' => $payload], $data);
    $state['last'] = $status === 200 && $key !== '' && !empty($data['id']) ? ['key' => $key, 'id' => (string)$data['id'], 'at' => time(), 'text' => $embeds[$key]['description']] : null;
}

// Une fois par jour : cartes et sous-tâches en retard, à rendre aujourd'hui ou demain.
function discord_send_due(array &$state): void
{
    $today = date('Y-m-d');
    if (($state['due_day'] ?? '') === $today) return;
    $open = "p.status = 'active' AND l.archived = 0 AND t.archived = 0 AND t.completed = 0";
    $board = 'JOIN projects p ON p.id = t.project_id JOIN lists l ON l.id = t.list_id';
    $stmt = db()->prepare("SELECT t.id AS id, t.title, '' AS item, t.due_date AS due, p.id AS project_id, p.name AS project_name FROM tasks t $board WHERE $open AND t.due_done = 0 AND t.due_date <= ? UNION ALL SELECT t.id AS id, t.title, i.text, i.due_date, p.id, p.name FROM checklist_items i JOIN checklists k ON k.id = i.checklist_id JOIN tasks t ON t.id = k.task_id $board WHERE $open AND i.done = 0 AND i.due_date <= ? ORDER BY due, id");
    $limit = date('Y-m-d', strtotime('+1 day'));
    $stmt->execute([$limit, $limit]);
    $rows = array_values(array_filter($stmt->fetchAll(), static fn(array $row): bool => !in_array((int)$row['project_id'], $state['excluded'], true)));
    if ($rows) {
        $groups = [];
        foreach (array_slice($rows, 0, 15) as $row) {
            $group = $row['due'] < $today ? '⚠️ En retard' : ($row['due'] === $today ? '📅 Aujourd’hui' : '🗓️ Demain');
            $groups[$group][] = '▫️ ' . discord_card_link($state, (int)$row['project_id'], (int)$row['id'], $row['title'], 80) . ($row['item'] !== '' ? ' › ' . discord_text($row['item'], 80) : '') . ' · ' . discord_text($row['project_name'], 40) . ($row['due'] < $today ? ' · ' . format_date($row['due']) : '');
        }
        $lines = [];
        foreach ($groups as $group => $items) $lines[] = '**' . $group . "**\n" . implode("\n", $items);
        if (count($rows) > 15) $lines[] = '*… et ' . (count($rows) - 15) . ' de plus*';
        $state['last'] = null;
        discord_call($state, 'POST', '?wait=true', ['username' => APP_NAME, 'embeds' => [['title' => '⏰ Échéances du ' . format_date($today), 'color' => 0xF2A541, 'description' => implode("\n\n", $lines)]]]);
        if (discord_paused($state)) return;
    }
    $state['due_day'] = $today;
    discord_save_state($state);
}

/* ---------- Tableaux : un message par tableau, modifié sur place ---------- */
// shortcut: tous les tableaux sont relus après chaque modification, cibler le tableau touché s'il y en a plus d'une cinquantaine.
function discord_sync_boards(array &$state): void
{
    $calls = 0;
    $boards = [];
    foreach (db()->query("SELECT id, name, description, color FROM projects WHERE status = 'active' ORDER BY id")->fetchAll() as $project) {
        if (!in_array((int)$project['id'], $state['excluded'], true)) $boards[(int)$project['id']] = $project;
    }
    foreach (array_diff_key($state['messages'], $boards) as $projectId => $message) {
        $state['trash'][] = $message['id'];
        unset($state['messages'][$projectId]);
    }
    while ($state['trash']) {
        if ($calls++ >= DISCORD_CALLS_PER_FLUSH) return;
        discord_call($state, 'DELETE', '/messages/' . rawurlencode((string)$state['trash'][0]));
        if (discord_paused($state)) return;
        array_shift($state['trash']);
        discord_save_state($state);
    }
    foreach ($boards as $projectId => $project) {
        $embed = discord_board_embed($project, $state);
        $hash = md5(serialize($embed));
        $payload = ['embeds' => [$embed + ['timestamp' => gmdate('c')]]];
        $message = $state['messages'][$projectId] ?? null;
        if ($message && $message['hash'] === $hash) continue;
        if ($calls++ >= DISCORD_CALLS_PER_FLUSH) return;
        $id = $message['id'] ?? '';
        $status = $id === '' ? 404 : discord_call($state, 'PATCH', '/messages/' . rawurlencode($id), $payload);
        if (discord_paused($state)) return;
        if ($status === 404) {
            // Premier envoi, ou message supprimé à la main dans Discord.
            $state['last'] = null;
            $status = discord_call($state, 'POST', '?wait=true', ['username' => APP_NAME] + $payload, $data);
            if (discord_paused($state)) return;
            $id = $status === 200 ? (string)($data['id'] ?? '') : '';
        }
        $state['messages'][$projectId] = ['id' => $id, 'hash' => $hash];
        discord_save_state($state);
    }
    $state['dirty'] = false;
    $state['board_day'] = date('Y-m-d');
}

function discord_flush(bool $changed, ?array $removed): void
{
    discord_locked(static function () use ($changed, $removed): void {
        $state = discord_state();
        if (!$state) return;
        if ($removed) $state['pending'] = array_slice([...($state['pending'] ?? []), $removed], -50);
        if ($changed) $state['dirty'] = true;
        $before = $changed || $removed ? null : $state;
        if (!discord_paused($state)) {
            discord_send_activity($state);
            if (!discord_paused($state)) discord_send_due($state);
            // Les retards changent avec la date, même si personne ne touche au tableau.
            if (!discord_paused($state) && (!empty($state['dirty']) || ($state['board_day'] ?? '') !== date('Y-m-d'))) discord_sync_boards($state);
        }
        if ($state !== $before) discord_save_state($state);
    }, $changed);
}

/* ---------- Branchement sur action.php ---------- */
// Une fois la carte, la liste ou le tableau supprimé, son nom n'est plus en base : on le lit avant.
function discord_item_to_remove(string $action, array $user): ?array
{
    [$table, $key, $label] = ['delete_task' => ['tasks', 'task_id', 'la carte'], 'delete_list' => ['lists', 'list_id', 'la liste'], 'delete_project' => ['projects', 'project_id', 'le tableau']][$action] ?? ['', '', ''];
    if ($table === '') return null;
    $stmt = db()->prepare('SELECT x.' . ($table === 'tasks' ? 'title' : 'name') . ' AS label, p.id AS project_id, p.name AS project_name, p.color FROM ' . $table . ' x JOIN projects p ON p.id = x.' . ($table === 'projects' ? 'id' : 'project_id') . ' WHERE x.id = ?');
    $stmt->execute([post_int($key)]);
    $row = $stmt->fetch();
    if (!$row) return null;
    return ['table' => $table, 'id' => post_int($key), 'project_id' => (int)$row['project_id'], 'project_name' => $row['project_name'], 'color' => $row['color'], 'line' => '🗑️ **' . discord_text($user['name'], 60) . '** a supprimé ' . $label . ' **' . discord_text($row['label'], 100) . '**'];
}

// À appeler avant de traiter l'action : l'envoi à Discord se fait à la fin, une fois la réponse partie vers le navigateur.
function discord_watch(string $action, array $user): void
{
    if (in_array($action, DISCORD_READ_ACTIONS, true) || (!is_file(discord_path()) && $action !== 'save_discord')) return;
    $removed = null;
    try {
        $removed = discord_item_to_remove($action, $user);
    } catch (Throwable $exception) {
        atlas_debug_log($exception);
    }
    ob_start();
    register_shutdown_function(static function () use ($action, $removed): void {
        try {
            send_response_first();
            if (db()->inTransaction()) db()->rollBack();
            if ($removed) {
                $exists = db()->prepare('SELECT 1 FROM ' . $removed['table'] . ' WHERE id = ?');
                $exists->execute([$removed['id']]);
                // Suppression refusée : rien à annoncer.
                if ($exists->fetchColumn()) $removed = null;
            }
            discord_flush($action !== 'get_notifications', $removed);
        } catch (Throwable $exception) {
            // Discord ne doit jamais faire échouer une action d'Atlas.
            atlas_debug_log($exception);
        }
    });
}

/* ---------- Actions du panel admin ---------- */
function discord_origin(): string
{
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    // Un lien vers localhost ne s'ouvrirait que sur ce PC : dans ce cas, pas de liens.
    if (!preg_match('/^[A-Za-z0-9.-]+(?::\d{1,5})?$/', $host) || preg_match('/^(?:localhost|127\.)/i', $host)) return '';
    return (request_is_https() ? 'https://' : 'http://') . $host;
}

function discord_connect(string $url, array $boardIds): string
{
    $webhook = $url === '' ? null : discord_parse_webhook($url);
    if ($url !== '' && $webhook === null) throw new RuntimeException('Cette adresse n’est pas un webhook Discord. Elle doit commencer par https://discord.com/api/webhooks/');
    $name = '';
    if ($webhook !== null) {
        $status = discord_http('GET', $webhook, null, $data);
        if ($status === 0) throw new RuntimeException('Discord est injoignable. Vérifiez la connexion internet du serveur.');
        if ($status !== 200) throw new RuntimeException($status === 401 || $status === 404 ? 'Discord ne reconnaît pas ce webhook. Copiez à nouveau son adresse.' : 'Discord a répondu avec l’erreur ' . $status . '. Réessayez dans une minute.');
        $name = text_substr((string)($data['name'] ?? ''), 0, 80);
    }
    discord_locked(static function () use ($webhook, $name, $boardIds): void {
        $state = discord_state();
        if ($webhook === null && !$state) throw new RuntimeException('Collez l’adresse du webhook Discord.');
        if ($webhook !== null && ($state['webhook'] ?? '') !== $webhook) $state = ['webhook' => $webhook, 'cursors' => discord_cursors(), 'messages' => [], 'trash' => [], 'pending' => []];
        if ($webhook !== null) $state = array_merge($state, ['name' => $name, 'disabled' => false, 'error' => '', 'retry_at' => 0]);
        $all = array_map('intval', db()->query('SELECT id FROM projects')->fetchAll(PDO::FETCH_COLUMN));
        $state['excluded'] = array_values(array_diff($all, $boardIds));
        $state['origin'] = discord_origin();
        discord_save_state($state);
    });
    return $name;
}

function discord_repost(): void
{
    discord_locked(static function (): void {
        $state = discord_state();
        if (!$state) throw new RuntimeException('Aucun webhook Discord n’est relié.');
        foreach ($state['messages'] as $message) if ($message['id'] !== '') $state['trash'][] = $message['id'];
        $state['messages'] = [];
        discord_save_state($state);
    });
}

function discord_disconnect(): void
{
    discord_locked(static function (): void {
        if (is_file(discord_path()) && !@unlink(discord_path())) throw new RuntimeException('Impossible de supprimer les réglages Discord.');
    });
}

function discord_admin_section(array $projects): void
{
    $state = discord_state();
    $excluded = $state['excluded'] ?? [];
    $hidden = static fn(string $action): string => '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '"><input type="hidden" name="action" value="' . $action . '">';
    $actionUrl = e(route_url('action'));
    ?>
        <div class="adm-grid">
            <article class="adm-card adm-update adm-span-2">
                <div class="adm-card-head"><div><h2><?= $state ? 'Relié à Discord' : 'Relier un salon Discord' ?></h2><p><?= $state ? 'Webhook « ' . e($state['name'] ?? '') . ' ». Son adresse est gardée secrète et n’est pas réaffichée.' : 'Atlas y publie vos tableaux et tout ce qui s’y passe.' ?></p></div></div>
                <?php if (!empty($state['error'])): ?><p class="adm-update-note is-warn"><?= e($state['error']) ?></p><?php endif; ?>
                <?php if (!extension_loaded('curl')): ?><p class="adm-update-note is-warn">L’extension PHP curl doit être activée sur le serveur.</p><?php endif; ?>
                <form class="admin-form" method="post" action="<?= $actionUrl ?>"><?= $hidden('save_discord') ?>
                    <label>Adresse du webhook<input name="webhook" type="password" maxlength="300" autocomplete="new-password" placeholder="<?= $state ? 'Laisser vide pour garder le webhook actuel' : 'https://discord.com/api/webhooks/…' ?>" <?= $state ? '' : 'required' ?>></label>
                    <div class="field"><span class="field-title">Tableaux visibles sur Discord</span>
                        <?php foreach ($projects as $project): ?><label class="check-row"><input type="checkbox" name="boards[]" value="<?= (int)$project['id'] ?>" <?= in_array((int)$project['id'], $excluded, true) ? '' : 'checked' ?>> <?= e($project['name']) ?></label><?php endforeach; ?>
                        <small>Toutes les personnes du salon verront les cartes et les commentaires de ces tableaux. Un nouveau tableau est ajouté automatiquement.</small>
                    </div>
                    <button class="button primary" type="submit"><?= $state ? 'Enregistrer' : 'Relier' ?></button>
                </form>
                <?php if ($state): ?><div class="modal-actions">
                    <form method="post" action="<?= $actionUrl ?>"><?= $hidden('repost_discord') ?><button class="button secondary" type="submit">Republier les tableaux en bas du salon</button></form>
                    <form method="post" action="<?= $actionUrl ?>" data-confirm="Arrêter l’envoi vers Discord ? Les messages déjà publiés restent dans le salon."><?= $hidden('disconnect_discord') ?><button class="button danger" type="submit">Déconnecter</button></form>
                </div><?php endif; ?>
            </article>
            <article class="adm-card adm-span-2">
                <div class="adm-card-head"><div><h2>Où trouver l’adresse ?</h2></div></div>
                <ul class="adm-checks">
                    <li class="is-ok"><b>1. Ouvrez les paramètres du salon</b><small>La roue dentée à côté du nom du salon, dans Discord</small></li>
                    <li class="is-ok"><b>2. Intégrations, puis Webhooks</b><small>Il faut le droit « Gérer les webhooks »</small></li>
                    <li class="is-ok"><b>3. Nouveau webhook, puis Copier l’URL</b><small>Collez-la ici. Ne la partagez pas : elle permet d’écrire dans le salon</small></li>
                </ul>
            </article>
        </div>
    <?php
}
