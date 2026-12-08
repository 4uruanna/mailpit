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
 */

$pending = array_values(array_filter($users, static fn (array $u): bool => $u['status'] === 'pending'));
$accounts = array_values(array_filter($users, static fn (array $u): bool => $u['status'] !== 'pending'));
$roles = ['admin' => 'Administrateur', 'member' => 'Membre'];
?>
<h1>Utilisateurs</h1>
<p class="muted">
    Les <strong>membres</strong> s'inscrivent eux-mêmes (<a href="<?= $e($url('/v1/app/signup')) ?>"><code><?= $e($url('/v1/app/signup')) ?></code></a>)
    et ne peuvent se connecter qu'une fois leur inscription validée ici. Ils réservent leurs adresses de test et ne voient que leurs mails.
    Les <strong>administrateurs</strong> voient tous les mails, gèrent les jetons et les comptes.
</p>

<h2>Inscriptions à valider<?= $pending !== [] ? ' (' . $e(count($pending)) . ')' : '' ?></h2>
<?php if ($pending === []): ?>
    <div class="card empty">Aucune inscription en attente.</div>
<?php else: ?>
<div class="table-wrap">
    <table>
        <thead><tr><th>Identifiant</th><th>Inscrit le</th><th>Depuis</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($pending as $user): ?>
            <tr>
                <td><a href="<?= $e($url('/v1/app/users/' . $user['id'])) ?>"><?= $e($user['username']) ?></a></td>
                <td class="nowrap"><?= $e($date($user['created_at'])) ?></td>
                <td><code><?= $e($user['signup_ip'] ?? '—') ?></code></td>
                <td class="nowrap">
                    <form class="inline" method="post" action="<?= $e($url('/v1/app/users/' . $user['id'] . '/approve')) ?>">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <button type="submit" class="small">Valider</button>
                    </form>
                    <form class="inline" method="post" action="<?= $e($url('/v1/app/users/' . $user['id'] . '/delete')) ?>"
                          data-confirm="<?= $e(sprintf('Refuser l\'inscription de « %s » ? Le compte est supprimé.', $user['username'])) ?>">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <button type="submit" class="danger">Refuser</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<h2>Comptes</h2>
<?php if ($accounts === []): ?>
    <div class="card empty">Aucun compte validé.</div>
<?php else: ?>
<div class="table-wrap">
    <table>
        <thead><tr><th>Identifiant</th><th>Rôle</th><th>Adresses réservées</th><th>Créé le</th><th>Validé le</th></tr></thead>
        <tbody>
        <?php foreach ($accounts as $user): ?>
            <tr>
                <td>
                    <a href="<?= $e($url('/v1/app/users/' . $user['id'])) ?>"><?= $e($user['username']) ?></a>
                    <?php if ($user['id'] === $me): ?><span class="tag">vous</span><?php endif; ?>
                    <?php if ($user['must_change_password']): ?><span class="tag warn" title="Réinitialisé : à changer à la prochaine connexion">mot de passe provisoire</span><?php endif; ?>
                </td>
                <td><?= $e($roles[$user['role']] ?? $user['role']) ?></td>
                <td><?= $e($user['addresses']) ?></td>
                <td class="nowrap"><?= $e($date($user['created_at'])) ?></td>
                <td class="nowrap"><?= $e($date($user['approved_at'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
