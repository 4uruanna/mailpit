<?php
/**
 * Documentation du Dashboard, pour tout compte connecté : où voir ses mails (organisations, équipes,
 * listes et rôles), et comment les lire par l'API avec un jeton de liste (routes, paramètres,
 * exemples curl, SDK Node.js). Version complète : api/README.md.
 *
 * @var string $origin début des URL de l'API vues par le client (« https://api.mondomaine.fr »)
 * @var callable $e
 * @var callable $url
 * @var callable $icon
 */

$api = $origin . $url('/v1');
$code = static fn (string $text): string => '<pre class="code-block"><code>' . $text . '</code></pre>';
?>
<div class="page-head">
    <div>
        <h1>Documentation</h1>
        <p class="page-desc">Où trouver vos mails de test dans le Dashboard, et comment les lire depuis vos tests automatisés, par l'API.</p>
    </div>
</div>

<nav class="card tight toc" aria-label="Sommaire">
    <ol>
        <li><a href="#voir">Voir ses mails</a></li>
        <li><a href="#roles">Rôles</a></li>
        <li><a href="#jeton">Créer un jeton</a></li>
        <li><a href="#routes">Routes de l'API</a></li>
        <li><a href="#attendre">Attendre un mail</a></li>
        <li><a href="#sdk">SDK Node.js</a></li>
        <li><a href="#erreurs">Erreurs</a></li>
    </ol>
</nav>

<section class="section prose" id="voir" aria-labelledby="voir-titre">
    <h2 id="voir-titre">Voir ses mails</h2>
    <p>
        Une <strong>organisation</strong> reçoit les mails de ses domaines (<code>*@acme.mail.mondomaine.fr</code>). Chacune de ses
        <strong>équipes</strong> y réserve un préfixe (<code>qa-*@…</code>), qu'elle découpe en <strong>listes de mails</strong> :
        des adresses (<code>qa-inscription@…</code>) ou des motifs avec un joker (<code>qa-inscription-*@…</code>).
    </p>
    <p>Le menu de gauche suit cette organisation, et le fil d'Ariane, en haut de chaque page, dit où vous êtes :</p>
    <ul>
        <li><strong>Accueil</strong> : vos organisations, vos abonnements, vos derniers mails, et le lien vers tous vos mails ;</li>
        <li>une <strong>organisation</strong>, une <strong>équipe</strong> ou une <strong>liste</strong> : leurs mails (parmi ceux que vous avez le droit de voir), puis leurs équipes, listes, membres, adresses ou jetons, en onglets. Un mail ouvert depuis une liste garde son chemin : <em>Organisation › Équipe › Liste › Mail</em> ;</li>
        <li><strong>Paramètres</strong> d'une organisation (ses administrateurs) : domaines, membres, création des équipes.</li>
    </ul>
    <p>Pour voir les mails d'une liste, ouvrez-la depuis la page de votre équipe et cliquez sur <strong>S'abonner</strong>.</p>
</section>

<section class="section prose" id="roles" aria-labelledby="roles-titre">
    <h2 id="roles-titre">Rôles</h2>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Rôle</th><th>Voit les mails</th><th>Peut aussi</th></tr></thead>
            <tbody>
                <tr><td><strong>Membre d'une équipe</strong></td><td>des listes de l'équipe auxquelles il est abonné</td><td>s'abonner aux listes, leur créer des jetons et supprimer les siens</td></tr>
                <tr><td><strong>Manager d'une équipe</strong></td><td>de tout le préfixe de l'équipe (<code>qa-*@…</code>)</td><td>créer et supprimer les listes, choisir leurs adresses, ajouter et retirer des membres, supprimer tout jeton de ses listes</td></tr>
                <tr><td><strong>Administrateur d'une organisation</strong></td><td>de tous ses domaines (<code>*@…</code>)</td><td>gérer ses membres et ses équipes, nommer les managers</td></tr>
                <tr><td><strong>Super administrateur</strong></td><td>tous</td><td>créer les organisations et leurs domaines, valider les inscriptions, gérer les comptes</td></tr>
            </tbody>
        </table>
    </div>
</section>

<section class="section prose" id="jeton" aria-labelledby="jeton-titre">
    <h2 id="jeton-titre">Créer un jeton</h2>
    <p>
        Un <strong>jeton</strong> (<code>mpt_…</code>) donne accès par l'API aux mails d'<strong>une liste</strong> : ceux dont un destinataire
        (To, Cc ou Bcc) est l'une de ses adresses, ou correspond à l'un de ses motifs, tels qu'ils sont au moment de l'appel.
    </p>
    <ol>
        <li>Ouvrez la liste (menu de gauche : votre équipe, onglet <strong>Listes</strong>), puis son onglet <strong>Jetons</strong>.</li>
        <li>Donnez un nom au jeton (projet, CI…) et créez-le. <strong>Copiez-le aussitôt</strong> : il n'est affiché qu'une fois.</li>
        <li>Envoyez-le dans l'en-tête <code>Authorization: Bearer mpt_…</code>, jamais dans l'URL.</li>
    </ol>
    <p class="inline-note"><?= $icon('info') ?><span>
        Un jeton appartient à son créateur : il est supprimé dès que celui-ci ne peut plus voir l'équipe de la liste
        (retiré de l'équipe ou de l'organisation, compte supprimé). Son créateur et les managers de l'équipe peuvent aussi le supprimer.
    </span></p>
</section>

<section class="section prose" id="routes" aria-labelledby="routes-titre">
    <h2 id="routes-titre">Routes de l'API</h2>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Requête</th><th>Réponse</th></tr></thead>
            <tbody>
                <tr><td class="nowrap"><code>GET /v1/messages</code></td><td>Les mails de la liste, du plus récent au plus ancien, en résumé (sans leur corps). Paramètres : <code>address</code> (une adresse de la liste, une adresse couverte par l'un de ses motifs, ou l'un de ses motifs tel quel), <code>limit</code> (5 par défaut, 25 au plus), <code>page</code> ou <code>offset</code>, <code>since</code>, <code>wait</code>.</td></tr>
                <tr><td class="nowrap"><code>GET /v1/messages/{id}</code></td><td>Un mail complet : texte, HTML, en-têtes, pièces jointes.</td></tr>
                <tr><td class="nowrap"><code>DELETE /v1/messages/{id}</code></td><td>Supprime ce mail (il reste dans Mailpit).</td></tr>
                <tr><td class="nowrap"><code>GET /v1/addresses</code></td><td>Les adresses et motifs de la liste, avec leur nombre de mails.</td></tr>
                <tr><td class="nowrap"><code>DELETE /v1/addresses?address=…</code></td><td>Supprime tous les mails d'une adresse (ou d'un motif) de la liste.</td></tr>
            </tbody>
        </table>
    </div>
    <p>Les 5 derniers mails d'une adresse :</p>
    <?= $code("curl -s -H 'Authorization: Bearer mpt_…' \\\n  '" . $e($api) . "/messages?address=qa-inscription@acme.mail.mondomaine.fr&amp;limit=5'") ?>
    <p>Un mail complet, avec son corps :</p>
    <?= $code("curl -s -H 'Authorization: Bearer mpt_…' '" . $e($api) . "/messages/{id}'") ?>
</section>

<section class="section prose" id="attendre" aria-labelledby="attendre-titre">
    <h2 id="attendre-titre">Attendre un mail</h2>
    <p>
        Avec <code>wait</code> (60 secondes au plus), la réponse attend qu'un mail <strong>complet</strong> corresponde aux filtres. Avec
        <code>since</code>, seuls comptent les mails arrivés après cette date : notez l'heure juste avant de déclencher l'envoi.
    </p>
    <?= $code("DEPUIS=\$(date -u +%Y-%m-%dT%H:%M:%SZ)\n# … votre application envoie le mail …\ncurl -s --max-time 70 -H 'Authorization: Bearer mpt_…' \\\n  \"" . $e($api) . "/messages?address=qa-inscription@acme.mail.mondomaine.fr&amp;since=\$DEPUIS&amp;wait=60&amp;limit=1\"") ?>
    <p>Rien n'arrive à temps : <code>200</code> au bout de <code>wait</code> secondes, avec <code>"count": 0</code>.</p>
</section>

<section class="section prose" id="sdk" aria-labelledby="sdk-titre">
    <h2 id="sdk-titre">SDK Node.js</h2>
    <p>Pour les tests de bout en bout en TypeScript : <code>npm install @gutilab/amnesic-mail</code>.</p>
    <?= $code("import { AmnesicMailClient, extractCode } from '@gutilab/amnesic-mail';\n\nconst mail = new AmnesicMailClient({ baseUrl: '" . $e($origin . $url('')) . "', token: process.env.AMNESIC_MAIL_TOKEN! });\nconst address = 'qa-inscription@acme.mail.mondomaine.fr';\nconst since = await mail.checkpoint({ address }); // repère, AVANT l'envoi\nawait inscrire(address);\nconst message = await mail.waitForMessage({ address, since });\nconst code = extractCode(message);") ?>
</section>

<section class="section prose" id="erreurs" aria-labelledby="erreurs-titre">
    <h2 id="erreurs-titre">Erreurs</h2>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Code</th><th>Cause</th></tr></thead>
            <tbody>
                <tr><td><code>401</code></td><td>Jeton absent, inconnu ou supprimé.</td></tr>
                <tr><td><code>403</code></td><td><code>address</code> n'est ni une adresse de la liste du jeton, ni couverte par l'un de ses motifs, ni l'un de ses motifs.</td></tr>
                <tr><td><code>404</code></td><td>Mail inconnu, ou reçu par aucune adresse de la liste.</td></tr>
                <tr><td><code>400</code></td><td>Paramètre invalide (<code>limit</code>, <code>since</code>, <code>wait</code>…).</td></tr>
            </tbody>
        </table>
    </div>
    <p>Les mails ne sont gardés que quelques jours : l'API les supprime automatiquement.</p>
</section>
