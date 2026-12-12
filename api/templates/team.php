<?php
/**
 * Page d'une équipe, en onglets (?tab=) :
 *   mails     ses mails : ceux de son préfixe que le compte a le droit de voir (gabarit mailbox)
 *   lists     ses listes de mails (création : manager)
 *   members   ses membres (ajout, rôle, retrait : manager, administrateur de l'organisation)
 *   settings  ses paramètres : nom (renommage) et préfixe (administrateur de l'organisation)
 *
 * @var array{id: int, organization_id: int, name: string, prefix: string, created_at: DateTimeImmutable} $team
 * @var array{id: int, name: string}|null $organization
 * @var list<string> $patterns motifs réservés à l'équipe, un par domaine de l'organisation (« qa-*@domaine »)
 * @var list<array{id: int, name: string, addresses: int, subscribers: int, subscribed: bool}> $lists
 * @var list<array{id: int, username: string, role: string, created_at: DateTimeImmutable}> $members
 * @var list<array{id: int, username: string}> $candidates comptes de l'organisation hors de l'équipe (si $manage)
 * @var bool $manage le compte gère l'équipe (manager, ou au-dessus)
 * @var bool $manageOrganization le compte gère l'organisation : nomme les managers, supprime l'équipe
 * @var bool $member le compte est membre de l'équipe : il peut s'abonner à ses listes
 * @var int $me ID du compte connecté
 * @var string $tab onglet affiché
 * @var array<string, mixed>|null $mailbox variables de mailbox.php (onglet mails)
 * @var int $nameMaxLength longueur maximale du nom d'une équipe
 * @var string $csrf
 * @var callable $e
 * @var callable $url
 * @var callable $date
 * @var callable $icon
 * @var callable $avatar
 * @var callable $partial
 */

$base = '/v1/app/teams/' . $team['id'];
$roles = ['manager' => 'Manager', 'member' => 'Membre'];
// Onglet => [libellé, icône, nombre affiché à côté (null : aucun)].
$tabs = [
    'mails'   => ['Mails', 'inbox', null],
    'lists'   => ['Listes', 'list', count($lists)],
    'members' => ['Membres', 'users', count($members)],
];
if ($manageOrganization) {
    $tabs['settings'] = ['Paramètres', 'settings', null];
}
?>
<div class="page-head">
    <div>
        <h1><?= $e($team['name']) ?></h1>
        <p class="page-desc">
            Équipe de <strong><?= $e($organization['name'] ?? '—') ?></strong>. Adresses réservées :
            <?php if ($patterns === []): ?>
                aucune (l'organisation n'a pas de domaine).
            <?php else: ?>
                <?php foreach ($patterns as $i => $pattern): ?><?= $i > 0 ? ', ' : '' ?><code><?= $e($pattern) ?></code><?php endforeach; ?>.
            <?php endif; ?>
            <?= $manage
                ? 'En tant que manager, vous voyez tous leurs mails.'
                : 'Vous voyez les mails des listes auxquelles vous êtes abonné.' ?>
        </p>
    </div>
    <?php if ($manageOrganization): ?>
    <div class="page-actions">
        <form method="post" action="<?= $e($url($base . '/delete')) ?>"
              data-confirm="<?= $e(sprintf('Supprimer l\'équipe « %s » ? Ses listes et leurs jetons sont supprimés. Les mails restent.', $team['name'])) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button type="submit" class="danger"><?= $icon('trash') ?>Supprimer l'équipe</button>
        </form>
    </div>
    <?php endif; ?>
</div>

<nav class="tabs" aria-label="Sections de l'équipe">
    <?php foreach ($tabs as $name => [$label, $tabIcon, $number]): ?>
        <a href="<?= $e($url($base . ($name === 'mails' ? '' : '?tab=' . $name))) ?>" <?= $tab === $name ? 'class="active" aria-current="page"' : '' ?>><?= $icon($tabIcon) ?><?= $e($label) ?><?php if ($number !== null): ?> <span class="count"><?= $e($number) ?></span><?php endif; ?></a>
    <?php endforeach; ?>
</nav>

<?php if ($tab === 'mails'): ?>
<?= $partial('mailbox', $mailbox + ['emptyText' => $manage
    ? 'Les mails envoyés aux adresses réservées de l\'équipe apparaissent ici quelques secondes après leur arrivée dans Mailpit.'
    : ($member ? 'Abonnez-vous à une liste de l\'équipe (onglet Listes) pour voir ses mails ici.' : 'Aucun mail de cette équipe ne vous est visible.')]) ?>
<?php endif; ?>

<?php if ($tab === 'lists'): ?>
<div class="section-head">
    <div>
        <h2>Listes de mails</h2>
        <p>Une liste regroupe des adresses de l'équipe. Abonnez-vous à une liste pour voir ses mails ici et sur sa page ; ouvrez-la pour lui créer un jeton.</p>
    </div>
</div>
<?php if ($manage): ?>
<div class="card">
    <form method="post" action="<?= $e($url($base . '/lists')) ?>" class="row">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="grow">
            <label for="list-name">Nouvelle liste</label>
            <input type="text" id="list-name" name="name" maxlength="100" placeholder="Nom : Inscriptions" required>
        </div>
        <button type="submit"><?= $icon('plus') ?>Créer</button>
    </form>
</div>
<?php endif; ?>
<?php if ($lists === []): ?>
    <div class="card empty<?= $manage ? ' section-gap' : '' ?>">
        <span class="empty-icon"><?= $icon('list') ?></span>
        <strong>Aucune liste pour l'instant.</strong>
        <p><?= $manage ? 'Créez une liste, puis ajoutez-lui des adresses.' : 'Un manager de l\'équipe doit d\'abord en créer une.' ?></p>
    </div>
<?php else: ?>
<div class="table-wrap<?= $manage ? ' section-gap' : '' ?>">
    <table>
        <thead><tr><th>Liste</th><th>Adresses</th><th>Abonnés</th><th class="actions"><span class="visually-hidden">Abonnement</span></th></tr></thead>
        <tbody>
        <?php foreach ($lists as $list): ?>
            <tr>
                <td>
                    <a class="subject" href="<?= $e($url('/v1/app/lists/' . $list['id'])) ?>"><?= $e($list['name']) ?></a>
                    <?php if ($list['subscribed']): ?><span class="tag ok">abonné</span><?php endif; ?>
                </td>
                <td><?= $e($list['addresses']) ?></td>
                <td><?= $e($list['subscribers']) ?></td>
                <td class="actions">
                    <?php if ($member): ?>
                    <form class="inline" method="post" action="<?= $e($url('/v1/app/lists/' . $list['id'] . ($list['subscribed'] ? '/unsubscribe' : '/subscribe'))) ?>">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <button type="submit" class="<?= $list['subscribed'] ? 'secondary ' : '' ?>small"><?= $list['subscribed'] ? 'Se désabonner' : $icon('bell') . 'S\'abonner' ?></button>
                    </form>
                    <?php endif; ?>
                </td>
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
        <p>Un <strong>manager</strong> voit tous les mails de l'équipe, gère ses listes et ses membres. Un <strong>membre</strong> s'abonne aux listes et crée des jetons pour elles.</p>
    </div>
</div>
<?php if ($manage): ?>
<div class="card">
    <?php if ($candidates === []): ?>
        <p class="inline-note"><?= $icon('info') ?><span>Tous les comptes de l'organisation sont déjà dans l'équipe. Pour en ajouter un autre, un administrateur de l'organisation doit d'abord l'ajouter à l'organisation.</span></p>
    <?php else: ?>
    <form method="post" action="<?= $e($url($base . '/members')) ?>" class="row">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="grow">
            <label for="user_id">Ajouter un membre de l'organisation</label>
            <select id="user_id" name="user_id" required>
                <?php foreach ($candidates as $candidate): ?>
                    <option value="<?= $e($candidate['id']) ?>"><?= $e($candidate['username']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php if ($manageOrganization): ?>
        <div>
            <label for="team-role">Rôle</label>
            <select id="team-role" name="role">
                <option value="member">Membre</option>
                <option value="manager">Manager</option>
            </select>
        </div>
        <?php endif; ?>
        <button type="submit"><?= $icon('user-plus') ?>Ajouter</button>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>
<?php if ($members === []): ?>
    <p class="inline-note section-gap"><?= $icon('info') ?><span>Aucun membre pour l'instant.</span></p>
<?php else: ?>
<div class="table-wrap<?= $manage ? ' section-gap' : '' ?>">
    <table>
        <thead><tr><th>Identifiant</th><th>Rôle</th><th>Ajouté le</th><?php if ($manage): ?><th class="actions"><span class="visually-hidden">Actions</span></th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($members as $row): ?>
            <?php $self = $row['id'] === $me; ?>
            <tr>
                <td>
                    <div class="person">
                        <?= $avatar($row['username'], null, $self ? 'me' : '') ?>
                        <span><?= $e($row['username']) ?> <?php if ($self): ?><span class="tag">vous</span><?php endif; ?></span>
                    </div>
                </td>
                <td><span class="tag<?= $row['role'] === 'manager' ? ' accent' : '' ?>"><?= $e($roles[$row['role']] ?? $row['role']) ?></span></td>
                <td class="nowrap muted"><?= $e($date($row['created_at'])) ?></td>
                <?php if ($manage): ?>
                <td class="actions">
                    <?php if ($manageOrganization || $row['role'] !== 'manager'): ?>
                    <div class="button-row">
                        <?php if ($manageOrganization): ?>
                        <form class="inline" method="post" action="<?= $e($url($base . '/members/role')) ?>">
                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                            <input type="hidden" name="user_id" value="<?= $e($row['id']) ?>">
                            <input type="hidden" name="role" value="<?= $row['role'] === 'manager' ? 'member' : 'manager' ?>">
                            <button type="submit" class="secondary small"><?= $row['role'] === 'manager' ? 'Rendre membre' : 'Nommer manager' ?></button>
                        </form>
                        <?php endif; ?>
                        <form class="inline" method="post" action="<?= $e($url($base . '/members/delete')) ?>"
                              data-confirm="<?= $e(sprintf('Retirer « %s » de l\'équipe ? Il est désabonné de ses listes, et les jetons qu\'il a créés pour elles sont supprimés (sauf s\'il administre l\'organisation).', $row['username'])) ?>">
                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                            <input type="hidden" name="user_id" value="<?= $e($row['id']) ?>">
                            <button type="submit" class="danger small">Retirer</button>
                        </form>
                    </div>
                    <?php endif; ?>
                </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'settings'): ?>
<div class="section-head">
    <div>
        <h2>Paramètres</h2>
        <p>Réservés aux administrateurs de l'organisation.</p>
    </div>
</div>
<div class="grid-2">
    <div class="card">
        <div class="card-head">
            <div>
                <h3>Nom de l'équipe</h3>
                <p>Affiché dans la barre latérale, le fil d'Ariane et les pages de l'organisation. Deux équipes d'une organisation ne portent jamais le même nom.</p>
            </div>
        </div>
        <form method="post" action="<?= $e($url($base . '/rename')) ?>" class="row">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <div class="grow">
                <label for="team-name">Nom</label>
                <input type="text" id="team-name" name="name" maxlength="<?= $e($nameMaxLength) ?>" value="<?= $e($team['name']) ?>" required aria-describedby="team-name-hint">
            </div>
            <button type="submit"><?= $icon('pencil') ?>Renommer</button>
        </form>
        <p class="hint" id="team-name-hint">Le préfixe ne change pas : les adresses de l'équipe, ses listes, leurs abonnés et leurs jetons restent les mêmes.</p>
    </div>
    <div class="card">
        <div class="card-head">
            <div>
                <h3>Préfixe réservé</h3>
                <p>Il ne se change pas : il définit les adresses de l'équipe, et celles de ses listes.</p>
            </div>
        </div>
        <dl class="meta">
            <dt>Préfixe</dt><dd><code><?= $e($team['prefix']) ?></code></dd>
            <dt>Adresses</dt><dd><?php if ($patterns === []): ?><span class="muted">aucune (l'organisation n'a pas de domaine)</span><?php else: ?><?php foreach ($patterns as $i => $pattern): ?><?= $i > 0 ? '<br>' : '' ?><code><?= $e($pattern) ?></code><?php endforeach; ?><?php endif; ?></dd>
            <dt>Créée le</dt><dd><?= $e($date($team['created_at'])) ?></dd>
        </dl>
    </div>
</div>
<?php endif; ?>
