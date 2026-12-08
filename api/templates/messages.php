<?php
/**
 * @var list<array<string, mixed>> $messages
 * @var int $total
 * @var int $pages
 * @var int $perPage
 * @var App\Dashboard\MessageFilter $filter
 * @var array<string, int> $recipients adresse => nombre de mails (pour un membre : ses adresses réservées)
 * @var list<string>|null $reserved adresses réservées d'un membre ; null pour un administrateur (tous les mails)
 * @var callable $e
 * @var callable $url
 * @var callable $date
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
<h1>Messages</h1>
<?php if ($reserved !== null): ?>
<p class="muted">
    <?php if ($reserved === []): ?>
        Vous n'avez réservé aucune adresse : <a href="<?= $e($url('/v1/app/addresses')) ?>">réservez une adresse</a> pour voir ses mails ici.
    <?php else: ?>
        Les mails reçus par vos adresses (<a href="<?= $e($url('/v1/app/addresses')) ?>">Mes adresses</a>).
    <?php endif; ?>
</p>
<?php endif; ?>

<form method="get" action="<?= $e($url('/v1/app/messages')) ?>" class="filters">
    <details class="dropdown">
        <summary>
            <?php if ($filter->addresses === []): ?>
                Toutes les adresses
            <?php elseif (count($filter->addresses) === 1): ?>
                <?= $e($filter->addresses[0]) ?>
            <?php else: ?>
                <?= $e(count($filter->addresses)) ?> adresses
            <?php endif; ?>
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
    <button type="submit">Filtrer</button>
    <?php if ($filter->isActive()): ?>
        <a href="<?= $e($url('/v1/app/messages')) ?>">Réinitialiser</a>
    <?php endif; ?>
</form>

<p class="muted">
    <?php if ($total === 0): ?>
        <?= $filter->addresses === [] ? 'Aucun mail.' : 'Aucun mail pour ces adresses.' ?>
    <?php elseif ($messages === []): ?>
        <?= $e(sprintf('%d mail(s).', $total)) ?>
    <?php else: ?>
        <?= $e(sprintf(
            '%d à %d sur %d mail(s), du plus %s au plus %s.',
            $first,
            $last,
            $total,
            $filter->oldestFirst ? 'ancien' : 'récent',
            $filter->oldestFirst ? 'récent' : 'ancien',
        )) ?>
    <?php endif; ?>
</p>

<?php if ($messages !== []): ?>
<?php /* autocomplete="off" : au retour sur la page, le navigateur ne recoche pas les cases d'avant,
         qui pourraient désigner d'autres mails si la liste a changé (voir dashboard.js). */ ?>
<form method="post" action="<?= $e($url('/v1/app/messages/delete')) ?>" data-selection autocomplete="off"
      data-confirm="Supprimer définitivement {n} mail(s) et leurs pièces jointes ? (Ils restent dans Mailpit.)">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<input type="hidden" name="back" value="<?= $e($filter->query()) ?>">
<div class="toolbar">
    <button type="submit" class="danger" data-needs-selection>Supprimer la sélection (<span data-selection-count>0</span>)</button>
</div>
<div class="table-wrap">
    <table class="selectable">
        <thead>
            <tr>
                <th class="check"><input type="checkbox" data-select-all aria-label="Tout sélectionner sur cette page"></th>
                <th>
                    <a href="<?= $e($url('/v1/app/messages' . $filter->query(['page' => 1, 'oldestFirst' => !$filter->oldestFirst]))) ?>" title="Inverser l'ordre">
                        Reçu le <?= $filter->oldestFirst ? '↑' : '↓' ?>
                    </a>
                </th>
                <th>De</th><th>À</th><th>Sujet</th><th>Pièces</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($messages as $message): ?>
            <?php $link = $url('/v1/app/messages/' . rawurlencode($message['id']) . $detailQuery); ?>
            <tr>
                <td class="check"><input type="checkbox" name="ids[]" value="<?= $e($message['id']) ?>" aria-label="Sélectionner « <?= $e($message['subject']) ?> »"></td>
                <td class="nowrap"><a href="<?= $e($link) ?>"><?= $e($date($message['created_at'])) ?></a></td>
                <td>
                    <?php if ($message['from'] !== null): ?>
                        <?php if ($message['from']['name'] !== ''): ?><?= $e($message['from']['name']) ?><br><?php endif; ?>
                        <span class="muted"><?= $e($message['from']['address']) ?></span>
                    <?php else: ?>
                        <span class="muted">—</span>
                    <?php endif; ?>
                </td>
                <td><?= $e($recipientList($message)) ?></td>
                <td>
                    <a class="subject" href="<?= $e($link) ?>"><?= $e($message['subject'] !== '' ? $message['subject'] : '(sans sujet)') ?></a>
                    <?php if ($message['snippet'] !== ''): ?><div class="snippet"><?= $e($message['snippet']) ?></div><?php endif; ?>
                    <?php if (!$message['complete']): ?><span class="tag">incomplet</span><?php endif; ?>
                    <?php if ($message['truncated']): ?><span class="tag warn" title="Trop volumineux pour l'API : texte, HTML ou en-têtes raccourcis par le relais">tronqué</span><?php endif; ?>
                </td>
                <td class="nowrap"><?= $message['attachments'] > 0 ? $e($message['attachments']) : '' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
</form>
<?php elseif ($total > 0): ?>
<div class="card empty">Cette page est vide. <a href="<?= $e($url('/v1/app/messages' . $filter->query(['page' => 1]))) ?>">Retour à la première page</a></div>
<?php endif; ?>

<?php if ($pages > 1 && $page <= $pages): ?>
<nav class="pager" aria-label="Pagination">
    <span>
        <?php if ($page > 1): ?><a class="button" href="<?= $e($url('/v1/app/messages' . $filter->query(['page' => $page - 1]))) ?>">← Précédents</a><?php endif; ?>
    </span>
    <span class="muted">Page <?= $e($page) ?> / <?= $e($pages) ?></span>
    <span>
        <?php if ($page < $pages): ?><a class="button" href="<?= $e($url('/v1/app/messages' . $filter->query(['page' => $page + 1]))) ?>">Suivants →</a><?php endif; ?>
    </span>
</nav>
<?php endif; ?>
