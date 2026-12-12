<?php
/**
 * Documentation, chapitre « SDK Node.js » (dans le cadre de docs-chapter.php).
 *
 * @var string $origin début des URL de l'API vues par le client
 * @var callable $e
 * @var callable $url
 * @var callable $icon
 * @var callable $code
 * @var callable $doc
 */

$baseUrl = $origin . $url('');
$npm = 'https://www.npmjs.com/package/amnesic-mail-sdk';
?>
<section class="section prose" id="installation" aria-labelledby="installation-titre">
    <h2 id="installation-titre">Installation</h2>
    <p>Le SDK <a href="<?= $e($npm) ?>" target="_blank" rel="noopener"><code>amnesic-mail-sdk</code></a>, publié sur npm, appelle l'API pour vos tests de bout en bout en TypeScript (Playwright, Vitest, Jest…). Node.js 22 ou plus.</p>
    <?= $code('npm install --save-dev amnesic-mail-sdk') ?>
    <?= $code("import { AmnesicMailClient } from 'amnesic-mail-sdk';\n\nconst mail = new AmnesicMailClient({\n  baseUrl: '" . $e($baseUrl) . "', // sans /v1\n  token: process.env.AMNESIC_MAIL_TOKEN!,  // un jeton de liste\n});") ?>
    <p>Le jeton est un <a href="<?= $e($doc('jetons')) ?>">jeton de liste</a>, à garder dans une variable d'environnement : le SDK ne l'envoie que dans l'en-tête, et ne l'écrit dans aucun message d'erreur.</p>
</section>

<section class="section prose" id="attendre" aria-labelledby="attendre-titre">
    <h2 id="attendre-titre">Attendre un mail</h2>
    <p>Le scénario type : <strong>noter un repère</strong>, <strong>déclencher l'envoi</strong>, <strong>attendre</strong>.</p>
    <?= $code("const address = 'qa-inscription@acme.mail.mondomaine.fr';\nconst since = await mail.checkpoint({ address }); // repère, AVANT l'envoi\nawait inscrire(address);\nconst message = await mail.waitForMessage({ address, since, timeout: 90_000 });") ?>
    <ul>
        <li><code>checkpoint()</code> renvoie la date du dernier mail de l'adresse, à l'heure du serveur Mailpit : plus sûr que <code>new Date()</code> si les horloges diffèrent.</li>
        <li><code>waitForMessage()</code> renvoie le prochain mail <strong>complet</strong>, en entier (texte, HTML, en-têtes), et enchaîne les attentes au-delà de 60 secondes. Rien à temps : <code>WaitTimeoutError</code>.</li>
        <li>Option <code>filter</code> : ne retenir que certains mails, d'après leur résumé (<code>(m) =&gt; m.subject.includes('Bienvenue')</code>). Tant que des mails écartés sont là, l'API répond sans attendre : le SDK vérifie alors une fois par seconde au plus (option <code>pollInterval</code>, 1000 ms au moins).</li>
    </ul>
</section>

<section class="section prose" id="extraire" aria-labelledby="extraire-titre">
    <h2 id="extraire-titre">Extraire un code ou un lien</h2>
    <p>Des fonctions sans requête, qui prennent un mail complet (ou un texte) :</p>
    <?= $code("import { extractCode, extractLink, extractLinks } from 'amnesic-mail-sdk';\n\nextractCode(message);                                   // premier nombre de 6 chiffres, ou null\nextractCode(message, { length: 4 });                    // un code à 4 chiffres\nextractLinks(message, { filter: '/reset-password' });   // les liens qui contiennent ce texte\nextractLink(message, { filter: /\\/confirmer\\?token=/ }); // le premier qui correspond, ou null") ?>
</section>

<section class="section prose" id="methodes" aria-labelledby="methodes-titre">
    <h2 id="methodes-titre">Les méthodes</h2>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Méthode</th><th>Route</th></tr></thead>
            <tbody>
                <tr><td><code>listMessages(options?)</code></td><td><code>GET /v1/messages</code> : une page de résumés</td></tr>
                <tr><td><code>iterateMessages(options?)</code></td><td><code>GET /v1/messages</code>, page après page (<code>for await</code>)</td></tr>
                <tr><td><code>getMessage(id)</code></td><td><code>GET /v1/messages/{id}</code> : le mail complet</td></tr>
                <tr><td><code>deleteMessage(id)</code></td><td><code>DELETE /v1/messages/{id}</code></td></tr>
                <tr><td><code>listAddresses()</code></td><td><code>GET /v1/addresses</code></td></tr>
                <tr><td><code>deleteAddressMessages(address)</code></td><td><code>DELETE /v1/addresses?address=…</code></td></tr>
                <tr><td><code>checkpoint(options?)</code></td><td><code>GET /v1/messages?limit=1</code> : date du dernier mail</td></tr>
                <tr><td><code>waitForMessage(options?)</code></td><td><code>GET /v1/messages?wait=…</code>, puis <code>GET /v1/messages/{id}</code></td></tr>
            </tbody>
        </table>
    </div>
    <p>Les erreurs de l'API deviennent des <code>ApiError</code> (avec <code>status</code>) ; les erreurs réseau, les <code>429</code> (<a href="<?= $e($doc('jetons', 'limite')) ?>">limite de requêtes</a>, après le délai de <code>Retry-After</code>) et les <code>5xx</code> sont relancées deux fois avant d'échouer.</p>
    <p>Le détail (options, objets renvoyés, erreurs, exemple Playwright) est sur la <a href="<?= $e($npm) ?>" target="_blank" rel="noopener">page npm du paquet</a>.</p>
</section>
