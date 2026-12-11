<?php
/**
 * @var string $username
 * @var array{type: string, message: string}|null $flash
 * @var string $csrf
 * @var callable $e
 * @var callable $url
 * @var callable $icon
 */
?>
<div class="auth-card">
    <h1>Connexion</h1>
    <p class="lead">Accédez aux mails de vos adresses de test.</p>
    <?php if ($flash !== null): ?>
        <div class="flash <?= $e($flash['type']) ?>" role="alert"><?= $e($flash['message']) ?></div>
    <?php endif; ?>
    <form method="post" action="<?= $e($url('/v1/app/signin')) ?>">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <label for="username">Identifiant</label>
        <input type="text" id="username" name="username" value="<?= $e($username) ?>" autocomplete="username" maxlength="255" required autofocus>
        <label for="password">Mot de passe</label>
        <input type="password" id="password" name="password" autocomplete="current-password" required>
        <button type="submit">Se connecter</button>
    </form>
    <p class="auth-note"><?= $icon('shield') ?><span>5 échecs en 24 heures bloquent un identifiant 72 heures depuis votre adresse ; 30 échecs bannissent l'adresse.</span></p>
</div>
<p class="auth-foot">Pas encore de compte ? <a href="<?= $e($url('/v1/app/signup')) ?>">Créer un compte</a></p>
