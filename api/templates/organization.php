<?php
/**
 * Page d'une organisation, pour tous ses membres (et les super administrateurs), en onglets (?tab=) :
 *   mails   ses mails : ceux de ses domaines que le compte a le droit de voir (gabarit mailbox)
 *   teams   ses équipes : toutes pour qui la gère, sinon celles du compte
 * Ses paramètres (domaines, membres, équipes), pour ses administrateurs : organization-settings.php.
 *
 * @var array{id: int, name: string, created_at: DateTimeImmutable} $organization
 * @var list<string> $domains
 * @var string|null $role rôle du compte dans l'organisation (admin, member) ; null : super administrateur qui n'en est pas membre
 * @var bool $manage le compte gère l'organisation (son administrateur, ou un super administrateur)
 * @var list<array{id: int, name: string, prefix: string, members: int, lists: int, role: ?string}> $teams
 * @var string $tab onglet affiché
 * @var array<string, mixed>|null $mailbox variables de mailbox.php (onglet mails)
 * @var callable $e
 * @var callable $url
 * @var callable $icon
 * @var callable $partial
 */

use App\Mailpit\Prefix;

$base = '/v1/app/organizations/' . $organization['id'];
$teamRoles = ['manager' => 'Manager', 'member' => 'Membre'];
$exampleDomain = $domains[0] ?? 'domaine';
// Onglet => [libellé, icône, nombre affiché à côté (null : aucun)].
$tabs = [
    'mails' => ['Mails', 'inbox', null],
    'teams' => ['Équipes', 'team', count($teams)],
];
?>
<div class="page-head">
    <div>
        <h1><?= $e($organization['name']) ?><?php if ($role === 'admin'): ?> <span class="tag accent">administrateur</span><?php endif; ?></h1>
        <p class="page-desc">
            <?php if ($domains === []): ?>
                Aucun domaine : cette organisation ne reçoit encore aucun mail.
            <?php else: ?>
                Reçoit les mails de
                <?php foreach ($domains as $i => $domain): ?><?= $i > 0 ? ', ' : '' ?><code>*@<?= $e($domain) ?></code><?php endforeach; ?>.
                <?= $manage
                    ? 'Vous voyez tous ses mails.'
                    : 'Vous en voyez ceux des listes auxquelles vous êtes abonné, et ceux des équipes dont vous êtes manager.' ?>
            <?php endif; ?>
        </p>
    </div>
    <?php if ($manage): ?>
    <div class="page-actions">
        <a class="button secondary" href="<?= $e($url($base . '/settings')) ?>"><?= $icon('settings') ?>Paramètres</a>
    </div>
    <?php endif; ?>
</div>

<nav class="tabs" aria-label="Sections de l'organisation">
    <?php foreach ($tabs as $name => [$label, $tabIcon, $number]): ?>
        <a href="<?= $e($url($base . ($name === 'mails' ? '' : '?tab=' . $name))) ?>" <?= $tab === $name ? 'class="active" aria-current="page"' : '' ?>><?= $icon($tabIcon) ?><?= $e($label) ?><?php if ($number !== null): ?> <span class="count"><?= $e($number) ?></span><?php endif; ?></a>
    <?php endforeach; ?>
</nav>

<?php if ($tab === 'mails'): ?>
<?= $partial('mailbox', $mailbox + ['emptyText' => $manage
    ? 'Les mails envoyés à ses domaines apparaissent ici quelques secondes après leur arrivée dans Mailpit.'
    : 'Abonnez-vous aux listes de vos équipes (onglet Équipes) pour voir leurs mails ici.']) ?>
<?php else: ?>
<?php if ($teams === []): ?>
    <div class="card empty">
        <span class="empty-icon"><?= $icon('team') ?></span>
        <?php if ($manage): ?>
            <strong>Aucune équipe pour l'instant.</strong>
            <p>Créez-en une dans les <a href="<?= $e($url($base . '/settings')) ?>">paramètres de l'organisation</a>.</p>
        <?php else: ?>
            <strong>Vous n'êtes dans aucune équipe de cette organisation.</strong>
            <p>Demandez à un administrateur de l'organisation, ou au manager d'une équipe, de vous y ajouter.</p>
        <?php endif; ?>
    </div>
<?php else: ?>
<div class="table-wrap">
    <table>
        <thead><tr><th>Équipe</th><th>Adresses réservées</th><th>Membres</th><th>Listes</th><th>Votre rôle</th></tr></thead>
        <tbody>
        <?php foreach ($teams as $team): ?>
            <tr>
                <td><a class="subject" href="<?= $e($url('/v1/app/teams/' . $team['id'])) ?>"><?= $e($team['name']) ?></a></td>
                <td><code><?= $e(Prefix::pattern($team['prefix'], $exampleDomain)) ?></code><?php if (count($domains) > 1): ?> <span class="muted">et <?= $e(count($domains) - 1) ?> autre(s) domaine(s)</span><?php endif; ?></td>
                <td><?= $e($team['members']) ?></td>
                <td><?= $e($team['lists']) ?></td>
                <td><?= $team['role'] === null ? '<span class="muted">—</span>' : '<span class="tag' . ($team['role'] === 'manager' ? ' accent' : '') . '">' . $e($teamRoles[$team['role']] ?? $team['role']) . '</span>' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
<?php endif; ?>
