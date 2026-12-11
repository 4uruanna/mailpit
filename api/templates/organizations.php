<?php
/**
 * Organisations du compte connecté (toutes, pour un super administrateur), avec leurs équipes.
 *
 * @var list<array{id: int, name: string, domains: list<string>, role: ?string, manage: bool, teams: list<array{id: int, name: string, prefix: string, members: int, lists: int, role: ?string}>}> $organizations
 *      role : rôle du compte dans l'organisation (null : super administrateur qui n'en est pas membre) ;
 *      manage : le compte gère l'organisation ; teams : toutes ses équipes s'il la gère, sinon les siennes
 * @var bool $super super administrateur
 * @var string $csrf
 * @var callable $e
 * @var callable $url
 * @var callable $icon
 */

$teamRoles = ['manager' => 'Manager', 'member' => 'Membre'];
?>
<div class="page-head">
    <div>
        <h1>Organisations</h1>
        <p class="page-desc">
            Une <strong>organisation</strong> reçoit ses mails sur ses propres domaines. Chacune de ses <strong>équipes</strong> y réserve un préfixe d'adresses
            (<code>qa-*@…</code>) et le découpe en <strong>listes</strong> : abonnez-vous à une liste pour voir ses mails dans
            <a href="<?= $e($url('/v1/app/messages')) ?>">Messages</a>, ou créez-lui un jeton pour les lire par l'API.
        </p>
    </div>
</div>

<?php if ($super): ?>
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
<?php endif; ?>

<?php if ($organizations === []): ?>
<div class="section">
    <div class="card empty">
        <span class="empty-icon"><?= $icon('building') ?></span>
        <?php if ($super): ?>
            <strong>Aucune organisation pour l'instant.</strong>
            <p>Créez une organisation ci-dessus, puis nommez son administrateur.</p>
        <?php else: ?>
            <strong>Vous n'êtes dans aucune organisation.</strong>
            <p>Demandez à l'administrateur de votre organisation de vous y ajouter, avec votre identifiant.</p>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<?php foreach ($organizations as $organization): ?>
<div class="section">
    <div class="section-head">
        <div>
            <h2>
                <?php if ($organization['manage']): ?>
                    <a href="<?= $e($url('/v1/app/organizations/' . $organization['id'])) ?>"><?= $e($organization['name']) ?></a>
                <?php else: ?>
                    <?= $e($organization['name']) ?>
                <?php endif; ?>
                <?php if ($organization['role'] === 'admin'): ?><span class="tag accent">administrateur</span><?php endif; ?>
            </h2>
            <p>
                <?php if ($organization['domains'] === []): ?>
                    Aucun domaine.
                <?php else: ?>
                    <?php foreach ($organization['domains'] as $i => $domain): ?><?= $i > 0 ? ', ' : '' ?><code>*@<?= $e($domain) ?></code><?php endforeach; ?>
                <?php endif; ?>
            </p>
        </div>
        <?php if ($organization['manage']): ?>
            <a class="button secondary small" href="<?= $e($url('/v1/app/organizations/' . $organization['id'])) ?>"><?= $icon('users') ?>Gérer</a>
        <?php endif; ?>
    </div>
    <?php if ($organization['teams'] === []): ?>
        <p class="inline-note"><?= $icon('info') ?><span><?= $organization['manage'] ? 'Aucune équipe : créez-en une depuis la page de l\'organisation.' : 'Vous n\'êtes dans aucune équipe de cette organisation.' ?></span></p>
    <?php else: ?>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Équipe</th><th>Adresses réservées</th><th>Membres</th><th>Listes</th><th>Votre rôle</th></tr></thead>
            <tbody>
            <?php foreach ($organization['teams'] as $team): ?>
                <tr>
                    <td><a class="subject" href="<?= $e($url('/v1/app/teams/' . $team['id'])) ?>"><?= $e($team['name']) ?></a></td>
                    <td><code><?= $e($team['prefix']) ?>*@…</code></td>
                    <td><?= $e($team['members']) ?></td>
                    <td><?= $e($team['lists']) ?></td>
                    <td><?= $team['role'] === null ? '<span class="muted">—</span>' : '<span class="tag' . ($team['role'] === 'manager' ? ' accent' : '') . '">' . $e($teamRoles[$team['role']] ?? $team['role']) . '</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>
<?php endforeach; ?>
