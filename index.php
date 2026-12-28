<?php
declare(strict_types=1);

// Beaucoup de serveurs envoient toutes les adresses à index.php : sans ce relais, /login ouvrirait l'accueil,
// qui renverrait vers /login, sans fin.
if (!defined('ATLAS_ROUTE')) {
    define('ATLAS_VIA_INDEX', true);
    require __DIR__ . '/router.php';
    exit;
}

require_once __DIR__ . '/functions.php';
$user = require_login();
// Mise à jour en direct (app.js) : réponse vide tant que rien n'a changé, sinon la page complète.
$liveHome = is_fetch_request() && isset($_GET['home']);
if (is_fetch_request() && !$liveHome) {
    $liveId = (int)($_GET['project'] ?? 0);
    if (!project_access($liveId, (int)$user['id'])) { http_response_code(403); header('X-Atlas-Board: closed'); exit; }
    if (board_revision($liveId) === ($_GET['rev'] ?? '')) { http_response_code(204); exit; }
}
$workspace = active_workspace($user);
$canCreateProject = $workspace && can_create_project($user, $workspace);
$projects = project_list((int)$user['id'], $user['role']);
$requestedProject = filter_input(INPUT_GET, 'project', FILTER_VALIDATE_INT) ?: 0;
$requestedView = filter_input(INPUT_GET, 'view', FILTER_UNSAFE_RAW);
$showBoard = $requestedProject > 0 || $requestedView === 'board' || $requestedView === 'list';
$project = $showBoard ? selected_project($projects, (int)$requestedProject) : null;

/* ------------------------------------------------------------------ */
/* Accueil : les tableaux, puis ce qui concerne la personne            */
/* ------------------------------------------------------------------ */
if (!$project) {
    $starred = starred_project_ids((int)$user['id']);
    $homeRevision = home_revision($user, $workspace, $projects, $starred);
    if ($liveHome && $homeRevision === ($_GET['rev'] ?? '')) { http_response_code(204); exit; }
    $boards = home_boards($projects);
    // Favoris d'abord, archivés à la fin ; sinon l'ordre de la barre latérale.
    $rank = static fn(array $item): int => $item['status'] === 'archived' ? 2 : (in_array((int)$item['id'], $starred, true) ? 0 : 1);
    $tiles = $projects;
    usort($tiles, static fn(array $a, array $b): int => $rank($a) <=> $rank($b));
    $activeIds = array_map(static fn(array $item): int => (int)$item['id'], array_filter($projects, static fn(array $item): bool => $item['status'] !== 'archived'));
    $myCards = home_cards((int)$user['id'], $activeIds);
    $groups = array_count_values(array_map(static fn(array $card): string => home_card_group($card['due_date']), $myCards));
    $activity = home_activity($activeIds);
    $dbNow = (string)db()->query('SELECT CURRENT_TIMESTAMP')->fetchColumn();
    $projectNames = array_column($projects, null, 'id');
    $urgent = array_filter([
        isset($groups['En retard']) ? '<b class="home-late">' . count_label($groups['En retard'], 'carte en retard', 'cartes en retard') . '</b>' : '',
        isset($groups['Aujourd’hui']) ? '<b>' . $groups['Aujourd’hui'] . ' à rendre aujourd’hui</b>' : '',
        isset($groups['Dans les 7 jours']) ? '<b>' . $groups['Dans les 7 jours'] . ' à rendre dans les 7 jours</b>' : '',
    ]);
    $lastUrgent = array_pop($urgent);
    if ($lastUrgent) $summary = 'Pour vous : ' . ($urgent ? implode(', ', $urgent) . ' et ' : '') . $lastUrgent . '.';
    else $summary = $myCards ? 'Aucune de vos cartes n’est à rendre dans les 7 jours.' : 'Aucune carte ne vous attend pour le moment.';
    layout_start('Accueil', $user, 'dashboard');
    ?>
<?php if ($showBoard && $requestedProject > 0): ?><div class="flash error" role="alert"><span>Ce tableau est introuvable ou vous n’y avez pas accès.</span><button type="button" class="flash-close" aria-label="Fermer"><?= icon('close') ?></button></div><?php endif; ?>
<section class="home" data-home data-rev="<?= e($homeRevision) ?>" data-workspace="<?= (int)($workspace['id'] ?? 0) ?>">
    <header class="home-heading" data-live="home-heading">
        <p class="home-workspace"><span class="ws-mark"<?= color_style('mark', $workspace['color'] ?? null) ?>><?= e(initials($workspace['name'] ?? 'Atlas')) ?></span><b><?= e($workspace['name'] ?? 'Aucun espace') ?></b><?php if (($workspace['description'] ?? '') !== ''): ?><span><?= e($workspace['description']) ?></span><?php endif; ?></p>
        <h1>Bonjour <?= e(explode(' ', trim($user['name']))[0]) ?></h1>
        <p class="home-summary"><?= $summary ?></p>
    </header>
    <div class="home-boards">
        <h2 class="home-title">Vos tableaux</h2>
        <div class="board-tiles">
            <div class="board-tiles-live" data-live="home-boards"><?php foreach ($tiles as $item):
                $id = (int)$item['id'];
                $board = $boards[$id];
                $isStarred = in_array($id, $starred, true);
                $shownLists = array_slice($board['lists'], 0, 5); // renumérotées à partir de 0
            ?><article class="board-tile<?= $item['status'] === 'archived' ? ' is-archived' : '' ?>" data-search-item="<?= e($item['name']) ?>"<?= color_style('tile', $item['color'] ?? null) ?>>
                <h3 class="board-tile-name"><a href="<?= e(route_url('', ['project' => $id])) ?>"><?= e($item['name']) ?></a></h3>
                <button type="button" class="board-tile-star<?= $isStarred ? ' is-starred' : '' ?>" data-star="<?= $id ?>" aria-pressed="<?= $isStarred ? 'true' : 'false' ?>" aria-label="Favori : <?= e($item['name']) ?>" title="<?= $isStarred ? 'Retirer des favoris' : 'Ajouter aux favoris' ?>"><?= icon($isStarred ? 'star-full' : 'star') ?></button>
                <div class="mini" aria-hidden="true"><?php foreach ($shownLists as $position => $list):
                    // Une petite carte par carte, cinq au plus : en retard, à faire, puis faites.
                    $open = $list['total'] - $list['late'] - $list['done'];
                    $blocks = array_slice([...array_fill(0, min(5, $list['late']), ' class="is-late"'), ...array_fill(0, min(5, $open), ''), ...array_fill(0, min(5, $list['done']), ' class="is-done"')], 0, 5);
                ?><div class="mini-list"><span class="mini-name"><?= e($list['name']) ?></span><?php foreach ($blocks as $class): ?><i<?= $class ?>></i><?php endforeach; ?><?php if (!$board['total'] && $position === 0): ?><i class="is-slot"></i><?php endif; ?><?php if ($list['total'] > 5): ?><small>+<?= $list['total'] - 5 ?></small><?php endif; ?></div><?php endforeach; ?></div>
                <p class="board-tile-meta"><?php if ($item['status'] === 'archived'): ?><span>Archivé</span><?php endif; ?><?php if (!$board['total']): ?><span>Aucune carte pour l’instant</span><?php else: ?><span class="tile-done"><?= $board['done'] ?> sur <?= count_label($board['total'], 'carte terminée', 'cartes terminées') ?></span><?php if ($board['late'] && $item['status'] !== 'archived'): ?><span class="tile-late"><?= $board['late'] ?> en retard</span><?php endif; ?><?php endif; ?></p>
                <div class="board-tile-foot"><span class="tile-members"><?php foreach (array_slice($board['members'], 0, 5) as $member): ?><span class="avatar avatar-xs" title="<?= e($member['name']) ?>"><?= avatar_face($member['name'], $member['avatar']) ?></span><?php endforeach; ?><?php if (count($board['members']) > 5): ?><span class="avatar avatar-xs avatar-more">+<?= count($board['members']) - 5 ?></span><?php endif; ?></span><?php if ($board['next']): ?><span class="badge badge-due <?= e(due_state($board['next'])) ?>" title="Prochaine échéance"><?= icon('date') ?> <?= e(format_date($board['next'])) ?></span><?php endif; ?></div>
            </article><?php endforeach; ?></div>
            <?php if ($canCreateProject): ?><button class="board-tile-new" type="button" data-open-project><?= icon('plus') ?><b>Créer un tableau</b><span>Des listes, et dans chaque liste des cartes à déplacer.</span></button><?php endif; ?>
        </div>
        <?php if (!$projects && !$canCreateProject): ?><p class="muted-block">Aucun tableau pour l’instant. Demandez à un administrateur ou à un manager de vous ajouter à un tableau.</p><?php endif; ?>
    </div>
    <aside class="home-side">
        <section class="home-panel" id="mes-cartes">
            <h2 class="home-title">Vos cartes</h2>
            <div data-live="home-cards">
            <?php if (!$myCards): ?><p class="muted-block">Quand on vous ajoute à une carte, elle s’affiche ici avec son échéance.</p><?php endif; ?>
            <?php $group = ''; foreach ($myCards as $index => $card): ?>
                <?php if ($index === 8): ?><details class="my-cards-more"><summary>Afficher <?= count($myCards) > 9 ? 'les ' . (count($myCards) - 8) . ' autres' : 'la dernière' ?></summary><?php endif; ?>
                <?php if ($group !== $next = home_card_group($card['due_date'])): $group = $next; ?><h3 class="my-cards-group<?= $group === 'En retard' ? ' home-late' : '' ?>"><?= e($group) ?></h3><?php endif; ?>
                <a class="my-card" data-search-item="<?= e($card['title'] . ' ' . $card['project_name']) ?>" href="<?= e(route_url('', ['project' => (int)$card['project_id']], 'card-' . (int)$card['id'])) ?>"<?= color_style('mark', $card['project_color'] ?? null) ?>>
                    <span class="my-card-title"><b><?= e($card['title']) ?></b><small><?= e($card['project_name']) ?> · <?= e($card['list_name']) ?></small></span>
                    <?php if ($card['due_date']): ?><span class="badge badge-due <?= e(card_due_state($card)) ?>"><?= e(format_date($card['due_date'])) ?></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
            <?php if (count($myCards) > 8): ?></details><?php endif; ?>
            </div>
        </section>
        <section class="home-panel">
            <h2 class="home-title">Activité récente</h2>
            <div data-live="home-activity">
            <?php if (!$activity): ?><p class="muted-block">Les changements et les commentaires de vos tableaux s’affichent ici.</p><?php endif; ?>
            <?php foreach ($activity as $line): ?>
                <a class="home-event" href="<?= e(route_url('', ['project' => (int)$line['project_id']], 'card-' . (int)$line['task_id'])) ?>">
                    <span class="avatar avatar-xs"><?= avatar_face($line['name'] ?? 'Ancien membre', $line['avatar']) ?></span>
                    <span><span class="home-event-text"><b><?= e($line['name'] ?? 'Ancien membre') ?></b> <?= $line['comment'] ? 'a commenté «&nbsp;' . e(trim(preg_replace('/\s+/u', ' ', $line['text']))) . '&nbsp;»' : e(strtr($line['text'], ['« ' => "«\u{a0}", ' »' => "\u{a0}»"])) ?><?= $line['count'] > 1 ? ' (' . $line['count'] . ' changements)' : '' ?></span><small><?= e(format_ago($line['created_at'], $dbNow)) ?> · <?= e($line['title']) ?> · <?= e($projectNames[(int)$line['project_id']]['name']) ?></small></span>
                </a>
            <?php endforeach; ?>
            </div>
        </section>
    </aside>
</section>
<?php
    layout_end();
    exit;
}

/* ------------------------------------------------------------------ */
/* Vue tableau : listes en colonnes et cartes déplaçables              */
/* ------------------------------------------------------------------ */
$projectId = (int)$project['id'];
run_list_sorts($projectId);
// Lu avant le contenu : un changement fait entre-temps sera vu à la vérification suivante.
$revision = board_revision($projectId);
$lists = project_lists($projectId);
$tasks = project_tasks($projectId);
$members = project_members($projectId);
$canManageProject = can_manage_project($projectId, $user);
$cardsByList = [];
foreach ($lists as $list) $cardsByList[(int)$list['id']] = [];
$firstListId = (int)$lists[0]['id'];
foreach ($tasks as $task) {
    $listId = (int)($task['list_id'] ?? 0);
    if (isset($cardsByList[$listId])) $cardsByList[$listId][] = $task;
}
$labels = board_labels($projectId);
$listPrefs = list_prefs($projectId, (int)$user['id']);
$membersById = [];
foreach ($members as $member) $membersById[(int)$member['id']] = $member;
$isStarred = in_array($projectId, starred_project_ids((int)$user['id']), true);
$archivedCards = project_tasks($projectId, true);
$archivedLists = project_lists($projectId, true);
$boardData = [
    'project_id' => $projectId,
    'user_id' => (int)$user['id'],
    'labels' => array_values($labels),
    'label_colors' => LABEL_COLORS,
    'members' => array_map(static fn(array $member): array => ['id' => (int)$member['id'], 'name' => $member['name'], 'initials' => initials($member['name']), 'photo' => avatar_url($member['avatar'])], $members),
    'lists' => array_map(static fn(array $list): array => ['id' => (int)$list['id'], 'name' => $list['name'], 'color' => $list['color'] ?? ''], $lists),
    'list_sorts' => LIST_SORTS,
    'automations' => board_automations($projectId),
    'automation_triggers' => AUTOMATION_TRIGGERS,
    'automation_targets' => AUTOMATION_TARGETS,
    'automation_actions' => AUTOMATION_ACTIONS,
];
$availableUsers = [];
if ($canManageProject) {
    $memberIds = array_map(static fn(array $member): int => (int)$member['id'], $members);
    $activeUsers = db()->query('SELECT id, name, email, role FROM users WHERE is_active = 1 ORDER BY name')->fetchAll();
    $availableUsers = array_values(array_filter($activeUsers, static fn(array $candidate): bool => !in_array((int)$candidate['id'], $memberIds, true)));
}
// Un simple membre peut créer son espace : il ne doit pas voir les emails de tous les comptes.
$showEmails = $user['role'] !== 'member';
$csrf = e(csrf_token());
$actionUrl = e(route_url('action'));

layout_start($project['name'], $user, 'board', ['board_id' => $projectId, 'board_color' => $project['color'] ?? null]);
?>
<script type="application/json" id="boardData"><?= json_encode($boardData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script type="application/json" id="ganttData"><?= json_encode(gantt_rows($projectId, $lists, $tasks), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<div class="board<?= $requestedView === 'gantt' ? ' is-gantt' : '' ?>" data-board data-project="<?= $projectId ?>" data-rev="<?= e($revision) ?>">
    <header class="board-header">
        <h1 class="board-title" data-live="title"><?= e($project['name']) ?></h1>
        <button class="board-star <?= $isStarred ? 'is-starred' : '' ?>" type="button" data-toggle-star aria-pressed="<?= $isStarred ? 'true' : 'false' ?>" title="Ajouter ou retirer des favoris"><?= icon($isStarred ? 'star-full' : 'star') ?></button>
        <span data-live="status"><?php if ($project['status'] === 'archived'): ?><span class="board-pill">Archivé</span><?php endif; ?></span>
        <span class="board-header-spacer"></span>
        <a class="board-button" href="<?= e(route_url('whiteboard', ['project' => $projectId])) ?>"><?= icon('whiteboard') ?> Tableau blanc</a>
        <button class="board-button" type="button" data-toggle-gantt aria-pressed="<?= $requestedView === 'gantt' ? 'true' : 'false' ?>"><?= icon('gantt') ?> Gantt</button>
        <button class="board-button" type="button" data-open-automation><?= icon('bolt') ?> Automatisation</button>
        <details class="dropdown filter-menu"><summary class="board-button" data-filter-button aria-label="Filtres"><?= icon('filter') ?><span class="board-button-text">Filtres</span><span class="filter-count" data-filter-count hidden></span></summary><div class="dropdown-panel dropdown-right filter-panel">
            <h3>Filtrer les cartes</h3>
            <div class="filter-group"><span class="field-title">Mots-clés</span><input type="search" data-filter-text placeholder="Saisissez un mot-clé…"></div>
            <div class="filter-group" data-live="filter-members"><span class="field-title">Membres</span>
                <label class="check-row"><input type="checkbox" data-filter-member="none"><span class="avatar avatar-xs avatar-more">?</span> Aucun membre</label>
                <label class="check-row"><input type="checkbox" data-filter-member="<?= (int)$user['id'] ?>"><span class="avatar avatar-xs"><?= avatar_face($user['name'], $user['avatar']) ?></span> Cartes qui me sont assignées</label>
                <?php foreach ($members as $member): if ((int)$member['id'] === (int)$user['id']) continue; ?><label class="check-row"><input type="checkbox" data-filter-member="<?= (int)$member['id'] ?>"><span class="avatar avatar-xs"><?= avatar_face($member['name'], $member['avatar']) ?></span> <?= e($member['name']) ?></label><?php endforeach; ?>
            </div>
            <div class="filter-group"><span class="field-title">Échéance</span>
                <label class="check-row"><input type="checkbox" data-filter-due="none"> Pas de date</label>
                <label class="check-row"><input type="checkbox" data-filter-due="overdue"> En retard</label>
                <label class="check-row"><input type="checkbox" data-filter-due="soon"> À rendre bientôt</label>
                <label class="check-row"><input type="checkbox" data-filter-due="done"> Marquée comme terminée</label>
            </div>
            <div class="filter-group"><span class="field-title">Étiquettes</span><div data-filter-labels></div></div>
            <button type="button" class="filter-clear" data-filter-clear>Effacer les filtres</button>
        </div></details>
        <div class="board-members" data-live="avatars" title="Membres du tableau"><?php foreach (array_slice($members, 0, 6) as $member): ?><span class="avatar avatar-sm" title="<?= e($member['name']) ?>"><?= avatar_face($member['name'], $member['avatar']) ?></span><?php endforeach; ?><?php if (count($members) > 6): ?><span class="avatar avatar-sm avatar-more">+<?= count($members) - 6 ?></span><?php endif; ?></div>
        <?php if ($canManageProject): ?><button class="board-button" type="button" data-open-members><?= icon('share') ?> Partager</button><?php endif; ?>
        <details class="board-menu dropdown"><summary class="board-button" aria-label="Menu du tableau"><?= icon('more') ?></summary><div class="dropdown-panel dropdown-right">
            <h3>Menu du tableau</h3>
            <button type="button" data-open-archives data-live="archives-count">Éléments archivés (<?= count($archivedCards) + count($archivedLists) ?>)</button>
            <button type="button" data-open-labels>Étiquettes</button>
            <?php if ($canManageProject): ?>
            <button type="button" data-open-board-settings>Modifier le tableau</button>
            <button type="button" data-open-members>Gérer les membres</button>
            <form method="post" action="<?= $actionUrl ?>" data-confirm="Supprimer définitivement ce tableau, ses listes et toutes ses cartes ?"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="delete_project"><input type="hidden" name="project_id" value="<?= $projectId ?>"><button type="submit" class="danger-text">Supprimer le tableau</button></form>
            <?php endif; ?>
        </div></details>
    </header>

    <section class="gantt" data-gantt aria-label="Diagramme de Gantt">
        <div class="gantt-head">
            <dl><dt>Projet</dt><dd data-live="gantt-name"><?= e($project['name']) ?></dd></dl>
            <dl><dt>Responsable</dt><dd data-live="gantt-owner"><?= e($project['owner_name']) ?></dd></dl>
            <dl><dt>Espace</dt><dd><?= e($workspace['name'] ?? '') ?></dd></dl>
            <dl><dt>Période</dt><dd class="gantt-period"><button type="button" class="icon-button" data-gantt-move="-3" aria-label="Trimestre précédent" title="Trimestre précédent"><?= icon('left') ?></button><span data-gantt-period aria-live="polite"></span><button type="button" class="icon-button" data-gantt-move="3" aria-label="Trimestre suivant" title="Trimestre suivant"><?= icon('right') ?></button></dd></dl>
            <button type="button" class="button secondary" data-gantt-today>Aujourd’hui</button>
            <label class="gantt-colors">Couleur des barres<select data-gantt-colors><option value="status">Statut</option><option value="list">Liste</option><option value="label">Première étiquette</option><option value="cover">Couverture</option></select></label>
            <label class="check-row"><input type="checkbox" data-gantt-subtasks checked> Sous-tâches</label>
        </div>
        <div class="gantt-scroll" data-gantt-scroll></div>
    </section>

    <div class="board-canvas" data-board-canvas>
        <?php foreach ($lists as $list): $listId = (int)$list['id']; $cards = $cardsByList[$listId]; $pref = $listPrefs[$listId] ?? ['collapsed' => 0, 'pinned' => 0, 'watched' => 0]; ?>
        <section class="list<?= $list['color'] ? ' has-color' : '' ?>" data-list data-list-id="<?= $listId ?>" data-collapsed="<?= (int)$pref['collapsed'] ?>" data-pinned="<?= (int)$pref['pinned'] ?>" data-watched="<?= (int)$pref['watched'] ?>" data-sort="<?= e($list['sort_every'] ? $list['sort_every'] . ':' . $list['sort_by'] : '') ?>"<?= $list['color'] ? ' style="--list-color:' . e($list['color']) . '"' : '' ?>>
            <div class="list-inner">
                <header class="list-header" data-list-handle>
                    <input class="list-title" value="<?= e($list['name']) ?>" maxlength="120" data-list-rename aria-label="Nom de la liste" spellcheck="false">
                    <span class="list-flags"><span class="flag-watched" title="Vous suivez cette liste"><?= icon('bell') ?></span><span class="flag-pinned" title="Liste épinglée"><?= icon('pin') ?></span></span>
                    <span class="list-count" data-list-count><?= count($cards) ?></span>
                    <button type="button" class="list-menu-button" data-list-pref="collapsed" title="Réduire la liste" aria-label="Réduire la liste"><?= icon('fold') ?></button>
                    <details class="dropdown list-menu"><summary class="list-menu-button" aria-label="Actions de la liste"><?= icon('more') ?></summary><div class="dropdown-panel">
                        <h3>Actions de la liste</h3>
                        <button type="button" data-open-composer>Ajouter une carte</button>
                        <button type="button" data-copy-list data-need="manage_lists create_cards">Copier la liste</button>
                        <button type="button" data-move-list data-need="manage_lists">Déplacer la liste</button>
                        <button type="button" data-move-all data-need="edit_cards">Déplacer toutes les cartes</button>
                        <button type="button" data-list-pref="pinned"></button>
                        <button type="button" data-list-pref="watched"></button>
                        <div class="menu-group" data-need="manage_lists"><h4>Couleur de la liste</h4><div data-list-colors></div></div>
                        <div class="menu-group" data-need="manage_automations"><h4>Automatisation</h4>
                            <button type="button" data-list-rule="card_entered">Quand une carte arrive ici…</button>
                            <button type="button" data-list-sort="day"></button>
                            <button type="button" data-list-sort="monday"></button>
                            <button type="button" data-list-rule>Créer une règle</button>
                        </div>
                        <div class="menu-group">
                            <button type="button" data-archive-list>Archiver cette liste</button>
                            <button type="button" data-archive-all data-need="edit_cards">Archiver toutes ses cartes</button>
                            <button type="button" data-delete-list class="danger-text">Supprimer la liste</button>
                        </div>
                    </div></details>
                </header>
                <div class="list-cards" data-list-cards>
                    <?php foreach ($cards as $task) echo render_card_front($task, $labels, $membersById); ?>
                </div>
                <form class="card-composer" data-card-composer hidden>
                    <textarea name="title" rows="3" maxlength="160" placeholder="Saisissez un titre pour cette carte…" required></textarea>
                    <div class="composer-actions"><button class="button primary" type="submit">Ajouter une carte</button><button class="icon-button" type="button" data-close-composer aria-label="Annuler"><?= icon('close') ?></button></div>
                </form>
                <button class="list-add-card" type="button" data-open-composer><span><?= icon('plus') ?></span> Ajouter une carte</button>
            </div>
            <button type="button" class="list-strip" data-list-pref="collapsed" title="Déplier la liste"><?= icon('unfold') ?><b data-list-count><?= count($cards) ?></b><span data-strip-name><?= e($list['name']) ?></span></button>
        </section>
        <?php endforeach; ?>
        <div class="list list-new">
            <button class="list-add" type="button" data-open-list-composer><span><?= icon('plus') ?></span> Ajouter une autre liste</button>
            <form class="list-inner list-composer" data-list-composer hidden>
                <input name="name" maxlength="120" placeholder="Saisissez le titre de la liste…" required>
                <div class="composer-actions"><button class="button primary" type="submit">Ajouter une liste</button><button class="icon-button" type="button" data-close-list-composer aria-label="Annuler"><?= icon('close') ?></button></div>
            </form>
        </div>
    </div>
</div>

<div class="modal-backdrop" id="cardModal" hidden><div class="modal modal-card" role="dialog" aria-modal="true" aria-label="Détail de la carte">
    <div class="cd-cover" data-cd-cover hidden><img data-cd-cover-img alt="" hidden></div>
    <div class="cd-topbar">
        <label class="cd-list-pill"><span class="sr-only">Liste</span><select data-cd-list><?php foreach ($lists as $list): ?><option value="<?= (int)$list['id'] ?>"><?= e($list['name']) ?></option><?php endforeach; ?></select></label>
        <span class="spacer"></span>
        <button type="button" class="cd-top-button" data-pop="cover" title="Couverture" aria-label="Couverture"><?= icon('image') ?></button>
        <button type="button" class="cd-top-button" data-pop="more" title="Actions" aria-label="Actions"><?= icon('more') ?></button>
        <button type="button" class="cd-top-button" data-close-modal title="Fermer" aria-label="Fermer"><?= icon('close') ?></button>
    </div>
    <div class="cd-archived" data-cd-archived hidden><?= icon('archive') ?> Cette carte est archivée. <button type="button" class="feed-link" data-cd-restore>Restaurer</button></div>
    <div class="cd-layout">
        <div class="cd-main">
            <div class="cd-title-row"><button type="button" class="cd-complete" data-cd-complete aria-label="Marquer comme terminée" title="Marquer comme terminée"></button><textarea class="card-detail-title" rows="1" maxlength="160" data-cd-title aria-label="Titre de la carte"></textarea></div>
            <div class="cd-actions">
                <button type="button" class="cd-chip-button" data-pop="add"><?= icon('plus') ?> Ajouter</button>
                <button type="button" class="cd-chip-button" data-pop="labels"><?= icon('label') ?> Étiquettes</button>
                <button type="button" class="cd-chip-button" data-pop="dates"><?= icon('date') ?> Dates</button>
                <button type="button" class="cd-chip-button" data-pop="checklist"><?= icon('checklist') ?> Checklist</button>
                <button type="button" class="cd-chip-button" data-pop="members"><?= icon('person') ?> Membres</button>
                <label class="cd-chip-button cd-file-button"><?= icon('clip') ?> Pièce jointe<input type="file" data-cd-file multiple hidden></label>
            </div>
            <div class="cd-buttons" data-cd-buttons hidden></div>
            <div class="cd-meta">
                <div class="cd-meta-block" data-cd-members-block hidden><span class="field-title">Membres</span><div class="cd-chips" data-cd-members></div></div>
                <div class="cd-meta-block" data-cd-labels-block hidden><span class="field-title">Étiquettes</span><div class="cd-chips" data-cd-labels></div></div>
                <div class="cd-meta-block" data-cd-due-block hidden><span class="field-title">Échéance</span><div class="cd-due"><input type="checkbox" data-cd-due-done aria-label="Échéance terminée"><button type="button" class="cd-due-button" data-pop="dates"><span data-cd-due-text></span><span class="cd-due-state" data-cd-due-state></span></button></div></div>
            </div>
            <section class="cd-section"><h3 class="card-detail-section"><span><?= icon('text') ?></span> Description</h3>
                <div class="cd-description" data-cd-description tabindex="0" role="button"></div>
                <div class="cd-description-editor" data-cd-description-editor hidden><textarea rows="6" maxlength="5000" placeholder="Ajoutez une description plus détaillée…"></textarea><div class="composer-actions"><button class="button primary" type="button" data-cd-description-save>Enregistrer</button><button class="button secondary" type="button" data-cd-description-cancel>Annuler</button></div></div>
            </section>
            <section class="cd-section" data-cd-attachments-block hidden><div class="cd-checklist-head"><h3 class="card-detail-section"><span><?= icon('clip') ?></span> Pièces jointes</h3><label class="button secondary">Ajouter<input type="file" data-cd-file multiple hidden></label></div><div class="cd-attachments" data-cd-attachments></div></section>
            <div data-cd-checklists></div>
            <div class="cd-drop-hint" data-cd-drop-hint hidden>Déposez vos fichiers pour les joindre à la carte</div>
        </div>
        <aside class="cd-side">
            <div class="cd-side-head"><h3 class="card-detail-section"><span><?= icon('comment') ?></span> Commentaires et activité</h3><button type="button" class="feed-link" data-cd-toggle-details>Afficher les détails</button></div>
            <form class="cd-comment-form" data-cd-comment-form><textarea rows="1" maxlength="5000" placeholder="Écrivez un commentaire… (@nom pour mentionner)" required></textarea><button class="button primary" type="submit" hidden>Enregistrer</button></form>
            <div class="cd-feed" data-cd-feed></div>
        </aside>
    </div>
</div></div>
<div class="popover" data-popover hidden role="dialog"><div class="popover-head"><span data-popover-title></span><button type="button" class="icon-button" data-popover-close aria-label="Fermer"><?= icon('close') ?></button></div><div class="popover-body" data-popover-body></div></div>

<div class="modal-backdrop" id="archivesModal" hidden><div class="modal" role="dialog" aria-modal="true" aria-label="Éléments archivés">
    <div class="modal-header"><div><span class="eyebrow">Tableau</span><h2>Éléments archivés</h2></div><button class="mini-button" type="button" data-close-archives aria-label="Fermer"><?= icon('close') ?></button></div>
    <div data-live="archives">
    <?php if (!$archivedCards && !$archivedLists): ?><p class="muted-block">Aucun élément archivé.</p><?php endif; ?>
    <?php if ($archivedLists): ?><h3 class="archive-title">Listes</h3><?php foreach ($archivedLists as $list): ?><div class="archive-row"><span class="archive-name"><?= e($list['name']) ?></span><form data-live-form method="post" action="<?= $actionUrl ?>"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="restore_list"><input type="hidden" name="list_id" value="<?= (int)$list['id'] ?>"><button class="mini-button" type="submit">Restaurer</button></form><form data-live-form method="post" action="<?= $actionUrl ?>" data-confirm="Supprimer définitivement la liste « <?= e($list['name']) ?> » et ses cartes ?"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="delete_list"><input type="hidden" name="list_id" value="<?= (int)$list['id'] ?>"><button class="mini-button danger-mini" type="submit">Supprimer</button></form></div><?php endforeach; ?><?php endif; ?>
    <?php if ($archivedCards): ?><h3 class="archive-title">Cartes</h3><?php foreach ($archivedCards as $task): ?><div class="archive-row archive-card"><div class="archive-card-front"><?= render_card_front($task, $labels, $membersById) ?></div><form data-live-form method="post" action="<?= $actionUrl ?>"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="restore_card"><input type="hidden" name="task_id" value="<?= (int)$task['id'] ?>"><button class="mini-button" type="submit">Restaurer</button></form><form data-live-form method="post" action="<?= $actionUrl ?>" data-confirm="Supprimer définitivement cette carte ?"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="delete_task"><input type="hidden" name="task_id" value="<?= (int)$task['id'] ?>"><button class="mini-button danger-mini" type="submit">Supprimer</button></form></div><?php endforeach; ?><?php endif; ?>
    </div>
</div></div>

<div class="modal-backdrop" id="automationModal" hidden><div class="modal modal-automation" role="dialog" aria-modal="true" aria-label="Automatisation">
    <div class="modal-header"><div><span class="eyebrow">Tableau</span><h2><?= icon('bolt') ?> Automatisation</h2></div><button class="mini-button" type="button" data-close-automation aria-label="Fermer"><?= icon('close') ?></button></div>
    <div class="auto-tabs" role="tablist"><button type="button" role="tab" class="auto-tab is-active" data-auto-tab="rule">Règles</button><button type="button" role="tab" class="auto-tab" data-auto-tab="card_button">Boutons de carte</button></div>
    <p class="auto-intro" data-auto-intro></p>
    <div class="auto-list" data-auto-list></div>
    <div data-auto-editor></div>
</div></div>
<div class="modal-backdrop" id="labelsModal" hidden><div class="modal modal-sm" role="dialog" aria-modal="true" aria-label="Étiquettes du tableau">
    <div class="modal-header"><div><span class="eyebrow">Tableau</span><h2>Étiquettes</h2></div><button class="mini-button" type="button" data-close-labels aria-label="Fermer"><?= icon('close') ?></button></div>
    <div data-board-labels-editor></div>
</div></div>

<?php if ($canManageProject): ?>
<div class="modal-backdrop" id="memberModal" hidden><div class="modal modal-sm" role="dialog" aria-modal="true" aria-label="Membres du tableau">
    <div class="modal-header"><div><span class="eyebrow">Partager le tableau</span><h2>Membres</h2></div><button class="mini-button" type="button" data-close-members aria-label="Fermer"><?= icon('close') ?></button></div>
    <div data-live="members">
    <?php if ($availableUsers): ?><form data-live-form method="post" action="<?= $actionUrl ?>" class="inline-form"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="add_project_member"><input type="hidden" name="project_id" value="<?= $projectId ?>"><select name="user_id" required aria-label="Personne à ajouter"><?php foreach ($availableUsers as $candidate): ?><option value="<?= (int)$candidate['id'] ?>"><?= e($candidate['name'] . ($showEmails ? ' · ' . $candidate['email'] : '')) ?></option><?php endforeach; ?></select><button class="button primary" type="submit">Ajouter</button></form><?php else: ?><p class="muted-block">Tous les utilisateurs actifs sont déjà membres de ce tableau.</p><?php endif; ?>
    <div class="member-list"><?php foreach ($members as $member): ?><div class="member-row"><span class="avatar avatar-sm"><?= avatar_face($member['name'], $member['avatar']) ?></span><span class="member-info"><b><?= e($member['name']) ?></b><small><?= e(implode(' · ', array_filter([$showEmails ? $member['email'] : '', (int)$member['id'] === (int)$project['owner_id'] ? 'Propriétaire' : '']))) ?></small></span><?php if ((int)$member['id'] !== (int)$project['owner_id']): ?><form data-live-form method="post" action="<?= $actionUrl ?>" data-confirm="Retirer <?= e($member['name']) ?> de ce tableau ?"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="remove_project_member"><input type="hidden" name="project_id" value="<?= $projectId ?>"><input type="hidden" name="user_id" value="<?= (int)$member['id'] ?>"><button class="mini-button danger-mini" type="submit">Retirer</button></form><?php endif; ?></div><?php endforeach; ?></div>
    </div>
</div></div>

<div class="modal-backdrop" id="boardSettingsModal" hidden><div class="modal modal-sm" role="dialog" aria-modal="true" aria-label="Modifier le tableau">
    <div class="modal-header"><div><span class="eyebrow">Tableau</span><h2>Modifier le tableau</h2></div><button class="mini-button" type="button" data-close-board-settings aria-label="Fermer"><?= icon('close') ?></button></div>
    <form data-live-form method="post" action="<?= $actionUrl ?>" class="stack-form"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="update_project"><input type="hidden" name="project_id" value="<?= $projectId ?>">
        <label>Titre<input name="name" required maxlength="120" value="<?= e($project['name']) ?>"></label>
        <label>Description<textarea name="description" rows="2" maxlength="500"><?= e($project['description']) ?></textarea></label>
        <div class="field"><span class="field-title">Fond du tableau</span><?= color_swatches(color_value($project['color'] ?? null)) ?></div>
        <div class="modal-actions"><button class="button secondary" type="button" data-close-board-settings>Annuler</button><button class="button primary" type="submit">Enregistrer</button></div>
    </form>
</div></div>
<?php endif; ?>
<?php layout_end(); ?>
