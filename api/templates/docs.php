<?php
/**
 * Documentation du Dashboard, pour tout compte connecté : son sommaire. Trois parcours de lecture
 * selon ce que l'on vient faire, puis une carte par chapitre, rangées par partie, avec ses sections
 * (liens directs). Chapitres : App\Dashboard\Documentation ; chacun est une page (docs-chapter.php).
 * Version complète, pour installer et administrer l'API : api/README.md.
 *
 * @var callable $e
 * @var callable $url
 * @var callable $icon
 */

use App\Dashboard\Documentation;

$doc = static fn (string $target, ?string $section = null): string => $url(Documentation::path($target, $section));
// Parcours : [titre, icône, description, chapitres à lire dans l'ordre].
$paths = [
    ['Je découvre le Dashboard', 'inbox', 'Trouver vos mails de test et vous abonner à une liste.', ['prise-en-main', 'roles']],
    ['J\'écris des tests automatisés', 'terminal', 'Lire par l\'API le mail que votre application vient d\'envoyer.', ['jetons', 'attendre', 'sdk']],
    ['J\'administre une organisation', 'building', 'Ajouter des membres, créer et renommer des équipes, préparer leurs listes.', ['organisations', 'roles']],
];
?>
<div class="page-head">
    <div>
        <h1>Documentation</h1>
        <p class="page-desc">Où trouver vos mails de test dans le Dashboard, et comment les lire depuis vos tests automatisés, par l'API. <?= $e(count(Documentation::CHAPTERS)) ?> chapitres, chacun sur sa page.</p>
    </div>
</div>

<section aria-labelledby="parcours-titre">
    <h2 class="visually-hidden" id="parcours-titre">Par où commencer</h2>
    <div class="doc-paths">
        <?php foreach ($paths as [$title, $pathIcon, $description, $chapters]): ?>
        <div class="card tight doc-path">
            <p class="doc-path-title"><?= $icon($pathIcon) ?><strong><?= $e($title) ?></strong></p>
            <p><?= $e($description) ?></p>
            <ol class="doc-path-steps">
                <?php foreach ($chapters as $slug): ?>
                <li><a href="<?= $e($doc($slug)) ?>"><?= $e(Documentation::CHAPTERS[$slug]['title']) ?></a></li>
                <?php endforeach; ?>
            </ol>
        </div>
        <?php endforeach; ?>
    </div>
</section>

<?php foreach (Documentation::PARTS as $part => [$partTitle, $partDescription]): ?>
<section class="section" aria-labelledby="partie-<?= $e($part) ?>">
    <div class="section-head">
        <div>
            <h2 id="partie-<?= $e($part) ?>"><?= $e($partTitle) ?></h2>
            <p><?= $e($partDescription) ?></p>
        </div>
    </div>
    <div class="cards">
        <?php foreach (Documentation::inPart($part) as $slug => $chapter): ?>
        <article class="card doc-card">
            <div class="card-head">
                <div>
                    <p class="eyebrow">Chapitre <?= $e(Documentation::number($slug)) ?></p>
                    <h3><a href="<?= $e($doc($slug)) ?>"><?= $e($chapter['title']) ?></a></h3>
                    <p><?= $e($chapter['summary']) ?></p>
                </div>
                <?= $icon($chapter['icon']) ?>
            </div>
            <ol class="doc-card-sections" aria-label="<?= $e('Sections du chapitre « ' . $chapter['title'] . ' »') ?>">
                <?php foreach ($chapter['sections'] as $id => $title): ?>
                <li><a href="<?= $e($doc($slug, $id)) ?>"><?= $e($title) ?></a></li>
                <?php endforeach; ?>
            </ol>
        </article>
        <?php endforeach; ?>
    </div>
</section>
<?php endforeach; ?>

<p class="inline-note section"><?= $icon('info') ?><span>Installer l'API, brancher un domaine, configurer le relais : voir le fichier <code>api/README.md</code> du dépôt, destiné aux administrateurs du serveur.</span></p>
