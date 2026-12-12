<?php
/**
 * Documentation, chapitre « Rôles et droits » (dans le cadre de docs-chapter.php).
 *
 * @var callable $e
 * @var callable $icon
 * @var callable $doc
 */

// Qui fait quoi : [action, membre d'équipe, manager, administrateur d'organisation, super administrateur].
// true : oui ; false : non ; texte : oui, avec cette précision.
$actions = [
    ['Créer un jeton pour une liste de l\'équipe, supprimer les siens', true, true, true, true],
    ['Créer et supprimer les listes, choisir leurs adresses et leurs motifs', false, true, true, true],
    ['Supprimer n\'importe quel jeton d\'une liste de l\'équipe', false, true, true, true],
    ['Ajouter et retirer des membres de l\'équipe', false, 'simples membres', true, true],
    ['Nommer et retirer les managers d\'une équipe', false, false, true, true],
    ['Créer, renommer et supprimer les équipes', false, false, true, true],
    ['Ajouter et retirer des membres de l\'organisation, changer leur rôle', false, false, true, true],
    ['Donner et retirer des domaines, créer et supprimer les organisations', false, false, false, true],
    ['Valider les inscriptions, gérer les comptes', false, false, false, true],
];
$cell = static fn (bool|string $value): string => match (true) {
    $value === true  => $icon('check', 'yes') . '<span class="visually-hidden">oui</span>',
    $value === false => '<span class="muted" aria-label="non">—</span>',
    default          => $icon('check', 'yes') . ' <span class="muted">' . $e($value) . '</span>',
};
?>
<section class="section prose" id="roles" aria-labelledby="roles-titre">
    <h2 id="roles-titre">Les quatre rôles</h2>
    <p>
        Un compte peut appartenir à plusieurs organisations, et à plusieurs équipes, avec un rôle différent dans chacune.
        Chaque rôle peut aussi tout ce que peuvent les rôles qui le précèdent dans ce tableau.
    </p>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Rôle</th><th>Voit les mails</th><th>Attribué par</th></tr></thead>
            <tbody>
                <tr><td><strong>Membre d'une équipe</strong></td><td>des listes de l'équipe auxquelles il est abonné</td><td>un manager de l'équipe</td></tr>
                <tr><td><strong>Manager d'une équipe</strong></td><td>de tout le préfixe de l'équipe (<code>qa-*@…</code>)</td><td>un administrateur de l'organisation</td></tr>
                <tr><td><strong>Administrateur d'une organisation</strong></td><td>de tous ses domaines (<code>*@…</code>)</td><td>un super administrateur, ou un autre administrateur de l'organisation</td></tr>
                <tr><td><strong>Super administrateur</strong></td><td>tous</td><td>un autre super administrateur</td></tr>
            </tbody>
        </table>
    </div>
    <p>Un simple membre d'une organisation, qui n'est dans aucune de ses équipes, ne voit aucun de ses mails.</p>
</section>

<section class="section prose" id="actions" aria-labelledby="actions-titre">
    <h2 id="actions-titre">Qui fait quoi</h2>
    <div class="table-wrap">
        <table class="doc-matrix">
            <thead><tr><th>Action</th><th>Membre</th><th>Manager</th><th>Administrateur de l'organisation</th><th>Super administrateur</th></tr></thead>
            <tbody>
                <?php foreach ($actions as [$action, $member, $manager, $admin, $super]): ?>
                <tr><td><?= $e($action) ?></td><td><?= $cell($member) ?></td><td><?= $cell($manager) ?></td><td><?= $cell($admin) ?></td><td><?= $cell($super) ?></td></tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="inline-note"><?= $icon('info') ?><span>
        S'abonner à une liste est réservé aux membres de son équipe, quel que soit leur rôle ailleurs. Les gestes des administrateurs
        sont détaillés dans <a href="<?= $e($doc('organisations')) ?>">Organisations et équipes</a>.
    </span></p>
</section>

<section class="section prose" id="fermees" aria-labelledby="fermees-titre">
    <h2 id="fermees-titre">Pages fermées</h2>
    <ul>
        <li>Une organisation, une équipe ou une liste que vous ne voyez pas répond <strong>Page introuvable</strong> (<code>404</code>), comme si elle n'existait pas.</li>
        <li>Une action au-dessus de votre rôle répond <strong>Accès refusé</strong> (<code>403</code>).</li>
        <li>Un administrateur d'organisation ne peut ni se retirer lui-même, ni changer son propre rôle : il reste toujours quelqu'un pour la gérer.</li>
        <li>Un changement de rôle vaut dès la page suivante, sans vous reconnecter.</li>
    </ul>
</section>
