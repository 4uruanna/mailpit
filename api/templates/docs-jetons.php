<?php
/**
 * Documentation, chapitre « Jetons d'API » (dans le cadre de docs-chapter.php).
 *
 * @var string $api URL de l'API, jusqu'à /v1
 * @var callable $e
 * @var callable $icon
 * @var callable $code
 * @var callable $doc
 */

use App\Persistence\TokenRepository;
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
    <p>
        Chaque jeton a droit à <strong><?= $e(TokenRepository::RATE_LIMIT) ?> requêtes par minute</strong>, en « seau » : il peut en enchaîner
        <?= $e(TokenRepository::RATE_LIMIT) ?> d'affilée, puis il en regagne <?= $e(TokenRepository::RATE_LIMIT / 60) ?> par seconde.
        Une vérification par seconde, comme le fait le <a href="<?= $e($doc('sdk')) ?>">SDK</a>, n'en utilise que la moitié.
    </p>
    <p>Au-delà, l'API répond <code>429</code>, sans rien faire, avec l'en-tête <code>Retry-After</code> : le nombre de secondes à attendre avant de réessayer.</p>
    <?= $code($e('{"error": "trop de requêtes : ' . TokenRepository::RATE_LIMIT . ' par minute au plus pour un jeton, réessayez dans 1 s"}')) ?>
    <ul>
        <li>Une requête refusée ne compte pas : réessayer après <code>Retry-After</code> suffit. Le SDK le fait seul.</li>
        <li>Une attente (<code>wait=60</code>) ne compte qu'une requête, quelle que soit sa durée : préférez-la à une boucle.</li>
        <li>Chaque jeton a sa propre limite : pour beaucoup de tests en parallèle, donnez un jeton à chaque projet.</li>
    </ul>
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
