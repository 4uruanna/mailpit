<?php
/**
 * Documentation, chapitre « Jetons d'API » (dans le cadre de docs-chapter.php).
 *
 * @var string $api URL de l'API, jusqu'à /v1
 * @var callable $e
 * @var callable $icon
 * @var callable $code
 * @var callable $doc
 * @var int $rateLimit requêtes par jeton toutes les 2 minutes (tokens.rate_limit), 0 = sans limite
 */

use App\Persistence\TokenRepository;

// Les seaux de tous les jetons sont remplis ensemble, toutes les … minutes (2).
$minutes = intdiv(TokenRepository::REFILL_PERIOD, 60);
?>
<section class="section prose" id="creer" aria-labelledby="creer-titre">
    <h2 id="creer-titre">Créer un jeton</h2>
    <p>
        Un <strong>jeton</strong> (<code>mpt_…</code>) donne accès par l'API aux mails d'<strong>une liste</strong> : ceux dont un destinataire
        (To, Cc ou Bcc) est l'une de ses adresses, ou correspond à l'un de ses motifs, tels qu'ils sont au moment de l'appel.
    </p>
    <ol>
        <li>Ouvrez la liste (menu de gauche : votre équipe, onglet <strong>Listes</strong>), puis son onglet <strong>Jetons</strong>.</li>
        <li>Donnez un nom au jeton (projet, CI…) et créez-le. <strong>Copiez-le aussitôt</strong> : il n'est affiché qu'une fois.</li>
        <li>Rangez-le hors du code : variable d'environnement, ou gestionnaire de secrets de votre CI.</li>
    </ol>
    <p>Tout compte qui voit l'équipe peut créer un jeton pour l'une de ses listes : ses membres, les administrateurs de l'organisation, les super administrateurs.</p>
</section>

<section class="section prose" id="utiliser" aria-labelledby="utiliser-titre">
    <h2 id="utiliser-titre">L'envoyer à l'API</h2>
    <p>Envoyez-le dans l'en-tête <code>Authorization: Bearer mpt_…</code>, <strong>jamais dans l'URL</strong> : il y serait refusé, et finirait dans les journaux des serveurs.</p>
    <p>Pour vérifier un jeton, demandez les adresses de sa liste :</p>
    <?= $code("export AMNESIC_MAIL_TOKEN='mpt_…'\ncurl -s -H \"Authorization: Bearer \$AMNESIC_MAIL_TOKEN\" '" . $e($api) . "/addresses'") ?>
    <?= $code($e("{\n  \"count\": 2,\n  \"addresses\": [\n    {\"address\": \"qa-inscription@acme.mail.mondomaine.fr\", \"messages\": 3, \"pattern\": false},\n    {\"address\": \"qa-inscription-*@acme.mail.mondomaine.fr\", \"messages\": 5, \"pattern\": true}\n  ]\n}")) ?>
    <p>Les routes de l'API sont détaillées dans <a href="<?= $e($doc('api')) ?>">Routes de l'API</a>.</p>
</section>

<section class="section prose" id="limite" aria-labelledby="limite-titre">
    <h2 id="limite-titre">Limite de requêtes</h2>
    <?php if ($rateLimit === 0): ?>
    <p>
        Cette instance ne limite pas le nombre de requêtes d'un jeton. Restez raisonnable : une vérification par seconde au plus,
        et une attente (<code>wait</code>) plutôt qu'une boucle.
    </p>
    <?php else: ?>
    <p>
        Chaque jeton a droit à <strong><?= $e($rateLimit) ?> requêtes toutes les <?= $e($minutes) ?> minutes</strong>, en « seau ».
        Toutes les <?= $e($minutes) ?> minutes, les seaux de tous les jetons repartent pleins, en même temps : ce qui n'a pas servi ne se reporte pas.
        <?php if ($rateLimit > TokenRepository::REFILL_PERIOD): ?>
        Une vérification par seconde, le rythme du <a href="<?= $e($doc('sdk')) ?>">SDK</a> quand l'API ne peut pas attendre, reste sous cette limite.
        <?php else: ?>
        Une vérification par seconde, le rythme du <a href="<?= $e($doc('sdk')) ?>">SDK</a> quand l'API ne peut pas attendre, peut l'atteindre : il attend alors le délai de <code>Retry-After</code>.
        <?php endif; ?>
    </p>
    <p>
        Seau vide, l'API répond <code>429</code>, sans rien faire, avec l'en-tête <code>Retry-After</code> : le nombre de secondes jusqu'à
        la prochaine recharge (<?= $e($minutes) ?> minutes au plus).
    </p>
    <?= $code($e('{"error": "trop de requêtes : ' . $rateLimit . ' toutes les ' . $minutes . ' minutes au plus pour un jeton, réessayez dans 37 s"}')) ?>
    <ul>
        <li>Une requête refusée ne compte pas : réessayer après <code>Retry-After</code> suffit. Le SDK le fait seul.</li>
        <li>Une attente (<code>wait=60</code>) ne compte qu'une requête, quelle que soit sa durée : préférez-la à une boucle.</li>
        <li>Chaque jeton a sa propre limite : pour beaucoup de tests en parallèle, donnez un jeton à chaque projet.</li>
    </ul>
    <?php endif; ?>
</section>

<section class="section prose" id="duree" aria-labelledby="duree-titre">
    <h2 id="duree-titre">Durée de vie</h2>
    <ul>
        <li>Un jeton n'expire pas : il vit jusqu'à sa suppression.</li>
        <li>Son créateur, les managers de l'équipe et les administrateurs de l'organisation peuvent le supprimer, dans l'onglet <strong>Jetons</strong> de la liste, où figure aussi sa dernière utilisation. Il est aussi supprimé avec sa liste.</li>
        <li>Il <strong>suit son créateur</strong> : il est supprimé dès que celui-ci ne voit plus l'équipe (retiré de l'équipe ou de l'organisation, rétrogradé, compte supprimé).</li>
        <li>Un jeton supprimé est refusé (<code>401</code>) dès l'appel suivant.</li>
    </ul>
    <p class="inline-note"><?= $icon('info') ?><span>
        Pour une CI, faites créer le jeton par un compte qui restera dans l'équipe. Jeton perdu : supprimez-le et créez-en un autre,
        seule son empreinte est gardée.
    </span></p>
</section>
