<?php
/**
 * Détail d'un compte (administrateurs) : informations, validation, rôle, réinitialisation du mot de
 * passe, suppression, adresses réservées.
 *
 * @var array{id: int, username: string, role: string, status: string, must_change_password: bool, created_at: DateTimeImmutable, approved_at: ?DateTimeImmutable, signup_ip: ?string} $account
 * @var array<string, int> $addresses adresses réservées => nombre de mails
 * @var int $me ID de l'administrateur connecté
 * @var string|null $provisional mot de passe provisoire, seulement juste après la réinitialisation
 * @var string $csrf
 * @var callable $e
 * @var callable $url
 * @var callable $date
 * @var callable $icon
 * @var callable $avatar
 */

$base = '/v1/app/users/' . $account['id'];
$self = $account['id'] === $me;
$pending = $account['status'] === 'pending';
$roles = ['admin' => 'Super administrateur', 'member' => 'Membre'];
?>
<div class="page-head">
    <div>
        <nav class="breadcrumb" aria-label="Fil d'Ariane">
            <a href="<?= $e($url('/v1/app/users')) ?>"><?= $icon('arrow-left') ?>Utilisateurs</a>
        </nav>
        <h1>
            <?= $e($account['username']) ?>
            <?php if ($self): ?><span class="tag">vous</span><?php endif; ?>
            <?php if ($pending): ?><span class="tag warn">en attente de validation</span><?php endif; ?>
        </h1>
    </div>
    <?php if (!$self): ?>
    <div class="page-actions">
        <form method="post" action="<?= $e($url($base . '/delete')) ?>"
              data-confirm="<?= $e($pending
                  ? sprintf('Refuser l\'inscription de « %s » ? Le compte est supprimé.', $account['username'])
                  : sprintf('Supprimer le compte « %s » ? Ses adresses sont libérées, leurs mails restent.', $account['username'])) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button type="submit" class="danger"><?= $icon('trash') ?><?= $pending ? 'Refuser l\'inscription' : 'Supprimer le compte' ?></button>
        </form>
    </div>
    <?php endif; ?>
</div>

<?php if ($provisional !== null): ?>
<div class="card accent reveal">
    <div class="card-head">
        <div>
            <h2>Mot de passe provisoire : transmettez-le à « <?= $e($account['username']) ?> ». Il ne sera plus jamais affiché.</h2>
            <p>À sa prochaine connexion, il devra choisir un nouveau mot de passe avant d'accéder au reste du Dashboard.</p>
        </div>
        <?= $icon('lock') ?>
    </div>
    <div class="copy-field"><code class="code secret" data-copy-source><?= $e($provisional) ?></code><button type="button" class="secondary small icon-button copy" data-copy aria-label="Copier" title="Copier"><span class="idle"><?= $icon('copy') ?></span><span class="done"><?= $icon('check') ?></span></button></div>
</div>
<?php endif; ?>

<?php if ($pending): ?>
<div class="card accent">
    <div class="status-hero">
        <p class="status"><?= $icon('clock') ?><span>Ce compte s'est inscrit le <?= $e($date($account['created_at'])) ?> et attend votre validation pour pouvoir se connecter.</span></p>
        <form method="post" action="<?= $e($url($base . '/approve')) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button type="submit"><?= $icon('check') ?>Valider l'inscription</button>
        </form>
    </div>
</div>
<?php endif; ?>

<div class="section">
<div class="section-head"><h2>Informations</h2></div>
<div class="card">
    <dl class="meta">
        <dt>Rôle</dt><dd><?= $e($roles[$account['role']] ?? $account['role']) ?></dd>
        <dt>État</dt><dd><?= $pending ? 'En attente de validation' : 'Actif' ?></dd>
        <dt>Créé le</dt><dd><?= $e($date($account['created_at'])) ?></dd>
        <dt>Validé le</dt><dd><?= $e($date($account['approved_at'])) ?></dd>
        <dt>Inscrit depuis</dt><dd><?= $account['signup_ip'] === null ? '— <span class="muted">(compte créé avec bin/create-admin.php)</span>' : '<code>' . $e($account['signup_ip']) . '</code>' ?></dd>
        <dt>Mot de passe</dt><dd><?= $account['must_change_password'] ? 'Provisoire : à changer à la prochaine connexion' : 'Choisi par l\'utilisateur' ?></dd>
    </dl>
</div>
</div>

<?php if ($self): ?>
<p class="inline-note section-gap"><?= $icon('info') ?><span>Votre propre rôle et votre compte ne se changent pas ici. Votre mot de passe se change dans <a href="<?= $e($url('/v1/app/account')) ?>">Mon compte</a>.</span></p>
<?php else: ?>
<div class="section grid-2">
    <div class="card">
        <div class="card-head">
            <div>
                <h2>Rôle</h2>
                <p>Un super administrateur voit tous les mails, gère les jetons d'instance, les comptes et les organisations. Un membre ne voit que les mails de ses adresses réservées, et ceux que lui donnent ses organisations et ses équipes.</p>
            </div>
        </div>
        <form method="post" action="<?= $e($url($base . '/role')) ?>" class="row">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <div>
                <label for="role" class="visually-hidden">Rôle</label>
                <select id="role" name="role">
                    <?php foreach ($roles as $value => $label): ?>
                        <option value="<?= $e($value) ?>" <?= $account['role'] === $value ? 'selected' : '' ?>><?= $e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="secondary">Changer le rôle</button>
        </form>
    </div>

    <div class="card">
        <div class="card-head">
            <div>
                <h2>Mot de passe</h2>
                <p>Réinitialiser le mot de passe génère un <strong>mot de passe provisoire</strong>, affiché une seule fois, à transmettre à « <?= $e($account['username']) ?> ».
                    Ses sessions ouvertes sont fermées, et il devra choisir un nouveau mot de passe à sa prochaine connexion.</p>
            </div>
        </div>
        <form method="post" action="<?= $e($url($base . '/password')) ?>"
              data-confirm="<?= $e(sprintf('Réinitialiser le mot de passe de « %s » ? Son mot de passe actuel ne fonctionnera plus.', $account['username'])) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button type="submit" class="danger"><?= $icon('lock') ?>Réinitialiser le mot de passe</button>
        </form>
    </div>
</div>
<?php endif; ?>

<div class="section">
<div class="section-head"><h2>Adresses réservées</h2></div>
<?php if ($addresses === []): ?>
    <div class="card empty">
        <span class="empty-icon"><?= $icon('at') ?></span>
        <strong>Aucune adresse réservée.</strong>
    </div>
<?php else: ?>
<div class="table-wrap">
    <table>
        <thead><tr><th>Adresse</th><th>Mails reçus</th><th class="actions"><span class="visually-hidden">Actions</span></th></tr></thead>
        <tbody>
        <?php foreach ($addresses as $address => $count): ?>
            <tr>
                <td><a href="<?= $e($url('/v1/app/messages?' . http_build_query(['address' => [(string) $address]], '', '&', PHP_QUERY_RFC3986))) ?>"><code><?= $e($address) ?></code></a></td>
                <td><?= $e($count) ?></td>
                <td class="actions">
                    <form class="inline" method="post" action="<?= $e($url($base . '/addresses/delete')) ?>"
                          data-confirm="<?= $e(sprintf('Libérer l\'adresse %s ? Ses mails restent.%s', $address, $account['role'] === 'member' ? sprintf(' « %s » ne les verra plus.', $account['username']) : '')) ?>">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <input type="hidden" name="address" value="<?= $e($address) ?>">
                        <button type="submit" class="secondary small">Libérer</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
</div>
