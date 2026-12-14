<?php
/**
 * Accueil du Dashboard (racine « / » du fil d'Ariane) : les organisations du compte et leurs équipes,
 * ses abonnements aux listes, ses derniers mails (actualisés toutes les 5 secondes, avec ?auto=1).
 *
 * @var list<array{id: int, name: string, role: string, manage: bool, teams: list<array{id: int, name: string, role: ?string}>}> $organizations
 * @var list<array{id: int, name: string, addresses: int, team_id: int, team: string, organization_id: int, organization: string}> $subscriptions
 * @var list<array<string, mixed>> $latest derniers mails que voit le compte
 * @var int $total nombre total de mails que voit le compte
 * @var App\Dashboard\Context $mails contexte de la page Mails (liens vers les mails)
 * @var string|null $currentUser
 * @var bool $isAdmin
 * @var int $pendingUsers
 * @var callable $e
 * @var callable $url
 * @var callable $date
 * @var callable $icon
 * @var callable $avatar
 */

$teamRoles = ['manager' => 'manager', 'member' => 'membre'];
?>
<div class="page-head">
    <div>
        <h1>Bonjour <?= $e($currentUser) ?></h1>
        <p class="page-desc">
            <?php if ($isAdmin): ?>
                Super administrateur : vous voyez tous les mails, et gérez organisations et comptes depuis <strong>Administration</strong>.
            <?php elseif ($organizations === []): ?>
                Vous n'êtes encore dans aucune organisation.
            <?php else: ?>
                Vos organisations, vos équipes et les listes auxquelles vous êtes abonné.
            <?php endif; ?>
        </p>
    </div>
</div>

<?php if ($isAdmin && $pendingUsers > 0): ?>
<div class="card accent tight">
    <p class="inline-note"><?= $icon('user-plus') ?><span>
        <?= $e($pendingUsers) ?> inscription(s) en attente de validation :
        <a href="<?= $e($url('/v1/app/users')) ?>">voir les comptes</a>.
    </span></p>
</div>
<?php endif; ?>

<div class="section">
<div class="section-head">
    <div>
        <h2>Vos organisations</h2>
        <p>Chaque organisation, ses équipes et ses paramètres sont aussi dans le menu de gauche.</p>
    </div>
</div>
<?php if ($organizations === []): ?>
    <div class="card empty">
        <span class="empty-icon"><?= $icon('building') ?></span>
        <?php if ($isAdmin): ?>
            <strong>Vous n'êtes membre d'aucune organisation.</strong>
            <p>Toutes les organisations sont dans <a href="<?= $e($url('/v1/app/organizations')) ?>">Administration › Organisations</a>.</p>
        <?php else: ?>
            <strong>Vous n'êtes dans aucune organisation.</strong>
            <p>Demandez à l'administrateur de votre organisation de vous y ajouter, avec votre identifiant : <code><?= $e($currentUser) ?></code>.</p>
        <?php endif; ?>
    </div>
<?php else: ?>
<div class="cards">
    <?php foreach ($organizations as $organization): ?>
    <?php $path = '/v1/app/organizations/' . $organization['id']; ?>
    <div class="card">
        <div class="card-head">
            <div>
                <h3><a href="<?= $e($url($path)) ?>"><?= $e($organization['name']) ?></a></h3>
                <p><?= $organization['role'] === 'admin' ? 'Administrateur' : 'Membre' ?></p>
            </div>
            <?= $icon('building') ?>
        </div>
        <?php if ($organization['teams'] === []): ?>
            <p class="inline-note"><?= $icon('info') ?><span><?= $organization['manage'] ? 'Aucune équipe : créez-en une dans ses paramètres.' : 'Vous n\'êtes dans aucune de ses équipes.' ?></span></p>
        <?php else: ?>
        <ul class="link-list" aria-label="<?= $e('Équipes de ' . $organization['name']) ?>">
            <?php foreach ($organization['teams'] as $team): ?>
            <li>
                <a href="<?= $e($url('/v1/app/teams/' . $team['id'])) ?>"><?= $icon('team') ?><?= $e($team['name']) ?></a>
                <?php if ($team['role'] !== null): ?><span class="tag<?= $team['role'] === 'manager' ? ' accent' : '' ?>"><?= $e($teamRoles[$team['role']] ?? $team['role']) ?></span><?php endif; ?>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <div class="card-foot button-row">
            <a class="button secondary small" href="<?= $e($url($path)) ?>"><?= $icon('inbox') ?>Ses mails</a>
            <?php if ($organization['manage']): ?>
                <a class="button ghost small" href="<?= $e($url($path . '/settings')) ?>"><?= $icon('settings') ?>Paramètres</a>
            <?php endif; ?>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>
</div>

<?php if (!$isAdmin || $subscriptions !== []): ?>
<div class="section">
<div class="section-head">
    <div>
        <h2>Vos abonnements</h2>
        <p>Vous voyez les mails des listes auxquelles vous êtes abonné. Abonnez-vous depuis la page d'une équipe ou d'une liste.</p>
    </div>
</div>
<?php if ($subscriptions === []): ?>
    <p class="inline-note"><?= $icon('info') ?><span>Vous n'êtes abonné à aucune liste.</span></p>
<?php else: ?>
<div class="table-wrap">
    <table>
        <thead><tr><th>Liste</th><th>Équipe</th><th>Organisation</th><th>Adresses</th></tr></thead>
        <tbody>
        <?php foreach ($subscriptions as $list): ?>
            <tr>
                <td><a class="subject" href="<?= $e($url('/v1/app/lists/' . $list['id'])) ?>"><?= $e($list['name']) ?></a></td>
                <td><a href="<?= $e($url('/v1/app/teams/' . $list['team_id'])) ?>"><?= $e($list['team']) ?></a></td>
                <td><a href="<?= $e($url('/v1/app/organizations/' . $list['organization_id'])) ?>"><?= $e($list['organization']) ?></a></td>
                <td><?= $e($list['addresses']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
</div>
<?php endif; ?>

<?php /* Actualisée toutes les 5 secondes, comme les listes de mails (dashboard.js, [data-auto-refresh]). */ ?>
<div class="section" data-auto-refresh="<?= $e($url('/v1/app?auto=1')) ?>">
<div data-refresh-region="latest">
<div class="section-head">
    <div>
        <h2>Derniers mails</h2>
        <p><?= $isAdmin ? 'Les derniers mails reçus.' : 'Les derniers mails de vos listes et de vos équipes.' ?></p>
    </div>
    <?php if ($total > 0): ?>
        <a class="button secondary small" href="<?= $e($url($mails->path)) ?>"><?= $icon('inbox') ?>Tous les mails (<?= $e($total) ?>)</a>
    <?php endif; ?>
</div>
<?php if ($latest === []): ?>
    <p class="inline-note"><?= $icon('info') ?><span>Aucun mail pour l'instant.</span></p>
<?php else: ?>
<div class="table-wrap">
    <table>
        <thead><tr><th>De</th><th>Sujet</th><th class="date-cell">Reçu le</th></tr></thead>
        <tbody>
        <?php foreach ($latest as $message): ?>
            <?php $link = $url($mails->messagePath($message['id'])); ?>
            <tr>
                <td class="from">
                    <?php if ($message['from'] !== null): ?>
                        <div class="person">
                            <?= $avatar($message['from']['name'] !== '' ? $message['from']['name'] : $message['from']['address'], $message['from']['address']) ?>
                            <span class="cell-stack"><span class="muted"><?= $e($message['from']['address']) ?></span></span>
                        </div>
                    <?php else: ?>
                        <span class="muted">—</span>
                    <?php endif; ?>
                </td>
                <td class="subject-cell"><a class="subject" href="<?= $e($link) ?>"><?= $e($message['subject'] !== '' ? $message['subject'] : '(sans sujet)') ?></a></td>
                <td class="nowrap date-cell muted"><?= $e($date($message['created_at'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
</div>
</div>
