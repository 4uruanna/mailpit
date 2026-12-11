<?php
/**
 * Inscription d'un membre : le compte attend ensuite la validation d'un administrateur.
 *
 * @var string $username identifiant saisi (après un refus)
 * @var array{type: string, message: string}|null $flash
 * @var string $csrf
 * @var callable $e
 * @var callable $url
 * @var callable $icon
 */
?>
<div class="auth-card">
    <h1>Créer un compte</h1>
    <p class="lead">Réservez vos adresses de test et lisez leurs mails.</p>
    <?php if ($flash !== null): ?>
        <div class="flash <?= $e($flash['type']) ?>" role="alert"><?= $e($flash['message']) ?></div>
    <?php endif; ?>
    <form method="post" action="<?= $e($url('/v1/app/signup')) ?>">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <label for="username">Identifiant</label>
        <input type="text" id="username" name="username" value="<?= $e($username) ?>" autocomplete="username" minlength="3" maxlength="64" pattern="[A-Za-z0-9][A-Za-z0-9._@\-]{2,63}" required autofocus aria-describedby="username-hint">
        <p class="hint" id="username-hint">3 à 64 caractères : lettres sans accent, chiffres, « . _ @ - ».</p>
        <label for="password">Mot de passe</label>
        <input type="password" id="password" name="password" autocomplete="new-password" minlength="12" required aria-describedby="password-hint">
        <p class="hint" id="password-hint">12 caractères minimum.</p>
        <label for="password_confirm">Confirmez le mot de passe</label>
        <input type="password" id="password_confirm" name="password_confirm" autocomplete="new-password" minlength="12" required>
        <button type="submit">Créer mon compte</button>
    </form>
    <p class="auth-note"><?= $icon('clock') ?><span>Un administrateur doit valider votre compte avant votre première connexion. Un administrateur d'organisation pourra ensuite vous ajouter à son organisation et à ses équipes : vous y lirez les mails de leurs listes.</span></p>
</div>
<p class="auth-foot">Déjà un compte ? <a href="<?= $e($url('/v1/app/signin')) ?>">Se connecter</a></p>
