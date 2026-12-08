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
 */
?>
<h1>Mes adresses</h1>
<p class="muted">
    Réservez les adresses e-mail qui servent à vos tests : vous retrouvez dans <a href="<?= $e($url('/v1/app/messages')) ?>">Messages</a>
    tous les mails qu'elles reçoivent (To, Cc ou Bcc), même ceux arrivés avant la réservation. Une adresse n'est réservée que par un seul compte.
    <?php if ($isAdmin): ?>En tant qu'administrateur, vous voyez de toute façon tous les mails.<?php endif; ?>
</p>

<div class="card">
    <form method="post" action="<?= $e($url('/v1/app/addresses')) ?>" class="row">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="grow">
            <label for="address">Réserver une adresse</label>
            <input type="email" id="address" name="address" maxlength="320" placeholder="essai@test.mondomaine.fr" required>
        </div>
        <button type="submit">Réserver</button>
    </form>
    <p class="muted hint"><?= $e(count($addresses)) ?> / <?= $e($max) ?> adresse(s) réservée(s).</p>
</div>

<?php if ($addresses === []): ?>
    <p class="muted">Aucune adresse réservée pour l'instant.</p>
<?php else: ?>
<div class="table-wrap" style="margin-top: 16px">
    <table>
        <thead><tr><th>Adresse</th><th>Mails reçus</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($addresses as $address => $count): ?>
            <tr>
                <td><a href="<?= $e($url('/v1/app/messages?' . http_build_query(['address' => [(string) $address]], '', '&', PHP_QUERY_RFC3986))) ?>"><code><?= $e($address) ?></code></a></td>
                <td><?= $e($count) ?></td>
                <td class="nowrap">
                    <?php if ($count > 0): ?>
                    <form class="inline" method="post" action="<?= $e($url('/v1/app/addresses/messages/delete')) ?>"
                          data-confirm="<?= $e(sprintf('Supprimer définitivement les %d mail(s) reçus par %s ? (Ils restent dans Mailpit. Un mail envoyé aussi à d\'autres adresses est supprimé pour tous.)', $count, $address)) ?>">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <input type="hidden" name="address" value="<?= $e($address) ?>">
                        <button type="submit" class="danger">Supprimer ses mails</button>
                    </form>
                    <?php endif; ?>
                    <form class="inline" method="post" action="<?= $e($url('/v1/app/addresses/delete')) ?>"
                          data-confirm="<?= $e(sprintf('Libérer l\'adresse %s ? %s', $address, $isAdmin ? 'Ses mails restent.' : 'Ses mails restent, mais vous ne les verrez plus.')) ?>">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <input type="hidden" name="address" value="<?= $e($address) ?>">
                        <button type="submit" class="danger">Libérer</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
