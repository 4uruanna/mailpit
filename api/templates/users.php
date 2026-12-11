<?php
/**
 * Comptes du Dashboard (administrateurs) : inscriptions à valider, puis tous les comptes.
 *
 * @var list<array{id: int, username: string, role: string, status: string, must_change_password: bool, created_at: DateTimeImmutable, approved_at: ?DateTimeImmutable, signup_ip: ?string, addresses: int}> $users
 * @var int $me ID de l'administrateur connecté
 * @var string $csrf
 * @var callable $e
 * @var callable $url
 * @var callable $date
 * @var callable $icon
 * @var callable $avatar
 */

$pending = array_values(array_filter($users, static fn (array $u): bool => $u['status'] === 'pending'));
$accounts = array_values(array_filter($users, static fn (array $u): bool => $u['status'] !== 'pending'));
$roles = ['admin' => 'Super administrateur', 'member' => 'Membre'];
?>
<div class="page-head">
    <div>
        <h1>Utilisateurs</h1>
        <p class="page-desc">
            Les <strong>membres</strong> s'inscrivent eux-mêmes (<a href="<?= $e($url('/v1/app/signup')) ?>"><code><?= $e($url('/v1/app/signup')) ?></code></a>)
            et ne peuvent se connecter qu'une fois leur inscription validée ici. Ils réservent leurs adresses de test, rejoignent des
            <a href="<?= $e($url('/v1/app/organizations')) ?>">organisations</a> et leurs équipes, et ne voient que les mails qui en viennent.
            Les <strong>super administrateurs</strong> voient tous les mails, gèrent les jetons d'instance, les comptes et les organisations.
        </p>
    </div>
</div>

<div class="section-head"><h2>Inscriptions à valider<?= $pending !== [] ? ' (' . $e(count($pending)) . ')' : '' ?></h2></div>
<?php if ($pending === []): ?>
    <div class="card empty">
        <span class="empty-icon"><?= $icon('user-plus') ?></span>
        <strong>Aucune inscription en attente.</strong>
    </div>
<?php else: ?>
<div class="table-wrap">
    <table>
        <thead><tr><th>Identifiant</th><th>Inscrit le</th><th>Depuis</th><th class="actions"><span class="visually-hidden">Actions</span></th></tr></thead>
        <tbody>
        <?php foreach ($pending as $user): ?>
            <tr>
                <td>
                    <div class="person">
                        <?= $avatar($user['username']) ?>
                        <a class="subject" href="<?= $e($url('/v1/app/users/' . $user['id'])) ?>"><?= $e($user['username']) ?></a>
                    </div>
                </td>
                <td class="nowrap muted"><?= $e($date($user['created_at'])) ?></td>
                <td><code><?= $e($user['signup_ip'] ?? '—') ?></code></td>
                <td class="actions">
                    <div class="button-row">
                        <form class="inline" method="post" action="<?= $e($url('/v1/app/users/' . $user['id'] . '/approve')) ?>">
                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                            <button type="submit" class="small"><?= $icon('check') ?>Valider</button>
                        </form>
                        <form class="inline" method="post" action="<?= $e($url('/v1/app/users/' . $user['id'] . '/delete')) ?>"
                              data-confirm="<?= $e(sprintf('Refuser l\'inscription de « %s » ? Le compte est supprimé.', $user['username'])) ?>">
                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                            <button type="submit" class="danger small">Refuser</button>
                        </form>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<div class="section">
<div class="section-head"><h2>Comptes</h2></div>
<?php if ($accounts === []): ?>
    <div class="card empty">
        <span class="empty-icon"><?= $icon('users') ?></span>
        <strong>Aucun compte validé.</strong>
    </div>
<?php else: ?>
<div class="table-wrap">
    <table>
        <thead><tr><th>Identifiant</th><th>Rôle</th><th>Adresses réservées</th><th>Créé le</th><th>Validé le</th></tr></thead>
        <tbody>
        <?php foreach ($accounts as $user): ?>
            <tr>
                <td>
                    <div class="person">
                        <?= $avatar($user['username'], null, $user['id'] === $me ? 'me' : '') ?>
                        <span>
                            <a class="subject" href="<?= $e($url('/v1/app/users/' . $user['id'])) ?>"><?= $e($user['username']) ?></a>
                            <?php if ($user['id'] === $me): ?><span class="tag">vous</span><?php endif; ?>
                            <?php if ($user['must_change_password']): ?><span class="tag warn" title="Réinitialisé : à changer à la prochaine connexion">mot de passe provisoire</span><?php endif; ?>
                        </span>
                    </div>
                </td>
                <td><span class="tag<?= $user['role'] === 'admin' ? ' accent' : '' ?>"><?= $e($roles[$user['role']] ?? $user['role']) ?></span></td>
                <td><?= $e($user['addresses']) ?></td>
                <td class="nowrap muted"><?= $e($date($user['created_at'])) ?></td>
                <td class="nowrap muted"><?= $e($date($user['approved_at'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
</div>
