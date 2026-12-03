<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Your own account: change your password, and see and revoke the browsers you
 * are signed in on.
 *
 * The browser list is the visible face of the session table — the mechanism
 * that lets an administrator work from the museum, from home and from a phone
 * at the same time, and sign out a machine they no longer trust.
 */
require_once __DIR__ . '/include/bootstrap.php';

Auth::requireLogin();

$me     = Auth::member();
$myId   = (int) $me['Member_ID'];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $action = postStr('action');

    // -----------------------------------------------------------------
    if ($action === 'change_password') {
        // Tidied here, not just in Auth, so that the match and the length
        // check see the value that will actually be stored.
        $current = Auth::tidyPassword((string) ($_POST['current_password'] ?? ''));
        $new     = Auth::tidyPassword((string) ($_POST['new_password'] ?? ''));
        $confirm = Auth::tidyPassword((string) ($_POST['new_password_confirm'] ?? ''));

        if (!password_verify($current, (string) $me['Password_Hash'])) {
            $errors[] = 'That is not your current password.';
            Auth::audit('password_change_failed', 'Wrong current password', $myId);
        } elseif ($new !== $confirm) {
            $errors[] = 'The two new passwords did not match.';
        } else {
            $problem = Auth::passwordProblem($new);
            if ($problem !== null) {
                $errors[] = $problem;
            }
        }

        if (!$errors) {
            // Changing the password signs every browser out, including this
            // one, so log straight back in rather than bouncing to the form.
            Auth::setPassword($myId, $new);
            Auth::login((string) $me['Username'], $new);
            setFlash('Your password has been changed. Every other browser has been signed out.');
            redirect('account.php');
        }
    }

    // -----------------------------------------------------------------
    if ($action === 'set_theme') {
        $theme = postStr('theme');
        $store = in_array($theme, Auth::THEMES, true) ? $theme : null;

        Database::update(MEMBER_TABLE, ['Theme' => $store], '`Member_ID` = ?', [$myId]);
        Auth::audit('theme_set', 'Appearance set to ' . ($store ?? 'follow the device'), $myId);

        setFlash('Appearance saved.');
        redirect('account.php');
    }

    // -----------------------------------------------------------------
    if ($action === 'revoke') {
        $sessionId = reqInt('session_id');
        if ($sessionId !== null) {
            if ($sessionId === Auth::sessionId()) {
                // Revoking the browser you are sitting at is just a logout.
                Auth::logout();
                redirect('login.php?loggedout=1');
            }
            Auth::revokeSession($sessionId, $myId);
            setFlash('That browser has been signed out.');
        }
        redirect('account.php');
    }

    // -----------------------------------------------------------------
    if ($action === 'revoke_others') {
        foreach (Auth::sessionsOf($myId) as $s) {
            if ((int) $s['Session_ID'] !== Auth::sessionId()) {
                Auth::revokeSession((int) $s['Session_ID'], $myId);
            }
        }
        setFlash('Every other browser has been signed out.');
        redirect('account.php');
    }
}

$sessions = Auth::sessionsOf($myId);

/**
 * Turn a user-agent string into something a committee member can recognise.
 * Crude on purpose: it only has to distinguish "my laptop" from "my phone".
 */
function describeBrowser(?string $agent): string
{
    $agent = (string) $agent;
    if ($agent === '') {
        return 'Unknown browser';
    }

    $browser = 'Browser';
    foreach (['Edg' => 'Edge', 'OPR' => 'Opera', 'Firefox' => 'Firefox',
              'Chrome' => 'Chrome', 'Safari' => 'Safari'] as $needle => $name) {
        if (str_contains($agent, $needle)) {
            $browser = $name;
            break;
        }
    }

    $platform = '';
    foreach (['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android',
              'Windows' => 'Windows', 'Macintosh' => 'Mac', 'Linux' => 'Linux'] as $needle => $name) {
        if (str_contains($agent, $needle)) {
            $platform = $name;
            break;
        }
    }

    return $platform !== '' ? "{$browser} on {$platform}" : $browser;
}

Page::top('My account', '');
?>
<h1>My account</h1>

<?php foreach ($errors as $e): ?>
  <?php Page::notice($e, 'error'); ?>
<?php endforeach; ?>

<section class="panel">
  <h2>Who you are</h2>
  <dl class="facts">
    <dt>Name</dt><dd><?= he(Auth::name()) ?></dd>
    <dt>Username</dt><dd><?= he((string) $me['Username']) ?></dd>
    <dt>Groups</dt><dd><?= he(implode(', ', Auth::groups())) ?: 'none' ?></dd>
    <dt>Member since</dt><dd><?= he(showDate($me['Date_Joined'])) ?: 'not recorded' ?></dd>
  </dl>
  <p class="hint">
    To correct your name or contact details, open
    <a href="member.php?id=<?= $myId ?>">your member record</a>.
  </p>
</section>

<section class="panel">
  <h2>Appearance</h2>
  <p class="hint">
    Your own choice, remembered against your name rather than in this browser,
    so it follows you to any computer you sign in on.
  </p>
  <form method="post" action="account.php" class="stack">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="set_theme">
    <?php $current = $me['Theme'] ?? ''; ?>
    <ul class="groups-list">
      <?php foreach ([
          ''      => ['Match my device', 'Light or dark, as the computer or phone is set.'],
          'light' => ['Light',           'Always light, whatever the device says.'],
          'dark'  => ['Dark',            'Always dark, whatever the device says.'],
      ] as $value => [$label, $note]): ?>
        <li>
          <label>
            <input type="radio" name="theme" value="<?= he($value) ?>"
              <?= (string) $current === $value ? ' checked' : '' ?>>
            <?= he($label) ?>
            <span class="hint"><?= he($note) ?></span>
          </label>
        </li>
      <?php endforeach; ?>
    </ul>
    <p><button type="submit">Save appearance</button></p>
  </form>
</section>

<section class="panel">
  <h2>Change your password</h2>
  <form method="post" action="account.php" class="stack">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="change_password">
    <p>
      <label for="current_password">Current password</label>
      <input type="password" id="current_password" name="current_password"
             autocomplete="current-password" required>
    </p>
    <div class="grid-2">
      <p>
        <label for="new_password">New password</label>
        <input type="password" id="new_password" name="new_password"
               autocomplete="new-password" required>
        <span class="hint">At least 10 characters.</span>
      </p>
      <p>
        <label for="new_password_confirm">Repeat new password</label>
        <input type="password" id="new_password_confirm" name="new_password_confirm"
               autocomplete="new-password" required>
      </p>
    </div>
    <p><button type="submit" class="primary">Change password</button></p>
  </form>
</section>

<section class="panel">
  <h2>Browsers you are signed in on</h2>
  <p class="hint">
    Signing in on a new computer adds a line here and does not disturb the
    others, so you can work from more than one machine. Sign out any you no
    longer use.
  </p>

  <table class="sessions">
    <thead>
      <tr><th>Browser</th><th>Signed in</th><th>Last used</th><th>Address</th><th></th></tr>
    </thead>
    <tbody>
    <?php foreach ($sessions as $s): ?>
      <?php $isThis = (int) $s['Session_ID'] === Auth::sessionId(); ?>
      <tr<?= $isThis ? ' class="current-session"' : '' ?>>
        <td>
          <?= he(describeBrowser($s['User_Agent'])) ?>
          <?php if ($isThis): ?><span class="badge">this one</span><?php endif; ?>
        </td>
        <td><?= he(showDate(substr((string) $s['Creation_Date'], 0, 10))) ?></td>
        <td><?= he($s['Last_Seen'] ? showDate(substr((string) $s['Last_Seen'], 0, 10)) : '') ?></td>
        <td class="ip"><?= he((string) $s['Remote_IP']) ?></td>
        <td>
          <form method="post" action="account.php" class="inline-form">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="revoke">
            <input type="hidden" name="session_id" value="<?= (int) $s['Session_ID'] ?>">
            <button type="submit" class="danger-link">
              <?= $isThis ? 'Sign out' : 'Sign this one out' ?>
            </button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <?php if (count($sessions) > 1): ?>
    <form method="post" action="account.php" class="inline-form"
          onsubmit="return confirm('Sign out every browser except this one?');">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="revoke_others">
      <button type="submit">Sign out all the others</button>
    </form>
  <?php endif; ?>
</section>
<?php
Page::bottom();
