<?php
/**
 * Page « Statut » : connexion du relais sur les dernières 24 heures.
 *
 * @var App\Dashboard\HealthReport $report
 * @var string $chart graphique SVG (LatencyChart, déjà échappé)
 * @var callable $e
 * @var callable $date
 * @var callable $icon
 */

use App\Dashboard\HealthReport;
use App\Dashboard\LatencyChart;

$since = $report->secondsSinceLastPing();
$count = static fn (?int $value): string => $value === null ? 'inconnu (Mailpit injoignable)' : (string) $value;
?>
<div class="page-head">
    <div>
        <h1>Statut</h1>
        <p class="page-desc">Le relais envoie un ping à l'API toutes les 30 secondes. Sans ping depuis plus de 90 secondes, il est considéré comme déconnecté. Page actualisée chaque minute.</p>
    </div>
    <div class="page-actions"><span class="tag"><?= $icon('clock') ?>Actualisation : 1 min</span></div>
</div>

<div class="card status-card">
    <div class="status-hero">
<?php if ($report->state === 'connected'): ?>
        <p class="status"><span class="badge ok">Connecté</span> <span class="muted">dernier ping il y a <?= $e(HealthReport::duration((int) $since)) ?></span></p>
<?php elseif ($report->state === 'disconnected'): ?>
        <p class="status"><span class="badge down">Déconnecté depuis <?= $e(HealthReport::duration((int) $since)) ?></span> <span class="muted">dernier ping le <?= $e($date($report->lastSeen)) ?></span></p>
<?php else: ?>
        <p class="status"><span class="badge none">Aucun ping reçu</span></p>
<?php endif; ?>
<?php if ($report->last !== null && $report->last['label'] !== null): ?>
        <span class="tag">instance « <?= $e($report->last['label']) ?> »</span>
<?php endif; ?>
    </div>
<?php if ($report->state !== 'connected' && $report->state !== 'disconnected'): ?>
    <p class="inline-note section-gap"><?= $icon('info') ?><span>Le relais n'a envoyé aucun ping depuis 48 heures. Vérifiez qu'il tourne et qu'il est à jour (<code>journalctl -u mailpit-relay</code>), et que <code>RELAY_HEARTBEAT_INTERVAL</code> ne vaut pas <code>0</code>.</span></p>
<?php elseif ($report->last === null && $report->lastSeen !== null): ?>
    <p class="inline-note section-gap"><?= $icon('info') ?><span>Aucun ping sur les dernières 24 heures.</span></p>
<?php endif; ?>
</div>

<?php if ($report->last !== null): ?>
<dl class="stats">
    <div class="stat">
        <dt>Dernier ping</dt>
        <?php [$day, $time] = explode(' ', $date($report->last['received_at'])) + [1 => '']; ?>
        <dd><?= $e($time) ?><small>le <?= $e($day) ?></small></dd>
    </div>
    <div class="stat">
        <dt>Dernière latence</dt>
        <dd><?= $report->last['latency_ms'] === null ? 'inconnue' : $e(LatencyChart::ms($report->last['latency_ms'])) ?></dd>
    </div>
    <div class="stat">
        <dt>Latence sur 24 h</dt>
        <dd><?= $report->medianLatency === null ? '—' : $e(LatencyChart::ms($report->medianLatency)) . '<small>médiane, maximum ' . $e(LatencyChart::ms((int) $report->maxLatency)) . '</small>' ?></dd>
    </div>
    <div class="stat">
        <dt>Disponibilité</dt>
        <dd>
            <?= $report->availability === null ? '—' : $e(number_format($report->availability, 1, ',', ' ') . ' %') ?>
            <small><?= $report->monitoredSince !== null ? 'depuis le premier ping, le ' . $e($date($report->monitoredSince)) : 'sur 24 heures' ?> (créneaux de 5 minutes ayant reçu au moins un ping)</small>
        </dd>
    </div>
    <div class="stat">
        <dt>Mails en attente</dt>
        <dd><?= $e($count($report->last['pending'])) ?></dd>
    </div>
    <div class="stat">
        <dt>Mails refusés</dt>
        <dd><?= $e($count($report->last['failed'])) ?><?= ($report->last['failed'] ?? 0) > 0 ? ' <span class="muted">(liste : <code>bin/status.php</code> du relais)</span>' : '' ?></dd>
    </div>
    <div class="stat">
        <dt>Pings reçus</dt>
        <dd><?= $e($report->pings) ?><small>sur 24 heures</small></dd>
    </div>
</dl>
<?php endif; ?>

<div class="section">
<div class="section-head">
    <div>
        <h2>Latence sur 24 heures</h2>
        <p>Par créneaux de 5 minutes, heure du Dashboard.</p>
    </div>
</div>
<div class="card">
    <?= $chart ?>
    <p class="legend muted">
        <span><i class="swatch bar"></i>médiane</span>
        <span><i class="swatch peak"></i>maximum</span>
        <span><i class="swatch down"></i>aucun ping (déconnexion)</span>
        <span><i class="swatch unknown"></i>connecté, latence inconnue</span>
    </p>
</div>
</div>

<div class="section">
<div class="section-head"><h2>Coupures</h2></div>
<?php if ($report->outages === []): ?>
    <div class="card empty">
        <span class="empty-icon"><?= $icon('check') ?></span>
        <strong>Aucune coupure sur les dernières 24 heures.</strong>
    </div>
<?php else: ?>
<p class="muted"><?= count($report->outages) ?> coupure(s) de plus de 90 secondes sans ping, <?= $e(HealthReport::duration($report->downtime)) ?> au total sur 24 heures.</p>
<div class="table-wrap">
    <table>
        <thead>
            <tr><th>Début (dernier ping)</th><th>Fin (ping suivant)</th><th>Durée</th></tr>
        </thead>
        <tbody>
        <?php foreach ($report->outages as $outage): ?>
            <tr>
                <td class="nowrap"><?= $e($date($outage['start'])) ?></td>
                <td class="nowrap"><?= $outage['end'] === null ? '<span class="badge down">en cours</span>' : $e($date($outage['end'])) ?></td>
                <td class="nowrap"><?= $e(HealthReport::duration($outage['seconds'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
</div>
