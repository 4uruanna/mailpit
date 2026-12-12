<?php
/**
 * Documentation, chapitre « Routes de l'API » (dans le cadre de docs-chapter.php).
 *
 * @var string $api URL de l'API, jusqu'à /v1
 * @var callable $e
 * @var callable $icon
 * @var callable $code
 * @var callable $doc
 * @var int $rateLimit requêtes par jeton toutes les 2 minutes (tokens.rate_limit), 0 = sans limite
 */

$auth = "-H 'Authorization: Bearer mpt_…'";
$address = 'qa-inscription@acme.mail.mondomaine.fr';
?>
<section class="section prose" id="routes" aria-labelledby="routes-titre">
    <h2 id="routes-titre">Les routes</h2>
    <p>
        Toutes demandent un <a href="<?= $e($doc('jetons')) ?>">jeton de liste</a> dans l'en-tête <code>Authorization</code>, et ne voient
        que les mails de sa liste. Elles commencent par <code><?= $e($api) ?></code> et répondent en JSON.
    </p>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Requête</th><th>Réponse</th></tr></thead>
            <tbody>
                <tr><td class="nowrap"><a href="#lister"><code>GET /v1/messages</code></a></td><td>Les mails de la liste, du plus récent au plus ancien, en résumé (sans leur corps).</td></tr>
                <tr><td class="nowrap"><a href="#lire"><code>GET /v1/messages/{id}</code></a></td><td>Un mail complet : texte, HTML, en-têtes, description des pièces jointes.</td></tr>
                <tr><td class="nowrap"><a href="#supprimer"><code>DELETE /v1/messages/{id}</code></a></td><td>Supprime ce mail (il reste dans Mailpit).</td></tr>
                <tr><td class="nowrap"><code>GET /v1/addresses</code></td><td>Les adresses et motifs de la liste, avec leur nombre de mails.</td></tr>
                <tr><td class="nowrap"><a href="#supprimer"><code>DELETE /v1/addresses?address=…</code></a></td><td>Supprime tous les mails d'une adresse (ou d'un motif) de la liste.</td></tr>
            </tbody>
        </table>
    </div>
</section>

<section class="section prose" id="lister" aria-labelledby="lister-titre">
    <h2 id="lister-titre">Lister les mails</h2>
    <p><code>GET /v1/messages</code> renvoie des <strong>résumés</strong> : adresses, sujet, extrait (<code>snippet</code>), dates, pièces jointes. Paramètres, tous facultatifs :</p>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Paramètre</th><th>Rôle</th></tr></thead>
            <tbody>
                <tr><td><code>address</code></td><td>Une adresse de la liste, une adresse couverte par l'un de ses motifs, ou l'un de ses motifs tel quel. Par défaut : toutes.</td></tr>
                <tr><td><code>limit</code></td><td>Nombre de mails renvoyés : 5 par défaut, 25 au plus.</td></tr>
                <tr><td><code>page</code> ou <code>offset</code></td><td>Page (à partir de 1), ou nombre de mails à sauter. Pas les deux à la fois.</td></tr>
                <tr><td><code>since</code></td><td>Seulement les mails reçus après cette date, ISO 8601 avec fuseau (<code>2026-11-09T14:03:00Z</code>).</td></tr>
                <tr><td><code>wait</code></td><td>Attendre qu'un mail arrive, 60 secondes au plus : voir <a href="<?= $e($doc('attendre')) ?>">Attendre un mail</a>.</td></tr>
            </tbody>
        </table>
    </div>
    <p>Le dernier mail d'une adresse :</p>
    <?= $code('curl -s ' . $e($auth) . " \\\n  '" . $e($api . '/messages?address=' . $address . '&limit=1') . "'") ?>
    <?= $code($e("{\n  \"total\": 12, \"count\": 1, \"limit\": 1, \"offset\": 0, \"page\": 1,\n  \"messages\": [{\n    \"id\": \"2qGgGUqCw5N3mAOHzyFGoJ\",\n    \"from\": {\"name\": \"Acme\", \"address\": \"no-reply@acme.fr\"},\n    \"to\": [{\"name\": \"\", \"address\": \"" . $address . "\"}],\n    \"subject\": \"Votre code\",\n    \"snippet\": \"Votre code de confirmation : 482913\",\n    \"created_at\": \"2026-11-09T08:31:20.474Z\",\n    \"complete\": true,\n    \"attachments\": 0, …\n  }]\n}")) ?>
    <p>
        <code>total</code> compte tous les mails correspondants, <code>count</code> ceux de la réponse. <code>created_at</code> est l'heure de
        réception par Mailpit ; <code>complete</code> vaut <code>false</code> tant que des pièces jointes sont en route.
    </p>
</section>

<section class="section prose" id="lire" aria-labelledby="lire-titre">
    <h2 id="lire-titre">Lire un mail</h2>
    <p><code>GET /v1/messages/{id}</code>, avec l'<code>id</code> d'un résumé, renvoie les mêmes champs, plus <code>text</code>, <code>html</code> et <code>headers</code> :</p>
    <?= $code('curl -s ' . $e($auth) . " '" . $e($api) . "/messages/2qGgGUqCw5N3mAOHzyFGoJ'") ?>
    <p>Le contenu des pièces jointes ne se télécharge pas par l'API : il est dans le Dashboard, onglet <strong>Pièces jointes</strong> du mail.</p>
</section>

<section class="section prose" id="supprimer" aria-labelledby="supprimer-titre">
    <h2 id="supprimer-titre">Supprimer des mails</h2>
    <p>Un mail, ou tous ceux d'une adresse (ou d'un motif) de la liste :</p>
    <?= $code('curl -s -X DELETE ' . $e($auth) . " '" . $e($api) . "/messages/2qGgGUqCw5N3mAOHzyFGoJ'\ncurl -s -X DELETE " . $e($auth) . " \\\n  '" . $e($api . '/addresses?address=' . $address) . "'") ?>
    <p>Un mail est le même pour tous ceux qui le voient : le supprimer l'efface aussi du Dashboard. Il reste dans Mailpit.</p>
</section>

<section class="section prose" id="erreurs" aria-labelledby="erreurs-titre">
    <h2 id="erreurs-titre">Erreurs</h2>
    <p>Une erreur répond avec son code HTTP et un message : <code>{"error": "…"}</code>.</p>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Code</th><th>Cause</th></tr></thead>
            <tbody>
                <tr><td><code>400</code></td><td>Paramètre invalide (<code>limit</code>, <code>since</code>, <code>wait</code>, <code>page</code> et <code>offset</code> ensemble, motif à plusieurs jokers…).</td></tr>
                <tr><td><code>401</code></td><td>Jeton absent, inconnu ou supprimé, ou passé dans l'URL au lieu de l'en-tête.</td></tr>
                <tr><td><code>403</code></td><td><code>address</code> n'est ni une adresse de la liste du jeton, ni couverte par l'un de ses motifs, ni l'un de ses motifs. Ou requête en <code>http://</code> : l'API n'accepte que <code>https://</code>.</td></tr>
                <tr><td><code>404</code></td><td>Mail inconnu, ou reçu par aucune adresse de la liste.</td></tr>
                <?php if ($rateLimit > 0): ?>
                <tr><td><code>429</code></td><td>Plus de <?= $e($rateLimit) ?> requêtes avec ce jeton depuis la dernière recharge (toutes les 2 minutes) : réessayez après le nombre de secondes de l'en-tête <code>Retry-After</code>. Voir <a href="<?= $e($doc('jetons', 'limite')) ?>">Limite de requêtes</a>.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
