<?php
/**
 * « Mes adresses » : adresses réservées par le compte connecté, et leur nombre de mails.
 *
 * @var array<string, int> $addresses adresse => nombre de mails reçus
 * @var int $max adresses au plus par compte
 * @var bool $isAdmin
 * @var string $csrf
 * @var callable $e
 * @var callable $url
 * @var callable $icon
 */
?>
<div class="page-head">
    <div>
        <h1>Mes adresses</h1>
        <p class="page-desc">
            Réservez les adresses e-mail qui servent à vos tests : vous retrouvez dans <a href="<?= $e($url('/v1/app/messages')) ?>">Messages</a>
            tous les mails qu'elles reçoivent (To, Cc ou Bcc), même ceux arrivés avant la réservation. Une adresse n'est réservée que par un seul compte.
            <?php if ($isAdmin): ?>En tant qu'administrateur, vous voyez de toute façon tous les mails.<?php endif; ?>
        </p>
    </div>
</div>

<div class="card">
    <form method="post" action="<?= $e($url('/v1/app/addresses')) ?>" class="row">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="grow">
            <label for="address">Réserver une adresse</label>
            <input type="email" id="address" name="address" maxlength="320" placeholder="essai@test.mondomaine.fr" required>
        </div>
        <button type="submit"><?= $icon('plus') ?>Réserver</button>
    </form>
    <div class="quota-label"><span>Adresses réservées</span><span><?= $e(count($addresses)) ?> / <?= $e($max) ?> adresse(s) réservée(s).</span></div>
    <progress class="quota" value="<?= $e(count($addresses)) ?>" max="<?= $e(max(1, $max)) ?>" aria-label="Adresses réservées"><?= $e(count($addresses)) ?> / <?= $e($max) ?></progress>
</div>

<div class="section">
<?php if ($addresses === []): ?>
    <div class="card empty">
        <span class="empty-icon"><?= $icon('at') ?></span>
        <strong>Aucune adresse réservée pour l'instant.</strong>
        <p>Réservez une adresse ci-dessus : ses mails apparaîtront dans Messages.</p>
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
                    <div class="button-row">
                    <?php if ($count > 0): ?>
                    <form class="inline" method="post" action="<?= $e($url('/v1/app/addresses/messages/delete')) ?>"
                          data-confirm="<?= $e(sprintf('Supprimer définitivement les %d mail(s) reçus par %s ? (Ils restent dans Mailpit. Un mail envoyé aussi à d\'autres adresses est supprimé pour tous.)', $count, $address)) ?>">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <input type="hidden" name="address" value="<?= $e($address) ?>">
                        <button type="submit" class="danger small"><?= $icon('trash') ?>Supprimer ses mails</button>
                    </form>
                    <?php endif; ?>
                    <form class="inline" method="post" action="<?= $e($url('/v1/app/addresses/delete')) ?>"
                          data-confirm="<?= $e(sprintf('Libérer l\'adresse %s ? %s', $address, $isAdmin ? 'Ses mails restent.' : 'Ses mails restent, mais vous ne les verrez plus.')) ?>">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <input type="hidden" name="address" value="<?= $e($address) ?>">
                        <button type="submit" class="secondary small">Libérer</button>
                    </form>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
</div>
