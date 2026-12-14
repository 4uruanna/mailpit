<?php
/**
 * Liste de mails partagée ($partial('mailbox', …)) : filtre par adresse, ordre, sélection et
 * suppression, pagination. Page « Mails », et onglet Mails d'une organisation, d'une équipe et d'une
 * liste : les liens restent dans le contexte (voir App\Dashboard\Context).
 *
 * Actualisée toutes les 5 secondes par dashboard.js ([data-auto-refresh]) : la même page est relue
 * avec ?auto=1 (ce qui ne prolonge pas la session), et ses zones [data-refresh-region] remplacent
 * celles-ci. Les mails cochés le restent ; les filtres ne sont mis à jour que si on n'y touche pas.
 *
 * @var list<array<string, mixed>> $messages
 * @var int $total
 * @var int $pages
 * @var int $perPage
 * @var App\Dashboard\MessageFilter $filter
 * @var array<string, int> $recipients adresse => nombre de mails (seulement celles que le compte voit, dans ce contexte)
 * @var App\Dashboard\Context $context
 * @var string|null $emptyText explication quand il n'y a aucun mail (facultatif)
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
$listPath = $context->path;
$emptyText ??= 'Les mails envoyés aux adresses de test apparaissent ici quelques secondes après leur arrivée dans Mailpit.';
$refreshUrl = $url($listPath . $filter->query(extra: [App\Middleware\DashboardMiddleware::AUTO_REFRESH => '1']));
?>
<div class="mailbox" data-auto-refresh="<?= $e($refreshUrl) ?>">

<form method="get" action="<?= $e($url($listPath)) ?>" class="filters" data-refresh-region="filters" data-refresh-when-idle>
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
            <?php else: ?>
                <?php /* Recherche parmi les adresses (dashboard.js, qui l'affiche) : sans « name », elle n'est pas envoyée avec le filtre. */ ?>
                <div class="menu-search" hidden>
                    <?= $icon('search') ?>
                    <input type="search" data-option-search placeholder="Rechercher une adresse" aria-label="Rechercher une adresse" autocomplete="off" spellcheck="false">
                </div>
            <?php endif; ?>
            <?php foreach ($recipients as $address => $count): ?>
                <label class="option" data-option="<?= $e($address) ?>">
                    <input type="checkbox" name="address[]" value="<?= $e($address) ?>" <?= isset($selected[(string) $address]) ? 'checked' : '' ?>>
                    <span class="grow"><?= $e($address) ?></span>
                    <span class="muted"><?= $e($count) ?></span>
                </label>
            <?php endforeach; ?>
            <?php if ($recipients !== []): ?>
                <p class="muted" data-option-none hidden>Aucune adresse ne correspond.</p>
            <?php endif; ?>
        </div>
    </details>
    <select name="sort" aria-label="Ordre">
        <option value="desc" <?= $filter->oldestFirst ? '' : 'selected' ?>>Plus récents d'abord</option>
        <option value="asc" <?= $filter->oldestFirst ? 'selected' : '' ?>>Plus anciens d'abord</option>
    </select>
    <button type="submit" class="secondary"><?= $icon('filter') ?>Filtrer</button>
    <?php if ($filter->isActive()): ?>
        <a class="reset" href="<?= $e($url($listPath)) ?>"><?= $icon('close') ?>Réinitialiser</a>
    <?php endif; ?>
</form>

<div data-refresh-region="results">
<?php if ($messages !== []): ?>
<?php /* autocomplete="off" : au retour sur la page, le navigateur ne recoche pas les cases d'avant,
         qui pourraient désigner d'autres mails si la liste a changé (voir dashboard.js). */ ?>
<form method="post" action="<?= $e($url('/v1/app/messages/delete')) ?>" data-selection autocomplete="off"
      data-confirm="Supprimer définitivement {n} mail(s) et leurs pièces jointes ? (Ils restent dans Mailpit.)">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<input type="hidden" name="back" value="<?= $e($listPath . $filter->query()) ?>">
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
                    <a href="<?= $e($url($listPath . $filter->query(['page' => 1, 'oldestFirst' => !$filter->oldestFirst]))) ?>" title="Inverser l'ordre">
                        Reçu le <?= $icon($filter->oldestFirst ? 'arrow-up' : 'arrow-down') ?>
                    </a>
                </th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($messages as $message): ?>
            <?php $link = $url($context->messagePath($message['id']) . $detailQuery); ?>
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
    <p><?= $e(sprintf('%d mail(s).', $total)) ?> <a href="<?= $e($url($listPath . $filter->query(['page' => 1]))) ?>">Retour à la première page</a></p>
</div>
<?php else: ?>
<div class="card empty">
    <span class="empty-icon"><?= $icon('inbox') ?></span>
    <strong><?= $filter->addresses === [] ? 'Aucun mail.' : 'Aucun mail pour ces adresses.' ?></strong>
    <p><?= $e($emptyText) ?></p>
</div>
<?php endif; ?>

<?php if ($pages > 1 && $page <= $pages): ?>
<nav class="pager" aria-label="Pagination">
    <span>
        <?php if ($page > 1): ?><a class="button secondary small" href="<?= $e($url($listPath . $filter->query(['page' => $page - 1]))) ?>"><?= $icon('chevron-left') ?>Précédents</a><?php endif; ?>
    </span>
    <span class="muted">Page <?= $e($page) ?> / <?= $e($pages) ?></span>
    <span>
        <?php if ($page < $pages): ?><a class="button secondary small" href="<?= $e($url($listPath . $filter->query(['page' => $page + 1]))) ?>">Suivants<?= $icon('chevron-right') ?></a><?php endif; ?>
    </span>
</nav>
<?php endif; ?>
</div>

</div>
