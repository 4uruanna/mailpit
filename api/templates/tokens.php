<?php
/**
 * @var list<array{id: int, name: string, hint: string, created_at: DateTimeImmutable, last_used_at: ?DateTimeImmutable, addresses: int}> $tokens
 * @var string $csrf
 * @var callable $e
 * @var callable $url
 * @var callable $date
 * @var callable $icon
 */
?>
<div class="page-head">
    <div>
        <h1>Tokens</h1>
        <p class="page-desc">Un jeton permet à un développeur de lire et supprimer, via l'API, les mails des adresses qui lui sont associées.</p>
    </div>
</div>

<div class="card">
    <form method="post" action="<?= $e($url('/v1/app/tokens')) ?>" class="row">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="grow">
            <label for="name">Nouveau jeton</label>
            <input type="text" id="name" name="name" maxlength="255" placeholder="Nom : projet, développeur…" required>
        </div>
        <button type="submit"><?= $icon('plus') ?>Créer</button>
    </form>
</div>

<div class="section">
<div class="section-head"><h2>Jetons existants</h2></div>
<?php if ($tokens === []): ?>
    <div class="card empty">
        <span class="empty-icon"><?= $icon('key') ?></span>
        <strong>Aucun jeton pour l'instant.</strong>
        <p>Créez un jeton, associez-lui des adresses, puis transmettez-le au développeur.</p>
    </div>
<?php else: ?>
<div class="table-wrap">
    <table>
        <thead>
            <tr><th>Nom</th><th>Jeton</th><th>Adresses</th><th>Créé le</th><th>Dernière utilisation</th><th class="actions"><span class="visually-hidden">Actions</span></th></tr>
        </thead>
        <tbody>
        <?php foreach ($tokens as $token): ?>
            <tr>
                <td><a class="subject" href="<?= $e($url('/v1/app/tokens/' . $token['id'])) ?>"><?= $e($token['name']) ?></a></td>
                <td><code><?= $e($token['hint']) ?>…</code></td>
                <td><?= $e($token['addresses']) ?></td>
                <td class="nowrap muted"><?= $e($date($token['created_at'])) ?></td>
                <td class="nowrap muted"><?= $e($date($token['last_used_at'])) ?></td>
                <td class="actions">
                    <form class="inline" method="post" action="<?= $e($url('/v1/app/tokens/' . $token['id'] . '/delete')) ?>"
                          data-confirm="<?= $e(sprintf('Supprimer le jeton « %s » ? Les appels qui l\'utilisent seront refusés.', $token['name'])) ?>">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <button type="submit" class="danger small"><?= $icon('trash') ?>Supprimer</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
</div>
