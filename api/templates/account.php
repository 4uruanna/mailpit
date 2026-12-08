<?php
/**
 * « Mon compte » : identifiant, rôle, changement du mot de passe.
 *
 * @var array{id: int, username: string, role: string, status: string, must_change_password: bool, created_at: DateTimeImmutable, approved_at: ?DateTimeImmutable} $account
 * @var string $csrf
 * @var callable $e
 * @var callable $url
 * @var callable $date
 */
?>
<h1>Mon compte</h1>

<div class="card">
    <dl class="meta">
        <dt>Identifiant</dt><dd><?= $e($account['username']) ?></dd>
        <dt>Rôle</dt><dd><?= $account['role'] === 'admin' ? 'Administrateur : tous les mails, jetons et comptes' : 'Membre : les mails des adresses que vous avez réservées' ?></dd>
        <dt>Créé le</dt><dd><?= $e($date($account['created_at'])) ?></dd>
    </dl>
</div>

<h2>Changer de mot de passe</h2>
<div class="card">
    <?php if ($account['must_change_password']): ?>
        <p><strong>Votre mot de passe est provisoire</strong> (réinitialisé par un administrateur) : choisissez-en un nouveau pour accéder au reste du Dashboard.</p>
    <?php endif; ?>
    <form method="post" action="<?= $e($url('/v1/app/account/password')) ?>" class="narrow-form">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="text" name="username" value="<?= $e($account['username']) ?>" autocomplete="username" hidden>
        <label for="current_password">Mot de passe actuel</label>
        <input type="password" id="current_password" name="current_password" autocomplete="current-password" required>
        <label for="password">Nouveau mot de passe</label>
        <input type="password" id="password" name="password" autocomplete="new-password" minlength="12" required>
        <p class="muted hint">12 caractères minimum. Vos autres sessions ouvertes seront fermées.</p>
        <label for="password_confirm">Confirmez le nouveau mot de passe</label>
        <input type="password" id="password_confirm" name="password_confirm" autocomplete="new-password" minlength="12" required>
        <p><button type="submit">Changer le mot de passe</button></p>
    </form>
</div>
