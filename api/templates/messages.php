<?php
/**
 * Page « Mails » : tous les mails que voit le compte (liste : gabarit mailbox).
 *
 * @var array<string, mixed> $mailbox variables de mailbox.php (MessagesController::mailbox())
 * @var App\Auth\MailScope $scope ce que le compte voit : tout (super administrateur), ou des adresses et des motifs
 * @var callable $e
 * @var callable $url
 * @var callable $partial
 */
?>
<div class="page-head">
    <div>
        <h1>Mails</h1>
        <p class="page-desc">
        <?php if ($scope->isAll()): ?>
            Tous les mails reçus par Mailpit et transmis par le relais.
        <?php elseif ($scope->isEmpty()): ?>
            Aucun mail à afficher pour l'instant : abonnez-vous à une liste de l'une de vos équipes (menu de gauche)
            pour voir ses mails ici. Si vous n'avez encore aucune équipe, demandez à un administrateur de votre organisation de vous y ajouter.
        <?php elseif ($scope->patterns === []): ?>
            Les mails reçus par les adresses des listes auxquelles vous êtes abonné, dans toutes vos équipes.
        <?php else: ?>
            Les mails reçus par les adresses de vos listes, et tous ceux que couvrent ces motifs :
            <?php foreach ($scope->patterns as $i => $pattern): ?><?= $i > 0 ? ', ' : '' ?><code><?= $e($pattern) ?></code><?php endforeach; ?>.
        <?php endif; ?>
        </p>
    </div>
</div>

<?= $partial('mailbox', $mailbox) ?>
