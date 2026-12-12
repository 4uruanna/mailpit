<?php
/**
 * Documentation, chapitre « Organisations et équipes » (dans le cadre de docs-chapter.php) : les gestes
 * des administrateurs d'organisation et des managers d'équipe.
 *
 * @var callable $e
 * @var callable $url
 * @var callable $icon
 * @var callable $code
 * @var callable $doc
 */

use App\Mailpit\Prefix;
use App\Persistence\OrganizationRepository;
use App\Persistence\TeamRepository;
?>
<section class="section prose" id="parametres" aria-labelledby="parametres-titre">
    <h2 id="parametres-titre">Paramètres d'une organisation</h2>
    <p>
        Les <strong>Paramètres</strong> d'une organisation sont dans le menu de gauche, sous son nom, pour ses administrateurs et les
        super administrateurs. Ils ont trois onglets :
    </p>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Onglet</th><th>Contenu</th></tr></thead>
            <tbody>
                <tr><td><strong>Domaines</strong></td><td>Les domaines dont l'organisation reçoit tous les mails. Seul un super administrateur en ajoute ou en retire : <?= $e(OrganizationRepository::MAX_DOMAINS) ?> au plus, et toujours au moins un.</td></tr>
                <tr><td><strong>Membres</strong></td><td>Les comptes de l'organisation, leur rôle (administrateur ou membre) et leur nombre d'équipes.</td></tr>
                <tr><td><strong>Équipes</strong></td><td>Ses équipes et leur préfixe, la création d'une équipe, et le lien <strong>Renommer</strong> de chacune.</td></tr>
            </tbody>
        </table>
    </div>
    <p class="inline-note"><?= $icon('info') ?><span>
        Un domaine ajouté dans le Dashboard ne fait que répartir les mails que reçoit déjà l'API : ses mails doivent aussi arriver
        jusqu'à Mailpit (enregistrement MX, destinataires acceptés). Demandez-le à l'administrateur du serveur.
    </span></p>
</section>

<section class="section prose" id="membres" aria-labelledby="membres-titre">
    <h2 id="membres-titre">Ajouter des membres</h2>
    <ol>
        <li>La personne crée son compte (<a href="<?= $e($url('/v1/app/signup')) ?>">page d'inscription</a>), puis un super administrateur le valide.</li>
        <li>Dans l'onglet <strong>Membres</strong> des paramètres, saisissez son identifiant exact, choisissez son rôle, puis <strong>Ajouter</strong>.</li>
        <li>Ajoutez-la ensuite à une équipe (onglet <strong>Membres</strong> de l'équipe) : sans équipe, un simple membre ne voit aucun mail.</li>
    </ol>
    <p>
        Retirer un membre de l'organisation le retire aussi de ses équipes et de leurs listes, et supprime les jetons qu'il a créés
        pour ces listes. Son compte reste.
    </p>
</section>

<section class="section prose" id="equipes" aria-labelledby="equipes-titre">
    <h2 id="equipes-titre">Créer une équipe</h2>
    <p>
        Dans l'onglet <strong>Équipes</strong> des paramètres, donnez à l'équipe un nom et un <strong>préfixe</strong> : toutes les adresses
        qui commencent par lui sont les siennes, sur chaque domaine de l'organisation.
    </p>
    <?= $code("préfixe qa-   →   qa-*@acme.mail.mondomaine.fr   (qa-inscription@…, qa-facture@…)") ?>
    <ul>
        <li>Le préfixe : <?= $e(Prefix::RULE) ?>.</li>
        <li>Terminez-le par un séparateur (<code>-</code>, <code>.</code>) : sans lui, <code>qa</code> couvrirait aussi <code>qatar@…</code>.</li>
        <li>Deux équipes d'une organisation n'ont jamais de préfixes qui se recouvrent : <code>qa-</code> interdit <code>qa</code>, <code>q</code> et <code>qa-web-</code> aux autres.</li>
        <li>Le préfixe est <strong>définitif</strong> ; le nom, lui, se change ensuite.</li>
    </ul>
    <p>Vous arrivez ensuite sur la page de l'équipe : nommez son manager dans son onglet <strong>Membres</strong>.</p>
</section>

<section class="section prose" id="renommer" aria-labelledby="renommer-titre">
    <h2 id="renommer-titre">Renommer ou supprimer une équipe</h2>
    <p>Réservé aux administrateurs de l'organisation et aux super administrateurs.</p>
    <ol>
        <li>Ouvrez l'équipe, puis son onglet <strong>Paramètres</strong> (ou cliquez sur <strong>Renommer</strong> en face d'elle, dans l'onglet <strong>Équipes</strong> des paramètres de l'organisation).</li>
        <li>Changez son nom (<?= $e(TeamRepository::NAME_MAX_LENGTH) ?> caractères au plus), puis <strong>Renommer</strong>.</li>
    </ol>
    <p>
        Le nouveau nom apparaît aussitôt partout : menu de gauche, fil d'Ariane, pages de l'organisation. Le préfixe, les adresses, les
        listes, leurs abonnés et leurs jetons ne changent pas. Deux équipes d'une organisation ne portent jamais le même nom, sans
        tenir compte des majuscules ni des accents.
    </p>
    <p>
        <strong>Supprimer l'équipe</strong>, en haut de sa page, supprime aussi ses listes, leurs abonnements et leurs jetons ; ses mails
        restent, et son préfixe redevient libre.
    </p>
</section>

<section class="section prose" id="listes" aria-labelledby="listes-titre">
    <h2 id="listes-titre">Listes, adresses et motifs</h2>
    <p>Les listes se gèrent par les <strong>managers</strong> de l'équipe (et les administrateurs de l'organisation) :</p>
    <ol>
        <li>Onglet <strong>Listes</strong> de l'équipe : donnez un nom à la nouvelle liste, puis <strong>Créer</strong>.</li>
        <li>Onglet <strong>Adresses</strong> de la liste : ajoutez des adresses ou des motifs, toujours dans l'espace de l'équipe.</li>
        <li>Les membres de l'équipe s'y abonnent, et créent des jetons pour elle (<a href="<?= $e($doc('jetons')) ?>">Jetons d'API</a>).</li>
    </ol>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Entrée</th><th>Exemple</th><th>Couvre</th></tr></thead>
            <tbody>
                <tr><td>Adresse</td><td><code>qa-inscription@acme.mail.mondomaine.fr</code></td><td>cette adresse</td></tr>
                <tr><td>Motif</td><td><code>qa-inscription-*@acme.mail.mondomaine.fr</code></td><td>toutes les adresses qui commencent par <code>qa-inscription-</code> : une adresse neuve par test, sans toucher à la liste</td></tr>
            </tbody>
        </table>
    </div>
    <p>
        Un motif a un seul joker <code>*</code>, avant le <code>@</code>. Une liste contient <?= $e(TeamRepository::MAX_LIST_ADDRESSES) ?> adresses et motifs
        au plus. Une adresse ajoutée est ouverte aussitôt à ses abonnés et à ses jetons ; une adresse retirée leur est fermée.
    </p>
</section>
