<?php
declare(strict_types=1);
if (!defined('ATLAS_ROUTE')) { http_response_code(404); exit; } // Page ouverte seulement par router.php.
require_once __DIR__ . '/../functions.php';

$user = require_login();
$projectId = (int)($_GET['project'] ?? 0);
$project = null;
foreach (project_list((int)$user['id'], $user['role']) as $candidate) if ((int)$candidate['id'] === $projectId) $project = $candidate;
if (!$project || !project_access($projectId, (int)$user['id'])) {
    flash('error', 'Tableau introuvable ou accès refusé.');
    redirect(route_url());
}
$stmt = db()->prepare('SELECT data, revision FROM whiteboards WHERE project_id = ?');
$stmt->execute([$projectId]);
$row = $stmt->fetch() ?: ['data' => '{"elements":[]}', 'revision' => 0];
$initial = ['project_id' => $projectId, 'revision' => (int)$row['revision'], 'read_only' => !user_can($user, 'edit_whiteboard'), 'data' => json_decode((string)$row['data'], true) ?: ['elements' => []]];

layout_start('Tableau blanc · ' . $project['name'], $user, 'board', ['board_id' => $projectId, 'body_class' => 'is-whiteboard']);
?>
<script type="application/json" id="whiteboardData"><?= json_encode($initial, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<div class="wb" data-whiteboard>
    <header class="wb-header">
        <a class="wb-back" href="<?= e(route_url('', ['project' => $projectId])) ?>"><?= icon('back') ?> <?= e($project['name']) ?></a>
        <h1>Tableau blanc</h1>
        <span class="wb-alert" aria-hidden="true"><?= icon('warning') ?></span><span class="wb-status" data-wb-status><?= user_can($user, 'edit_whiteboard') ? 'Enregistré' : 'Lecture seule' ?></span>
        <span class="spacer"></span>
        <button type="button" class="wb-hbtn" data-wb-undo title="Annuler (Ctrl+Z)" aria-label="Annuler"><?= icon('undo') ?></button>
        <button type="button" class="wb-hbtn" data-wb-redo title="Rétablir (Ctrl+Y)" aria-label="Rétablir"><?= icon('redo') ?></button>
        <button type="button" class="wb-hbtn" data-wb-export title="Exporter en image PNG"><?= icon('download') ?> PNG</button>
    </header>
    <div class="wb-stage" data-wb-stage tabindex="0" aria-label="Zone de dessin du tableau blanc">
        <svg class="wb-svg" data-wb-svg xmlns="http://www.w3.org/2000/svg">
            <defs>
                <pattern id="wbDots" width="24" height="24" patternUnits="userSpaceOnUse"><circle cx="1" cy="1" r="1" class="wb-dot"></circle></pattern>
            </defs>
            <rect class="wb-grid" data-wb-grid x="0" y="0" width="100%" height="100%" fill="url(#wbDots)"></rect>
            <g data-wb-world><g data-wb-layer></g><g data-wb-overlay></g></g>
        </svg>
        <textarea class="wb-editor" data-wb-editor hidden aria-label="Texte"></textarea>
        <nav class="wb-toolbar" aria-label="Outils">
            <button type="button" data-tool="select" class="is-active" title="Sélection (V)"><?= icon('cursor') ?></button>
            <button type="button" data-tool="hand" title="Main : se déplacer (H ou Espace)"><?= icon('hand') ?></button>
            <span class="wb-sep"></span>
            <button type="button" data-tool="note" title="Note (N)"><?= icon('note') ?></button>
            <button type="button" data-tool="text" title="Texte (T)"><?= icon('type') ?></button>
            <button type="button" data-tool="rect" title="Rectangle (R)"><?= icon('rect') ?></button>
            <button type="button" data-tool="ellipse" title="Ellipse (O)"><?= icon('ellipse') ?></button>
            <button type="button" data-tool="arrow" title="Flèche (A)"><?= icon('arrow') ?></button>
            <button type="button" data-tool="line" title="Ligne (L)"><?= icon('line') ?></button>
            <button type="button" data-tool="pen" title="Crayon (P)"><?= icon('pencil') ?></button>
            <label class="wb-tool-label" title="Image : importer, ou coller avec Ctrl+V"><?= icon('image') ?><input type="file" accept="image/png,image/jpeg,image/gif,image/webp" multiple hidden data-wb-image-input></label>
            <button type="button" data-tool="eraser" title="Gomme (E)"><?= icon('eraser') ?></button>
        </nav>
        <div class="wb-props" data-wb-props>
            <span class="field-title">Couleur</span>
            <div class="wb-colors" data-wb-colors></div>
            <button type="button" class="wb-hbtn" data-wb-front title="Mettre au premier plan"><?= icon('front') ?> Devant</button>
            <button type="button" class="wb-hbtn" data-wb-duplicate title="Dupliquer (Ctrl+D)"><?= icon('copy') ?> Dupliquer</button>
            <button type="button" class="wb-hbtn danger-text" data-wb-delete title="Supprimer (Suppr)"><?= icon('trash') ?> Supprimer</button>
        </div>
        <div class="wb-zoom">
            <button type="button" data-wb-zoom-out aria-label="Dézoomer"><?= icon('minus') ?></button>
            <button type="button" data-wb-zoom-reset title="Revenir à 100 %"><span data-wb-zoom-label>100 %</span></button>
            <button type="button" data-wb-zoom-in aria-label="Zoomer"><?= icon('plus') ?></button>
            <button type="button" data-wb-fit title="Tout afficher"><?= icon('fit') ?></button>
        </div>
        <p class="wb-hint" data-wb-hint>Choisissez un outil en bas, puis cliquez sur la zone. Molette : se déplacer · Ctrl + molette : zoomer · Double-clic : écrire · Ctrl+V : coller une image.</p>
    </div>
</div>
<script src="<?= e(asset_url('assets/whiteboard.js')) ?>" defer></script>
<?php layout_end(); ?>
