<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['file' => 'bugs', 'active' => 'company', 'suffix' => 'Bug Tracker', 'description' => 'Report a problem with the OxyFit public website or product using the public Bug Tracker.']);
$bugTypes = ['Website', 'Account & login', 'Payments', 'Mobile experience', 'Documentation', 'Other'];
?>
<main id="main">
  <section class="page-hero">
    <div class="container">
      <span class="eyebrow">Public Bug Tracker</span>
      <h1>Report a problem</h1>
      <p>Found something broken on our website, documentation or product experience? Send us a report and we will investigate. You will receive a reference number to include in follow-up emails.</p>
    </div>
  </section>

  <section class="section" style="padding-top:16px">
    <div class="container contact-grid">
      <div>
        <div class="info-card">
          <h3 style="font-size:1.05rem;margin-bottom:6px">Before you report</h3>
          <ul class="ticks" role="list">
            <li><span class="material-symbols-outlined">check_circle</span>Include the page address where it happened</li>
            <li><span class="material-symbols-outlined">check_circle</span>Describe what you expected and what actually happened</li>
            <li><span class="material-symbols-outlined">check_circle</span>Do not include passwords, card numbers or private member records</li>
            <li><span class="material-symbols-outlined">check_circle</span>For account-specific support, sign in and use Support Tickets inside the app</li>
          </ul>
        </div>
        <div class="info-card" style="margin-top:16px">
          <h3 style="font-size:1rem">What happens next?</h3>
          <p style="margin-top:6px;color:var(--muted);font-size:0.92rem">Reports submitted here are stored privately for the OxyFit product team. Public pages never display other people's reports or customer data. For urgent account issues, email <a class="text-link" href="mailto:<?= oxyE(oxyPublicContactEmail()) ?>"><?= oxyE(oxyPublicContactEmail()) ?></a>.</p>
        </div>
      </div>
      <div class="form-card" id="bug-report-form">
        <h2>Submit a bug report</h2>
        <p>Fields marked with an asterisk are required.</p>
        <form data-bug-form novalidate>
          <div class="form-grid">
            <div class="form-status" data-form-status role="status" aria-live="polite" hidden></div>
            <div class="field">
              <label for="b-type">Area <span class="req">*</span></label>
              <select id="b-type" name="bugType" class="select">
<?php foreach ($bugTypes as $t): ?>
                <option value="<?= oxyE($t) ?>"><?= oxyE($t) ?></option>
<?php endforeach; ?>
              </select>
            </div>
            <div class="field">
              <label for="b-subject">Subject <span class="req">*</span></label>
              <input id="b-subject" name="subject" class="input" placeholder="Short summary of the problem" required>
              <span class="field-error"></span>
            </div>
            <div class="field">
              <label for="b-name">Your name <span class="opt">(optional)</span></label>
              <input id="b-name" name="name" class="input" autocomplete="name" placeholder="Your name">
            </div>
            <div class="field">
              <label for="b-email">Email <span class="opt">(optional)</span></label>
              <input id="b-email" name="email" type="email" class="input" autocomplete="email" placeholder="you@example.com">
              <span class="field-error"></span>
            </div>
            <div class="field full">
              <label for="b-url">Page address <span class="opt">(optional)</span></label>
              <input id="b-url" name="pageUrl" class="input" placeholder="https://www.oxyfit.org/..." inputmode="url">
            </div>
            <div class="field full">
              <label for="b-env">Device / browser <span class="opt">(optional)</span></label>
              <input id="b-env" name="environment" class="input" placeholder="e.g. iPhone Safari, Windows Chrome">
            </div>
            <div class="field full">
              <label for="b-desc">What happened? <span class="req">*</span></label>
              <textarea id="b-desc" name="description" class="textarea" placeholder="Steps to reproduce, what you expected and what happened instead. Do not include private member data or passwords." required></textarea>
              <span class="field-error"></span>
            </div>
            <div class="field full">
              <label for="b-captcha">Security check <span class="req">*</span></label>
              <div class="verify-box">
                <span class="verify-q" data-captcha-question aria-live="polite"><span class="material-symbols-outlined">shield</span>Loading…</span>
                <input id="b-captcha" name="captchaAnswer" class="input" inputmode="numeric" autocomplete="off" placeholder="Answer">
                <button type="button" class="verify-refresh" data-captcha-refresh><span class="material-symbols-outlined">refresh</span>New check</button>
              </div>
              <small style="color:var(--muted);font-size:0.8rem">Solve the sum so we know you are not a bot.</small>
              <span class="field-error"></span>
            </div>
            <div class="hp-field" aria-hidden="true"><label for="b-website">Leave this empty</label><input id="b-website" name="website" tabindex="-1" autocomplete="off"></div>
            <div class="form-foot">
              <small>We use your email only to follow up on this report. See our <a href="privacy">privacy policy</a>.</small>
              <button type="submit" class="btn btn-primary" data-submit>Submit report</button>
            </div>
          </div>
        </form>
      </div>
    </div>
  </section>
</main>
<?php oxyPublicFooter(); ?>
