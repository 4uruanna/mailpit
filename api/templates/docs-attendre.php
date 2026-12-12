<?php
/**
 * Documentation, chapitre « Attendre un mail » (dans le cadre de docs-chapter.php).
 *
 * @var string $api URL de l'API, jusqu'à /v1
 * @var callable $e
 * @var callable $icon
 * @var callable $code
 * @var callable $doc
 * @var int $rateLimit requêtes par jeton toutes les 2 minutes (tokens.rate_limit), 0 = sans limite
 */
?>
<section class="section prose" id="wait" aria-labelledby="wait-titre">
    <h2 id="wait-titre">Les paramètres wait et since</h2>
    <p>
        Inutile d'interroger l'API en boucle : avec <code>wait</code> (en secondes, 60 au plus), la réponse à <code>GET /v1/messages</code>
        <strong>attend</strong> qu'un mail <strong>complet</strong> (pièces jointes comprises) corresponde aux filtres. Avec <code>since</code>,
        seuls comptent les mails arrivés après cette date : c'est ce qui permet d'attendre un <strong>nouveau</strong> mail.
    </p>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Cas</th><th>Réponse</th></tr></thead>
            <tbody>
                <tr><td>Un mail est déjà là, ou arrive pendant l'attente</td><td><code>200</code> dès qu'il est là (l'API vérifie chaque seconde), avec le mail dans <code>messages</code> et la durée de l'attente dans <code>waited_ms</code>.</td></tr>
                <tr><td>Rien n'arrive à temps</td><td><code>200</code> au bout de <code>wait</code> secondes, avec <code>"count": 0</code>.</td></tr>
                <tr><td>Paramètre invalide, adresse hors de la liste</td><td><code>400</code> ou <code>403</code> tout de suite, sans attendre.</td></tr>
            </tbody>
        </table>
    </div>
</section>

<section class="section prose" id="exemple" aria-labelledby="exemple-titre">
    <h2 id="exemple-titre">Exemple complet</h2>
    <p>Noter l'heure, déclencher l'envoi, attendre le mail, puis le lire en entier :</p>
    <?= $code("ADRESSE='qa-inscription@acme.mail.mondomaine.fr'\n\n# 1. Noter l'heure (UTC), juste AVANT l'envoi\nDEPUIS=\$(date -u +%Y-%m-%dT%H:%M:%SZ)\n\n# 2. Votre application envoie le mail (formulaire, appel d'API…)\n\n# 3. Attendre le mail, 60 s au plus (--max-time : un peu plus que wait)\ncurl -s --max-time 70 -H \"Authorization: Bearer \$AMNESIC_MAIL_TOKEN\" \\\n  \"" . $e($api) . "/messages?address=\$ADRESSE&amp;since=\$DEPUIS&amp;wait=60&amp;limit=1\"\n\n# 4. Le lire en entier, avec l'« id » de la réponse\ncurl -s -H \"Authorization: Bearer \$AMNESIC_MAIL_TOKEN\" \"" . $e($api) . "/messages/{id}\"") ?>
    <p>En Node.js, le <a href="<?= $e($doc('sdk')) ?>">SDK</a> fait tout cela en une ligne, et attend au-delà de 60 secondes si besoin.</p>
</section>

<section class="section prose" id="conseils" aria-labelledby="conseils-titre">
    <h2 id="conseils-titre">Conseils</h2>
    <ul>
        <li><strong>Une adresse neuve par test.</strong> Avec un motif dans la liste (<code>qa-test-*@…</code>), chaque test envoie à sa propre adresse (<code>qa-test-7f3a9c@…</code>) et ne voit jamais le mail d'un autre.</li>
        <li><strong>Notez <code>since</code> avant l'envoi</strong>, jamais après : un mail rapide arriverait avant le repère, et serait ignoré.</li>
        <li><strong>Horloges décalées.</strong> <code>since</code> est comparé à l'heure du serveur Mailpit. Dans le doute, prenez comme repère le <code>created_at</code> du dernier mail de l'adresse (<code>limit=1</code>), avant l'envoi.</li>
        <li><strong>Plusieurs mails ?</strong> Pour attendre le suivant, passez en <code>since</code> le <code>created_at</code> du dernier mail lu.</li>
        <li><strong>Dans une URL, un <code>+</code> devient une espace</strong> : écrivez le fuseau <code>Z</code> (UTC) ou <code>%2B01:00</code>.</li>
        <li><strong>Pas plus d'une vérification par seconde.</strong> Si l'API répond sans attendre (mails déjà là, mais pas celui que vous cherchez), patientez une seconde avant de redemander<?php if ($rateLimit > 0): ?> : chaque jeton a une <a href="<?= $e($doc('jetons', 'limite')) ?>">limite de requêtes</a>. Une attente ne compte qu'une requête<?php endif; ?>.</li>
        <li>Chaque attente occupe le serveur : évitez d'en lancer des dizaines en parallèle.</li>
    </ul>
</section>
