<?php include __DIR__ . '/../../layouts/admin-header.php'; ?>
<style>
.sms-create{max-width:1440px;margin:24px auto 48px;padding:0 22px;color:#172033}
.sms-create-head{display:flex;justify-content:space-between;align-items:flex-end;gap:18px;flex-wrap:wrap;margin-bottom:20px}
.sms-kicker{font-size:.75rem;font-weight:800;letter-spacing:.12em;text-transform:uppercase;color:#7650a5;margin-bottom:7px}
.sms-create h1{font-size:clamp(1.6rem,3vw,2.1rem);font-weight:800;letter-spacing:-.035em;margin:0 0 5px}
.sms-create-head p{margin:0;color:#667085}
.sms-back{color:#7041a6;font-weight:700;text-decoration:none}.sms-back:hover{text-decoration:underline}
.sms-steps{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin-bottom:18px}
.sms-step{background:#fff;border:1px solid #e7e9ef;border-radius:12px;padding:12px 15px;display:flex;align-items:center;gap:10px;color:#667085;font-size:.82rem;font-weight:700}
.sms-step b{width:27px;height:27px;border-radius:50%;display:grid;place-items:center;background:#f2edf8;color:#7041a6}.sms-step.active{border-color:#cbb8df;background:#fcfaff;color:#39245a}
.sms-create-grid{display:grid;grid-template-columns:minmax(0,1.65fr) minmax(290px,.85fr);gap:18px;align-items:start}
.sms-card{background:#fff;border:1px solid #e7e9ef;border-radius:15px;box-shadow:0 5px 18px rgba(16,24,40,.035);overflow:hidden;margin-bottom:16px}
.sms-card-head{padding:17px 20px;border-bottom:1px solid #edf0f4}.sms-card-head h2{font-size:1rem;font-weight:800;margin:0}.sms-card-head p{font-size:.82rem;color:#667085;margin:4px 0 0}
.sms-card-body{padding:20px}.sms-label{display:block;font-size:.82rem;font-weight:750;color:#344054;margin-bottom:7px}
.sms-field{width:100%;min-height:44px;border:1px solid #dfe3eb;border-radius:9px;padding:10px 12px;color:#172033;background:#fff}
.sms-field:focus{outline:3px solid rgba(112,65,166,.14);border-color:#8a64b5}
.sms-help{font-size:.76rem;color:#667085;margin-top:6px}
.sms-form-row{margin-bottom:18px}.sms-form-row:last-child{margin-bottom:0}
.sms-message-field{min-height:145px;resize:vertical;line-height:1.5}
.sms-count-line{display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-top:7px;font-size:.76rem;color:#667085}
.sms-segment-chip{display:inline-flex;align-items:center;gap:6px;border-radius:999px;background:#f3edfa;color:#60388d;padding:5px 9px;font-weight:750}
.sms-audience-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.sms-audience-option{border:1px solid #e2e6ed;border-radius:10px;padding:12px;display:flex;gap:10px;align-items:flex-start;cursor:pointer}
.sms-audience-option:has(input:checked){border-color:#a88ac8;background:#fbf8ff}
.sms-audience-option input{margin-top:3px;accent-color:#7041a6}.sms-audience-option strong{display:block;font-size:.84rem}.sms-audience-option small{color:#667085}
.sms-custom-box{background:#faf9fc;border:1px solid #ece7f3;border-radius:12px;padding:15px;margin-top:14px}
.sms-custom-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.sms-inline-btn{border:1px solid #d8c8e7;background:#fff;color:#60388d;border-radius:9px;padding:9px 13px;font-weight:750;min-height:40px}
.sms-schedule{display:flex;align-items:center;gap:10px;padding:13px;border:1px solid #e2e6ed;border-radius:10px}
.sms-schedule input{accent-color:#7041a6;width:17px;height:17px}.sms-schedule strong{display:block;font-size:.85rem}.sms-schedule small{color:#667085}
.sms-form-actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:20px}
.sms-btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:44px;padding:11px 16px;border-radius:10px;font-weight:750;text-decoration:none;border:1px solid transparent}
.sms-btn-primary{background:#7041a6;color:#fff}.sms-btn-primary:hover{background:#5d338e;color:#fff}
.sms-btn-light{background:#fff;color:#344054;border-color:#dfe3eb}.sms-btn-light:hover{background:#f8f7fb;color:#344054}
.sms-side-sticky{position:sticky;top:20px}.sms-stat-list{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.sms-stat{padding:12px;background:#fafbfc;border:1px solid #edf0f4;border-radius:10px}.sms-stat span{display:block;font-size:.72rem;color:#667085}.sms-stat strong{display:block;font-size:1.2rem;margin-top:3px}
.sms-phone{max-width:280px;margin:4px auto 0;border:8px solid #202938;border-radius:28px;overflow:hidden;background:#f7f8fa;box-shadow:0 14px 35px rgba(16,24,40,.12)}
.sms-phone-top{background:#fff;padding:13px;text-align:center;border-bottom:1px solid #edf0f4}.sms-phone-top strong{display:block;font-size:.8rem}.sms-phone-top small{color:#667085;font-size:.68rem}
.sms-phone-body{min-height:175px;padding:18px 13px}.sms-phone-bubble{background:#e8e5ed;color:#202939;border-radius:13px 13px 13px 3px;padding:12px;font-size:.8rem;line-height:1.5;white-space:pre-wrap;overflow-wrap:anywhere;min-height:55px}
.sms-preview-placeholder{color:#98a2b3;font-style:italic}
.sms-alert{border-radius:10px;padding:12px 14px;font-size:.82rem}
@media(max-width:900px){.sms-create-grid{grid-template-columns:1fr}.sms-side-sticky{position:static}}
@media(max-width:560px){.sms-create{padding:0 13px}.sms-steps{grid-template-columns:1fr}.sms-audience-grid,.sms-custom-grid{grid-template-columns:1fr}.sms-form-actions .sms-btn{width:100%}}
</style>

<main class="sms-create">
    <header class="sms-create-head">
        <div><div class="sms-kicker">SHENA · Messaging</div><h1>Create SMS campaign</h1><p>Choose who should receive the message, compose it and review before saving.</p></div>
        <a class="sms-back" href="/admin/bulk-sms"><i class="fas fa-arrow-left"></i> Back to campaigns</a>
    </header>

    <?php if (isset($_SESSION['errors'])): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert"><strong>Please fix the following:</strong><ul class="mb-0 mt-2"><?php foreach ($_SESSION['errors'] as $error): ?><li><?= htmlspecialchars($error, ENT_QUOTES) ?></li><?php endforeach; ?></ul><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>
        <?php unset($_SESSION['errors']); ?>
    <?php endif; ?>

    <div class="sms-steps" aria-label="Campaign steps">
        <div class="sms-step active"><b>1</b> Campaign details</div><div class="sms-step"><b>2</b> Audience</div><div class="sms-step"><b>3</b> Schedule & review</div>
    </div>

    <form method="POST" action="/admin/bulk-sms/store" id="campaignForm">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES) ?>">
        <div class="sms-create-grid">
            <div>
                <section class="sms-card">
                    <div class="sms-card-head"><h2>01 · Campaign details</h2><p>Give the campaign an internal name and write the message members will receive.</p></div>
                    <div class="sms-card-body">
                        <div class="sms-form-row"><label class="sms-label" for="title">Campaign name <span class="text-danger">*</span></label><input type="text" class="sms-field" id="title" name="title" value="<?= old('title') ?>" placeholder="e.g. December contribution reminder" required><div class="sms-help">Only staff see this name. It helps identify the campaign in reports.</div></div>
                        <div class="sms-form-row"><label class="sms-label" for="message">Message <span class="text-danger">*</span></label><textarea class="sms-field sms-message-field" id="message" name="message" rows="5" maxlength="480" required placeholder="Write a clear message for your members..."><?= old('message') ?></textarea>
                            <div class="sms-count-line"><span id="charCount" aria-live="polite">0 / 480 characters</span><span class="sms-segment-chip" id="smsSegments">0 SMS segments</span></div>
                            <div class="sms-help">The current limit is 480 characters (up to 3 standard SMS segments). Personal and payment information should be checked before sending.</div>
                        </div>
                    </div>
                </section>

                <section class="sms-card">
                    <div class="sms-card-head"><h2>02 · Choose recipients</h2><p>Start with a member group or narrow the audience using custom filters.</p></div>
                    <div class="sms-card-body">
                        <div class="sms-audience-grid">
                            <label class="sms-audience-option"><input type="radio" name="target_audience" value="all_members" <?= old('target_audience') === 'all_members' ? 'checked' : '' ?> required><span><strong>All members</strong><small><?= number_format($stats['total_members'] ?? 0) ?> records</small></span></label>
                            <label class="sms-audience-option"><input type="radio" name="target_audience" value="active" <?= old('target_audience') === 'active' ? 'checked' : '' ?>><span><strong>Active members</strong><small><?= number_format($stats['active_count'] ?? 0) ?> records</small></span></label>
                            <label class="sms-audience-option"><input type="radio" name="target_audience" value="grace_period" <?= old('target_audience') === 'grace_period' ? 'checked' : '' ?>><span><strong>Grace period</strong><small><?= number_format($stats['grace_period_count'] ?? 0) ?> records</small></span></label>
                            <label class="sms-audience-option"><input type="radio" name="target_audience" value="defaulted" <?= old('target_audience') === 'defaulted' ? 'checked' : '' ?>><span><strong>Defaulted</strong><small><?= number_format($stats['defaulted_count'] ?? 0) ?> records</small></span></label>
                            <label class="sms-audience-option"><input type="radio" name="target_audience" value="custom" <?= old('target_audience') === 'custom' ? 'checked' : '' ?>><span><strong>Custom audience</strong><small>Apply package, status or date filters</small></span></label>
                        </div>
                        <div id="customFilters" class="sms-custom-box" style="display:none">
                            <div class="sms-custom-grid">
                                <div><label class="sms-label" for="filter_package">Membership package</label><select class="sms-field" id="filter_package" name="filter_package"><option value="">All packages</option><option value="individual" <?= old('filter_package') === 'individual' ? 'selected' : '' ?>>Individual</option><option value="family" <?= old('filter_package') === 'family' ? 'selected' : '' ?>>Family</option><option value="extended_family_1" <?= old('filter_package') === 'extended_family_1' ? 'selected' : '' ?>>Extended Family 1</option><option value="extended_family_2" <?= old('filter_package') === 'extended_family_2' ? 'selected' : '' ?>>Extended Family 2</option><option value="executive" <?= old('filter_package') === 'executive' ? 'selected' : '' ?>>Executive</option></select></div>
                                <div><label class="sms-label" for="filter_status">Member status</label><select class="sms-field" id="filter_status" name="filter_status"><option value="">All statuses</option><option value="active" <?= old('filter_status') === 'active' ? 'selected' : '' ?>>Active</option><option value="grace_period" <?= old('filter_status') === 'grace_period' ? 'selected' : '' ?>>Grace period</option><option value="defaulted" <?= old('filter_status') === 'defaulted' ? 'selected' : '' ?>>Defaulted</option><option value="inactive" <?= old('filter_status') === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div>
                                <div><label class="sms-label" for="filter_joined_after">Joined from</label><input type="date" class="sms-field" id="filter_joined_after" name="filter_joined_after"></div>
                                <div><label class="sms-label" for="filter_joined_before">Joined to</label><input type="date" class="sms-field" id="filter_joined_before" name="filter_joined_before"></div>
                            </div>
                            <div class="d-flex gap-2 flex-wrap align-items-center mt-3"><button type="button" class="sms-inline-btn" id="previewBtn"><i class="fas fa-users"></i> Preview audience</button><div id="previewResult" class="small text-muted" aria-live="polite">Choose filters, then preview the matching recipient count.</div></div>
                        </div>
                    </div>
                </section>

                <section class="sms-card">
                    <div class="sms-card-head"><h2>03 · Schedule & review</h2><p>Save as a draft or set a date and time for later processing.</p></div>
                    <div class="sms-card-body">
                        <label class="sms-schedule"><input type="checkbox" id="scheduleCheckbox"><span><strong>Schedule this campaign</strong><small>Leave unchecked to save it as a draft for staff review.</small></span></label>
                        <div id="scheduleInput" class="sms-form-row mt-3" style="display:none"><label class="sms-label" for="scheduled_at">Send date and time</label><input type="datetime-local" class="sms-field" id="scheduled_at" name="scheduled_at"><div class="sms-help">Confirm the intended time before saving the scheduled campaign.</div></div>
                        <div class="sms-form-actions"><button type="submit" class="sms-btn sms-btn-primary"><i class="fas fa-save"></i> Save campaign</button><a href="/admin/bulk-sms" class="sms-btn sms-btn-light">Cancel</a></div>
                    </div>
                </section>
            </div>

            <aside class="sms-side-sticky">
                <section class="sms-card"><div class="sms-card-head"><h2>Audience overview</h2><p>Current member counts from SHENA.</p></div><div class="sms-card-body"><div class="sms-stat-list">
                    <div class="sms-stat"><span>Total members</span><strong><?= number_format($stats['total_members'] ?? 0) ?></strong></div>
                    <div class="sms-stat"><span>SMS enabled</span><strong><?= number_format($stats['sms_enabled_count'] ?? 0) ?></strong></div>
                    <div class="sms-stat"><span>Active</span><strong><?= number_format($stats['active_count'] ?? 0) ?></strong></div>
                    <div class="sms-stat"><span>Grace period</span><strong><?= number_format($stats['grace_period_count'] ?? 0) ?></strong></div>
                </div><div class="sms-help mt-3">The final audience is determined by the selected group, filters and member notification preferences.</div></div></section>

                <section class="sms-card"><div class="sms-card-head"><h2>Message preview</h2><p>Preview updates as you type.</p></div><div class="sms-card-body">
                    <div class="sms-phone"><div class="sms-phone-top"><strong>SHENA</strong><small>SMS message preview</small></div><div class="sms-phone-body"><div id="smsLivePreview" class="sms-phone-bubble"><span class="sms-preview-placeholder">Your message will appear here.</span></div></div></div>
                    <div class="sms-help text-center mt-3">Preview only. Saving a campaign does not confirm delivery.</div>
                </div></section>

                <div class="sms-alert alert-info"><i class="fas fa-shield-alt"></i> Always verify the audience and message content before any campaign is sent.</div>
            </aside>
        </div>
    </form>
</main>

<script>
(() => {
    const message = document.getElementById('message');
    const charCount = document.getElementById('charCount');
    const segments = document.getElementById('smsSegments');
    const livePreview = document.getElementById('smsLivePreview');
    const audienceRadios = document.querySelectorAll('input[name="target_audience"]');
    const customFilters = document.getElementById('customFilters');
    const scheduleCheckbox = document.getElementById('scheduleCheckbox');
    const scheduleInput = document.getElementById('scheduleInput');

    function updateMessagePreview() {
        const value = message.value || '';
        const count = value.length;
        const parts = count === 0 ? 0 : Math.ceil(count / 160);
        charCount.textContent = count + ' / 480 characters';
        segments.textContent = parts + ' SMS segment' + (parts === 1 ? '' : 's');
        segments.style.background = parts > 3 ? '#feeceb' : '#f3edfa';
        segments.style.color = parts > 3 ? '#b42318' : '#60388d';
        livePreview.textContent = value || 'Your message will appear here.';
        livePreview.classList.toggle('sms-preview-placeholder', !value);
    }
    function updateAudienceFields() {
        const selected = document.querySelector('input[name="target_audience"]:checked');
        customFilters.style.display = selected && selected.value === 'custom' ? 'block' : 'none';
    }
    message.addEventListener('input', updateMessagePreview);
    audienceRadios.forEach(radio => radio.addEventListener('change', updateAudienceFields));
    scheduleCheckbox.addEventListener('change', () => {
        scheduleInput.style.display = scheduleCheckbox.checked ? 'block' : 'none';
        if (!scheduleCheckbox.checked) document.getElementById('scheduled_at').value = '';
    });
    updateMessagePreview();
    updateAudienceFields();

    document.getElementById('previewBtn').addEventListener('click', async () => {
        const selected = document.querySelector('input[name="target_audience"]:checked');
        const result = document.getElementById('previewResult');
        if (!selected) {
            result.textContent = 'Select a target audience first.';
            return;
        }
        const params = new URLSearchParams({
            target_audience: selected.value,
            filter_package: document.getElementById('filter_package').value,
            filter_status: document.getElementById('filter_status').value,
            filter_joined_after: document.getElementById('filter_joined_after').value,
            filter_joined_before: document.getElementById('filter_joined_before').value
        });
        result.textContent = 'Checking recipients…';
        try {
            const response = await fetch('/admin/bulk-sms/preview-recipients?' + params.toString(), {headers:{'Accept':'application/json'}});
            if (!response.ok) throw new Error('Preview request failed');
            const data = await response.json();
            const count = Number(data.count);
            result.textContent = Number.isFinite(count) ? count.toLocaleString() + ' matching recipients' : 'Audience preview is unavailable.';
        } catch (error) {
            result.textContent = 'Could not load the audience preview. You can still save the campaign and review its audience.';
        }
    });
})();
</script>
<?php include __DIR__ . '/../../layouts/admin-footer.php'; ?>
