<?php
/**
 * Administration › Organisations : toutes les organisations de l'instance, et leur création.
 * Réservé aux super administrateurs. Les organisations dont le compte est membre sont aussi dans
 * la barre latérale.
 *
 * @var list<array{id: int, name: string, domains: list<string>, members: int, teams: int, role: ?string}> $organizations
 *      role : rôle du super administrateur dans l'organisation (null : il n'en est pas membre)
 * @var string $csrf
 * @var callable $e
 * @var callable $url
 * @var callable $icon
 */

$roles = ['admin' => 'Administrateur', 'member' => 'Membre'];
?>
<div class="page-head">
    <div>
        <h1>Organisations</h1>
        <p class="page-desc">
            Une <strong>organisation</strong> reçoit ses mails sur ses propres domaines. Chacune de ses <strong>équipes</strong> y réserve un préfixe d'adresses
            (<code>qa-*@…</code>) et le découpe en <strong>listes</strong> : leurs membres s'abonnent à une liste pour voir ses mails, ou lui créent un jeton pour les lire par l'API.
        </p>
    </div>
</div>

<div class="card">
    <form method="post" action="<?= $e($url('/v1/app/organizations')) ?>" class="row">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="grow">
            <label for="name">Nouvelle organisation</label>
            <input type="text" id="name" name="name" maxlength="100" placeholder="Nom : Acme" required>
        </div>
        <div class="grow">
            <label for="domain">Son domaine</label>
            <input type="text" id="domain" name="domain" maxlength="253" placeholder="acme.mail.mondomaine.fr" required aria-describedby="domain-hint" autocapitalize="none" spellcheck="false">
        </div>
        <button type="submit"><?= $icon('plus') ?>Créer</button>
    </form>
    <p class="hint" id="domain-hint">Un sous-domaine du domaine de test, ou tout autre domaine : ses mails doivent déjà arriver dans Mailpit (enregistrement MX, et <code>MP_SMTP_ALLOWED_RECIPIENTS</code>).</p>
</div>

<div class="section">
<?php if ($organizations === []): ?>
    <div class="card empty">
        <span class="empty-icon"><?= $icon('building') ?></span>
        <strong>Aucune organisation pour l'instant.</strong>
        <p>Créez une organisation ci-dessus, puis nommez son administrateur dans ses paramètres.</p>
    </div>
<?php else: ?>
<div class="table-wrap">
    <table>
        <thead><tr><th>Organisation</th><th>Domaines</th><th>Membres</th><th>Équipes</th><th>Votre rôle</th><th class="actions"><span class="visually-hidden">Actions</span></th></tr></thead>
        <tbody>
        <?php foreach ($organizations as $organization): ?>
            <?php $path = '/v1/app/organizations/' . $organization['id']; ?>
            <tr>
                <td><a class="subject" href="<?= $e($url($path)) ?>"><?= $e($organization['name']) ?></a></td>
                <td>
                    <?php if ($organization['domains'] === []): ?>
                        <span class="muted">aucun</span>
                    <?php else: ?>
                        <?php foreach ($organization['domains'] as $i => $domain): ?><?= $i > 0 ? ', ' : '' ?><code><?= $e($domain) ?></code><?php endforeach; ?>
                    <?php endif; ?>
                </td>
                <td><?= $e($organization['members']) ?></td>
                <td><?= $e($organization['teams']) ?></td>
                <td><?= $organization['role'] === null ? '<span class="muted">—</span>' : '<span class="tag' . ($organization['role'] === 'admin' ? ' accent' : '') . '">' . $e($roles[$organization['role']] ?? $organization['role']) . '</span>' ?></td>
                <td class="actions"><a class="button secondary small" href="<?= $e($url($path . '/settings')) ?>"><?= $icon('settings') ?>Paramètres</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
</div>
