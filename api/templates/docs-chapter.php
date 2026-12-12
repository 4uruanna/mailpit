<?php
/**
 * Un chapitre de la Documentation : son en-tête, le bloc « Sur cette page » (ses sections), son
 * contenu (gabarit docs-{slug}.php), puis les liens vers les chapitres précédent et suivant.
 * Chapitres et sections : App\Dashboard\Documentation.
 *
 * Variables passées au gabarit du chapitre, en plus des aides habituelles :
 *   $api       URL de l'API vue par le client, jusqu'à /v1 (« https://api.mondomaine.fr/v1 »)
 *   $origin    début des URL de l'API (« https://api.mondomaine.fr »)
 *   $code      bloc de code (texte déjà échappé)
 *   $doc       URL d'un chapitre, ou d'une de ses sections : $doc('jetons', 'creer')
 *   $rateLimit requêtes par jeton toutes les 2 minutes (tokens.rate_limit), 0 = sans limite
 *
 * @var string $slug
 * @var array{title: string, summary: string, icon: string, part: string, sections: array<string, string>} $chapter
 * @var int $number numéro du chapitre dans le sommaire
 * @var string|null $previous chapitre précédent
 * @var string|null $next chapitre suivant
 * @var string $origin début des URL de l'API vues par le client
 * @var int $rateLimit requêtes par jeton toutes les 2 minutes, 0 = sans limite
 * @var callable $e
 * @var callable $url
 * @var callable $icon
 * @var callable $partial
 */

use App\Dashboard\Documentation;

$api = $origin . $url('/v1');
$code = static fn (string $text): string => '<pre class="code-block"><code>' . $text . '</code></pre>';
$doc = static fn (string $target, ?string $section = null): string => $url(Documentation::path($target, $section));
?>
<div class="page-head">
    <div>
        <p class="eyebrow">Chapitre <?= $e($number) ?> · <?= $e(Documentation::PARTS[$chapter['part']][0]) ?></p>
        <h1><?= $e($chapter['title']) ?></h1>
        <p class="page-desc"><?= $e($chapter['summary']) ?></p>
    </div>
</div>

<div class="doc-layout">
    <nav class="card tight doc-toc" aria-labelledby="doc-toc-title">
        <p class="doc-toc-title" id="doc-toc-title">Sur cette page</p>
        <ol>
            <?php foreach ($chapter['sections'] as $id => $title): ?>
            <li><a href="#<?= $e($id) ?>"><?= $e($title) ?></a></li>
            <?php endforeach; ?>
        </ol>
        <p class="doc-toc-back"><a href="<?= $e($url(Documentation::PATH)) ?>"><?= $icon('arrow-left') ?>Sommaire</a></p>
    </nav>

    <div class="doc-body">
<?= $partial('docs-' . $slug, ['api' => $api, 'origin' => $origin, 'code' => $code, 'doc' => $doc, 'rateLimit' => $rateLimit]) ?>

        <nav class="doc-pager" aria-label="Chapitres précédent et suivant">
            <?php if ($previous !== null): ?>
            <a class="doc-pager-link" href="<?= $e($doc($previous)) ?>" rel="prev">
                <span class="doc-pager-label"><?= $icon('chevron-left') ?>Précédent</span>
                <strong><?= $e(Documentation::CHAPTERS[$previous]['title']) ?></strong>
            </a>
            <?php else: ?>
            <span></span>
            <?php endif; ?>
            <?php if ($next !== null): ?>
            <a class="doc-pager-link next" href="<?= $e($doc($next)) ?>" rel="next">
                <span class="doc-pager-label">Suivant<?= $icon('chevron-right') ?></span>
                <strong><?= $e(Documentation::CHAPTERS[$next]['title']) ?></strong>
            </a>
            <?php endif; ?>
        </nav>
    </div>
</div>
