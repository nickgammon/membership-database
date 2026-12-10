<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Log in.
 */
require_once __DIR__ . '/include/bootstrap.php';

if (Auth::isLoggedIn()) {
    redirect(Auth::landingPage());
}

$username = '';
$error    = null;

// Where to go after logging in.  Auth::requireLogin() passes the whole request
// URI, which includes the directory the application is installed in, so reduce
// it to a page name and query string and then insist it is one of our own
// pages.  A white list rather than a pattern, so that neither somebody else's
// site nor a page that does not exist can be reached from here.
const NEXT_PAGES = ['members.php', 'member.php', 'account.php',
                    'labels.php', 'label_setup.php',
                    'setup.php', 'groups.php', 'contact_types.php',
                    'emails.php', 'tags.php', 'member_categories.php',
                    'summary.php', 'audit.php', 'backups.php',
                    'activity.php'];

$next = getStr('next') !== '' ? getStr('next') : postStr('next');
$tail = str_contains($next, '?') ? substr($next, strpos($next, '?')) : '';
$page = preg_replace('#^.*/#', '', (string) strtok($next, '?'));

if (!in_array($page, NEXT_PAGES, true) || !preg_match('#^(\?[A-Za-z0-9_=&%.+-]*)?$#', $tail)) {
    $next = '';
} else {
    $next = $page . $tail;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $username = postStr('username');

    if (Auth::login($username, (string) ($_POST['password'] ?? ''), $error)) {
        setFlash('Welcome, ' . Auth::name() . '.');
        // Only now is it known what this person may see, so the default
        // landing page is chosen here rather than above.
        redirect($next !== '' ? $next : Auth::landingPage());
    }
}

Page::top('Log in', '');
?>
<div class="login-box">
  <h1>Membership database</h1>
  <p class="login-blurb">
    This is the in-house membership register for
    <?= he((string) config('society.name')) ?>.
    Committee members with a login may sign in below.
  </p>

<?php if ($error !== null): ?>
  <?php Page::notice($error, 'error'); ?>
<?php elseif (getStr('loggedout') !== ''): ?>
  <?php Page::notice('You have been logged out.'); ?>
<?php endif; ?>

  <form method="post" action="login.php" class="stack">
    <?= csrfField() ?>
    <input type="hidden" name="next" value="<?= he($next) ?>">

    <p>
      <label for="username">Username</label>
      <input type="text" id="username" name="username" value="<?= he($username) ?>"
             autocomplete="username" autocapitalize="none" autofocus required>
    </p>
    <p>
      <label for="password">Password</label>
      <input type="password" id="password" name="password"
             autocomplete="current-password" required>
    </p>
    <p>
      <button type="submit" class="primary">Log in</button>
    </p>
  </form>

  <p class="login-footnote">
    Forgotten your password? Ask the secretary to reset it &mdash;
    there is no automatic reset yet.
  </p>
</div>
<?php
Page::bottom();
