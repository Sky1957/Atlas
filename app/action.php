<?php
declare(strict_types=1);
if (!defined('ATLAS_ROUTE')) { http_response_code(404); exit; } // Page ouverte seulement par router.php.
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../update.php';
require_once __DIR__ . '/discord.php';
require_once __DIR__ . '/twofa.php';
$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Méthode non autorisée.');
}
$isAjax = is_fetch_request();
verify_csrf();
$action = post_string('action', 60);
// Signale la modification aux pages ouvertes. Avant discord_watch(), qui répond au navigateur puis continue lentement.
if (!in_array($action, [...DISCORD_READ_ACTIONS, 'get_notifications'], true)) {
    // Lu maintenant : après une suppression, la carte ou la liste n'existe plus.
    $liveBoardId = str_contains($action, 'project') ? 0 : (int)(task_project_id(post_int('task_id')) ?? list_project_id(post_int('list_id')) ?? post_int('project_id'));
    register_shutdown_function(static function () use ($liveBoardId): void {
        try {
            if (db()->inTransaction()) db()->rollBack();
            touch_board($liveBoardId);
        } catch (Throwable $exception) {
            atlas_debug_log($exception);
        }
    });
}
discord_watch($action, $user);

function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}


// Réponse standard après une modification de carte : HTML de la carte sur le tableau + détails de la fiche.
function card_response(int $taskId, array $user, array $extra = []): never
{
    $projectId = (int)task_project_id($taskId);
    $task = task_row($taskId);
    if (!$task) json_response(['ok' => true, 'deleted' => true] + $extra);
    $members = [];
    foreach (project_members($projectId) as $member) $members[(int)$member['id']] = $member;
    json_response(['ok' => true, 'card_html' => render_card_front($task, board_labels($projectId), $members), 'card' => card_details($taskId, $user)] + $extra);
}

function require_task(array $user, string $key = 'task_id'): int
{
    $taskId = post_int($key);
    if (!task_access($taskId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
    return $taskId;
}

// Supprime du disque les fichiers dont la pièce jointe n'existe plus (carte, liste, tableau supprimés).
// Type réel d'un fichier envoyé. getimagesize() fait partie de PHP : il marche même sans l'extension fileinfo (désactivée par défaut sous Windows).
function detect_upload_mime(string $path): string
{
    $image = @getimagesize($path);
    if ($image !== false && isset(UPLOAD_IMAGE_TYPES[$image['mime'] ?? ''])) return (string)$image['mime'];
    if (function_exists('finfo_open')) {
        $mime = (string)finfo_file(finfo_open(FILEINFO_MIME_TYPE), $path);
        if (!isset(UPLOAD_IMAGE_TYPES[$mime])) return $mime ?: 'application/octet-stream';
    }
    return 'application/octet-stream';
}

// Range une image recadrée dans la page (photo de profil, couverture) et renvoie son nom.
function store_cropped_image(string $key): string
{
    $file = $_FILES[$key] ?? null;
    if (!is_array($file) || is_array($file['error'] ?? null)) throw new RuntimeException('Aucune image reçue.');
    if (in_array((int)$file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || (int)$file['size'] > CROPPED_MAX_BYTES) throw new RuntimeException('L’image doit faire au plus 2 Mo.');
    if ((int)$file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) throw new RuntimeException('L’envoi de l’image a échoué.');
    $dimensions = @getimagesize((string)$file['tmp_name']);
    if ($dimensions === false || !isset(UPLOAD_IMAGE_TYPES[$dimensions['mime']])) throw new RuntimeException('Choisissez une image PNG, JPEG, GIF ou WebP.');
    // Une image minuscule en octets mais immense en pixels bloquerait le navigateur des autres.
    if (max($dimensions[0], $dimensions[1]) > 6000) throw new RuntimeException('L’image doit faire au plus 6000 pixels de côté.');
    if (!is_dir(UPLOAD_DIR) && !@mkdir(UPLOAD_DIR, 0750, true)) throw new RuntimeException('Le dossier data/uploads ne peut pas être créé.');
    $stored = bin2hex(random_bytes(16));
    if (!move_uploaded_file((string)$file['tmp_name'], UPLOAD_DIR . DIRECTORY_SEPARATOR . $stored)) throw new RuntimeException('Impossible d’enregistrer l’image.');
    return $stored;
}

function purge_orphan_uploads(): void
{
    if (!is_dir(UPLOAD_DIR)) return;
    $known = array_flip(db()->query('SELECT stored_name FROM attachments UNION SELECT stored_name FROM whiteboard_images UNION SELECT avatar FROM users WHERE avatar IS NOT NULL UNION SELECT cover_name FROM attachments WHERE cover_name IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN));
    foreach (scandir(UPLOAD_DIR) ?: [] as $file) {
        if (preg_match('/^[a-f0-9]{32}$/', $file) && !isset($known[$file])) @unlink(UPLOAD_DIR . DIRECTORY_SEPARATOR . $file);
    }
}

// Date envoyée par le navigateur : null si elle est vide.
function post_date(string $key): ?string
{
    $date = post_string($key, 10) ?: null;
    if (!valid_date($date)) throw new RuntimeException('Date invalide.');
    return $date;
}

function check_date_order(?string $start, ?string $due): void
{
    if ($start && $due && $start > $due) throw new RuntimeException('Le début doit être avant la fin.');
}

function checklist_task_id(int $checklistId): int
{
    $stmt = db()->prepare('SELECT task_id FROM checklists WHERE id = ?');
    $stmt->execute([$checklistId]);
    return (int)$stmt->fetchColumn();
}

function list_name(int $listId): string
{
    $stmt = db()->prepare('SELECT name FROM lists WHERE id = ?');
    $stmt->execute([$listId]);
    return (string)$stmt->fetchColumn();
}

// Copie une carte avec ses étiquettes, ses membres et ses checklists (décochées), dans une transaction ouverte par l'appelant.
function copy_task(PDO $pdo, array $source, int $listId, int $position, string $title, int $userId): int
{
    $pdo->prepare('INSERT INTO tasks (project_id, list_id, title, description, position, priority, start_date, due_date, due_done, cover, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$source['project_id'], $listId, $title, $source['description'], $position, $source['priority'], $source['start_date'], $source['due_date'], $source['due_done'], $source['cover'], $userId]);
    $copyId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO card_labels (task_id, label_id) SELECT ?, label_id FROM card_labels WHERE task_id = ?')->execute([$copyId, $source['id']]);
    $pdo->prepare('INSERT INTO card_members (task_id, user_id) SELECT ?, user_id FROM card_members WHERE task_id = ?')->execute([$copyId, $source['id']]);
    $checklists = $pdo->prepare('SELECT id, title, position FROM checklists WHERE task_id = ?');
    $checklists->execute([$source['id']]);
    foreach ($checklists->fetchAll() as $checklist) {
        $pdo->prepare('INSERT INTO checklists (task_id, title, position) VALUES (?, ?, ?)')->execute([$copyId, $checklist['title'], $checklist['position']]);
        $pdo->prepare('INSERT INTO checklist_items (checklist_id, text, done, position, start_date, due_date, user_id) SELECT ?, text, 0, position, start_date, due_date, user_id FROM checklist_items WHERE checklist_id = ?')->execute([(int)$pdo->lastInsertId(), (int)$checklist['id']]);
    }
    return $copyId;
}

// Liste active d'un tableau que la personne peut ouvrir.
function require_list(array $user, string $key = 'list_id'): array
{
    $stmt = db()->prepare('SELECT * FROM lists WHERE id = ? AND archived = 0');
    $stmt->execute([post_int($key)]);
    $list = $stmt->fetch();
    if (!$list || !project_access((int)$list['project_id'], (int)$user['id'])) throw new RuntimeException('Cette liste est introuvable ou vous n’y avez pas accès.');
    return $list;
}

function list_cards(int $listId): array
{
    $stmt = db()->prepare('SELECT * FROM tasks WHERE list_id = ? AND archived = 0 ORDER BY position, id');
    $stmt->execute([$listId]);
    return $stmt->fetchAll();
}

$pdo = db();

try {
    foreach (ACTION_PERMISSIONS[$action] ?? [] as $permission) {
        if (!user_can($user, $permission)) throw new RuntimeException('Votre compte n’a pas ce droit : ' . '« ' . PERMISSIONS[$permission]['label'] . ' »' . '.');
    }
    switch ($action) {
        case 'update_profile':
            $name = post_string('name', 100);
            $email = strtolower(post_string('email', 190));
            if (text_length($name) < 2 || !valid_email($email)) throw new RuntimeException('Nom et adresse email valides requis.');
            $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ? AND id != ? LIMIT 1');
            $stmt->execute([$email, $user['id']]);
            if ($stmt->fetchColumn()) throw new RuntimeException('Cette adresse email est déjà utilisée.');
            // Sinon, une session laissée ouverte suffirait à détourner les codes de connexion.
            if ($email !== strtolower($user['email']) && (int)login_account('id', (int)$user['id'])['twofa_email'] === 1) throw new RuntimeException('Retirez d’abord les codes par e-mail, puis changez d’adresse.');
            $pdo->prepare('UPDATE users SET name = ?, email = ? WHERE id = ?')->execute([$name, $email, $user['id']]);
            audit('update_profile', 'user', (int)$user['id']);
            flash('success', 'Profil mis à jour.');
            redirect(route_url('profile'));
        case 'save_avatar':
            $stored = store_cropped_image('avatar');
            $pdo->prepare('UPDATE users SET avatar = ? WHERE id = ?')->execute([$stored, $user['id']]);
            purge_orphan_uploads();
            audit('update_profile', 'user', (int)$user['id']);
            flash('success', post_string('whole', 1) === '1' ? 'Photo enregistrée sans recadrage : la protection contre le pistage de votre navigateur l’empêche.' : 'Photo de profil enregistrée.');
            redirect(route_url('profile'));
        case 'remove_avatar':
            $pdo->prepare('UPDATE users SET avatar = NULL WHERE id = ?')->execute([$user['id']]);
            purge_orphan_uploads();
            audit('update_profile', 'user', (int)$user['id']);
            flash('success', 'Photo de profil retirée.');
            redirect(route_url('profile'));
        case 'change_password':
            $currentPassword = post_secret('current_password');
            $newPassword = post_secret('new_password');
            $confirmation = post_secret('new_password_confirmation');
            $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$user['id']]);
            $hash = (string)$stmt->fetchColumn();
            if (!password_verify($currentPassword, $hash)) throw new RuntimeException('Le mot de passe actuel est incorrect.');
            if (text_length($newPassword) < security_setting('password_min') || $newPassword !== $confirmation) throw new RuntimeException('Le nouveau mot de passe doit contenir ' . security_setting('password_min') . ' caractères minimum et les deux saisies doivent correspondre.');
            set_user_password((int)$user['id'], $newPassword);
            audit('change_password', 'user', (int)$user['id']);
            flash('success', 'Mot de passe modifié.');
            redirect(route_url('profile'));
        case 'unlock_security':
        case 'save_login_mode':
        case 'start_totp':
        case 'confirm_totp':
        case 'cancel_setup':
        case 'remove_totp':
        case 'start_email_codes':
        case 'confirm_email_codes':
        case 'remove_email_codes':
        case 'new_recovery_codes':
            $message = twofa_action($action, $user);
            if (!in_array($action, ['unlock_security', 'start_totp', 'cancel_setup', 'start_email_codes'], true)) audit('change_login_mode', 'user', (int)$user['id']);
            if ($message !== '') flash('success', $message);
            redirect(action_return_url($action));
        case 'create_task':
            $listId = post_int('list_id');
            $projectId = $listId > 0 ? (int)(list_project_id($listId) ?? 0) : post_int('project_id');
            if (!project_access($projectId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            if ($listId <= 0) $listId = (int)project_lists($projectId)[0]['id'];
            $title = post_string('title', 160);
            if ($title === '') throw new RuntimeException('Le titre est obligatoire.');
            $priority = in_array(post_string('priority', 20), ['low', 'medium', 'high'], true) ? post_string('priority', 20) : 'medium';
            $positionStmt = $pdo->prepare('SELECT COALESCE(MAX(position), -1) + 1 FROM tasks WHERE list_id = ?');
            $positionStmt->execute([$listId]);
            $position = max(0, (int)$positionStmt->fetchColumn());
            $stmt = $pdo->prepare('INSERT INTO tasks (project_id, list_id, title, description, position, priority, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$projectId, $listId, $title, post_string('description', 2000), $position, $priority, $user['id']]);
            $taskId = (int)$pdo->lastInsertId();
            audit('create', 'task', $taskId);
            card_event($taskId, 'a ajouté cette carte à « ' . list_name($listId) . ' »');
            fire_automations($taskId, 'card_created', $listId, $user);
            if ($isAjax) card_response($taskId, $user);
            flash('success', 'Carte créée.');
            redirect(route_url('', ['project' => $projectId]));
        case 'update_task':
            $taskId = post_int('task_id');
            if (!task_access($taskId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            $projectId = (int)task_project_id($taskId);
            $title = post_string('title', 160);
            if ($title === '') throw new RuntimeException('Le titre est obligatoire.');
            $priority = in_array(post_string('priority', 20), ['low', 'medium', 'high'], true) ? post_string('priority', 20) : 'medium';
            $assignee = post_int('assignee_id') ?: null;
            if ($assignee !== null) { $memberCheck = $pdo->prepare('SELECT 1 FROM project_members WHERE project_id = ? AND user_id = ? LIMIT 1'); $memberCheck->execute([$projectId, $assignee]); if (!$memberCheck->fetchColumn()) throw new RuntimeException('Membre invalide pour ce tableau.'); }
            $dueDate = post_string('due_date', 10) ?: null;
            if (!valid_date($dueDate)) throw new RuntimeException('Échéance invalide.');
            $before = task_row($taskId);
            $oldListId = (int)$before['list_id'];
            $listId = post_int('list_id');
            if ($listId <= 0 || list_project_id($listId) !== $projectId) $listId = $oldListId;
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare('UPDATE tasks SET title = ?, description = ?, priority = ?, assignee_id = ?, due_date = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
                $stmt->execute([$title, post_string('description', 2000), $priority, $assignee, $dueDate, $taskId]);
                if ($listId !== $oldListId) place_task($pdo, $taskId, $listId, PHP_INT_MAX);
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $exception;
            }
            card_change_events($taskId, $before, ['title' => $title, 'description' => post_string('description', 2000), 'due_date' => $dueDate]);
            if ($listId !== $oldListId) card_event($taskId, 'a déplacé cette carte de « ' . list_name($oldListId) . ' » vers « ' . list_name($listId) . ' »', $oldListId);
            audit('update', 'task', $taskId);
            flash('success', 'Carte mise à jour.');
            redirect(route_url('', ['project' => $projectId]));
        case 'move_task':
            $taskId = post_int('task_id');
            if (!task_access($taskId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            $projectId = (int)task_project_id($taskId);
            $listId = post_int('list_id');
            if (list_project_id($listId) !== $projectId) throw new RuntimeException('Liste invalide.');
            $fromList = $pdo->prepare('SELECT list_id FROM tasks WHERE id = ?');
            $fromList->execute([$taskId]);
            $fromListId = (int)$fromList->fetchColumn();
            if ($fromListId !== $listId) card_event($taskId, 'a déplacé cette carte de « ' . list_name($fromListId) . ' » vers « ' . list_name($listId) . ' »', $listId);
            $pdo->beginTransaction();
            try {
                place_task($pdo, $taskId, $listId, max(0, post_int('position')));
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $exception;
            }
            audit('move', 'task', $taskId);
            $automated = $fromListId !== $listId && fire_automations($taskId, 'card_moved', $listId, $user);
            if ($isAjax && $automated) card_response($taskId, $user, ['automated' => true]);
            if ($isAjax) json_response(['ok' => true]);
            redirect(route_url('', ['project' => $projectId]));
        case 'delete_task':
            $taskId = post_int('task_id');
            if (!task_access($taskId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            $projectId = (int)task_project_id($taskId);
            $pdo->prepare('DELETE FROM tasks WHERE id = ?')->execute([$taskId]);
            purge_orphan_uploads();
            audit('delete', 'task', $taskId);
            if ($isAjax) json_response(['ok' => true]);
            flash('success', 'Carte supprimée.');
            redirect(route_url('', ['project' => $projectId]));
        case 'create_list':
            $projectId = post_int('project_id');
            if (!project_access($projectId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            $name = post_string('name', 120);
            if ($name === '') throw new RuntimeException('Le titre de la liste est obligatoire.');
            $positionStmt = $pdo->prepare('SELECT COALESCE(MAX(position), -1) + 1 FROM lists WHERE project_id = ?');
            $positionStmt->execute([$projectId]);
            $pdo->prepare('INSERT INTO lists (project_id, name, position) VALUES (?, ?, ?)')->execute([$projectId, $name, (int)$positionStmt->fetchColumn()]);
            $listId = (int)$pdo->lastInsertId();
            audit('create', 'list', $listId);
            if ($isAjax) json_response(['ok' => true, 'list' => ['id' => $listId, 'name' => $name]]);
            redirect(route_url('', ['project' => $projectId]));
        case 'rename_list':
            $listId = post_int('list_id');
            $projectId = (int)(list_project_id($listId) ?? 0);
            if (!project_access($projectId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            $name = post_string('name', 120);
            if ($name === '') throw new RuntimeException('Le titre de la liste est obligatoire.');
            $pdo->prepare('UPDATE lists SET name = ? WHERE id = ?')->execute([$name, $listId]);
            audit('rename', 'list', $listId);
            if ($isAjax) json_response(['ok' => true, 'name' => $name]);
            redirect(route_url('', ['project' => $projectId]));
        case 'color_list':
            $listId = post_int('list_id');
            $projectId = (int)(list_project_id($listId) ?? 0);
            if (!project_access($projectId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            $color = strtolower(post_string('color', 7));
            if ($color !== '' && !valid_color($color)) throw new RuntimeException('Cette couleur n’est pas valide.');
            $pdo->prepare('UPDATE lists SET color = ? WHERE id = ?')->execute([$color ?: null, $listId]);
            audit('color', 'list', $listId);
            json_response(['ok' => true]);
        case 'move_list':
            $listId = post_int('list_id');
            $projectId = (int)(list_project_id($listId) ?? 0);
            if (!project_access($projectId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            $pdo->beginTransaction();
            place_list($pdo, $projectId, $listId, post_int('position'));
            $pdo->commit();
            audit('move', 'list', $listId);
            if ($isAjax) json_response(['ok' => true]);
            redirect(route_url('', ['project' => $projectId]));
        case 'copy_list':
            $list = require_list($user);
            $projectId = (int)$list['project_id'];
            $name = post_string('name', 120);
            if ($name === '') throw new RuntimeException('Le titre de la liste est obligatoire.');
            $position = array_search((int)$list['id'], array_map(static fn(array $item): int => (int)$item['id'], project_lists($projectId)), true);
            $copies = [];
            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO lists (project_id, name, color) VALUES (?, ?, ?)')->execute([$projectId, $name, $list['color']]);
            $listId = (int)$pdo->lastInsertId();
            place_list($pdo, $projectId, $listId, (int)$position + 1);
            foreach (list_cards((int)$list['id']) as $index => $card) $copies[] = copy_task($pdo, $card, $listId, $index, $card['title'], (int)$user['id']);
            $pdo->commit();
            audit('create', 'list', $listId);
            foreach ($copies as $copyId) {
                card_event($copyId, 'a copié cette carte avec la liste « ' . $list['name'] . ' »');
                fire_automations($copyId, 'card_copied', 0, $user);
            }
            json_response(['ok' => true]);
        case 'move_all_cards':
            $from = require_list($user);
            $to = require_list($user, 'to_list_id');
            if ((int)$from['project_id'] !== (int)$to['project_id'] || $from['id'] === $to['id']) throw new RuntimeException('Liste invalide.');
            $cards = list_cards((int)$from['id']);
            $pdo->beginTransaction();
            $next = $pdo->prepare('SELECT COALESCE(MAX(position), -1) + 1 FROM tasks WHERE list_id = ?');
            $next->execute([(int)$to['id']]);
            $position = (int)$next->fetchColumn();
            $update = $pdo->prepare('UPDATE tasks SET list_id = ?, position = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
            foreach ($cards as $card) $update->execute([(int)$to['id'], $position++, (int)$card['id']]);
            $pdo->commit();
            foreach ($cards as $card) {
                card_event((int)$card['id'], 'a déplacé cette carte de « ' . $from['name'] . ' » vers « ' . $to['name'] . ' »', (int)$from['id']);
                fire_automations((int)$card['id'], 'card_moved', (int)$to['id'], $user);
            }
            json_response(['ok' => true]);
        case 'archive_all_cards':
            $list = require_list($user);
            foreach (list_cards((int)$list['id']) as $card) {
                $pdo->prepare('UPDATE tasks SET archived = 1 WHERE id = ?')->execute([(int)$card['id']]);
                card_event((int)$card['id'], 'a archivé cette carte');
                fire_automations((int)$card['id'], 'card_archived', 0, $user);
            }
            json_response(['ok' => true]);
        case 'sort_list':
            $list = require_list($user);
            $every = post_string('every', 10);
            $by = post_string('by', 10);
            if ($every !== '' && (!in_array($every, ['day', 'monday'], true) || !isset(LIST_SORTS[$by]))) throw new RuntimeException('Tri invalide.');
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE lists SET sort_every = ?, sort_by = ?, sorted_on = ? WHERE id = ?')->execute($every === '' ? [null, null, null, (int)$list['id']] : [$every, $by, date('Y-m-d'), (int)$list['id']]);
            // Trié tout de suite aussi : on voit le résultat sans attendre demain.
            if ($every !== '') sort_list($pdo, (int)$list['id'], $by);
            $pdo->commit();
            audit('automation', 'project', (int)$list['project_id']);
            json_response(['ok' => true]);
        case 'set_list_pref':
            $list = require_list($user);
            $pref = post_string('pref', 10);
            if (!in_array($pref, ['collapsed', 'pinned', 'watched'], true)) throw new RuntimeException('Réglage invalide.');
            $pdo->prepare(db_insert_ignore_sql('list_prefs', 'list_id, user_id', '(?, ?)'))->execute([(int)$list['id'], (int)$user['id']]);
            $pdo->prepare('UPDATE list_prefs SET ' . $pref . ' = ? WHERE list_id = ? AND user_id = ?')->execute([post_int('value') === 1 ? 1 : 0, (int)$list['id'], (int)$user['id']]);
            json_response(['ok' => true]);
        case 'delete_list':
            $listId = post_int('list_id');
            $projectId = (int)(list_project_id($listId) ?? 0);
            if (!project_access($projectId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            $count = $pdo->prepare('SELECT COUNT(*) FROM lists WHERE project_id = ? AND archived = 0 AND id != ?');
            $count->execute([$projectId, $listId]);
            $isArchived = $pdo->prepare('SELECT archived FROM lists WHERE id = ?');
            $isArchived->execute([$listId]);
            if ((int)$isArchived->fetchColumn() === 0 && (int)$count->fetchColumn() === 0) throw new RuntimeException('Un tableau doit garder au moins une liste.');
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM tasks WHERE list_id = ?')->execute([$listId]);
            $pdo->prepare('DELETE FROM lists WHERE id = ?')->execute([$listId]);
            $pdo->commit();
            purge_orphan_uploads();
            audit('delete', 'list', $listId);
            if ($isAjax) json_response(['ok' => true]);
            flash('success', 'Liste supprimée.');
            redirect(route_url('', ['project' => $projectId]));
        case 'get_notifications':
            generate_due_notifications((int)$user['id']);
            if ($user['role'] === 'admin') {
                generate_update_notification((int)$user['id']);
                // GitHub est interrogé (au plus toutes les 12 h) une fois la réponse envoyée : personne n'attend.
                ob_start();
                register_shutdown_function(static function (): void {
                    send_response_first();
                    update_state();
                });
            }
            json_response(['ok' => true] + user_notifications((int)$user['id']));
        case 'read_notifications':
            $notificationId = post_int('notification_id');
            $now = date('Y-m-d H:i:s');
            if ($notificationId > 0) $pdo->prepare('UPDATE notifications SET read_at = ? WHERE id = ? AND user_id = ? AND read_at IS NULL')->execute([$now, $notificationId, $user['id']]);
            else $pdo->prepare('UPDATE notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL')->execute([$now, $user['id']]);
            json_response(['ok' => true] + user_notifications((int)$user['id']));
        case 'upload_whiteboard_image':
            $projectId = post_int('project_id');
            if (!project_access($projectId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            $file = $_FILES['file'] ?? null;
            if (!is_array($file) || is_array($file['error'] ?? null)) throw new RuntimeException('Aucune image reçue.');
            if ((int)$file['error'] === UPLOAD_ERR_INI_SIZE || (int)$file['error'] === UPLOAD_ERR_FORM_SIZE) throw new RuntimeException('Image trop lourde pour la configuration PHP (upload_max_filesize).');
            if ((int)$file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) throw new RuntimeException('L’envoi de l’image a échoué.');
            $size = (int)$file['size'];
            if ($size <= 0 || $size > UPLOAD_MAX_BYTES) throw new RuntimeException('L’image doit faire au plus 10 Mo.');
            $mime = detect_upload_mime((string)$file['tmp_name']);
            $dimensions = @getimagesize((string)$file['tmp_name']);
            if (!isset(UPLOAD_IMAGE_TYPES[$mime]) || $dimensions === false) throw new RuntimeException('Seules les images PNG, JPEG, GIF et WebP peuvent être collées.');
            if (!is_dir(UPLOAD_DIR) && !@mkdir(UPLOAD_DIR, 0750, true)) throw new RuntimeException('Le dossier data/uploads ne peut pas être créé.');
            $stored = bin2hex(random_bytes(16));
            if (!move_uploaded_file((string)$file['tmp_name'], UPLOAD_DIR . DIRECTORY_SEPARATOR . $stored)) throw new RuntimeException('Impossible d’enregistrer l’image.');
            $pdo->prepare('INSERT INTO whiteboard_images (project_id, user_id, stored_name, mime, size) VALUES (?, ?, ?, ?, ?)')->execute([$projectId, $user['id'], $stored, $mime, $size]);
            $imageId = (int)$pdo->lastInsertId();
            json_response(['ok' => true, 'image_id' => $imageId, 'url' => route_url('attachment', ['wb' => $imageId]), 'width' => (int)$dimensions[0], 'height' => (int)$dimensions[1]]);
        case 'get_whiteboard':
        case 'save_whiteboard':
            $projectId = post_int('project_id');
            if (!project_access($projectId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            if ($action === 'get_whiteboard') {
                // Rien de nouveau : ne pas renvoyer tout le dessin à chaque vérification.
                $known = $pdo->prepare('SELECT revision FROM whiteboards WHERE project_id = ?');
                $known->execute([$projectId]);
                if ((int)$known->fetchColumn() === post_int('revision')) json_response(['ok' => true, 'revision' => post_int('revision')]);
            }
            $current = $pdo->prepare('SELECT data, revision FROM whiteboards WHERE project_id = ?');
            $current->execute([$projectId]);
            $row = $current->fetch() ?: ['data' => '{"elements":[]}', 'revision' => 0];
            if ($action === 'get_whiteboard') json_response(['ok' => true, 'revision' => (int)$row['revision'], 'data' => json_decode((string)$row['data'], true)]);
            $raw = (string)($_POST['data'] ?? '');
            if (strlen($raw) > 4 * 1024 * 1024) throw new RuntimeException('Le tableau blanc est trop lourd (4 Mo maximum).');
            $decoded = json_decode($raw, true);
            if (!is_array($decoded) || !is_array($decoded['elements'] ?? null)) throw new RuntimeException('Données du tableau blanc invalides.');
            // Si quelqu'un d'autre a enregistré entre-temps, on renvoie sa version au lieu d'écraser.
            if (post_int('revision') !== (int)$row['revision']) json_response(['ok' => true, 'conflict' => true, 'revision' => (int)$row['revision'], 'data' => json_decode((string)$row['data'], true)]);
            $revision = (int)$row['revision'] + 1;
            $data = json_encode(['elements' => array_values($decoded['elements'])], JSON_UNESCAPED_UNICODE);
            if ((int)$row['revision'] === 0) $pdo->prepare('INSERT INTO whiteboards (project_id, data, revision, updated_by) VALUES (?, ?, ?, ?)')->execute([$projectId, $data, $revision, $user['id']]);
            else $pdo->prepare('UPDATE whiteboards SET data = ?, revision = ?, updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE project_id = ?')->execute([$data, $revision, $user['id'], $projectId]);
            json_response(['ok' => true, 'revision' => $revision]);
        case 'save_automation':
            $projectId = post_int('project_id');
            if (!project_access($projectId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            $kind = post_string('kind', 20) === 'card_button' ? 'card_button' : 'rule';
            $name = post_string('name', 100);
            $trigger = $kind === 'rule' ? post_string('trigger_type', 30) : null;
            if ($kind === 'rule' && !isset(AUTOMATION_TRIGGERS[$trigger])) throw new RuntimeException('Déclencheur invalide.');
            $memberIds = array_map(static fn(array $member): int => (int)$member['id'], project_members($projectId));
            $targetKind = $kind === 'rule' ? AUTOMATION_TARGETS[$trigger] ?? null : null;
            $triggerTarget = $targetKind ? max(0, post_int('trigger_list_id')) : 0;
            $targetExists = $triggerTarget === 0 || match ($targetKind) {
                'list' => list_project_id($triggerTarget) === $projectId,
                'label' => isset(board_labels($projectId)[$triggerTarget]),
                'member' => in_array($triggerTarget, $memberIds, true),
                'button' => in_array($triggerTarget, array_column(board_automations($projectId, 'card_button'), 'id'), true),
            };
            if (!$targetExists) throw new RuntimeException('La liste, l’étiquette, le membre ou le bouton choisi n’existe plus.');
            $triggerUser = $kind === 'rule' ? max(0, post_int('trigger_user_id')) : 0;
            if ($triggerUser > 0 && !in_array($triggerUser, $memberIds, true)) throw new RuntimeException('La personne choisie ne fait pas partie du tableau.');
            $decoded = json_decode(post_string('actions', 20000), true);
            $actions = sanitize_automation_actions(is_array($decoded) ? $decoded : [], $projectId, $kind);
            // Un bouton sans action sert à déclencher des règles, par exemple une par personne.
            if (!$actions && ($kind === 'rule' || $decoded)) throw new RuntimeException('Ajoutez au moins une action.');
            if ($name === '' && $kind === 'card_button') $name = 'Bouton';
            $onlyAdded = $kind === 'card_button' && post_int('only_added') === 1 ? 1 : 0;
            $membersOnly = $kind === 'card_button' && post_int('members_only') === 1 ? 1 : 0;
            $automationId = post_int('automation_id');
            if ($automationId > 0) {
                $pdo->prepare('UPDATE automations SET name = ?, trigger_type = ?, trigger_list_id = ?, trigger_user_id = ?, actions = ?, only_added = ?, members_only = ? WHERE id = ? AND project_id = ?')->execute([$name, $trigger, $triggerTarget, $triggerUser, json_encode($actions, JSON_UNESCAPED_UNICODE), $onlyAdded, $membersOnly, $automationId, $projectId]);
            } else {
                $pdo->prepare('INSERT INTO automations (project_id, kind, name, trigger_type, trigger_list_id, trigger_user_id, actions, only_added, members_only, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$projectId, $kind, $name, $trigger, $triggerTarget, $triggerUser, json_encode($actions, JSON_UNESCAPED_UNICODE), $onlyAdded, $membersOnly, $user['id']]);
            }
            audit('automation', 'project', $projectId);
            json_response(['ok' => true, 'automations' => board_automations($projectId)]);
        case 'toggle_automation':
        case 'delete_automation':
            $projectId = post_int('project_id');
            if (!project_access($projectId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            if ($action === 'delete_automation') $pdo->prepare('DELETE FROM automations WHERE id = ? AND project_id = ?')->execute([post_int('automation_id'), $projectId]);
            else $pdo->prepare('UPDATE automations SET enabled = 1 - enabled WHERE id = ? AND project_id = ?')->execute([post_int('automation_id'), $projectId]);
            audit('automation', 'project', $projectId);
            json_response(['ok' => true, 'automations' => board_automations($projectId)]);
        case 'run_card_button':
            $taskId = require_task($user);
            $button = null;
            foreach (board_automations((int)task_project_id($taskId), 'card_button') as $candidate) if ($candidate['id'] === post_int('automation_id')) $button = $candidate;
            if (!$button || !$button['enabled']) throw new RuntimeException('Bouton introuvable.');
            if ($button['members_only']) {
                $isMember = $pdo->prepare('SELECT 1 FROM card_members WHERE task_id = ? AND user_id = ?');
                $isMember->execute([$taskId, $user['id']]);
                if (!$isMember->fetchColumn()) throw new RuntimeException('Seuls les membres de la carte peuvent utiliser ce bouton.');
            }
            $state = $pdo->prepare('SELECT removed FROM card_buttons WHERE task_id = ? AND automation_id = ?');
            $state->execute([$taskId, $button['id']]);
            $removed = $state->fetchColumn();
            if ($removed === false ? $button['only_added'] : (int)$removed === 1) throw new RuntimeException('Ce bouton n’est pas sur cette carte.');
            card_event($taskId, 'a utilisé le bouton « ' . $button['name'] . ' »');
            foreach (run_automation_actions($taskId, $button['actions'], $user, 'bouton « ' . $button['name'] . ' »') as [$next, $nextTarget]) fire_automations($taskId, $next, $nextTarget, $user, 1);
            fire_automations($taskId, 'button_pressed', $button['id'], $user);
            card_response($taskId, $user);
        case 'get_card':
            card_response(require_task($user), $user);
        case 'update_card':
            $taskId = require_task($user);
            $projectId = (int)task_project_id($taskId);
            $before = task_row($taskId);
            $fields = [];
            if (isset($_POST['title'])) { $title = post_string('title', 160); if ($title === '') throw new RuntimeException('Le titre est obligatoire.'); $fields['title'] = $title; }
            if (isset($_POST['description'])) $fields['description'] = post_string('description', 5000);
            if (isset($_POST['due_date'])) { $due = post_string('due_date', 10) ?: null; if (!valid_date($due)) throw new RuntimeException('Échéance invalide.'); $fields['due_date'] = $due; if ($due === null) $fields['due_done'] = 0; }
            if (isset($_POST['start_date'])) $fields['start_date'] = post_date('start_date');
            if (isset($_POST['start_date']) || isset($_POST['due_date'])) check_date_order(array_key_exists('start_date', $fields) ? $fields['start_date'] : $before['start_date'], array_key_exists('due_date', $fields) ? $fields['due_date'] : $before['due_date']);
            if (isset($_POST['due_done'])) { $fields['due_done'] = post_int('due_done') ? 1 : 0; }
            if (isset($_POST['cover'])) { $fields['cover'] = label_color(post_string('cover', 20), '') ?: null; if ($fields['cover'] !== null) $fields['cover_attachment_id'] = null; }
            if (isset($_POST['completed'])) { $fields['completed'] = post_int('completed') ? 1 : 0; }
            if ($fields) {
                $sql = implode(', ', array_map(static fn(string $column): string => $column . ' = ?', array_keys($fields)));
                $pdo->prepare('UPDATE tasks SET ' . $sql . ', updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([...array_values($fields), $taskId]);
                card_change_events($taskId, $before, $fields);
            }
            if (isset($_POST['list_id'])) {
                $listId = post_int('list_id');
                $current = $pdo->prepare('SELECT list_id FROM tasks WHERE id = ?');
                $current->execute([$taskId]);
                $oldListId = (int)$current->fetchColumn();
                if ($listId !== $oldListId && list_project_id($listId) === $projectId) {
                    $pdo->beginTransaction();
                    place_task($pdo, $taskId, $listId, PHP_INT_MAX);
                    $pdo->commit();
                    card_event($taskId, 'a déplacé cette carte de « ' . list_name($oldListId) . ' » vers « ' . list_name($listId) . ' »');
                    fire_automations($taskId, 'card_moved', $listId, $user);
                }
            }
            $changed = static fn(string $field): bool => array_key_exists($field, $fields) && (string)$fields[$field] !== (string)$before[$field];
            if ($changed('title')) fire_automations($taskId, 'card_renamed', 0, $user);
            if ($changed('description')) fire_automations($taskId, 'description_changed', 0, $user);
            if ($changed('cover') || (!empty($fields['cover']) && $before['cover_attachment_id'])) fire_automations($taskId, 'cover_changed', 0, $user);
            if ($changed('due_date')) fire_automations($taskId, $fields['due_date'] === null ? 'due_removed' : 'due_set', 0, $user);
            if ($changed('completed')) fire_automations($taskId, $fields['completed'] ? 'card_completed' : 'card_uncompleted', 0, $user);
            if (isset($_POST['due_done']) && $changed('due_done')) fire_automations($taskId, $fields['due_done'] ? 'due_done' : 'due_undone', 0, $user);
            audit('update', 'task', $taskId);
            card_response($taskId, $user);
        case 'upload_attachment':
            $taskId = require_task($user);
            $file = $_FILES['file'] ?? null;
            if (!is_array($file) || is_array($file['error'] ?? null)) throw new RuntimeException('Aucun fichier reçu.');
            if ((int)$file['error'] === UPLOAD_ERR_INI_SIZE || (int)$file['error'] === UPLOAD_ERR_FORM_SIZE) throw new RuntimeException('Fichier trop lourd pour la configuration PHP (upload_max_filesize).');
            if ((int)$file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) throw new RuntimeException('L’envoi du fichier a échoué.');
            $size = (int)$file['size'];
            if ($size <= 0 || $size > UPLOAD_MAX_BYTES) throw new RuntimeException('Le fichier doit faire au plus 10 Mo.');
            $mime = detect_upload_mime((string)$file['tmp_name']);
            $filename = preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '_', basename((string)$file['name'])) ?: 'fichier';
            $filename = text_substr($filename, 0, 200);
            if (!is_dir(UPLOAD_DIR) && !@mkdir(UPLOAD_DIR, 0750, true)) throw new RuntimeException('Le dossier data/uploads ne peut pas être créé.');
            $stored = bin2hex(random_bytes(16));
            if (!move_uploaded_file((string)$file['tmp_name'], UPLOAD_DIR . DIRECTORY_SEPARATOR . $stored)) throw new RuntimeException('Impossible d’enregistrer le fichier.');
            $pdo->prepare('INSERT INTO attachments (task_id, user_id, filename, stored_name, mime, size) VALUES (?, ?, ?, ?, ?, ?)')->execute([$taskId, $user['id'], $filename, $stored, $mime, $size]);
            $attachmentId = (int)$pdo->lastInsertId();
            // La première image jointe devient l'image de couverture.
            if (isset(UPLOAD_IMAGE_TYPES[$mime])) $pdo->prepare('UPDATE tasks SET cover_attachment_id = ?, cover = NULL WHERE id = ? AND cover_attachment_id IS NULL')->execute([$attachmentId, $taskId]);
            card_event($taskId, 'a joint le fichier « ' . $filename . ' »');
            audit('upload', 'attachment', $attachmentId);
            fire_automations($taskId, 'attachment_added', 0, $user);
            card_response($taskId, $user);
        case 'delete_attachment':
        case 'set_cover_image':
            $attachmentId = post_int('attachment_id');
            $row = $pdo->prepare('SELECT task_id, mime, filename FROM attachments WHERE id = ?');
            $row->execute([$attachmentId]);
            $attachment = $row->fetch();
            $taskId = require_task($user);
            if ($action === 'set_cover_image' && $attachmentId === 0) {
                $removed = $pdo->prepare('UPDATE tasks SET cover_attachment_id = NULL WHERE id = ? AND cover_attachment_id IS NOT NULL');
                $removed->execute([$taskId]);
                if ($removed->rowCount() > 0) {
                    card_event($taskId, 'a retiré la couverture');
                    fire_automations($taskId, 'cover_changed', 0, $user);
                }
                card_response($taskId, $user);
            }
            if (!$attachment || (int)$attachment['task_id'] !== $taskId) throw new RuntimeException('Pièce jointe introuvable.');
            if ($action === 'set_cover_image') {
                if (!isset(UPLOAD_IMAGE_TYPES[$attachment['mime']])) throw new RuntimeException('Seule une image peut servir de couverture.');
                // Sans recadrage envoyé, l'image entière sert de couverture.
                $pdo->prepare('UPDATE attachments SET cover_name = ? WHERE id = ?')->execute([isset($_FILES['crop']) ? store_cropped_image('crop') : null, $attachmentId]);
                $pdo->prepare('UPDATE tasks SET cover_attachment_id = ?, cover = NULL WHERE id = ?')->execute([$attachmentId, $taskId]);
                purge_orphan_uploads();
            } else {
                $pdo->prepare('UPDATE tasks SET cover_attachment_id = NULL WHERE id = ? AND cover_attachment_id = ?')->execute([$taskId, $attachmentId]);
                $pdo->prepare('DELETE FROM attachments WHERE id = ?')->execute([$attachmentId]);
                purge_orphan_uploads();
            }
            card_event($taskId, $action === 'set_cover_image' ? 'a changé la couverture' : 'a supprimé le fichier « ' . $attachment['filename'] . ' »');
            fire_automations($taskId, $action === 'set_cover_image' ? 'cover_changed' : 'attachment_deleted', 0, $user);
            card_response($taskId, $user);
        case 'toggle_card_label':
            $taskId = require_task($user);
            $labelId = post_int('label_id');
            $check = $pdo->prepare('SELECT 1 FROM labels WHERE id = ? AND project_id = ?');
            $check->execute([$labelId, task_project_id($taskId)]);
            if (!$check->fetchColumn()) throw new RuntimeException('Étiquette introuvable.');
            $exists = $pdo->prepare('SELECT 1 FROM card_labels WHERE task_id = ? AND label_id = ?');
            $exists->execute([$taskId, $labelId]);
            $had = (bool)$exists->fetchColumn();
            if ($had) $pdo->prepare('DELETE FROM card_labels WHERE task_id = ? AND label_id = ?')->execute([$taskId, $labelId]);
            else $pdo->prepare('INSERT INTO card_labels (task_id, label_id) VALUES (?, ?)')->execute([$taskId, $labelId]);
            card_event($taskId, ($had ? 'a retiré l’étiquette ' : 'a ajouté l’étiquette ') . label_title($labelId));
            fire_automations($taskId, $had ? 'label_removed' : 'label_added', $labelId, $user);
            card_response($taskId, $user);
        case 'toggle_card_member':
            $taskId = require_task($user);
            $memberId = post_int('user_id');
            $check = $pdo->prepare('SELECT u.name FROM project_members pm JOIN users u ON u.id = pm.user_id WHERE pm.project_id = ? AND pm.user_id = ? AND u.is_active = 1');
            $check->execute([task_project_id($taskId), $memberId]);
            $memberName = $check->fetchColumn();
            if ($memberName === false) throw new RuntimeException('Ce membre ne fait pas partie du tableau.');
            $exists = $pdo->prepare('SELECT 1 FROM card_members WHERE task_id = ? AND user_id = ?');
            $exists->execute([$taskId, $memberId]);
            $had = (bool)$exists->fetchColumn();
            if ($had) {
                $pdo->prepare('DELETE FROM card_members WHERE task_id = ? AND user_id = ?')->execute([$taskId, $memberId]);
                card_event($taskId, $memberId === (int)$user['id'] ? 'a quitté cette carte' : 'a retiré ' . $memberName . ' de cette carte');
            } else {
                $pdo->prepare('INSERT INTO card_members (task_id, user_id) VALUES (?, ?)')->execute([$taskId, $memberId]);
                card_event($taskId, $memberId === (int)$user['id'] ? 'a rejoint cette carte' : 'a ajouté ' . $memberName . ' à cette carte');
                notify($memberId, $taskId, 'member', $user['name'] . ' vous a ajouté à la carte « ' . card_title($taskId) . ' ».');
            }
            fire_automations($taskId, $had ? 'member_removed' : 'member_added', $memberId, $user);
            card_response($taskId, $user);
        case 'save_label':
            $projectId = post_int('project_id');
            if (!project_access($projectId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            $name = post_string('name', 60);
            $color = label_color(post_string('color', 20));
            $labelId = post_int('label_id');
            if ($labelId > 0) {
                $stmt = $pdo->prepare('UPDATE labels SET name = ?, color = ? WHERE id = ? AND project_id = ?');
                $stmt->execute([$name, $color, $labelId, $projectId]);
            } else {
                $position = $pdo->prepare('SELECT COALESCE(MAX(position), -1) + 1 FROM labels WHERE project_id = ?');
                $position->execute([$projectId]);
                $pdo->prepare('INSERT INTO labels (project_id, name, color, position) VALUES (?, ?, ?, ?)')->execute([$projectId, $name, $color, (int)$position->fetchColumn()]);
                $labelId = (int)$pdo->lastInsertId();
            }
            audit('labels', 'project', $projectId);
            json_response(['ok' => true, 'label' => ['id' => $labelId, 'name' => $name, 'color' => $color]]);
        case 'delete_label':
            $projectId = post_int('project_id');
            if (!project_access($projectId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            $labelId = post_int('label_id');
            $pdo->prepare('DELETE FROM card_labels WHERE label_id IN (SELECT id FROM labels WHERE id = ? AND project_id = ?)')->execute([$labelId, $projectId]);
            $pdo->prepare('DELETE FROM labels WHERE id = ? AND project_id = ?')->execute([$labelId, $projectId]);
            audit('labels', 'project', $projectId);
            json_response(['ok' => true]);
        case 'add_checklist':
            $taskId = require_task($user);
            $title = post_string('title', 160) ?: 'Checklist';
            $position = $pdo->prepare('SELECT COALESCE(MAX(position), -1) + 1 FROM checklists WHERE task_id = ?');
            $position->execute([$taskId]);
            $pdo->prepare('INSERT INTO checklists (task_id, title, position) VALUES (?, ?, ?)')->execute([$taskId, $title, (int)$position->fetchColumn()]);
            $checklistId = (int)$pdo->lastInsertId();
            card_event($taskId, 'a ajouté la checklist « ' . $title . ' »');
            fire_automations($taskId, 'checklist_added', 0, $user);
            card_response($taskId, $user, ['checklist_id' => $checklistId]);
        case 'delete_checklist':
            $checklistId = post_int('checklist_id');
            $taskId = checklist_task_id($checklistId);
            if (!task_access($taskId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            $checklistTitle = $pdo->prepare('SELECT title FROM checklists WHERE id = ?');
            $checklistTitle->execute([$checklistId]);
            card_event($taskId, 'a supprimé la checklist « ' . $checklistTitle->fetchColumn() . ' »');
            $pdo->prepare('DELETE FROM checklist_items WHERE checklist_id = ?')->execute([$checklistId]);
            $pdo->prepare('DELETE FROM checklists WHERE id = ?')->execute([$checklistId]);
            fire_automations($taskId, 'checklist_deleted', 0, $user);
            card_response($taskId, $user);
        case 'add_check_item':
            $checklistId = post_int('checklist_id');
            $taskId = checklist_task_id($checklistId);
            if (!task_access($taskId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            $text = post_string('text', 500);
            if ($text === '') throw new RuntimeException('Le texte de l’élément est obligatoire.');
            $position = $pdo->prepare('SELECT COALESCE(MAX(position), -1) + 1 FROM checklist_items WHERE checklist_id = ?');
            $position->execute([$checklistId]);
            $pdo->prepare('INSERT INTO checklist_items (checklist_id, text, position) VALUES (?, ?, ?)')->execute([$checklistId, $text, (int)$position->fetchColumn()]);
            card_event($taskId, 'a ajouté la sous-tâche « ' . text_substr($text, 0, 200) . ' »');
            fire_automations($taskId, 'check_item_added', 0, $user);
            card_response($taskId, $user);
        case 'update_check_item':
            $itemId = post_int('item_id');
            $item = $pdo->prepare('SELECT i.text, i.start_date, i.due_date, i.user_id, k.task_id FROM checklist_items i JOIN checklists k ON k.id = i.checklist_id WHERE i.id = ?');
            $item->execute([$itemId]);
            $itemRow = $item->fetch();
            if (!$itemRow || !task_access((int)$itemRow['task_id'], (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            $start = isset($_POST['start_date']) ? post_date('start_date') : $itemRow['start_date'];
            $due = isset($_POST['due_date']) ? post_date('due_date') : $itemRow['due_date'];
            check_date_order($start, $due);
            $personId = isset($_POST['user_id']) ? (post_int('user_id') ?: null) : $itemRow['user_id'];
            if (isset($_POST['user_id']) && $personId !== null && !in_array($personId, array_map(static fn(array $member): int => (int)$member['id'], project_members((int)task_project_id((int)$itemRow['task_id']))), true)) throw new RuntimeException('Ce membre ne fait pas partie du tableau.');
            $pdo->prepare('UPDATE checklist_items SET start_date = ?, due_date = ?, user_id = ? WHERE id = ?')->execute([$start, $due, $personId, $itemId]);
            $itemName = ' de la sous-tâche « ' . text_substr($itemRow['text'], 0, 200) . ' »';
            if ($start !== $itemRow['start_date']) card_event((int)$itemRow['task_id'], date_event('le début' . $itemName, $start));
            if ($due !== $itemRow['due_date']) card_event((int)$itemRow['task_id'], date_event('l’échéance' . $itemName, $due));
            if ((int)$personId !== (int)$itemRow['user_id']) card_event((int)$itemRow['task_id'], $personId ? 'a confié à ' . user_name((int)$personId) . ' la sous-tâche « ' . text_substr($itemRow['text'], 0, 200) . ' »' : 'a retiré la personne' . $itemName);
            card_response((int)$itemRow['task_id'], $user);
        case 'toggle_check_item':
        case 'delete_check_item':
            $itemId = post_int('item_id');
            $item = $pdo->prepare('SELECT i.text, i.done, k.task_id FROM checklist_items i JOIN checklists k ON k.id = i.checklist_id WHERE i.id = ?');
            $item->execute([$itemId]);
            $itemRow = $item->fetch();
            if (!$itemRow || !task_access((int)$itemRow['task_id'], (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            if ($action === 'delete_check_item') {
                $pdo->prepare('DELETE FROM checklist_items WHERE id = ?')->execute([$itemId]);
                card_event((int)$itemRow['task_id'], 'a supprimé la sous-tâche « ' . text_substr($itemRow['text'], 0, 200) . ' »');
                fire_automations((int)$itemRow['task_id'], 'check_item_deleted', 0, $user);
            } else {
                $pdo->prepare('UPDATE checklist_items SET done = ? WHERE id = ?')->execute([(int)$itemRow['done'] ? 0 : 1, $itemId]);
                if ((int)$itemRow['done']) {
                    card_event((int)$itemRow['task_id'], 'a rouvert la sous-tâche « ' . text_substr($itemRow['text'], 0, 200) . ' »');
                    fire_automations((int)$itemRow['task_id'], 'check_item_undone', 0, $user);
                } else {
                    card_event((int)$itemRow['task_id'], 'a terminé la sous-tâche « ' . text_substr($itemRow['text'], 0, 200) . ' »');
                    fire_automations((int)$itemRow['task_id'], 'check_item_done', 0, $user);
                    if (checklists_all_done((int)$itemRow['task_id'])) fire_automations((int)$itemRow['task_id'], 'checklist_done', 0, $user);
                }
            }
            card_response((int)$itemRow['task_id'], $user);
        case 'add_comment':
            $taskId = require_task($user);
            $body = post_string('body', 5000);
            if ($body === '') throw new RuntimeException('Le commentaire est vide.');
            $pdo->prepare('INSERT INTO comments (task_id, user_id, body) VALUES (?, ?, ?)')->execute([$taskId, $user['id'], $body]);
            audit('comment', 'task', $taskId);
            $cardTitle = card_title($taskId);
            $boardMembers = $pdo->prepare('SELECT u.id, u.name FROM project_members pm JOIN users u ON u.id = pm.user_id WHERE pm.project_id = ? AND u.is_active = 1');
            $boardMembers->execute([task_project_id($taskId)]);
            $mentioned = mentioned_user_ids($body, $boardMembers->fetchAll());
            foreach ($mentioned as $mentionId) notify($mentionId, $taskId, 'mention', $user['name'] . ' vous a mentionné sur « ' . $cardTitle . ' » : ' . text_substr($body, 0, 140));
            $cardMembers = $pdo->prepare('SELECT user_id FROM card_members WHERE task_id = ?');
            $cardMembers->execute([$taskId]);
            $cardMemberIds = array_map('intval', $cardMembers->fetchAll(PDO::FETCH_COLUMN));
            notify_list_watchers($taskId, 'a commenté cette carte', 0, [...$mentioned, ...$cardMemberIds]);
            foreach ($cardMemberIds as $memberId) {
                if (!in_array((int)$memberId, $mentioned, true)) notify((int)$memberId, $taskId, 'comment', $user['name'] . ' a commenté « ' . $cardTitle . ' » : ' . text_substr($body, 0, 140));
            }
            fire_automations($taskId, 'comment_added', 0, $user);
            card_response($taskId, $user);
        case 'delete_comment':
            $commentId = post_int('comment_id');
            $comment = $pdo->prepare('SELECT task_id, user_id FROM comments WHERE id = ?');
            $comment->execute([$commentId]);
            $commentRow = $comment->fetch();
            if (!$commentRow || !task_access((int)$commentRow['task_id'], (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            if ((int)$commentRow['user_id'] !== (int)$user['id'] && !user_can($user, 'moderate_comments')) throw new RuntimeException('Vous ne pouvez supprimer que vos propres commentaires.');
            $pdo->prepare('DELETE FROM comments WHERE id = ?')->execute([$commentId]);
            card_event((int)$commentRow['task_id'], 'a supprimé un commentaire');
            fire_automations((int)$commentRow['task_id'], 'comment_deleted', 0, $user);
            card_response((int)$commentRow['task_id'], $user);
        case 'archive_card':
        case 'restore_card':
            $taskId = require_task($user);
            $restore = $action === 'restore_card';
            $wasArchived = (int)task_row($taskId)['archived'] === 1;
            $pdo->prepare('UPDATE tasks SET archived = ? WHERE id = ?')->execute([$restore ? 0 : 1, $taskId]);
            if ($restore) {
                $listId = $pdo->prepare('SELECT t.list_id, l.archived FROM tasks t JOIN lists l ON l.id = t.list_id WHERE t.id = ?');
                $listId->execute([$taskId]);
                $listRow = $listId->fetch();
                if ($listRow && (int)$listRow['archived'] === 1) $pdo->prepare('UPDATE lists SET archived = 0 WHERE id = ?')->execute([(int)$listRow['list_id']]);
            }
            card_event($taskId, $restore ? 'a restauré cette carte' : 'a archivé cette carte');
            audit($restore ? 'restore' : 'archive', 'task', $taskId);
            if ($wasArchived === $restore) fire_automations($taskId, $restore ? 'card_restored' : 'card_archived', 0, $user);
            if ($isAjax) card_response($taskId, $user);
            flash('success', $restore ? 'Carte restaurée.' : 'Carte archivée.');
            redirect(route_url('', ['project' => (int)task_project_id($taskId)]));
        case 'copy_card':
            $taskId = require_task($user);
            $source = $pdo->prepare('SELECT * FROM tasks WHERE id = ?');
            $source->execute([$taskId]);
            $sourceTask = $source->fetch();
            $title = post_string('title', 160) ?: $sourceTask['title'];
            $pdo->beginTransaction();
            try {
                $copyId = copy_task($pdo, $sourceTask, (int)$sourceTask['list_id'], 0, $title, (int)$user['id']);
                $position = $pdo->prepare('SELECT COUNT(*) FROM tasks WHERE list_id = ? AND archived = 0 AND id != ? AND (position < ? OR (position = ? AND id <= ?))');
                $position->execute([$sourceTask['list_id'], $copyId, $sourceTask['position'], $sourceTask['position'], $taskId]);
                place_task($pdo, $copyId, (int)$sourceTask['list_id'], (int)$position->fetchColumn());
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $exception;
            }
            card_event($copyId, 'a copié cette carte depuis « ' . $sourceTask['title'] . ' »');
            fire_automations($copyId, 'card_copied', 0, $user);
            card_response($copyId, $user, ['after_id' => $taskId]);
        case 'archive_list':
        case 'restore_list':
            $listId = post_int('list_id');
            $projectId = (int)(list_project_id($listId) ?? 0);
            if (!project_access($projectId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            if ($action === 'archive_list') {
                $count = $pdo->prepare('SELECT COUNT(*) FROM lists WHERE project_id = ? AND archived = 0 AND id != ?');
                $count->execute([$projectId, $listId]);
                if ((int)$count->fetchColumn() === 0) throw new RuntimeException('Un tableau doit garder au moins une liste.');
            }
            $pdo->prepare('UPDATE lists SET archived = ? WHERE id = ?')->execute([$action === 'archive_list' ? 1 : 0, $listId]);
            audit($action === 'archive_list' ? 'archive' : 'restore', 'list', $listId);
            if ($isAjax) json_response(['ok' => true]);
            flash('success', $action === 'archive_list' ? 'Liste archivée.' : 'Liste restaurée.');
            redirect(route_url('', ['project' => $projectId]));
        case 'toggle_star':
            $projectId = post_int('project_id');
            if (!project_access($projectId, (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            $exists = $pdo->prepare('SELECT 1 FROM board_stars WHERE user_id = ? AND project_id = ?');
            $exists->execute([$user['id'], $projectId]);
            $starred = !$exists->fetchColumn();
            if ($starred) $pdo->prepare('INSERT INTO board_stars (user_id, project_id) VALUES (?, ?)')->execute([$user['id'], $projectId]);
            else $pdo->prepare('DELETE FROM board_stars WHERE user_id = ? AND project_id = ?')->execute([$user['id'], $projectId]);
            if ($isAjax) json_response(['ok' => true, 'starred' => $starred]);
            redirect(route_url('', ['project' => $projectId]));
        case 'switch_workspace':
            $workspaceId = post_int('workspace_id');
            if (!workspace_access($workspaceId, $user)) throw new RuntimeException('Accès refusé à cet espace.');
            $_SESSION['workspace_id'] = $workspaceId;
            flash('success', 'Espace de travail changé.');
            redirect(route_url());
        case 'delete_workspace':
            $workspaceId = post_int('workspace_id');
            if ($workspaceId <= 0 || !workspace_access($workspaceId, $user)) throw new RuntimeException('Espace de travail introuvable ou accès refusé.');
            $ownerId = workspace_owner_id($workspaceId);
            if ($user['role'] !== 'admin' && $ownerId !== (int)$user['id']) throw new RuntimeException('Seul le propriétaire ou un administrateur peut supprimer cet espace.');
            if ($user['role'] === 'admin') {
                $workspaceCount = (int)$pdo->query('SELECT COUNT(*) FROM workspaces')->fetchColumn();
            } else {
                $workspaceCountStmt = $pdo->prepare('SELECT COUNT(*) FROM workspace_members WHERE user_id = ?');
                $workspaceCountStmt->execute([(int)$user['id']]);
                $workspaceCount = (int)$workspaceCountStmt->fetchColumn();
            }
            if ($workspaceCount <= 1) throw new RuntimeException('Votre dernier espace de travail accessible ne peut pas être supprimé.');
            $workspaceName = $pdo->prepare('SELECT name FROM workspaces WHERE id = ? LIMIT 1');
            $workspaceName->execute([$workspaceId]);
            if ($workspaceName->fetchColumn() === false) throw new RuntimeException('Espace de travail introuvable.');

            $pdo->beginTransaction();
            try {
                // Remove dependent records explicitly so this also works with older schemas.
                $pdo->prepare('DELETE FROM tasks WHERE project_id IN (SELECT id FROM projects WHERE workspace_id = ?)')->execute([$workspaceId]);
                $pdo->prepare('DELETE FROM project_members WHERE project_id IN (SELECT id FROM projects WHERE workspace_id = ?)')->execute([$workspaceId]);
                $pdo->prepare('DELETE FROM projects WHERE workspace_id = ?')->execute([$workspaceId]);
                $pdo->prepare('DELETE FROM workspace_members WHERE workspace_id = ?')->execute([$workspaceId]);
                $pdo->prepare('DELETE FROM workspaces WHERE id = ?')->execute([$workspaceId]);
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $exception;
            }

            if ((int)($_SESSION['workspace_id'] ?? 0) === $workspaceId) {
                unset($_SESSION['workspace_id']);
                $remaining = workspace_list($user);
                if ($remaining) $_SESSION['workspace_id'] = (int)$remaining[0]['id'];
            }
            purge_orphan_uploads();
            audit('delete', 'workspace', $workspaceId);
            flash('success', 'Espace de travail supprimé.');
            redirect(route_url());
        case 'color_workspace':
            $workspaceId = post_int('workspace_id');
            $owner = $pdo->prepare('SELECT owner_id FROM workspaces WHERE id = ?');
            $owner->execute([$workspaceId]);
            $ownerId = $owner->fetchColumn();
            if ($ownerId === false || ($user['role'] !== 'admin' && (int)$ownerId !== (int)$user['id'])) throw new RuntimeException('Accès refusé.');
            $color = post_string('color', 20);
            if (!valid_color($color)) throw new RuntimeException('Cette couleur n’est pas valide.');
            $pdo->prepare('UPDATE workspaces SET color = ? WHERE id = ?')->execute([strtolower($color), $workspaceId]);
            audit('update', 'workspace', $workspaceId);
            flash('success', 'Couleur de l’espace changée.');
            redirect(route_url());
        case 'create_workspace':
            $name = post_string('name', 100);
            if ($name === '') throw new RuntimeException('Le nom de l’espace est obligatoire.');
            $color = post_string('color', 20);
            if (!valid_color($color)) $color = '#5c9973';
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare('INSERT INTO workspaces (name, description, color, owner_id) VALUES (?, ?, ?, ?)');
                $stmt->execute([$name, post_string('description', 300), $color, $user['id']]);
                $workspaceId = (int)$pdo->lastInsertId();
                $pdo->prepare('INSERT INTO workspace_members (workspace_id, user_id, role) VALUES (?, ?, \'owner\')')->execute([$workspaceId, $user['id']]);
                $pdo->commit();
            } catch (Throwable $exception) {
                $pdo->rollBack();
                throw $exception;
            }
            $_SESSION['workspace_id'] = $workspaceId;
            audit('create', 'workspace', $workspaceId);
            flash('success', 'Espace de travail créé.');
            redirect(route_url());
        case 'create_project':
            $activeWorkspaceId = (int)($_SESSION['workspace_id'] ?? 0);
            if ($activeWorkspaceId <= 0 || !workspace_access($activeWorkspaceId, $user)) throw new RuntimeException('Espace de travail invalide.');
            if (!can_create_project($user, ['id' => $activeWorkspaceId])) throw new RuntimeException('Votre compte n’a pas le droit de créer un tableau dans cet espace.');
            $name = post_string('name', 120);
            if ($name === '') throw new RuntimeException('Le nom du projet est obligatoire.');
            $color = post_string('color', 20);
            if (!valid_color($color)) $color = '#0c66e4';
            $workspaceId = $activeWorkspaceId;
            $stmt = $pdo->prepare('INSERT INTO projects (workspace_id, name, description, color, owner_id) VALUES (?, ?, ?, ?, ?)');
            $stmt->execute([$workspaceId, $name, post_string('description', 500), $color, $user['id']]);
            $projectId = (int)$pdo->lastInsertId();
            $pdo->prepare('INSERT INTO project_members (project_id, user_id) VALUES (?, ?)')->execute([$projectId, $user['id']]);
            create_default_lists($pdo, $projectId);
            create_default_labels($pdo, $projectId);
            audit('create', 'project', $projectId);
            flash('success', 'Tableau créé.');
            redirect(route_url('', ['project' => $projectId]));
        case 'update_project':
            $projectId = post_int('project_id');
            if (!can_manage_project($projectId, $user)) throw new RuntimeException('Accès refusé.');
            $name = post_string('name', 120);
            if ($name === '') throw new RuntimeException('Le titre du tableau est obligatoire.');
            $color = post_string('color', 20);
            if (!valid_color($color)) $color = '#0c66e4';
            $pdo->prepare('UPDATE projects SET name = ?, description = ?, color = ? WHERE id = ?')->execute([$name, post_string('description', 500), strtolower($color), $projectId]);
            audit('update', 'project', $projectId);
            if ($isAjax) json_response(['ok' => true]);
            flash('success', 'Tableau mis à jour.');
            redirect(route_url('', ['project' => $projectId]));
        case 'archive_project':
            $projectId = post_int('project_id');
            if (!can_manage_project($projectId, $user)) throw new RuntimeException('Accès refusé.');
            $pdo->prepare('UPDATE projects SET status = \'archived\' WHERE id = ?')->execute([$projectId]);
            audit('archive', 'project', $projectId);
            flash('success', 'Projet archivé.');
            redirect(route_url('projects'));
        case 'delete_project':
            $projectId = post_int('project_id');
            if (!can_manage_project($projectId, $user)) throw new RuntimeException('Accès refusé.');
            $projectName = $pdo->prepare('SELECT name FROM projects WHERE id = ? LIMIT 1');
            $projectName->execute([$projectId]);
            if ($projectName->fetchColumn() === false) throw new RuntimeException('Projet introuvable.');
            $pdo->prepare('DELETE FROM projects WHERE id = ?')->execute([$projectId]);
            purge_orphan_uploads();
            audit('delete', 'project', $projectId);
            flash('success', 'Tableau supprimé définitivement.');
            redirect(route_url());
        case 'add_project_member':
            $projectId = post_int('project_id');
            if (!can_manage_project($projectId, $user)) throw new RuntimeException('Accès refusé.');
            $memberId = post_int('user_id');
            $check = $pdo->prepare('SELECT id FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
            $check->execute([$memberId]);
            if (!$check->fetchColumn()) throw new RuntimeException('Utilisateur actif introuvable.');
            $workspaceId = project_workspace_id($projectId);
            if ($workspaceId === null) throw new RuntimeException('Espace de travail du projet introuvable.');
            $workspaceMember = $pdo->prepare(db_insert_ignore_prefix() . 'workspace_members (workspace_id, user_id, role) VALUES (?, ?, \'member\')');
            $workspaceMember->execute([$workspaceId, $memberId]);
            $stmt = $pdo->prepare(db_insert_ignore_sql('project_members', 'project_id, user_id', '(?, ?)'));
            $stmt->execute([$projectId, $memberId]);
            audit('add_member', 'project', $projectId);
            if ($isAjax) json_response(['ok' => true]);
            flash('success', 'Membre ajouté au projet.');
            redirect(route_url('', ['project' => $projectId]));
        case 'remove_project_member':
            $projectId = post_int('project_id');
            if (!can_manage_project($projectId, $user)) throw new RuntimeException('Accès refusé.');
            $memberId = post_int('user_id');
            if (project_owner_id($projectId) === $memberId) throw new RuntimeException('Le propriétaire doit rester membre du projet.');
            $pdo->prepare('DELETE FROM project_members WHERE project_id = ? AND user_id = ?')->execute([$projectId, $memberId]);
            $pdo->prepare('UPDATE tasks SET assignee_id = NULL WHERE project_id = ? AND assignee_id = ?')->execute([$projectId, $memberId]);
            $pdo->prepare('DELETE FROM card_members WHERE user_id = ? AND task_id IN (SELECT id FROM tasks WHERE project_id = ?)')->execute([$memberId, $projectId]);
            $pdo->prepare('UPDATE checklist_items SET user_id = NULL WHERE user_id = ? AND checklist_id IN (SELECT k.id FROM checklists k JOIN tasks t ON t.id = k.task_id WHERE t.project_id = ?)')->execute([$memberId, $projectId]);
            audit('remove_member', 'project', $projectId);
            if ($isAjax) json_response(['ok' => true]);
            flash('success', 'Membre retiré du projet.');
            redirect(route_url('', ['project' => $projectId]));
        case 'toggle_theme':
            $theme = clean_theme(post_string('theme', 40));
            $pdo->prepare('UPDATE users SET theme = ? WHERE id = ?')->execute([$theme, $user['id']]);
            use_theme($theme);
            header('Cache-Control: no-store, max-age=0');
            $returnTo = safe_return_path(post_string('return_to', 2048), route_url());
            if ($returnTo === route_url()) $returnTo = route_url();
            redirect($returnTo);
        case 'save_theme':
            $colors = array_map(static fn(string $part): string => post_string('color_' . $part, 7), array_keys(THEME_PARTS));
            if (array_filter($colors, 'valid_color') !== $colors) throw new RuntimeException('Une de ces couleurs n’est pas valide.');
            $theme = strtolower(implode('-', array_map(static fn(string $color): string => substr($color, 1), $colors)));
            $pdo->prepare('UPDATE users SET theme = ?, custom_theme = ? WHERE id = ?')->execute([$theme, $theme, $user['id']]);
            use_theme($theme);
            flash('success', 'Votre thème est enregistré et actif.');
            redirect(route_url('profile', [], 'mon-theme'));
        case 'create_user':
            require_role('admin');
            $name = post_string('name', 100);
            $email = strtolower(post_string('email', 190));
            $password = post_secret('password');
            $requestedRole = post_string('role', 20);
            $role = in_array($requestedRole, ['admin', 'manager', 'member'], true) ? $requestedRole : 'member';
            if (text_length($name) < 2) throw new RuntimeException('Le nom doit contenir au moins 2 caractères.');
            if (!valid_email($email)) throw new RuntimeException('L’adresse email est invalide.');
            if (text_length($password) < security_setting('password_min')) throw new RuntimeException('Le mot de passe doit contenir au moins ' . security_setting('password_min') . ' caractères.');

            $duplicate = $pdo->prepare('SELECT 1 FROM users WHERE email = ? LIMIT 1');
            $duplicate->execute([$email]);
            if ($duplicate->fetchColumn()) throw new RuntimeException('Cette adresse email est déjà utilisée.');

            // Rétablir l’espace actif même après une ancienne session ou une
            // migration incomplète. Si aucun espace n’existe, l’administrateur
            // reçoit un espace principal afin que la création reste possible.
            $activeWorkspace = active_workspace($user);
            $workspaceId = $activeWorkspace ? (int)$activeWorkspace['id'] : 0;
            $newUserId = 0;
            $pdo->beginTransaction();
            try {
                if ($workspaceId <= 0 || !workspace_access($workspaceId, $user)) {
                    $workspaceId = (int)$pdo->query('SELECT id FROM workspaces ORDER BY id LIMIT 1')->fetchColumn();
                }
                if ($workspaceId <= 0) {
                    $workspaceColumns = db_table_columns($pdo, 'workspaces');
                    if (in_array('color', $workspaceColumns, true)) {
                        $workspace = $pdo->prepare('INSERT INTO workspaces (name, description, color, owner_id) VALUES (?, ?, ?, ?)');
                        $workspace->execute(['Espace principal', 'Espace de travail principal', '#5c9973', (int)$user['id']]);
                    } else {
                        $workspace = $pdo->prepare('INSERT INTO workspaces (name, description, owner_id) VALUES (?, ?, ?)');
                        $workspace->execute(['Espace principal', 'Espace de travail principal', (int)$user['id']]);
                    }
                    $workspaceId = (int)$pdo->lastInsertId();
                    $memberColumns = db_table_columns($pdo, 'workspace_members');
                    if (in_array('role', $memberColumns, true)) {
                        $ownerMember = $pdo->prepare(db_insert_ignore_prefix() . 'workspace_members (workspace_id, user_id, role) VALUES (?, ?, \'owner\')');
                    } else {
                        $ownerMember = $pdo->prepare(db_insert_ignore_prefix() . 'workspace_members (workspace_id, user_id) VALUES (?, ?)');
                    }
                    $ownerMember->execute([$workspaceId, (int)$user['id']]);
                }
                $_SESSION['workspace_id'] = $workspaceId;

                $stmt = $pdo->prepare('INSERT INTO users (name, email, password_hash, role, permissions) VALUES (?, ?, ?, ?, ?)');
                $stmt->execute([$name, $email, password_hash_secure($password), $role, encode_permissions($role, $_POST['permissions'] ?? [])]);
                $newUserId = (int)$pdo->lastInsertId();
                if ($newUserId <= 0) throw new RuntimeException('Le compte n’a pas pu être créé.');

                $memberColumns = db_table_columns($pdo, 'workspace_members');
                if (in_array('role', $memberColumns, true)) {
                    $member = $pdo->prepare(db_insert_ignore_prefix() . 'workspace_members (workspace_id, user_id, role) VALUES (?, ?, \'member\')');
                } else {
                    $member = $pdo->prepare(db_insert_ignore_prefix() . 'workspace_members (workspace_id, user_id) VALUES (?, ?)');
                }
                $member->execute([$workspaceId, $newUserId]);
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $exception;
            }

            // Une panne du journal ne doit pas annuler un compte déjà créé.
            try { audit('create', 'user', $newUserId); } catch (Throwable $ignored) { }
            clear_old();
            flash('success', 'Utilisateur créé et ajouté à l’espace actif.');
            redirect(route_url('admin', ['section' => 'users'], 'add-user'));
        case 'toggle_user':
            require_role('admin');
            $targetId = post_int('user_id');
            if ($targetId === (int)$user['id']) throw new RuntimeException('Vous ne pouvez pas désactiver votre propre compte.');
            $target = $pdo->prepare('SELECT role, is_active FROM users WHERE id = ? LIMIT 1');
            $target->execute([$targetId]);
            $targetData = $target->fetch();
            if (!$targetData) throw new RuntimeException('Utilisateur introuvable.');
            if ((int)$targetData['is_active'] === 1 && $targetData['role'] === 'admin' && (int)$pdo->query('SELECT COUNT(*) FROM users WHERE role = \'admin\' AND is_active = 1')->fetchColumn() <= 1) throw new RuntimeException('Gardez au moins un administrateur actif.');
            $pdo->prepare('UPDATE users SET is_active = CASE is_active WHEN 1 THEN 0 ELSE 1 END WHERE id = ?')->execute([$targetId]);
            audit('toggle_active', 'user', $targetId);
            flash('success', 'Statut utilisateur mis à jour.');
            redirect(route_url('admin', ['section' => 'users', 'user' => $targetId]));
        case 'save_permissions':
            require_role('admin');
            $targetId = post_int('user_id');
            $role = post_string('role', 20);
            if (!in_array($role, ['admin', 'manager', 'member'], true)) throw new RuntimeException('Rôle invalide.');
            // L'administrateur connecté ne peut pas se rétrograder : il en reste donc toujours au moins un.
            if ($targetId === (int)$user['id']) throw new RuntimeException('Vous ne pouvez pas modifier vos propres droits.');
            $target = $pdo->prepare('SELECT 1 FROM users WHERE id = ? LIMIT 1');
            $target->execute([$targetId]);
            if (!$target->fetchColumn()) throw new RuntimeException('Utilisateur introuvable.');
            $pdo->prepare('UPDATE users SET role = ?, permissions = ? WHERE id = ?')->execute([$role, encode_permissions($role, $_POST['permissions'] ?? []), $targetId]);
            audit('change_permissions', 'user', $targetId);
            flash('success', 'Rôle et permissions enregistrés.');
            redirect(route_url('admin', ['section' => 'users', 'user' => $targetId]));
        case 'update_user':
            require_role('admin');
            $targetId = post_int('user_id');
            $name = post_string('name', 100);
            $email = strtolower(post_string('email', 190));
            if (text_length($name) < 2 || !valid_email($email)) throw new RuntimeException('Nom et adresse email valides requis.');
            $target = $pdo->prepare('SELECT 1 FROM users WHERE id = ? LIMIT 1');
            $target->execute([$targetId]);
            if (!$target->fetchColumn()) throw new RuntimeException('Utilisateur introuvable.');
            $duplicate = $pdo->prepare('SELECT 1 FROM users WHERE email = ? AND id != ? LIMIT 1');
            $duplicate->execute([$email, $targetId]);
            if ($duplicate->fetchColumn()) throw new RuntimeException('Cette adresse email est déjà utilisée.');
            $pdo->prepare('UPDATE users SET name = ?, email = ? WHERE id = ?')->execute([$name, $email, $targetId]);
            audit('update_user', 'user', $targetId);
            flash('success', 'Compte mis à jour.');
            redirect(route_url('admin', ['section' => 'users', 'user' => $targetId]));
        case 'delete_user':
            require_role('admin');
            $targetId = post_int('user_id');
            $heirId = post_int('heir_id');
            if ($targetId === (int)$user['id']) throw new RuntimeException('Vous ne pouvez pas supprimer votre propre compte.');
            $target = $pdo->prepare('SELECT name FROM users WHERE id = ? LIMIT 1');
            $target->execute([$targetId]);
            $targetName = $target->fetchColumn();
            if ($targetName === false) throw new RuntimeException('Utilisateur introuvable.');
            $heir = $pdo->prepare('SELECT 1 FROM users WHERE id = ? AND id != ? AND is_active = 1 LIMIT 1');
            $heir->execute([$heirId, $targetId]);
            if (!$heir->fetchColumn()) throw new RuntimeException('Choisissez un compte actif pour reprendre ses tableaux et ses cartes.');
            $pdo->beginTransaction();
            try {
                // Le repreneur doit être membre de ce qu'il reçoit, sinon il n'y aurait pas accès.
                $ignore = db_insert_ignore_prefix();
                $pdo->prepare($ignore . "workspace_members (workspace_id, user_id, role) SELECT id, ?, 'owner' FROM workspaces WHERE owner_id = ?")->execute([$heirId, $targetId]);
                $pdo->prepare("UPDATE workspace_members SET role = 'owner' WHERE user_id = ? AND workspace_id IN (SELECT id FROM workspaces WHERE owner_id = ?)")->execute([$heirId, $targetId]);
                $pdo->prepare($ignore . "workspace_members (workspace_id, user_id, role) SELECT DISTINCT workspace_id, ?, 'member' FROM projects WHERE owner_id = ? AND workspace_id IS NOT NULL")->execute([$heirId, $targetId]);
                $pdo->prepare($ignore . 'project_members (project_id, user_id) SELECT id, ? FROM projects WHERE owner_id = ?')->execute([$heirId, $targetId]);
                $pdo->prepare('UPDATE workspaces SET owner_id = ? WHERE owner_id = ?')->execute([$heirId, $targetId]);
                $pdo->prepare('UPDATE projects SET owner_id = ? WHERE owner_id = ?')->execute([$heirId, $targetId]);
                $pdo->prepare('UPDATE tasks SET created_by = ? WHERE created_by = ?')->execute([$heirId, $targetId]);
                $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$targetId]);
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $exception;
            }
            purge_orphan_uploads();
            audit('delete_user', 'user', $targetId);
            flash('success', 'Le compte de ' . $targetName . ' a été supprimé.');
            redirect(route_url('admin', ['section' => 'users']));
        case 'reset_password':
            require_role('admin');
            $targetId = post_int('user_id');
            $password = post_secret('password');
            if ($targetId <= 0 || text_length($password) < security_setting('password_min')) throw new RuntimeException('Le mot de passe doit contenir au moins ' . security_setting('password_min') . ' caractères.');
            $target = $pdo->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
            $target->execute([$targetId]);
            if (!$target->fetchColumn()) throw new RuntimeException('Utilisateur introuvable.');
            set_user_password($targetId, $password);
            audit('reset_password', 'user', $targetId);
            flash('success', 'Mot de passe réinitialisé.');
            redirect(route_url('admin', ['section' => 'users', 'user' => $targetId]));
        case 'reset_twofa':
            require_role('admin');
            $targetId = post_int('user_id');
            $pdo->prepare("UPDATE users SET login_mode = 'password', twofa_email = 0, totp_secret = NULL, recovery_codes = NULL WHERE id = ?")->execute([$targetId]);
            audit('reset_twofa', 'user', $targetId);
            flash('success', 'A2F désactivée. Ce compte se connecte avec son mot de passe seul.');
            redirect(action_return_url($action));
        case 'save_security':
            require_role('admin');
            $changed = security_save($user);
            foreach ($changed as $key => $label) audit('security_' . $key, $label);
            flash('success', $changed ? 'Réglages de sécurité enregistrés.' : 'Aucun réglage n’a changé.');
            redirect(action_return_url($action));
        case 'logout_sessions':
            require_role('admin');
            $targetId = post_int('user_id');
            close_sessions($targetId);
            audit('logout_sessions', $targetId ? 'user' : 'tous les comptes', $targetId ?: null);
            flash('success', $targetId ? 'Appareils déconnectés.' : 'Tout le monde est déconnecté, sauf vous sur cet appareil.');
            redirect(action_return_url($action));
        case 'toggle_project_status':
            require_role('admin');
            $projectId = post_int('project_id');
            $exists = $pdo->prepare('SELECT id FROM projects WHERE id = ? LIMIT 1');
            $exists->execute([$projectId]);
            if (!$exists->fetchColumn()) throw new RuntimeException('Projet introuvable.');
            $stmt = $pdo->prepare('UPDATE projects SET status = CASE status WHEN \'active\' THEN \'archived\' ELSE \'active\' END WHERE id = ?');
            $stmt->execute([$projectId]);
            audit('toggle_status', 'project', $projectId);
            flash('success', 'Statut du projet mis à jour.');
            redirect(route_url('admin', ['section' => 'projects']));
        case 'maintenance_vacuum':
            require_role('admin');
            if (db_driver() === 'sqlite') $pdo->exec('VACUUM'); else $pdo->exec('ANALYZE');
            audit('optimize_database', 'database');
            flash('success', 'Base de données optimisée.');
            redirect(route_url('admin', ['section' => 'security'], 'maintenance'));
        case 'maintenance_cleanup':
            require_role('admin');
            $pdo->prepare('DELETE FROM login_attempts WHERE created_at < ?')->execute([date('Y-m-d H:i:s', time() - 24 * 60 * 60)]);
            audit('cleanup_login_attempts', 'security');
            flash('success', 'Anciennes tentatives de connexion supprimées.');
            redirect(route_url('admin', ['section' => 'security'], 'maintenance'));
        case 'export_audit':
            require_role('admin');
            $rows = $pdo->query('SELECT a.created_at, COALESCE(u.name, \'Système\') AS user_name, a.action, a.entity_type, a.entity_id, a.ip_address FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.created_at DESC')->fetchAll();
            audit('export_audit', 'audit');
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="atlas-audit-' . date('Y-m-d') . '.csv"');
            $output = fopen('php://output', 'wb');
            fputcsv($output, ['Date', 'Utilisateur', 'Action', 'Type', 'ID', 'Adresse IP']);
            // Un nom comme « =1+1 » serait exécuté comme formule par Excel.
            foreach ($rows as $row) fputcsv($output, [$row['created_at'], preg_replace('/^(?=[=+\-@\t\r])/', "'", $row['user_name']), $row['action'], $row['entity_type'], $row['entity_id'], $row['ip_address']]);
            fclose($output);
            exit;
        case 'save_discord':
            require_role('admin');
            $boardIds = is_array($_POST['boards'] ?? null) ? array_map('intval', array_filter($_POST['boards'], 'is_string')) : [];
            discord_connect(post_string('webhook', 300), $boardIds);
            audit('save_discord', 'system');
            flash('success', 'Discord est relié. Les tableaux arrivent dans le salon.');
            redirect(route_url('admin', ['section' => 'discord']));
        case 'repost_discord':
            require_role('admin');
            discord_repost();
            flash('success', 'Les tableaux sont republiés en bas du salon.');
            redirect(route_url('admin', ['section' => 'discord']));
        case 'disconnect_discord':
            require_role('admin');
            discord_disconnect();
            audit('disconnect_discord', 'system');
            flash('success', 'Discord est déconnecté.');
            redirect(route_url('admin', ['section' => 'discord']));
        case 'save_mail':
            require_role('admin');
            foreach (['host', 'port', 'encryption', 'smtp_user', 'from', 'from_name'] as $key) $typed[$key] = post_string($key, 253);
            remember_old($typed);
            mail_connect($user);
            clear_old();
            audit('save_mail', 'system');
            flash('success', 'E-mail d’essai envoyé à ' . $user['email'] . '. Réglages enregistrés.');
            redirect(action_return_url($action));
        case 'disconnect_mail':
            require_role('admin');
            mail_disconnect();
            audit('disconnect_mail', 'system');
            flash('success', 'L’envoi d’e-mails est arrêté.');
            redirect(action_return_url($action));
        case 'check_update':
            require_role('admin');
            $update = update_state(true);
            if ($update['error'] !== '') throw new RuntimeException($update['error']);
            flash('success', $update['available'] ? 'La version ' . $update['release']['version'] . ' est disponible.' : 'Atlas est à jour.');
            redirect(route_url('admin', ['section' => 'updates']));
        case 'install_update':
            require_role('admin');
            $version = update_install();
            audit('install_update', 'system');
            flash('success', 'Atlas est passé à la version ' . $version . '.');
            redirect(route_url('admin', ['section' => 'updates']));
        default:
            throw new RuntimeException('Action inconnue.');
    }
} catch (PDOException $exception) {
    if ($action === 'create_user') {
        remember_old([
            'name' => post_string('name', 100),
            'email' => strtolower(post_string('email', 190)),
            'role' => post_string('role', 20),
            'permissions' => encode_permissions(post_string('role', 20), $_POST['permissions'] ?? []) ?? '',
        ]);
    }
    atlas_debug_log($exception);
    $message = (str_contains($exception->getMessage(), 'UNIQUE') || str_contains($exception->getMessage(), 'Duplicate')) ? 'Cette adresse email existe déjà.' : 'Opération impossible.';
    if ($isAjax) json_response(['ok' => false, 'error' => $message], 400);
    flash('error', $message);
    redirect(action_return_url($action));
} catch (RuntimeException $exception) {
    if ($action === 'create_user') {
        remember_old([
            'name' => post_string('name', 100),
            'email' => strtolower(post_string('email', 190)),
            'role' => post_string('role', 20),
            'permissions' => encode_permissions(post_string('role', 20), $_POST['permissions'] ?? []) ?? '',
        ]);
    }
    if ($isAjax) json_response(['ok' => false, 'error' => $exception->getMessage()], 400);
    flash('error', $exception->getMessage());
    redirect(action_return_url($action));
} catch (Throwable $exception) {
    if (function_exists('atlas_debug_log')) atlas_debug_log($exception);
    if ($action === 'create_user') {
        remember_old([
            'name' => post_string('name', 100),
            'email' => strtolower(post_string('email', 190)),
            'role' => post_string('role', 20),
            'permissions' => encode_permissions(post_string('role', 20), $_POST['permissions'] ?? []) ?? '',
        ]);
    }
    if ($isAjax) json_response(['ok' => false, 'error' => 'Opération impossible.'], 500);
    flash('error', $action === 'create_user' ? 'La création du compte a échoué. Vérifiez les droits de la base et réessayez.' : 'Opération impossible. Réessayez.');
    redirect(action_return_url($action));
}
