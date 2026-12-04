<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/store.php';
require_once __DIR__ . '/includes/mailer.php';
session_start();

// Openings are managed in admin (Job posts); applications and CVs go to admin (Applications).
$jobs = array_values(array_filter(store('jobs'), fn($j) => !empty($j['open'])));
$positions = array_merge(array_column($jobs, 'title'), ['General application']);
$experience = ['Fresher', '1-3 years', '3-5 years', '5-10 years', '10+ years'];

$errors = [];
$old = ['name' => '', 'email' => '', 'phone' => '', 'position' => '', 'experience' => '', 'city' => '', 'message' => ''];
if (isset($_GET['job']) && ($j = find_by_id($jobs, (string)$_GET['job']))) $old['position'] = $j['title'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($old as $k => $_) $old[$k] = field($k, $k === 'message' ? 2000 : 150);

    $errors = form_guard();
    if ($old['name'] === '' || mb_strlen($old['name']) > 100) $errors[] = 'Please enter your name.';
    if (!filter_var($old['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Please enter a valid email.';
    if (!preg_match('/^[0-9 +\-()]{7,20}$/', $old['phone'])) $errors[] = 'Please enter a valid phone number.';
    if (!in_array($old['position'], $positions, true)) $errors[] = 'Please choose a position.';
    if (!in_array($old['experience'], $experience, true)) $errors[] = 'Please choose your experience.';
    if ($old['city'] === '' || mb_strlen($old['city']) > 80) $errors[] = 'Please enter your current city.';

    // CV: required, real PDF/DOC/DOCX (checked from the file's first bytes), saved under a random name.
    $cv = $_FILES['cv'] ?? null;
    $problem = upload_problem($cv, RESUME_MAX);
    $type = '';
    if ($problem === 'none') $errors[] = 'Please attach your CV.';
    elseif ($problem !== '') $errors[] = $problem;
    elseif (!($type = resume_type($cv['tmp_name']))) $errors[] = 'CV must be a PDF, DOC or DOCX file.';

    if (!$errors && rate_limited('apply', 5, 3600)) $errors[] = 'Too many applications from your connection. Please try again in an hour.';

    if (!$errors) {
        if (!is_dir(RESUME_DIR)) mkdir(RESUME_DIR, 0755, true);
        $stored = new_id() . '.' . $type;
        if (move_uploaded_file($cv['tmp_name'], RESUME_DIR . '/' . $stored)) {
            $orig = preg_replace('/[^A-Za-z0-9._-]+/', '_', pathinfo($cv['name'], PATHINFO_FILENAME));
            $app = ['name' => $old['name'], 'email' => $old['email'], 'phone' => $old['phone'], 'position' => $old['position'],
                    'experience' => $old['experience'], 'location' => $old['city'], 'message' => $old['message'],
                    'id' => new_id(), 'file' => $stored, 'file_name' => substr($orig, 0, 60) . '.' . $type, 'created' => time(), 'status' => 'new'];
            store('applications', function ($d) use ($app) { array_unshift($d, $app); return $d; });
            $_SESSION['last_post'] = time();
            header('Location: /careers?sent=1#apply', true, 303);
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); // visitor sees the thank-you page before mail goes out
            notify_submission('application', $old);
            exit;
        }
        $errors[] = 'Sorry, we could not save your application. Please email your CV to ' . EMAIL . '.';
    } elseif ($cv && $cv['error'] === UPLOAD_ERR_OK) {
        $errors[] = 'Please attach your CV again.'; // browsers don't keep file inputs after a failed submit
    }
}
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));

$title = 'Careers';
$desc  = 'Join OctaPower — careers for electrical, mechanical and civil engineers, site supervisors, HSE officers and project managers in power infrastructure.';
require __DIR__ . '/includes/header.php';
page_hero('Careers', 'Build the grid. <span class="grad-text">Build your career.</span>', 'Work on landmark energy projects with a team that invests in your growth and goes home safe every day.', 'lineman');
?>

<section class="sec sec-alt">
  <div class="wrap">
    <div class="sec-head center reveal"><p class="eyebrow">Life at OctaPower</p><h2>Why engineers choose us</h2></div>
    <div class="grid g4 stagger">
      <div class="card"><div class="ibox"><?= icon('tower') ?></div><h3>Real Projects</h3><p>Hands-on exposure to 400 kV substations and GW-scale solar from year one.</p></div>
      <div class="card"><div class="ibox"><?= icon('gear') ?></div><h3>Learning</h3><p>Sponsored certifications, software training and mentorship by senior engineers.</p></div>
      <div class="card"><div class="ibox"><?= icon('shield') ?></div><h3>Safety &amp; Care</h3><p>Medical insurance, site allowances and a genuine zero-harm culture.</p></div>
      <div class="card"><div class="ibox"><?= icon('users') ?></div><h3>Fast Growth</h3><p>Performance-driven promotions and leadership roles on new divisions.</p></div>
    </div>
  </div>
</section>

<section class="sec" id="openings" style="scroll-margin-top:80px">
  <div class="wrap">
    <div class="sec-head reveal" style="display:flex;justify-content:space-between;align-items:end;gap:20px;flex-wrap:wrap;max-width:none">
      <div><p class="eyebrow">Careers</p><h2 style="margin:0">Current openings</h2></div>
      <span class="jobs-count"><?= count($jobs) ?> open position<?= count($jobs) === 1 ? '' : 's' ?></span>
    </div>
    <?php if (!$jobs): ?>
      <div class="card jobs-empty reveal"><div class="ibox"><?= icon('users') ?></div><p>There are no open positions right now. You are welcome to send your CV below and we will contact you when a suitable role opens.</p></div>
    <?php endif; ?>
    <div class="jobs">
      <?php foreach ($jobs as $j): ?>
      <details class="job reveal">
        <summary>
          <span class="job-title"><?= h($j['title']) ?></span>
          <span class="job-meta">
            <?php if ($j['location'] !== ''): ?><span><?= icon('pin') ?><?= h($j['location']) ?></span><?php endif; ?>
            <?php if ($j['type'] !== ''): ?><span><?= icon('clock') ?><?= h($j['type']) ?></span><?php endif; ?>
            <?php if ($j['experience'] !== ''): ?><span><?= icon('users') ?><?= h($j['experience']) ?></span><?php endif; ?>
          </span>
          <span class="job-toggle" aria-hidden="true">+</span>
        </summary>
        <div class="job-body">
          <?= rich_text($j['description']) ?>
          <a class="btn btn-sm" href="/careers?job=<?= h($j['id']) ?>#apply">Apply for this role <?= icon('arrow') ?></a>
        </div>
      </details>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="sec sec-alt" id="apply" style="scroll-margin-top:80px">
  <div class="wrap contact-grid">
    <div class="reveal">
      <p class="eyebrow">Apply now</p>
      <h2>Send us your application</h2>
      <p class="lead">Electrical, mechanical, civil or HSE — if you love building infrastructure, we want to hear from you.</p>
      <ul class="ticks">
        <li><?= icon('check') ?><span><strong>Apply</strong> — fill the form and attach your CV (PDF/DOC, max 5 MB).</span></li>
        <li><?= icon('check') ?><span><strong>HR call</strong> — shortlisted candidates hear from us within 7 days.</span></li>
        <li><?= icon('check') ?><span><strong>Interview</strong> — technical round with the project head, then offer.</span></li>
      </ul>
      <p style="margin-top:24px;color:var(--muted)">Questions? Call <a href="tel:<?= preg_replace('/\s+/', '', PHONE) ?>" style="color:var(--orange);font-weight:700"><?= PHONE ?></a></p>
    </div>

    <form class="form reveal" method="post" action="/careers#apply" enctype="multipart/form-data" novalidate style="--d:.12s">
      <?php if (isset($_GET['sent'])): ?>
        <div class="alert ok" role="status">Thank you! Your application has been received. Our HR team will contact you if your profile matches.</div>
      <?php endif; ?>
      <?php if ($errors): ?>
        <div class="alert err" role="alert"><?= implode('<br>', array_map('e', $errors)) ?></div>
      <?php endif; ?>
      <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
      <input type="hidden" name="MAX_FILE_SIZE" value="<?= RESUME_MAX ?>">
      <div class="hp" aria-hidden="true"><label for="website">Website</label><input id="website" name="website" tabindex="-1" autocomplete="off"></div>
      <div class="fgrid">
        <div><label for="name">Full name *</label><input id="name" name="name" required maxlength="100" autocomplete="name" value="<?= e($old['name']) ?>"></div>
        <div><label for="email">Email *</label><input id="email" name="email" type="email" required maxlength="150" autocomplete="email" value="<?= e($old['email']) ?>"></div>
        <div><label for="phone">Phone *</label><input id="phone" name="phone" type="tel" required maxlength="20" autocomplete="tel" value="<?= e($old['phone']) ?>"></div>
        <div><label for="city">Current city *</label><input id="city" name="city" required maxlength="80" autocomplete="address-level2" value="<?= e($old['city']) ?>"></div>
        <div><label for="position">Position *</label>
          <select id="position" name="position" required>
            <option value="">Select a position</option>
            <?php foreach ($positions as $p): ?><option<?= $old['position'] === $p ? ' selected' : '' ?>><?= e($p) ?></option><?php endforeach; ?>
          </select></div>
        <div><label for="experience">Experience *</label>
          <select id="experience" name="experience" required>
            <option value="">Select</option>
            <?php foreach ($experience as $x): ?><option<?= $old['experience'] === $x ? ' selected' : '' ?>><?= e($x) ?></option><?php endforeach; ?>
          </select></div>
        <div class="full"><label for="cv">Upload CV * <small style="font-weight:500;color:var(--muted)">(PDF, DOC, DOCX — max 5 MB)</small></label>
          <input id="cv" name="cv" type="file" required accept=".pdf,.doc,.docx,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document"></div>
        <div class="full"><label for="message">Cover note</label><textarea id="message" name="message" maxlength="2000" placeholder="Key projects, certifications, notice period…"><?= e($old['message']) ?></textarea></div>
        <div class="full"><button class="btn" type="submit">Submit Application <?= icon('arrow') ?></button></div>
      </div>
    </form>
  </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
