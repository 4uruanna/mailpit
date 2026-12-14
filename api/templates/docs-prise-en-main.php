<?php
/**
 * Documentation, chapitre « Prise en main » (dans le cadre de docs-chapter.php).
 *
 * @var callable $e
 * @var callable $icon
 * @var callable $code
 * @var callable $doc
 */
?>
<section class="section prose" id="principe" aria-labelledby="principe-titre">
    <h2 id="principe-titre">Le principe</h2>
    <p>
        Une <strong>organisation</strong> reçoit les mails de ses domaines (<code>*@acme.mail.mondomaine.fr</code>). Chacune de ses
        <strong>équipes</strong> y réserve un préfixe (<code>qa-*@…</code>), qu'elle découpe en <strong>listes de mails</strong> :
        des adresses (<code>qa-inscription@…</code>) ou des motifs avec un joker (<code>qa-inscription-*@…</code>).
    </p>
    <?= $code("organisation « Acme »            *@acme.mail.mondomaine.fr\n └─ équipe « QA »                qa-*@acme.mail.mondomaine.fr\n     ├─ liste « Inscriptions »   qa-inscription@…, qa-inscription-*@…\n     └─ liste « Factures »       qa-facture@…") ?>
    <p>
        Vous voyez les mails que vos rôles vous ouvrent : ceux des listes auxquelles vous êtes abonné, tout le préfixe de l'équipe
        si vous en êtes manager, tous les domaines de l'organisation si vous l'administrez. Voir <a href="<?= $e($doc('roles')) ?>">Rôles et droits</a>.
    </p>
    <p class="inline-note"><?= $icon('clock') ?><span>Les mails ne sont gardés que quelques jours : l'API les supprime automatiquement. Ne vous en servez pas comme archive.</span></p>
</section>

<section class="section prose" id="navigation" aria-labelledby="navigation-titre">
    <h2 id="navigation-titre">Se repérer</h2>
    <p>Le <strong>menu de gauche</strong> suit l'organisation de vos adresses :</p>
    <ul>
        <li><strong>Accueil</strong> : vos organisations, vos abonnements, vos derniers mails, et le lien vers tous vos mails ;</li>
        <li>une section par <strong>organisation</strong> dont vous êtes membre : ses équipes (les vôtres, ou toutes si vous l'administrez), et ses <strong>Paramètres</strong> pour ses administrateurs ;</li>
        <li><strong>Documentation</strong> : ce sommaire et ses chapitres ;</li>
        <li><strong>Administration</strong> (super administrateurs) : toutes les organisations, les comptes et le statut du relais.</li>
    </ul>
    <p>
        Le <strong>fil d'Ariane</strong>, en haut de chaque page, dit où vous êtes, et chaque étape est cliquable :
        <em>Acme › QA › Inscriptions › Sujet du mail</em>. Un mail ouvert depuis une liste garde ce chemin, et sa suppression y ramène.
    </p>
    <p>Chaque page est découpée en <strong>onglets</strong>, dont le premier montre ses mails (parmi ceux que vous avez le droit de voir) :</p>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Page</th><th>Onglets</th></tr></thead>
            <tbody>
                <tr><td><strong>Organisation</strong></td><td>Mails, Équipes</td></tr>
                <tr><td><strong>Paramètres</strong> d'une organisation</td><td>Domaines, Membres, Équipes (ses administrateurs)</td></tr>
                <tr><td><strong>Équipe</strong></td><td>Mails, Listes, Membres, et Paramètres pour les administrateurs de l'organisation</td></tr>
                <tr><td><strong>Liste</strong></td><td>Mails, Adresses, Jetons</td></tr>
                <tr><td><strong>Mail</strong></td><td>Mail, Pièces jointes, En-têtes</td></tr>
            </tbody>
        </table>
    </div>
</section>

<section class="section prose" id="abonnement" aria-labelledby="abonnement-titre">
    <h2 id="abonnement-titre">S'abonner à une liste</h2>
    <ol>
        <li>Ouvrez votre équipe dans le menu de gauche, puis son onglet <strong>Listes</strong>.</li>
        <li>Cliquez sur <strong>S'abonner</strong> en face de la liste qui vous concerne.</li>
        <li>Ses mails apparaissent aussitôt sur la page de la liste, de l'équipe, de l'organisation et dans <strong>Tous les mails</strong>, y compris ceux déjà reçus.</li>
    </ol>
    <p class="inline-note"><?= $icon('info') ?><span>
        Seuls les membres de l'équipe s'abonnent à ses listes. Vous n'êtes dans aucune équipe ? Demandez à son manager, ou à un administrateur
        de l'organisation, de vous y ajouter. Un manager n'a pas besoin de s'abonner : il voit déjà tout le préfixe de l'équipe.
    </span></p>
</section>

<section class="section prose" id="lire" aria-labelledby="lire-titre">
    <h2 id="lire-titre">Lire et supprimer un mail</h2>
    <p>Cliquez sur la date ou le sujet d'un mail. Il s'ouvre en trois onglets :</p>
    <ul>
        <li><strong>Mail</strong> : expéditeur, destinataires, dates, puis la version HTML, dans un cadre isolé où aucun script ne s'exécute ; les images distantes y sont bloquées tant que vous ne cliquez pas sur <strong>Afficher les images distantes</strong>. Le bouton <strong>Texte</strong> affiche la version texte ;</li>
        <li><strong>Pièces jointes</strong> : chaque pièce, à télécharger ;</li>
        <li><strong>En-têtes</strong> : tous les en-têtes du mail, dans l'ordre.</li>
    </ul>
    <p>
        Au-dessus de la liste des mails, deux filtres : les <strong>adresses</strong> destinataires (une ou plusieurs) et l'<strong>ordre</strong>.
        Ils sont dans l'URL : la liste filtrée peut être mise en favori. Beaucoup d'adresses ? Tapez une partie de celle que vous cherchez
        dans <strong>Rechercher une adresse</strong>, en haut de la liste déroulante.
    </p>
    <p>
        La liste se met à jour toute seule toutes les 5 secondes : un mail envoyé par vos tests y apparaît sans recharger la page.
        Les mails que vous avez cochés le restent.
    </p>
    <p>
        Pour <strong>supprimer</strong>, cochez des mails puis <strong>Supprimer la sélection</strong>, ou ouvrez un mail et cliquez sur
        <strong>Supprimer ce mail</strong>. Un mail est le même pour tous ceux qui le voient : le supprimer l'efface pour tout le monde
        (il reste dans Mailpit).
    </p>
</section>
