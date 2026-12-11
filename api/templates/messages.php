<?php
/**
 * @var list<array<string, mixed>> $messages
 * @var int $total
 * @var int $pages
 * @var int $perPage
 * @var App\Dashboard\MessageFilter $filter
 * @var array<string, int> $recipients adresse => nombre de mails (seulement les adresses que le compte voit)
 * @var App\Auth\MailScope $scope ce que le compte voit : tout (super administrateur), ou des adresses et des motifs
 * @var callable $e
 * @var callable $url
 * @var callable $date
 * @var callable $icon
 * @var callable $avatar
 * @var string $csrf
 */

$recipientList = static function (array $message): string {
    $list = [];
    foreach (['to' => '', 'cc' => 'Cc : ', 'bcc' => 'Bcc : '] as $key => $prefix) {
        foreach ($message[$key] as $recipient) {
            $list[] = $prefix . ($recipient['address'] ?? '');
        }
    }

    return implode(', ', $list);
};
$page = $filter->page;
$first = ($page - 1) * $perPage + 1;
$last = min($total, $page * $perPage);
$selected = array_flip($filter->addresses);
$detailQuery = $filter->query();
?>
<div class="page-head">
    <div>
        <h1>Messages</h1>
        <p class="page-desc">
        <?php if ($scope->isAll()): ?>
            Tous les mails reçus par Mailpit et transmis par le relais.
        <?php elseif ($scope->isEmpty()): ?>
            Vous n'avez réservé aucune adresse : <a href="<?= $e($url('/v1/app/addresses')) ?>">réservez une adresse</a> pour voir ses mails ici,
            ou abonnez-vous à une liste de l'une de <a href="<?= $e($url('/v1/app/organizations')) ?>">vos équipes</a>.
        <?php elseif ($scope->patterns === []): ?>
            Les mails reçus par vos adresses (<a href="<?= $e($url('/v1/app/addresses')) ?>">Mes adresses</a>) et par les listes auxquelles vous êtes abonné
            (<a href="<?= $e($url('/v1/app/organizations')) ?>">Organisations</a>).
        <?php else: ?>
            Les mails reçus par vos adresses, vos listes, et tous ceux de vos espaces :
            <?php foreach ($scope->patterns as $i => $pattern): ?><?= $i > 0 ? ', ' : '' ?><code><?= $e($pattern) ?></code><?php endforeach; ?>.
        <?php endif; ?>
        </p>
    </div>
</div>

<form method="get" action="<?= $e($url('/v1/app/messages')) ?>" class="filters">
    <details class="dropdown">
        <summary>
            <?= $icon('at') ?>
            <span>
            <?php if ($filter->addresses === []): ?>
                Toutes les adresses
            <?php elseif (count($filter->addresses) === 1): ?>
                <?= $e($filter->addresses[0]) ?>
            <?php else: ?>
                <?= $e(count($filter->addresses)) ?> adresses
            <?php endif; ?>
            </span>
        </summary>
        <div class="menu">
            <?php if ($recipients === []): ?>
                <p class="muted">Aucune adresse.</p>
            <?php endif; ?>
            <?php foreach ($recipients as $address => $count): ?>
                <label class="option">
                    <input type="checkbox" name="address[]" value="<?= $e($address) ?>" <?= isset($selected[(string) $address]) ? 'checked' : '' ?>>
                    <span class="grow"><?= $e($address) ?></span>
                    <span class="muted"><?= $e($count) ?></span>
                </label>
            <?php endforeach; ?>
        </div>
    </details>
    <select name="sort" aria-label="Ordre">
        <option value="desc" <?= $filter->oldestFirst ? '' : 'selected' ?>>Plus récents d'abord</option>
        <option value="asc" <?= $filter->oldestFirst ? 'selected' : '' ?>>Plus anciens d'abord</option>
    </select>
    <button type="submit" class="secondary"><?= $icon('filter') ?>Filtrer</button>
    <?php if ($filter->isActive()): ?>
        <a class="reset" href="<?= $e($url('/v1/app/messages')) ?>"><?= $icon('close') ?>Réinitialiser</a>
    <?php endif; ?>
</form>

<?php if ($messages !== []): ?>
<?php /* autocomplete="off" : au retour sur la page, le navigateur ne recoche pas les cases d'avant,
         qui pourraient désigner d'autres mails si la liste a changé (voir dashboard.js). */ ?>
<form method="post" action="<?= $e($url('/v1/app/messages/delete')) ?>" data-selection autocomplete="off"
      data-confirm="Supprimer définitivement {n} mail(s) et leurs pièces jointes ? (Ils restent dans Mailpit.)">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<input type="hidden" name="back" value="<?= $e($filter->query()) ?>">
<div class="table-wrap">
    <div class="table-toolbar">
        <span class="muted"><?= $e(sprintf(
            '%d à %d sur %d mail(s), du plus %s au plus %s.',
            $first,
            $last,
            $total,
            $filter->oldestFirst ? 'ancien' : 'récent',
            $filter->oldestFirst ? 'récent' : 'ancien',
        )) ?></span>
        <button type="submit" class="danger small" data-needs-selection><?= $icon('trash') ?><span>Supprimer la sélection (<span data-selection-count>0</span>)</span></button>
    </div>
    <table class="selectable">
        <thead>
            <tr>
                <th class="check"><label class="select-all"><input type="checkbox" data-select-all><span class="visually-hidden">Tout sélectionner sur cette page</span></label></th>
                <th>De</th><th>Sujet</th><th>À</th>
                <th class="date-cell">
                    <a href="<?= $e($url('/v1/app/messages' . $filter->query(['page' => 1, 'oldestFirst' => !$filter->oldestFirst]))) ?>" title="Inverser l'ordre">
                        Reçu le <?= $icon($filter->oldestFirst ? 'arrow-up' : 'arrow-down') ?>
                    </a>
                </th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($messages as $message): ?>
            <?php $link = $url('/v1/app/messages/' . rawurlencode($message['id']) . $detailQuery); ?>
            <tr>
                <td class="check"><input type="checkbox" name="ids[]" value="<?= $e($message['id']) ?>" aria-label="Sélectionner « <?= $e($message['subject']) ?> »"></td>
                <td class="from">
                    <?php if ($message['from'] !== null): ?>
                        <div class="person">
                            <?= $avatar($message['from']['name'] !== '' ? $message['from']['name'] : $message['from']['address'], $message['from']['address']) ?>
                            <span class="cell-stack">
                                <?php if ($message['from']['name'] !== ''): ?><span><?= $e($message['from']['name']) ?></span><?php endif; ?>
                                <span class="muted"><?= $e($message['from']['address']) ?></span>
                            </span>
                        </div>
                    <?php else: ?>
                        <span class="muted">—</span>
                    <?php endif; ?>
                </td>
                <td class="subject-cell">
                    <div class="subject-line">
                        <a class="subject" href="<?= $e($link) ?>"><?= $e($message['subject'] !== '' ? $message['subject'] : '(sans sujet)') ?></a>
                        <?php if ($message['attachments'] > 0): ?>
                            <span class="attachments" title="<?= $e($message['attachments']) ?> pièce(s) jointe(s)"><?= $icon('paperclip') ?><?= $e($message['attachments']) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($message['snippet'] !== ''): ?><div class="snippet"><?= $e($message['snippet']) ?></div><?php endif; ?>
                    <?php if (!$message['complete'] || $message['truncated']): ?>
                    <div class="tags">
                        <?php if (!$message['complete']): ?><span class="tag">incomplet</span><?php endif; ?>
                        <?php if ($message['truncated']): ?><span class="tag warn" title="Trop volumineux pour l'API : texte, HTML ou en-têtes raccourcis par le relais">tronqué</span><?php endif; ?>
                    </div>
                    <?php endif; ?>
                </td>
                <td class="to"><div class="recipients"><span class="visually-hidden">À : </span><?= $e($recipientList($message)) ?></div></td>
                <?php [$day, $time] = explode(' ', $date($message['created_at'])) + [1 => '']; ?>
                <td class="nowrap date-cell"><a href="<?= $e($link) ?>"><span><?= $e($day) ?></span> <span class="time"><?= $e($time) ?></span></a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
</form>
<?php elseif ($total > 0): ?>
<div class="card empty">
    <span class="empty-icon"><?= $icon('inbox') ?></span>
    <strong>Cette page est vide</strong>
    <p><?= $e(sprintf('%d mail(s).', $total)) ?> <a href="<?= $e($url('/v1/app/messages' . $filter->query(['page' => 1]))) ?>">Retour à la première page</a></p>
</div>
<?php else: ?>
<div class="card empty">
    <span class="empty-icon"><?= $icon('inbox') ?></span>
    <strong><?= $filter->addresses === [] ? 'Aucun mail.' : 'Aucun mail pour ces adresses.' ?></strong>
    <p>Les mails envoyés aux adresses de test apparaissent ici quelques secondes après leur arrivée dans Mailpit.</p>
</div>
<?php endif; ?>

<?php if ($pages > 1 && $page <= $pages): ?>
<nav class="pager" aria-label="Pagination">
    <span>
        <?php if ($page > 1): ?><a class="button secondary small" href="<?= $e($url('/v1/app/messages' . $filter->query(['page' => $page - 1]))) ?>"><?= $icon('chevron-left') ?>Précédents</a><?php endif; ?>
    </span>
    <span class="muted">Page <?= $e($page) ?> / <?= $e($pages) ?></span>
    <span>
        <?php if ($page < $pages): ?><a class="button secondary small" href="<?= $e($url('/v1/app/messages' . $filter->query(['page' => $page + 1]))) ?>">Suivants<?= $icon('chevron-right') ?></a><?php endif; ?>
    </span>
</nav>
<?php endif; ?>
