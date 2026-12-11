<?php
/**
 * « Mon compte » : identifiant, rôle, changement du mot de passe.
 *
 * @var array{id: int, username: string, role: string, status: string, must_change_password: bool, created_at: DateTimeImmutable, approved_at: ?DateTimeImmutable} $account
 * @var string $csrf
 * @var callable $e
 * @var callable $url
 * @var callable $date
 * @var callable $icon
 * @var callable $avatar
 */
?>
<div class="page-head">
    <div>
        <h1>Mon compte</h1>
        <p class="page-desc">Votre identifiant, votre rôle et votre mot de passe.</p>
    </div>
</div>

<?php if ($account['must_change_password']): ?>
    <div class="flash warn" role="status"><strong>Votre mot de passe est provisoire</strong> (réinitialisé par un administrateur) : choisissez-en un nouveau pour accéder au reste du Dashboard.</div>
<?php endif; ?>

<div class="grid-2">
    <div class="card">
        <div class="mail-head">
            <?= $avatar($account['username'], null, 'me lg') ?>
            <span class="cell-stack">
                <strong><?= $e($account['username']) ?></strong>
                <span class="muted"><?= $account['role'] === 'admin' ? 'Super administrateur' : 'Membre' ?></span>
            </span>
        </div>
        <dl class="meta">
            <dt>Identifiant</dt><dd><?= $e($account['username']) ?></dd>
            <dt>Rôle</dt><dd><?= $account['role'] === 'admin' ? 'Super administrateur : tous les mails, jetons d\'instance, comptes et organisations' : 'Membre : les mails de vos adresses réservées, de vos organisations et de vos équipes' ?></dd>
            <dt>Créé le</dt><dd><?= $e($date($account['created_at'])) ?></dd>
        </dl>
    </div>

    <div class="card">
        <div class="card-head">
            <div>
                <h2>Changer de mot de passe</h2>
                <p>12 caractères minimum. Vos autres sessions ouvertes seront fermées.</p>
            </div>
        </div>
        <form method="post" action="<?= $e($url('/v1/app/account/password')) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="text" name="username" value="<?= $e($account['username']) ?>" autocomplete="username" hidden>
            <label for="current_password">Mot de passe actuel</label>
            <input type="password" id="current_password" name="current_password" autocomplete="current-password" required>
            <label for="password">Nouveau mot de passe</label>
            <input type="password" id="password" name="password" autocomplete="new-password" minlength="12" required>
            <label for="password_confirm">Confirmez le nouveau mot de passe</label>
            <input type="password" id="password_confirm" name="password_confirm" autocomplete="new-password" minlength="12" required>
            <div class="form-actions"><button type="submit">Changer le mot de passe</button></div>
        </form>
    </div>
</div>
