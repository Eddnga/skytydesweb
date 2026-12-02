<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_role('superadmin');

$fields = [
    'ga_id' => ['Google Analytics Measurement ID', 'Google Analytics → Admin → Data streams → your website. Looks like G-AB12CD34EF. Pasting the whole code snippet also works. Your own visits while logged in to the dashboard are not counted.'],
    'google_verification' => ['Google Search Console verification', 'In Search Console add the property https://' . (parse_url(abs_url(''), PHP_URL_HOST) ?: 'skytydessafaris.com') . ', choose “HTML tag”, and paste the whole tag or just the code.'],
    'bing_verification' => ['Bing Webmaster Tools verification', 'Optional — Bing also feeds ChatGPT and Copilot search. Easiest: in Bing Webmaster Tools choose “Import from Google Search Console”. Otherwise paste the msvalidate.01 tag or code.'],
];

if (is_post()) {
    csrf_check();
    $changed = [];
    foreach ($fields as $k => $f) {
        $v = mb_substr(trim((string) ($_POST[$k] ?? '')), 0, 500);
        if ($v !== setting($k)) $changed[] = $f[0];
        set_setting($k, $v);
    }
    audit('update', 'settings', null, ['changed' => $changed ?: ['nothing (saved again)']]);
    flash('ok', 'Saved.' . (in_array($fields['google_verification'][0], $changed, true) ? ' Now click “Verify” in Search Console.' : ''));
    redirect('admin/tracking.php');
}
$ga = ga_id(); $gsc = verification_code('google_verification'); $bing = verification_code('bing_verification');
$site = abs_url('');
admin_header('Analytics & search', 'tech:tracking');
?>
<div class="stats">
  <div class="stat card <?= $ga ? '' : 'hl' ?>"><?= icon('chart', 22) ?><b><?= $ga ? h($ga) : 'Not connected' ?></b><span>Google Analytics</span></div>
  <div class="stat card <?= $gsc ? '' : 'hl' ?>"><?= icon('globe', 22) ?><b><?= $gsc ? 'Code added' : 'Not verified' ?></b><span>Google Search Console</span></div>
  <div class="stat card"><?= icon('globe', 22) ?><b><?= $bing ? 'Code added' : 'Not added' ?></b><span>Bing Webmaster</span></div>
</div>
<div class="cols wide-first">
<section class="card">
  <h2 class="card-title">Codes</h2>
  <form method="post" class="form pad">
    <?= csrf_field() ?>
    <?php foreach ($fields as $k => $f): ?>
      <label><?= h($f[0]) ?><input name="<?= h($k) ?>" value="<?= h((string) setting($k)) ?>" autocomplete="off"></label>
      <p class="hint"><?= h($f[1]) ?></p>
    <?php endforeach; ?>
    <button class="btn"><?= icon('check', 18) ?> Save</button>
  </form>
</section>
<section class="card">
  <h2 class="card-title">Give these to Google &amp; Bing</h2>
  <div class="pad">
    <p class="small muted">After verifying, submit the sitemap in Search Console → Sitemaps.</p>
    <?php foreach (['Sitemap' => abs_url('sitemap.xml'), 'Robots file' => abs_url('robots.txt'), 'AI summary (llms.txt)' => abs_url('llms.txt')] as $l => $u): ?>
      <label class="small"><?= h($l) ?></label>
      <div class="sharerow"><input readonly value="<?= h($u) ?>"><button type="button" class="btn ghost sm" data-copy="<?= h($u) ?>">Copy</button></div>
    <?php endforeach; ?>
    <h3 class="sub" style="margin-top:18px">Open</h3>
    <ul class="checks">
      <li><a href="https://search.google.com/search-console" target="_blank" rel="noopener">Google Search Console</a></li>
      <li><a href="https://analytics.google.com/" target="_blank" rel="noopener">Google Analytics</a></li>
      <li><a href="https://www.bing.com/webmasters" target="_blank" rel="noopener">Bing Webmaster Tools</a></li>
      <li><a href="https://pagespeed.web.dev/analysis?url=<?= rawurlencode($site) ?>" target="_blank" rel="noopener">PageSpeed test for this site</a></li>
      <li><a href="https://search.google.com/test/rich-results?url=<?= rawurlencode($site) ?>" target="_blank" rel="noopener">Rich results test (schema)</a></li>
    </ul>
    <p class="hint">Page titles and descriptions for Google are content, so they stay in <a href="<?= url('admin/settings.php') ?>">Site settings</a> and on each tour, destination and blog post.</p>
  </div>
</section>
</div>
<?php admin_footer();
