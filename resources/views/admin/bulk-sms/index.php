<?php include __DIR__ . '/../../layouts/admin-header.php'; ?>
<?php
$visibleCampaigns = is_array($campaigns ?? null) ? $campaigns : [];
$visibleDelivered = 0;
$visibleFailed = 0;
foreach ($visibleCampaigns as $row) {
    $visibleDelivered += (int)($row['delivered_count'] ?? $row['sent_count'] ?? 0);
    $visibleFailed += (int)($row['failed_count'] ?? 0);
}
?>
<style>
.sms-workspace{max-width:1440px;margin:24px auto 48px;padding:0 22px;color:#172033}
.sms-hero{display:flex;justify-content:space-between;align-items:center;gap:20px;flex-wrap:wrap;margin-bottom:24px}
.sms-eyebrow{font-size:.75rem;font-weight:800;letter-spacing:.12em;text-transform:uppercase;color:#7650a5;margin-bottom:8px}
.sms-hero h1{font-size:clamp(1.6rem,3vw,2.15rem);font-weight:800;letter-spacing:-.035em;margin:0 0 6px}
.sms-hero p{color:#667085;margin:0}
.sms-actions{display:flex;gap:10px;flex-wrap:wrap}
.sms-btn{display:inline-flex;align-items:center;justify-content:center;gap:9px;border-radius:10px;padding:11px 16px;font-weight:700;text-decoration:none;border:1px solid transparent;min-height:44px}
.sms-btn-primary{background:#7041a6;color:#fff}.sms-btn-primary:hover{background:#5d338e;color:#fff}
.sms-btn-light{background:#fff;color:#344054;border-color:#dfe3eb}.sms-btn-light:hover{background:#f8f7fb;color:#344054}
.sms-metrics{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;margin-bottom:20px}
.sms-metric,.sms-panel{background:#fff;border:1px solid #e7e9ef;border-radius:15px;box-shadow:0 5px 18px rgba(16,24,40,.035)}
.sms-metric{padding:18px 20px;display:flex;justify-content:space-between;align-items:center;gap:12px}
.sms-metric span{display:block;color:#667085;font-size:.82rem;font-weight:600}.sms-metric strong{display:block;font-size:1.65rem;letter-spacing:-.04em;margin-top:4px}
.sms-metric-icon{width:42px;height:42px;border-radius:12px;background:#f3edfa;color:#7041a6;display:grid;place-items:center;font-size:1.1rem}
.sms-panel{overflow:hidden;margin-bottom:18px}.sms-panel-head{padding:17px 20px;border-bottom:1px solid #edf0f4;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.sms-panel-head h2{font-size:1rem;font-weight:800;margin:0}.sms-panel-head p{margin:4px 0 0;color:#667085;font-size:.84rem}
.sms-filter-form{padding:16px 20px;display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;align-items:end}
.sms-filter-form label{display:block;font-size:.78rem;font-weight:700;color:#475467;margin-bottom:6px}
.sms-filter-form .form-control,.sms-filter-form .form-select{min-height:43px;border-color:#dfe3eb;border-radius:9px}
.sms-table-wrap{overflow-x:auto}.sms-table{width:100%;border-collapse:separate;border-spacing:0;min-width:850px}
.sms-table th{font-size:.72rem;letter-spacing:.06em;text-transform:uppercase;color:#667085;background:#fafbfc;padding:13px 15px;border-top:1px solid #edf0f4;border-bottom:1px solid #edf0f4;text-align:left;white-space:nowrap}
.sms-table td{padding:15px;border-bottom:1px solid #f0f2f5;vertical-align:middle;font-size:.86rem}
.sms-table tr:last-child td{border-bottom:0}.sms-campaign-name{font-weight:800;color:#202939}.sms-campaign-preview{display:block;color:#667085;font-size:.78rem;margin-top:4px;max-width:260px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.sms-badge{display:inline-flex;align-items:center;border-radius:999px;padding:5px 9px;font-size:.72rem;font-weight:800;white-space:nowrap}
.sms-status-draft{background:#f2f4f7;color:#475467}.sms-status-scheduled{background:#eaf3ff;color:#175cd3}.sms-status-sending{background:#fff4e5;color:#b54708}.sms-status-completed{background:#e8f7ef;color:#067647}.sms-status-failed{background:#feeceb;color:#b42318}
.sms-progress{height:6px;background:#eef0f4;border-radius:20px;overflow:hidden;min-width:90px;margin-top:6px}.sms-progress span{display:block;height:100%;background:#16a36a;border-radius:20px}
.sms-row-actions{display:flex;align-items:center;gap:7px}.sms-icon-btn{width:34px;height:34px;display:inline-grid;place-items:center;border-radius:8px;border:1px solid #e3e6ec;background:#fff;color:#475467;text-decoration:none}.sms-icon-btn:hover{background:#f6f2fb;color:#7041a6}
.sms-empty{text-align:center;padding:54px 20px}.sms-empty-icon{width:58px;height:58px;margin:0 auto 14px;border-radius:17px;background:#f3edfa;color:#7041a6;display:grid;place-items:center;font-size:1.35rem}.sms-empty h3{font-size:1.05rem;font-weight:800}.sms-empty p{color:#667085;max-width:440px;margin:0 auto 18px}
@media(max-width:850px){.sms-metrics{grid-template-columns:1fr 1fr}.sms-filter-form{grid-template-columns:1fr 1fr}}
@media(max-width:560px){.sms-workspace{padding:0 13px}.sms-metrics,.sms-filter-form{grid-template-columns:1fr}.sms-hero .sms-actions{width:100%}.sms-hero .sms-btn{flex:1}}
</style>

<main class="sms-workspace">
    <header class="sms-hero">
        <div>
            <div class="sms-eyebrow">SHENA · Communications</div>
            <h1>SMS workspace</h1>
            <p>Create targeted messages, schedule campaigns and follow delivery from one place.</p>
        </div>
        <div class="sms-actions">
            <a class="sms-btn sms-btn-light" href="/sms-review"><i class="fas fa-inbox"></i> Review action drafts</a>
            <a class="sms-btn sms-btn-primary" href="/admin/bulk-sms/create"><i class="fas fa-plus"></i> Create campaign</a>
        </div>
    </header>

    <?php if (isset($_SESSION['flash_message'])): ?>
        <div class="alert alert-<?= htmlspecialchars($_SESSION['flash_type'] ?? 'info', ENT_QUOTES) ?> alert-dismissible fade show" role="alert">
            <?= htmlspecialchars($_SESSION['flash_message'], ENT_QUOTES) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        <?php unset($_SESSION['flash_message'], $_SESSION['flash_type']); ?>
    <?php endif; ?>

    <section class="sms-metrics" aria-label="Visible campaign summary">
        <article class="sms-metric"><div><span>Campaigns in this view</span><strong><?= number_format(count($visibleCampaigns)) ?></strong></div><div class="sms-metric-icon"><i class="fas fa-layer-group"></i></div></article>
        <article class="sms-metric"><div><span>Delivered / submitted</span><strong><?= number_format($visibleDelivered) ?></strong></div><div class="sms-metric-icon"><i class="fas fa-check-circle"></i></div></article>
        <article class="sms-metric"><div><span>Failed</span><strong><?= number_format($visibleFailed) ?></strong></div><div class="sms-metric-icon"><i class="fas fa-exclamation-circle"></i></div></article>
    </section>

    <section class="sms-panel">
        <div class="sms-panel-head"><div><h2>Find a campaign</h2><p>Filter the campaign history by status or date.</p></div></div>
        <form method="GET" action="/admin/bulk-sms" class="sms-filter-form">
            <div><label for="sms-status">Status</label><select id="sms-status" name="status" class="form-select">
                <option value="">All statuses</option>
                <?php foreach (['draft'=>'Draft','scheduled'=>'Scheduled','sending'=>'Sending','completed'=>'Completed','failed'=>'Failed'] as $value=>$label): ?>
                    <option value="<?= $value ?>" <?= ($filters['status'] ?? '') === $value ? 'selected' : '' ?>><?= $label ?></option>
                <?php endforeach; ?>
            </select></div>
            <div><label for="sms-date-from">From date</label><input id="sms-date-from" type="date" name="date_from" class="form-control" value="<?= htmlspecialchars($filters['date_from'] ?? '', ENT_QUOTES) ?>"></div>
            <div><label for="sms-date-to">To date</label><input id="sms-date-to" type="date" name="date_to" class="form-control" value="<?= htmlspecialchars($filters['date_to'] ?? '', ENT_QUOTES) ?>"></div>
            <div><button type="submit" class="sms-btn sms-btn-primary w-100"><i class="fas fa-filter"></i> Apply filters</button></div>
        </form>
    </section>

    <section class="sms-panel">
        <div class="sms-panel-head"><div><h2>Campaign history</h2><p>Check audience, delivery outcomes and the next available action.</p></div><span class="text-muted small"><?= number_format(count($visibleCampaigns)) ?> shown</span></div>
        <?php if (!$visibleCampaigns): ?>
            <div class="sms-empty">
                <div class="sms-empty-icon"><i class="fas fa-paper-plane"></i></div>
                <h3>No campaigns match these filters</h3>
                <p>Create a campaign to send an update to members, or clear the filters to see existing campaign history.</p>
                <a href="/admin/bulk-sms/create" class="sms-btn sms-btn-primary"><i class="fas fa-plus"></i> Create your first campaign</a>
                <a href="/admin/bulk-sms" class="sms-btn sms-btn-light">Clear filters</a>
            </div>
        <?php else: ?>
            <div class="sms-table-wrap"><table class="sms-table">
                <thead><tr><th>Campaign</th><th>Audience</th><th>Recipients</th><th>Delivery</th><th>Failed</th><th>Status</th><th>Created</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($visibleCampaigns as $campaign): ?>
                    <?php
                    $status = (string)($campaign['status'] ?? 'draft');
                    $statusClass = ['draft'=>'draft','scheduled'=>'scheduled','sending'=>'sending','completed'=>'completed','failed'=>'failed'][$status] ?? 'draft';
                    $delivered = (int)($campaign['delivered_count'] ?? $campaign['sent_count'] ?? 0);
                    $failed = (int)($campaign['failed_count'] ?? 0);
                    $total = max(0, (int)($campaign['total_recipients'] ?? 0));
                    $rate = max(0, min(100, (float)($campaign['success_rate'] ?? ($total > 0 ? ($delivered / $total) * 100 : 0))));
                    ?>
                    <tr>
                        <td><span class="sms-campaign-name"><?= htmlspecialchars($campaign['title'] ?? 'Untitled campaign', ENT_QUOTES) ?></span><span class="sms-campaign-preview"><?= htmlspecialchars($campaign['message'] ?? '', ENT_QUOTES) ?></span></td>
                        <td><span class="sms-badge sms-status-draft"><?= htmlspecialchars(ucwords(str_replace('_',' ',(string)($campaign['target_audience'] ?? 'custom'))), ENT_QUOTES) ?></span></td>
                        <td><strong><?= number_format($total) ?></strong></td>
                        <td><strong><?= number_format($delivered) ?></strong><div class="sms-progress" role="progressbar" aria-label="Delivery progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int)$rate ?>"><span style="width:<?= $rate ?>%"></span></div><small class="text-muted"><?= number_format($rate,1) ?>%</small></td>
                        <td><span class="sms-badge <?= $failed ? 'sms-status-failed' : 'sms-status-draft' ?>"><?= number_format($failed) ?></span></td>
                        <td><span class="sms-badge sms-status-<?= $statusClass ?>"><?= htmlspecialchars(ucfirst($status), ENT_QUOTES) ?></span></td>
                        <td><small><?= !empty($campaign['created_at']) ? htmlspecialchars(date('d M Y', strtotime($campaign['created_at'])), ENT_QUOTES) : '—' ?></small></td>
                        <td><div class="sms-row-actions">
                            <a class="sms-icon-btn" href="/admin/bulk-sms/view/<?= (int)$campaign['id'] ?>" title="View campaign" aria-label="View campaign"><i class="fas fa-eye"></i></a>
                            <?php if ($status === 'draft'): ?>
                                <form method="POST" action="/admin/bulk-sms/send/<?= (int)$campaign['id'] ?>" onsubmit="return handleConfirmSubmit(event, 'Send this campaign now?', 'primary', 'Send campaign', 'Send now')">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES) ?>">
                                    <button class="sms-icon-btn" type="submit" title="Send campaign" aria-label="Send campaign"><i class="fas fa-paper-plane"></i></button>
                                </form>
                                <form method="POST" action="/admin/bulk-sms/delete/<?= (int)$campaign['id'] ?>" onsubmit="return handleConfirmSubmit(event, 'Delete this campaign?', 'danger', 'Delete campaign', 'Delete')">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES) ?>">
                                    <button class="sms-icon-btn" type="submit" title="Delete campaign" aria-label="Delete campaign"><i class="fas fa-trash"></i></button>
                                </form>
                            <?php endif; ?>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>
</main>

<script>
function handleConfirmSubmit(event, message, type = 'warning', title = 'Confirm action', confirmText = 'Confirm') {
    event.preventDefault();
    const form = event.target;
    if (window.ShenaApp && typeof ShenaApp.confirmAction === 'function') {
        ShenaApp.confirmAction(message, () => form.submit(), null, {type, title, confirmText});
    } else if (window.confirm(message)) {
        form.submit();
    }
    return false;
}
</script>
<?php include __DIR__ . '/../../layouts/admin-footer.php'; ?>
