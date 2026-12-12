<?php
/**
 * Page d'une liste de mails d'une équipe, en onglets (?tab=) :
 *   mails       ses mails : ceux de ses adresses que le compte a le droit de voir (gabarit mailbox)
 *   addresses   ses adresses et ses motifs (ajout, retrait : manager), ses abonnés (manager)
 *   tokens      ses jetons (création : membre de l'équipe)
 * L'abonnement et la suppression sont dans l'en-tête ; un jeton qui vient d'être créé s'affiche
 * au-dessus des onglets.
 *
 * @var array{id: int, team_id: int, name: string, created_at: DateTimeImmutable} $list
 * @var array{id: int, organization_id: int, name: string, prefix: string} $team
 * @var list<string> $patterns motifs réservés à l'équipe, un par domaine de l'organisation
 * @var list<array{address: string, messages: int, pattern: bool}> $addresses adresses et motifs de la liste, avec leur nombre de mails
 * @var int $maxAddresses
 * @var list<array{id: int, username: string}> $subscribers
 * @var list<array{id: int, name: string, hint: string, created_at: DateTimeImmutable, last_used_at: ?DateTimeImmutable, created_by: int, creator: string}> $tokens
 * @var string|null $plain jeton en clair, seulement juste après sa création
 * @var string $origin https://api.mondomaine.fr
 * @var bool $manage le compte gère l'équipe (manager, ou au-dessus)
 * @var bool $member le compte est membre de l'équipe : il peut s'abonner
 * @var bool $subscribed le compte est abonné à la liste
 * @var int $me ID du compte connecté
 * @var string $tab onglet affiché
 * @var array<string, mixed>|null $mailbox variables de mailbox.php (onglet mails)
 * @var string $csrf
 * @var callable $e
 * @var callable $url
 * @var callable $date
 * @var callable $icon
 * @var callable $partial
 */

use App\Mailpit\AddressPattern;

$base = '/v1/app/lists/' . $list['id'];
// Adresse de l'exemple curl : la première de la liste ; pour un motif, une adresse qu'il couvre.
$example = str_replace(AddressPattern::WILDCARD, 'essai', $addresses[0]['address'] ?? ($patterns[0] ?? 'adresse@exemple.fr'));
$copyField = static fn (string $code): string => '<div class="copy-field"><code class="code secret" data-copy-source>' . $code . '</code>'
    . '<button type="button" class="secondary small icon-button copy" data-copy aria-label="Copier" title="Copier">'
    . '<span class="idle">' . $icon('copy') . '</span><span class="done">' . $icon('check') . '</span></button></div>';
// Onglet => [libellé, icône, nombre affiché à côté (null : aucun)].
$tabs = [
    'mails'     => ['Mails', 'inbox', null],
    'addresses' => ['Adresses', 'at', count($addresses)],
    'tokens'    => ['Jetons', 'key', count($tokens)],
];
?>
<div class="page-head">
    <div>
        <h1>
            <?= $e($list['name']) ?>
            <?php if ($subscribed): ?><span class="tag ok">abonné</span><?php endif; ?>
        </h1>
        <p class="page-desc">
            <?php if ($subscribed): ?>
                Vous êtes abonné : vous voyez les mails de ses adresses, ici et sur la page de l'équipe.
            <?php elseif ($manage && $member): ?>
                Vous gérez l'équipe : vous voyez les mails de ses adresses sans vous abonner.
            <?php elseif ($manage): ?>
                Vous gérez l'équipe et voyez les mails de ses adresses. Seuls les membres de l'équipe s'y abonnent.
            <?php elseif ($member): ?>
                Abonnez-vous pour voir les mails de ses adresses.
            <?php else: ?>
                Liste de l'équipe <?= $e($team['name']) ?>. Seuls les membres de l'équipe s'y abonnent.
            <?php endif; ?>
        </p>
    </div>
    <div class="page-actions">
        <?php if ($member): ?>
        <form method="post" action="<?= $e($url($base . ($subscribed ? '/unsubscribe' : '/subscribe'))) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button type="submit"<?= $subscribed ? ' class="secondary"' : '' ?>><?= $subscribed ? 'Se désabonner' : $icon('bell') . 'S\'abonner' ?></button>
        </form>
        <?php endif; ?>
        <?php if ($manage): ?>
        <form method="post" action="<?= $e($url($base . '/delete')) ?>"
              data-confirm="<?= $e(sprintf('Supprimer la liste « %s » ? Ses jetons sont supprimés, ses abonnés ne verront plus ses mails. Les mails restent.', $list['name'])) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button type="submit" class="danger"><?= $icon('trash') ?>Supprimer la liste</button>
        </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($plain !== null): ?>
<div class="card accent reveal">
    <div class="card-head">
        <div>
            <h2>Copiez ce jeton maintenant : il ne sera plus jamais affiché.</h2>
            <p>À envoyer dans l'en-tête <code>Authorization: Bearer …</code> des appels à l'API. Il voit les mails des adresses de cette liste.</p>
        </div>
        <?= $icon('key') ?>
    </div>
    <?= $copyField($e($plain)) ?>
    <p class="hint">Les 5 derniers mails d'une adresse de la liste :</p>
    <?= $copyField("curl -s -H 'Authorization: Bearer " . $e($plain) . "' '" . $e($origin . $url('/v1/messages')) . '?address=' . $e($example) . "&amp;limit=5'") ?>
</div>
<?php endif; ?>

<nav class="tabs" aria-label="Sections de la liste">
    <?php foreach ($tabs as $name => [$label, $tabIcon, $number]): ?>
        <a href="<?= $e($url($base . ($name === 'mails' ? '' : '?tab=' . $name))) ?>" <?= $tab === $name ? 'class="active" aria-current="page"' : '' ?>><?= $icon($tabIcon) ?><?= $e($label) ?><?php if ($number !== null): ?> <span class="count"><?= $e($number) ?></span><?php endif; ?></a>
    <?php endforeach; ?>
</nav>

<?php if ($tab === 'mails'): ?>
<?= $partial('mailbox', $mailbox + ['emptyText' => match (true) {
    $addresses === []           => 'Aucune adresse : cette liste ne montre encore aucun mail.',
    $subscribed || $manage      => 'Les mails envoyés aux adresses de la liste apparaissent ici quelques secondes après leur arrivée dans Mailpit.',
    $member                     => 'Abonnez-vous à la liste pour voir ses mails ici.',
    default                     => 'Seuls les abonnés de la liste et les managers de l\'équipe voient ses mails.',
}]) ?>
<?php endif; ?>

<?php if ($tab === 'addresses'): ?>
<div class="section-head">
    <div>
        <h2>Adresses</h2>
        <p>
            Les abonnés et les jetons de la liste voient les mails dont un destinataire (To, Cc ou Bcc) est l'une de ces adresses, ou correspond à l'un de ces motifs.
        </p>
    </div>
</div>
<?php if ($manage): ?>
<div class="card">
    <form method="post" action="<?= $e($url($base . '/addresses')) ?>" class="row">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="grow">
            <label for="address">Ajouter une adresse ou un motif</label>
            <input type="email" id="address" name="address" maxlength="320" placeholder="<?= $e(str_replace(AddressPattern::WILDCARD, 'inscription', $patterns[0] ?? 'adresse@exemple.fr')) ?>" required aria-describedby="address-hint">
        </div>
        <button type="submit"><?= $icon('plus') ?>Ajouter</button>
    </form>
    <p class="hint" id="address-hint">
        Dans l'espace de l'équipe seulement :
        <?php foreach ($patterns as $i => $pattern): ?><?= $i > 0 ? ' ou ' : '' ?><code><?= $e($pattern) ?></code><?php endforeach; ?>.
        Un seul joker <code>*</code> par motif, avant le @ (<code><?= $e($team['prefix']) ?>inscription-*@…</code>) : il couvre aussi les adresses créées plus tard. <?= $e($maxAddresses) ?> adresses et motifs au plus.
    </p>
</div>
<?php endif; ?>
<?php if ($addresses === []): ?>
    <p class="inline-note section-gap"><?= $icon('info') ?><span>Aucune adresse : cette liste ne montre encore aucun mail.</span></p>
<?php else: ?>
<div class="table-wrap<?= $manage ? ' section-gap' : '' ?>">
    <table>
        <thead><tr><th>Adresse</th><th>Mails reçus</th><?php if ($manage): ?><th class="actions"><span class="visually-hidden">Actions</span></th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($addresses as $row): ?>
            <tr>
                <td>
                    <code><?= $e($row['address']) ?></code>
                    <?php if ($row['pattern']): ?><span class="tag accent" title="Toutes les adresses qui correspondent à ce motif">motif</span><?php endif; ?>
                </td>
                <td><?= $e($row['messages']) ?></td>
                <?php if ($manage): ?>
                <td class="actions">
                    <form class="inline" method="post" action="<?= $e($url($base . '/addresses/delete')) ?>">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <input type="hidden" name="address" value="<?= $e($row['address']) ?>">
                        <button type="submit" class="secondary small">Retirer</button>
                    </form>
                </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<?php if ($manage): ?>
<div class="section">
<div class="section-head"><h2>Abonnés<?= $subscribers !== [] ? ' (' . $e(count($subscribers)) . ')' : '' ?></h2></div>
<?php if ($subscribers === []): ?>
    <p class="inline-note"><?= $icon('info') ?><span>Aucun abonné pour l'instant.</span></p>
<?php else: ?>
<div class="card">
    <p><?php foreach ($subscribers as $i => $subscriber): ?><?= $i > 0 ? ', ' : '' ?><?= $e($subscriber['username']) ?><?php endforeach; ?></p>
</div>
<?php endif; ?>
</div>
<?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'tokens'): ?>
<div class="section-head">
    <div>
        <h2>Jetons</h2>
        <p>Un jeton lit et supprime, par l'API, les mails des adresses de cette liste. Chaque membre de l'équipe peut en créer ; seuls son créateur et les managers le suppriment. Un jeton suit son créateur : il est supprimé dès que celui-ci ne voit plus l'équipe (retiré de l'équipe ou de l'organisation, compte supprimé…).</p>
    </div>
</div>
<div class="card">
    <form method="post" action="<?= $e($url($base . '/tokens')) ?>" class="row">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="grow">
            <label for="token-name">Nouveau jeton</label>
            <input type="text" id="token-name" name="name" maxlength="255" placeholder="Nom : projet, tests de bout en bout…" required>
        </div>
        <button type="submit"><?= $icon('key') ?>Créer</button>
    </form>
</div>
<?php if ($tokens !== []): ?>
<div class="table-wrap section-gap">
    <table>
        <thead><tr><th>Nom</th><th>Jeton</th><th>Créé par</th><th>Créé le</th><th>Dernière utilisation</th><th class="actions"><span class="visually-hidden">Actions</span></th></tr></thead>
        <tbody>
        <?php foreach ($tokens as $token): ?>
            <tr>
                <td><?= $e($token['name']) ?></td>
                <td><code><?= $e($token['hint']) ?>…</code></td>
                <td><?= $e($token['creator']) ?><?php if ($token['created_by'] === $me): ?> <span class="tag">vous</span><?php endif; ?></td>
                <td class="nowrap muted"><?= $e($date($token['created_at'])) ?></td>
                <td class="nowrap muted"><?= $e($date($token['last_used_at'])) ?></td>
                <td class="actions">
                    <?php if ($manage || $token['created_by'] === $me): ?>
                    <form class="inline" method="post" action="<?= $e($url($base . '/tokens/' . $token['id'] . '/delete')) ?>"
                          data-confirm="<?= $e(sprintf('Supprimer le jeton « %s » ? Les appels qui l\'utilisent seront refusés.', $token['name'])) ?>">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <button type="submit" class="danger small"><?= $icon('trash') ?>Supprimer</button>
                    </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
<?php endif; ?>
