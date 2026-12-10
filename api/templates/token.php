<?php
/**
 * @var array{id: int, name: string, hint: string, created_at: DateTimeImmutable, last_used_at: ?DateTimeImmutable} $token
 * @var list<array{address: string, messages: int, pattern: bool}> $addresses adresses et motifs, avec leur nombre de mails
 * @var string|null $plain jeton en clair, seulement juste après sa création
 * @var string $origin https://api.mondomaine.fr
 * @var string $csrf
 * @var callable $e
 * @var callable $url
 * @var callable $date
 * @var callable $icon
 */

use App\Mailpit\AddressPattern;

$bearer = $plain ?? $token['hint'] . '…';
// Adresse des exemples : la première associée ; pour un motif, une adresse qu'il couvre.
$example = str_replace(AddressPattern::WILDCARD, 'essai', $addresses[0]['address'] ?? 'adresse@exemple.fr');
// Bloc de code (déjà échappé) avec bouton « Copier » (dashboard.js).
$copyField = static fn (string $code): string => '<div class="copy-field"><code class="code secret" data-copy-source>' . $code . '</code>'
    . '<button type="button" class="secondary small icon-button copy" data-copy aria-label="Copier" title="Copier">'
    . '<span class="idle">' . $icon('copy') . '</span><span class="done">' . $icon('check') . '</span></button></div>';
?>
<div class="page-head">
    <div>
        <nav class="breadcrumb" aria-label="Fil d'Ariane">
            <a href="<?= $e($url('/v1/app/tokens')) ?>"><?= $icon('arrow-left') ?>Tokens</a>
        </nav>
        <h1><?= $e($token['name']) ?></h1>
    </div>
</div>

<?php if ($plain !== null): ?>
<div class="card accent reveal">
    <div class="card-head">
        <div>
            <h2>Copiez ce jeton maintenant : il ne sera plus jamais affiché.</h2>
            <p>À envoyer dans l'en-tête <code>Authorization: Bearer …</code> des appels à l'API.</p>
        </div>
        <?= $icon('key') ?>
    </div>
    <?= $copyField($e($plain)) ?>
</div>
<?php endif; ?>

<div class="section">
<div class="section-head"><h2>Informations</h2></div>
<div class="card">
    <dl class="meta">
        <dt>Jeton</dt><dd><code><?= $e($token['hint']) ?>…</code></dd>
        <dt>Créé le</dt><dd><?= $e($date($token['created_at'])) ?></dd>
        <dt>Dernière utilisation</dt><dd><?= $e($date($token['last_used_at'])) ?></dd>
    </dl>
</div>
</div>

<div class="section">
<div class="section-head">
    <div>
        <h2>Adresses associées</h2>
        <p>Le jeton ne voit que les mails dont un destinataire (To, Cc ou Bcc) est l'une de ces adresses, ou correspond à l'un de ces motifs.</p>
    </div>
</div>
<div class="card">
    <form method="post" action="<?= $e($url('/v1/app/tokens/' . $token['id'] . '/addresses')) ?>" class="row">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="grow">
            <label for="address">Ajouter une adresse ou un motif</label>
            <input type="email" id="address" name="address" maxlength="320" placeholder="essai@test.mondomaine.fr" required aria-describedby="address-hint">
        </div>
        <button type="submit"><?= $icon('plus') ?>Associer</button>
    </form>
    <p class="hint" id="address-hint">Le joker <code>*</code> remplace n'importe quelle suite de caractères, avant le @ seulement (<?= $e(AddressPattern::MAX_WILDCARDS) ?> au plus) : <code>monapp-*@test.mondomaine.fr</code> couvre toutes les adresses de ce domaine qui commencent par <code>monapp-</code>.</p>
</div>

<?php if ($addresses === []): ?>
    <p class="inline-note section-gap"><?= $icon('info') ?><span>Aucune adresse ni motif : ce jeton ne voit encore aucun mail.</span></p>
<?php else: ?>
<div class="table-wrap section-gap">
    <table>
        <thead><tr><th>Adresse</th><th>Mails reçus</th><th class="actions"><span class="visually-hidden">Actions</span></th></tr></thead>
        <tbody>
        <?php foreach ($addresses as $row): ?>
            <tr>
                <td>
                    <code><?= $e($row['address']) ?></code>
                    <?php if ($row['pattern']): ?><span class="tag accent" title="Toutes les adresses qui correspondent à ce motif">motif</span><?php endif; ?>
                </td>
                <td><?= $e($row['messages']) ?></td>
                <td class="actions">
                    <form class="inline" method="post" action="<?= $e($url('/v1/app/tokens/' . $token['id'] . '/addresses/delete')) ?>">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <input type="hidden" name="address" value="<?= $e($row['address']) ?>">
                        <button type="submit" class="secondary small">Retirer</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
</div>

<div class="section">
<div class="section-head"><h2>Utilisation</h2></div>
<div class="card">
    <ol class="steps">
        <li>
            <p>Les 5 derniers mails d'une adresse : résumés seulement (sujet, extrait, pièces jointes…), sans le corps.</p>
            <?= $copyField("curl -s -H 'Authorization: Bearer " . $e($bearer) . "' '" . $e($origin . $url('/v1/messages')) . '?address=' . $e($example) . "'") ?>
        </li>
        <li>
            <p>Un mail complet (texte, HTML, en-têtes), avec l'<code>id</code> lu dans la liste.</p>
            <?= $copyField("curl -s -H 'Authorization: Bearer " . $e($bearer) . "' '" . $e($origin . $url('/v1/messages/')) . "ID_DU_MAIL'") ?>
        </li>
        <li>
            <p>Attendre un nouveau mail : notez l'heure juste avant l'envoi, déclenchez l'envoi, puis attendez (60 s au plus ; seuls les mails complets, pièces jointes reçues, comptent).</p>
            <?= $copyField('DEPUIS=$(date -u +%Y-%m-%dT%H:%M:%SZ)') ?>
            <?= $copyField("curl -s --max-time 70 -H 'Authorization: Bearer " . $e($bearer) . "' \"" . $e($origin . $url('/v1/messages')) . '?address=' . $e($example) . '&amp;since=$DEPUIS&amp;wait=60"') ?>
        </li>
    </ol>
</div>
</div>
