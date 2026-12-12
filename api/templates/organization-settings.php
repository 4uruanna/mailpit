<?php
/**
 * Paramètres d'une organisation, pour ses administrateurs (et les super administrateurs), en onglets
 * (?tab=) :
 *   domains   ses domaines (ajout, retrait : super administrateur)
 *   members   ses membres et leur rôle
 *   teams     ses équipes : création, lien vers les paramètres de chacune (renommage)
 * Ses mails et ses équipes, pour tous ses membres : organization.php.
 *
 * @var array{id: int, name: string, created_at: DateTimeImmutable} $organization
 * @var list<string> $domains
 * @var list<array{id: int, username: string, role: string, created_at: DateTimeImmutable, teams: int}> $members
 * @var list<array{id: int, name: string, prefix: string, members: int, lists: int}> $teams
 * @var bool $super super administrateur : seul à gérer les domaines et à supprimer l'organisation
 * @var int $me ID du compte connecté
 * @var int $maxDomains
 * @var string $tab onglet affiché
 * @var string $csrf
 * @var callable $e
 * @var callable $url
 * @var callable $date
 * @var callable $icon
 * @var callable $avatar
 */

use App\Mailpit\Prefix;

// Formulaires : routes de l'organisation ; ils ramènent à leur onglet, sauf la création d'une équipe
// (sa page) et la suppression de l'organisation (Administration › Organisations).
$base = '/v1/app/organizations/' . $organization['id'];
$settings = $base . '/settings';
$roles = ['admin' => 'Administrateur', 'member' => 'Membre'];
$exampleDomain = $domains[0] ?? 'domaine';
// Onglet => [libellé, icône, nombre affiché à côté].
$tabs = [
    'domains' => ['Domaines', 'at', count($domains)],
    'members' => ['Membres', 'users', count($members)],
    'teams'   => ['Équipes', 'team', count($teams)],
];
?>
<div class="page-head">
    <div>
        <h1>Paramètres</h1>
        <p class="page-desc">Domaines, membres et équipes de l'organisation <a href="<?= $e($url($base)) ?>"><strong><?= $e($organization['name']) ?></strong></a>.</p>
    </div>
    <?php if ($super): ?>
    <div class="page-actions">
        <form method="post" action="<?= $e($url($base . '/delete')) ?>"
              data-confirm="<?= $e(sprintf('Supprimer l\'organisation « %s » ? Ses équipes, leurs listes et leurs jetons sont supprimés. Les mails restent.', $organization['name'])) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button type="submit" class="danger"><?= $icon('trash') ?>Supprimer l'organisation</button>
        </form>
    </div>
    <?php endif; ?>
</div>

<nav class="tabs" aria-label="Sections des paramètres">
    <?php foreach ($tabs as $name => [$label, $tabIcon, $number]): ?>
        <a href="<?= $e($url($settings . ($name === 'domains' ? '' : '?tab=' . $name))) ?>" <?= $tab === $name ? 'class="active" aria-current="page"' : '' ?>><?= $icon($tabIcon) ?><?= $e($label) ?> <span class="count"><?= $e($number) ?></span></a>
    <?php endforeach; ?>
</nav>

<?php if ($tab === 'domains'): ?>
<div class="section-head">
    <div>
        <h2>Domaines</h2>
        <p>L'organisation reçoit tous les mails de ces domaines. Ses administrateurs les voient tous, sur sa page.</p>
    </div>
</div>
<?php if ($super): ?>
<div class="card">
    <form method="post" action="<?= $e($url($base . '/domains')) ?>" class="row">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="grow">
            <label for="domain">Ajouter un domaine</label>
            <input type="text" id="domain" name="domain" maxlength="253" placeholder="fly.autredomaine.com" required aria-describedby="domain-hint" autocapitalize="none" spellcheck="false">
        </div>
        <button type="submit"><?= $icon('plus') ?>Ajouter</button>
    </form>
    <p class="hint" id="domain-hint">Ses mails doivent déjà arriver dans Mailpit : enregistrement MX vers le serveur, et domaine accepté par <code>MP_SMTP_ALLOWED_RECIPIENTS</code>. <?= $e($maxDomains) ?> domaines au plus.</p>
</div>
<?php endif; ?>
<?php if ($domains === []): ?>
    <p class="inline-note section-gap"><?= $icon('info') ?><span>Aucun domaine : cette organisation ne reçoit aucun mail.</span></p>
<?php else: ?>
<div class="table-wrap section-gap">
    <table>
        <thead><tr><th>Domaine</th><th>Adresses</th><?php if ($super): ?><th class="actions"><span class="visually-hidden">Actions</span></th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($domains as $domain): ?>
            <tr>
                <td><code><?= $e($domain) ?></code></td>
                <td><code>*@<?= $e($domain) ?></code></td>
                <?php if ($super): ?>
                <td class="actions">
                    <form class="inline" method="post" action="<?= $e($url($base . '/domains/delete')) ?>"
                          data-confirm="<?= $e(sprintf('Retirer le domaine %s ? Ses adresses quittent les listes des équipes. Les mails restent.', $domain)) ?>">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <input type="hidden" name="domain" value="<?= $e($domain) ?>">
                        <button type="submit" class="secondary small">Retirer</button>
                    </form>
                </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'members'): ?>
<div class="section-head">
    <div>
        <h2>Membres</h2>
        <p>Un <strong>administrateur</strong> voit tous les mails de l'organisation, gère ses membres et ses équipes. Un <strong>membre</strong> ne voit rien tant qu'il n'est pas dans une équipe.</p>
    </div>
</div>
<div class="card">
    <form method="post" action="<?= $e($url($base . '/members')) ?>" class="row">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="grow">
            <label for="username">Ajouter un compte</label>
            <input type="text" id="username" name="username" maxlength="64" placeholder="Son identifiant" required aria-describedby="username-hint" autocapitalize="none" spellcheck="false">
        </div>
        <div>
            <label for="member-role">Rôle</label>
            <select id="member-role" name="role">
                <option value="member">Membre</option>
                <option value="admin">Administrateur</option>
            </select>
        </div>
        <button type="submit"><?= $icon('user-plus') ?>Ajouter</button>
    </form>
    <p class="hint" id="username-hint">La personne doit déjà avoir un compte validé (<a href="<?= $e($url('/v1/app/signup')) ?>"><code><?= $e($url('/v1/app/signup')) ?></code></a>). Un compte peut appartenir à plusieurs organisations.</p>
</div>
<?php if ($members === []): ?>
    <p class="inline-note section-gap"><?= $icon('info') ?><span>Aucun membre : ajoutez d'abord un administrateur.</span></p>
<?php else: ?>
<div class="table-wrap section-gap">
    <table>
        <thead><tr><th>Identifiant</th><th>Rôle</th><th>Équipes</th><th>Ajouté le</th><th class="actions"><span class="visually-hidden">Actions</span></th></tr></thead>
        <tbody>
        <?php foreach ($members as $member): ?>
            <?php $self = $member['id'] === $me; ?>
            <tr>
                <td>
                    <div class="person">
                        <?= $avatar($member['username'], null, $self ? 'me' : '') ?>
                        <span><?= $e($member['username']) ?> <?php if ($self): ?><span class="tag">vous</span><?php endif; ?></span>
                    </div>
                </td>
                <td><span class="tag<?= $member['role'] === 'admin' ? ' accent' : '' ?>"><?= $e($roles[$member['role']] ?? $member['role']) ?></span></td>
                <td><?= $e($member['teams']) ?></td>
                <td class="nowrap muted"><?= $e($date($member['created_at'])) ?></td>
                <td class="actions">
                    <?php if (!$self || $super): ?>
                    <div class="button-row">
                        <form class="inline" method="post" action="<?= $e($url($base . '/members/role')) ?>">
                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                            <input type="hidden" name="user_id" value="<?= $e($member['id']) ?>">
                            <input type="hidden" name="role" value="<?= $member['role'] === 'admin' ? 'member' : 'admin' ?>">
                            <button type="submit" class="secondary small"><?= $member['role'] === 'admin' ? 'Rendre membre' : 'Nommer administrateur' ?></button>
                        </form>
                        <form class="inline" method="post" action="<?= $e($url($base . '/members/delete')) ?>"
                              data-confirm="<?= $e(sprintf('Retirer « %s » de l\'organisation ? Il quitte aussi ses équipes et leurs listes, et les jetons qu\'il a créés pour ces listes sont supprimés.', $member['username'])) ?>">
                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                            <input type="hidden" name="user_id" value="<?= $e($member['id']) ?>">
                            <button type="submit" class="danger small">Retirer</button>
                        </form>
                    </div>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'teams'): ?>
<div class="section-head">
    <div>
        <h2>Équipes</h2>
        <p>Chaque équipe réserve un préfixe : toutes les adresses qui commencent par lui sont les siennes, sur chaque domaine de l'organisation. Deux préfixes ne se recouvrent jamais. Une équipe se renomme dans ses paramètres ; son préfixe, lui, ne change plus.</p>
    </div>
</div>
<div class="card">
    <form method="post" action="<?= $e($url($base . '/teams')) ?>" class="row">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="grow">
            <label for="team-name">Nouvelle équipe</label>
            <input type="text" id="team-name" name="name" maxlength="100" placeholder="Nom : QA" required>
        </div>
        <div class="grow">
            <label for="team-prefix">Préfixe réservé</label>
            <input type="text" id="team-prefix" name="prefix" maxlength="<?= $e(Prefix::MAX_LENGTH + 1) ?>" placeholder="qa-" required aria-describedby="prefix-hint" autocapitalize="none" spellcheck="false">
        </div>
        <button type="submit"><?= $icon('plus') ?>Créer</button>
    </form>
    <p class="hint" id="prefix-hint">Avec le préfixe <code>qa-</code>, l'équipe possède <code>qa-*@<?= $e($exampleDomain) ?></code>. Terminez-le par un séparateur (<code>-</code>, <code>.</code>) : sans lui, <code>qa</code> couvrirait aussi <code>qatar@…</code>. Il ne se change plus ensuite.</p>
</div>
<?php if ($teams === []): ?>
    <p class="inline-note section-gap"><?= $icon('info') ?><span>Aucune équipe pour l'instant.</span></p>
<?php else: ?>
<div class="table-wrap section-gap">
    <table>
        <thead><tr><th>Équipe</th><th>Adresses réservées</th><th>Membres</th><th>Listes</th><th class="actions"><span class="visually-hidden">Actions</span></th></tr></thead>
        <tbody>
        <?php foreach ($teams as $team): ?>
            <tr>
                <td><a class="subject" href="<?= $e($url('/v1/app/teams/' . $team['id'])) ?>"><?= $e($team['name']) ?></a></td>
                <td><code><?= $e(Prefix::pattern($team['prefix'], $exampleDomain)) ?></code><?php if (count($domains) > 1): ?> <span class="muted">et <?= $e(count($domains) - 1) ?> autre(s) domaine(s)</span><?php endif; ?></td>
                <td><?= $e($team['members']) ?></td>
                <td><?= $e($team['lists']) ?></td>
                <td class="actions">
                    <a class="button secondary small" href="<?= $e($url('/v1/app/teams/' . $team['id'] . '?tab=settings')) ?>" aria-label="<?= $e(sprintf('Renommer l\'équipe « %s »', $team['name'])) ?>"><?= $icon('pencil') ?>Renommer</a>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
<?php endif; ?>
