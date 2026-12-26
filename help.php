<?php
declare(strict_types=1);
require_once __DIR__ . '/functions.php';

/*
 * Personnalisez cette page ici sans toucher à la structure HTML.
 * Remplacez les textes entre crochets par vos propres informations.
 */
$helpContent = [
    'title' => 'Aide & ressources',
    'intro' => 'Retrouvez ici les informations utiles pour votre espace de travail.',
    'contact_title' => 'Besoin d’aide ?',
    'contact_text' => 'Ajoutez ici votre adresse email, votre Discord ou votre autre moyen de contact.',
    'contact_label' => 'Votre contact',
    'contact_value' => '[votre-contact@example.com]',
    'documentation_title' => 'Documentation',
    'documentation_text' => 'Ajoutez ici vos liens vers la documentation, les règles de votre équipe ou vos ressources internes.',
    'documentation_link_label' => 'Ouvrir la documentation',
    'documentation_link' => '#',
    'faq' => [
        ['question' => 'Comment rejoindre un projet ?', 'answer' => 'Ajoutez ici les instructions pour rejoindre un projet.'],
        ['question' => 'Comment signaler un problème ?', 'answer' => 'Ajoutez ici la procédure à suivre pour signaler un problème.'],
        ['question' => 'Où trouver les règles de l’équipe ?', 'answer' => 'Ajoutez ici le lien ou les informations concernant vos règles.'],
    ],
];

$user = require_login();
layout_start($helpContent['title'], $user, 'help');
?>
<section class="page-heading"><div><span class="eyebrow">Centre d’information</span><h1><?= e($helpContent['title']) ?></h1><p><?= e($helpContent['intro']) ?></p></div></section>
<div class="help-grid">
    <article class="panel help-card"><div class="help-card-icon">?</div><span class="eyebrow">Contact</span><h2><?= e($helpContent['contact_title']) ?></h2><p><?= e($helpContent['contact_text']) ?></p><a class="button primary" href="mailto:<?= e($helpContent['contact_value']) ?>"><?= e($helpContent['contact_label']) ?> <span>→</span></a></article>
    <article class="panel help-card"><div class="help-card-icon">↗</div><span class="eyebrow">Ressources</span><h2><?= e($helpContent['documentation_title']) ?></h2><p><?= e($helpContent['documentation_text']) ?></p><a class="button secondary" href="<?= e($helpContent['documentation_link']) ?>"><?= e($helpContent['documentation_link_label']) ?> <span>→</span></a></article>
</div>
<section class="panel help-faq"><div class="panel-header"><div><span class="eyebrow">Questions fréquentes</span><h2>Informations pratiques</h2></div></div><div class="faq-list"><?php foreach ($helpContent['faq'] as $item): ?><details><summary><?= e($item['question']) ?><span>＋</span></summary><p><?= e($item['answer']) ?></p></details><?php endforeach; ?></div></section>
<?php layout_end(); ?>