<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

$me = require_login();
require_role($me, 'admin');

$q = trim((string)($_GET['q'] ?? ''));
$limit = 500;
if ($q !== '') {
    $st = db()->prepare("SELECT * FROM audit_log
                         WHERE action ILIKE :q OR actor_name ILIKE :q OR target ILIKE :q OR detail ILIKE :q OR ip ILIKE :q
                         ORDER BY at DESC LIMIT $limit");
    $st->execute(['q' => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%']);
} else {
    $st = db()->query("SELECT * FROM audit_log ORDER BY at DESC LIMIT $limit");
}
$rows = $st->fetchAll();

render_header('Audit log', $me);
?>
<h1>Audit log</h1>
<form method="get" action="/audit.php" class="card row no-print">
  <label>Search <input name="q" value="<?= h($q) ?>" placeholder="user, action or IP"></label>
  <button type="submit">Search</button>
  <?php if ($q !== ''): ?><a href="/audit.php">Clear</a><?php endif; ?>
  <span class="muted small">Newest <?= $limit ?> events. Sign-ins, failed attempts, MFA changes, user and role changes, and budget sharing are recorded.</span>
</form>
<div class="card scroll">
  <table class="small">
    <thead><tr><th>Time</th><th>By</th><th>Event</th><th>Subject</th><th>Detail</th><th>IP address</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr class="<?= str_ends_with($r['action'], '_failed') ? 'neg' : '' ?>">
        <td><?= h(substr($r['at'], 0, 19)) ?></td>
        <td><?= h($r['actor_name']) ?></td>
        <td><?= h(str_replace('_', ' ', $r['action'])) ?></td>
        <td><?= h($r['target']) ?></td>
        <td><?= h($r['detail']) ?></td>
        <td><code><?= h($r['ip']) ?></code></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="6" class="muted">No events.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php render_footer();
