<?php
/**
 * Mise en page commune du Dashboard.
 *
 * Connecté : barre latérale (navigation, compte, thème), fil d'Ariane et contenu ; sous 960 px de
 * large, la barre devient un tiroir ouvert par le bouton du bandeau (dashboard.js). Sans compte
 * (connexion, inscription, erreurs hors session) : page centrée, sans navigation.
 * Styles : templates/assets/dashboard.css (design system, police Inter).
 *
 * Barre latérale :
 *   Accueil
 *   une section par organisation du compte (App\Dashboard\Navigation) : l'organisation, ses équipes
 *     visibles, et « Paramètres » pour qui la gère
 *   Documentation : le sommaire, puis un lien par chapitre (App\Dashboard\Documentation)
 *   Administration (super administrateurs) : Organisations, Utilisateurs, Statut
 * L'élément marqué « active » est la page affichée, ou à défaut son plus proche parent dans le fil
 * d'Ariane (l'équipe pour une liste ou un mail de cette liste ; l'Accueil pour la page Mails ; le
 * chapitre pour une page de la Documentation).
 *
 * @var string $content HTML de la page (déjà échappé)
 * @var string|null $title
 * @var string $page nom du gabarit affiché
 * @var list<array{label: string, path: ?string, href?: string}>|null $breadcrumb fil d'Ariane après la racine (href : lien, s'il diffère du chemin)
 *      (l'Accueil) : [] sur l'Accueil, null sur une page sans fil d'Ariane
 * @var list<array{id: int, name: string, role: string, manage: bool, teams: list<array{id: int, name: string, role: ?string}>}> $navigation
 * @var string|null $currentUser identifiant du compte connecté
 * @var bool $isAdmin
 * @var int $pendingUsers inscriptions en attente de validation (administrateurs)
 * @var array{type: string, message: string}|null $flash
 * @var string $csrf
 * @var callable $e
 * @var callable $url
 * @var callable $asset
 * @var callable $icon
 * @var callable $avatar
 */

use App\Dashboard\Documentation;
use App\Dashboard\Icons;

// Page affichée (dernier élément du fil d'Ariane), et élément actif de la barre latérale : cette
// page si elle y est, sinon son plus proche parent qui y est. La page Mails relève de l'Accueil.
$current = match (true) {
    $breadcrumb === null => null,
    $breadcrumb === []   => '/v1/app',
    default              => $breadcrumb[array_key_last($breadcrumb)]['path'],
};
$navPaths = ['/v1/app', Documentation::PATH];
foreach (array_keys(Documentation::CHAPTERS) as $chapter) {
    $navPaths[] = Documentation::path($chapter);
}
foreach ($navigation as $section) {
    $navPaths[] = '/v1/app/organizations/' . $section['id'];
    foreach ($section['teams'] as $team) {
        $navPaths[] = '/v1/app/teams/' . $team['id'];
    }
    $navPaths[] = '/v1/app/organizations/' . $section['id'] . '/settings';
}
if ($isAdmin) {
    array_push($navPaths, '/v1/app/organizations', '/v1/app/users', '/v1/app/status');
}
$active = $breadcrumb === [] ? '/v1/app' : null;
foreach (array_reverse($breadcrumb ?? []) as $crumb) {
    $path = $crumb['path'] === '/v1/app/messages' ? '/v1/app' : $crumb['path'];
    if ($path !== null && in_array($path, $navPaths, true)) {
        $active = $path;
        break;
    }
}

// Lien de la barre latérale : « active » sur sa page et sous elle, aria-current="page" sur sa page seulement.
$navItem = static function (string $path, string $iconName, string $label, string $class = '', string $extra = '') use ($e, $url, $icon, $active, $current): string {
    return sprintf(
        '<a href="%s" class="%s"%s>%s<span class="nav-text">%s</span>%s</a>',
        $e($url($path)),
        $e(implode(' ', array_filter(['nav-item', $class, $active === $path ? 'active' : '']))),
        $current === $path ? ' aria-current="page"' : '',
        $icon($iconName),
        $e($label),
        $extra,
    );
};
$showFlash = $flash !== null && !in_array($page, ['signin', 'signup'], true);
$showBreadcrumb = $breadcrumb !== null && $breadcrumb !== [];
?>
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="color-scheme" content="light dark">
<meta name="theme-color" content="#f6f6f7" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#08080b" media="(prefers-color-scheme: dark)">
<?php if ($page === 'status'): ?>
<?php /* Rechargement chaque minute, marqué ?auto=1 : il ne prolonge pas la session (DashboardMiddleware). */ ?>
<meta http-equiv="refresh" content="60; url=<?= $e($url('/v1/app/status?auto=1')) ?>">
<?php endif; ?>
<title><?= $e(($title !== null ? $title . ' · ' : '') . 'Amnesic Mail') ?></title>
<link rel="icon" href="<?= $e(Icons::favicon()) ?>" type="image/svg+xml">
<link rel="preload" href="<?= $e($asset('inter-latin.woff2')) ?>" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= $e($asset('dashboard.css')) ?>">
<?php /* Sans « defer » : le thème choisi (clair ou sombre) est appliqué avant le premier affichage. */ ?>
<script src="<?= $e($asset('dashboard.js')) ?>"></script>
</head>
<?php if ($currentUser !== null): ?>
<body>
<a class="skip-link" href="#contenu">Aller au contenu</a>
<div class="shell">
    <aside class="sidebar" id="sidebar" aria-label="Menu principal">
        <div class="sidebar-head">
            <a class="brand" href="<?= $e($url('/v1/app')) ?>"><?= Icons::logo() ?><span class="brand-name">Amnesic Mail</span></a>
            <button type="button" class="ghost icon-button small nav-close" data-nav-close aria-label="Fermer le menu"><?= $icon('close') ?></button>
        </div>

        <nav class="nav" aria-label="Navigation principale">
            <div class="nav-group">
                <?= $navItem('/v1/app', 'home', 'Accueil') ?>
            </div>

            <?php foreach ($navigation as $section): ?>
            <?php $organizationPath = '/v1/app/organizations/' . $section['id']; ?>
            <div class="nav-group nav-section" role="group" aria-label="<?= $e('Organisation ' . $section['name']) ?>">
                <?= $navItem($organizationPath, 'building', $section['name'], 'nav-section-head') ?>
                <?php if ($section['teams'] !== [] || $section['manage']): ?>
                <div class="nav-sub">
                    <?php foreach ($section['teams'] as $team): ?>
                        <?= $navItem('/v1/app/teams/' . $team['id'], 'team', $team['name']) ?>
                    <?php endforeach; ?>
                    <?php if ($section['manage']): ?>
                        <?= $navItem($organizationPath . '/settings', 'settings', 'Paramètres', 'nav-secondary') ?>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>

            <div class="nav-group nav-docs" role="group" aria-label="Documentation">
                <?= $navItem(Documentation::PATH, 'book', 'Documentation', 'nav-docs-head') ?>
                <div class="nav-sub">
                    <?php foreach (Documentation::CHAPTERS as $chapter => $doc): ?>
                        <?= $navItem(Documentation::path($chapter), $doc['icon'], $doc['title']) ?>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php if ($isAdmin): ?>
            <div class="nav-group" role="group" aria-labelledby="nav-admin">
                <p class="nav-label" id="nav-admin">Administration</p>
                <?= $navItem('/v1/app/organizations', 'building', 'Organisations') ?>
                <?= $navItem('/v1/app/users', 'users', 'Utilisateurs', '', $pendingUsers > 0
                    ? ' <span class="count" title="' . $e($pendingUsers) . ' inscription(s) à valider">' . $e($pendingUsers) . '</span>'
                    : '') ?>
                <?= $navItem('/v1/app/status', 'activity', 'Statut') ?>
            </div>
            <?php endif; ?>
        </nav>

        <div class="sidebar-foot">
            <a class="user-card<?= $page === 'account' ? ' active' : '' ?>" href="<?= $e($url('/v1/app/account')) ?>" title="Mon compte"<?= $page === 'account' ? ' aria-current="page"' : '' ?>>
                <?= $avatar($currentUser, null, 'me') ?>
                <span class="who">
                    <span class="name"><?= $e($currentUser) ?></span>
                    <span class="role"><?= $isAdmin ? 'Super administrateur' : 'Membre' ?> · Mon compte</span>
                </span>
            </a>
            <div class="sidebar-actions">
                <?php /* Bascule clair / sombre (dashboard.js) : la lune en thème clair, le soleil en thème sombre. */ ?>
                <button type="button" class="ghost icon-button small theme-toggle" data-theme-toggle aria-label="Mode sombre" aria-pressed="false" title="Passer en mode sombre">
                    <?= $icon('moon', 'moon') ?><?= $icon('sun', 'sun') ?>
                </button>
                <form method="post" action="<?= $e($url('/v1/app/signout')) ?>">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <button type="submit" class="ghost small signout"><?= $icon('logout') ?>Déconnexion</button>
                </form>
            </div>
        </div>
    </aside>
    <div class="nav-backdrop" data-nav-close></div>

    <div class="main">
        <header class="topbar">
            <button type="button" class="ghost icon-button" data-nav-toggle aria-controls="sidebar" aria-expanded="false" aria-label="Ouvrir le menu"><?= $icon('menu') ?></button>
            <a class="brand" href="<?= $e($url('/v1/app')) ?>"><?= Icons::logo() ?><span class="brand-name">Amnesic Mail</span></a>
            <a href="<?= $e($url('/v1/app/account')) ?>" aria-label="Mon compte"><?= $avatar($currentUser, null, 'me') ?></a>
        </header>
        <main class="page" id="contenu" tabindex="-1">
<?php if ($showBreadcrumb): ?>
            <nav class="breadcrumb" aria-label="Fil d'Ariane">
                <ol>
                    <li><a href="<?= $e($url('/v1/app')) ?>" class="crumb-home" title="Accueil"><?= $icon('home') ?><span class="visually-hidden">Accueil</span></a></li>
                    <?php foreach ($breadcrumb as $i => $crumb): ?>
                    <li>
                        <?= $icon('chevron-right', 'crumb-sep') ?>
                        <?php if ($i === array_key_last($breadcrumb)): ?>
                            <span class="crumb-current" aria-current="page"><?= $e($crumb['label']) ?></span>
                        <?php elseif ($crumb['path'] !== null): ?>
                            <a href="<?= $e($url($crumb['href'] ?? $crumb['path'])) ?>"><?= $e($crumb['label']) ?></a>
                        <?php else: ?>
                            <span><?= $e($crumb['label']) ?></span>
                        <?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ol>
            </nav>
<?php endif; ?>
<?php if ($showFlash): ?>
            <div class="flash <?= $e($flash['type']) ?>" role="status"><?= $e($flash['message']) ?></div>
<?php endif; ?>
<?= $content ?>
        </main>
    </div>
</div>
<?php else: ?>
<body class="is-guest">
<main class="guest" id="contenu">
    <div class="guest-brand">
        <a class="brand" href="<?= $e($url('/v1/app/signin')) ?>"><?= Icons::logo() ?><span class="brand-name">Amnesic Mail</span></a>
    </div>
<?php if ($showFlash): ?>
    <div class="flash <?= $e($flash['type']) ?>" role="status"><?= $e($flash['message']) ?></div>
<?php endif; ?>
<?= $content ?>
</main>
<?php endif; ?>
</body>
</html>
