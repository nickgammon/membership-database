<?php
/**
 * View, add and edit one member: their details, their contact details and
 * which groups they belong to.
 *
 * The core fields, the groups and the existing contact rows are all in one
 * form and saved by one POST, so an editor can change a surname, correct an
 * email address and tick a group in a single action.  The login credentials
 * are a separate form, so that a password can never be changed by accident
 * while fixing a phone number.
 */
require_once __DIR__ . '/include/bootstrap.php';

Auth::requireLogin();

$id    = reqInt('id');
$isNew = $id === null;

$contactTypes = Database::fetchAll(
    'SELECT * FROM `' . CONTACT_TYPE_TABLE . '` ORDER BY `Sort_Order`, `Description`'
);
$allGroups = Database::fetchAll(
    'SELECT * FROM `' . GROUP_TABLE . '` ORDER BY `Sort_Order`, `Name`'
);

$member = null;
if (!$isNew) {
    $member = Database::fetchOne(
        'SELECT * FROM `' . MEMBER_TABLE . '` WHERE `Member_ID` = ?', [$id]
    );
    if (!$member) {
        Page::top('Member not found');
        Page::notice('There is no member with that number. It may have been deleted.', 'error');
        echo '<p><a href="members.php">Back to the member list</a></p>';
        Page::bottom();
        exit;
    }
}

$errors = [];


// ===========================================================================
// POST
// ===========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $action = postStr('action');

    // -----------------------------------------------------------------
    // Delete the member outright.
    // -----------------------------------------------------------------
    if ($action === 'delete' && !$isNew) {
        if ($id === Auth::memberId()) {
            $errors[] = 'You cannot delete your own record while you are logged in as that member.';
        } else {
            $name = trim($member['Given_Name'] . ' ' . $member['Family_Name']);
            // Contacts, group memberships and sessions go with it: the foreign
            // keys are ON DELETE CASCADE.  The audit rows deliberately remain.
            Database::execute('DELETE FROM `' . MEMBER_TABLE . '` WHERE `Member_ID` = ?', [$id]);
            Auth::audit('member_deleted', "Deleted member {$id}: {$name}");
            setFlash("Deleted {$name}.", 'warn');
            redirect('members.php');
        }
    }

    // -----------------------------------------------------------------
    // Set or change the login.
    // -----------------------------------------------------------------
    if ($action === 'set_login' && !$isNew) {
        $username = postStr('username');
        $password = (string) ($_POST['password'] ?? '');
        $confirm  = (string) ($_POST['password_confirm'] ?? '');

        if ($username === '') {
            $errors[] = 'A login needs a username.';
        } elseif (!preg_match('/^[A-Za-z0-9._-]{3,60}$/', $username)) {
            $errors[] = 'A username may be 3 to 60 letters, digits, dots, dashes or underscores.';
        } elseif (Database::exists(MEMBER_TABLE, '`Username` = ? AND `Member_ID` <> ?', [$username, $id])) {
            $errors[] = 'Another member already uses that username.';
        }

        $hasPassword = $member['Password_Hash'] !== null && $member['Password_Hash'] !== '';

        if ($password === '' && !$hasPassword) {
            $errors[] = 'Please set a password as well, or the login cannot be used.';
        } elseif ($password !== '') {
            if ($password !== $confirm) {
                $errors[] = 'The two passwords did not match.';
            } else {
                $problem = Auth::passwordProblem($password);
                if ($problem !== null) {
                    $errors[] = $problem;
                }
            }
        }

        if (!$errors) {
            Database::update(MEMBER_TABLE, [
                'Username'          => $username,
                'Blocked'           => postStr('blocked') !== '' ? 1 : 0,
                // Saving the login also clears a lockout, which is how an
                // administrator rescues somebody who has mistyped their
                // password too many times.
                'Failed_Logins'     => 0,
                'Modification_Date' => nowSql(),
                'Modified_By'       => Auth::memberId(),
                'Modified_IP'       => clientIp(),
            ], '`Member_ID` = ?', [$id]);

            if ($password !== '') {
                // Also logs that member out of every browser.
                Auth::setPassword($id, $password);
            }

            Auth::audit('login_changed', "Login details changed for member {$id}");
            setFlash($password !== ''
                ? 'Login saved. The new password takes effect immediately and any browsers that member was logged in on have been signed out.'
                : 'Login saved.');
            redirect('member.php?id=' . $id);
        }
    }

    // -----------------------------------------------------------------
    // Remove the login, leaving the member in place.
    // -----------------------------------------------------------------
    if ($action === 'clear_login' && !$isNew) {
        if ($id === Auth::memberId()) {
            $errors[] = 'You cannot remove your own login while you are using it.';
        } else {
            Auth::clearLogin($id);
            setFlash('Login removed. That member can no longer sign in.', 'warn');
            redirect('member.php?id=' . $id);
        }
    }

    // -----------------------------------------------------------------
    // Save the details, the groups and the contacts.
    // -----------------------------------------------------------------
    if ($action === 'save') {
        $given  = postStr('given_name');
        $family = postStr('family_name');
        $org    = postStr('organisation');
        $notes  = postStr('notes');

        $joined = postDate('date_joined');
        $left   = postDate('date_left');

        if ($given === '' && $family === '' && $org === '') {
            $errors[] = 'Please give at least a name or an organisation.';
        }
        if ($joined === false) {
            $errors[] = 'The date joined is not a valid date. Use the date picker, or YYYY-MM-DD.';
        }
        if ($left === false) {
            $errors[] = 'The date left is not a valid date. Use the date picker, or YYYY-MM-DD.';
        }
        if ($joined && $left && $left < $joined) {
            $errors[] = 'The date left is before the date joined.';
        }

        // Which groups were ticked.
        $wantGroups = [];
        foreach ((array) ($_POST['groups'] ?? []) as $g) {
            if (preg_match('/^\d+$/', (string) $g)) {
                $wantGroups[] = (int) $g;
            }
        }
        $validGroupIds = array_map('intval', array_column($allGroups, 'Group_ID'));
        $wantGroups = array_values(array_intersect($wantGroups, $validGroupIds));

        // Guard against locking yourself out: editing your own record and
        // un-ticking every group that grants access, or marking yourself as
        // having left, would end the session on the next click.
        if (!$isNew && $id === Auth::memberId()) {
            $grantingIds = [];
            foreach ($allGroups as $g) {
                if ((int) $g['Grants_Login'] === 1) {
                    $grantingIds[] = (int) $g['Group_ID'];
                }
            }
            if (!array_intersect($wantGroups, $grantingIds)) {
                $errors[] = 'You cannot remove your own administrator group — you would be locked out immediately. Ask another administrator to do it.';
            }
            if ($left !== null) {
                $errors[] = 'You cannot set a leaving date on your own record while you are logged in as that member.';
            }
        }

        if (!$errors) {
            $core = [
                'Given_Name'        => $given,
                'Family_Name'       => $family,
                'Organisation'      => $org !== '' ? $org : null,
                'Date_Joined'       => $joined,
                'Date_Left'         => $left,
                'Notes'             => $notes !== '' ? $notes : null,
                'Modification_Date' => nowSql(),
                'Modified_By'       => Auth::memberId(),
                'Modified_IP'       => clientIp(),
            ];

            $newId = Database::transaction(function () use (
                $core, $id, $isNew, $wantGroups, $contactTypes
            ) {
                if ($isNew) {
                    $core['Creation_Date'] = nowSql();
                    $core['Created_By']    = Auth::memberId();
                    $core['Created_IP']    = clientIp();
                    $memberId = Database::insert(MEMBER_TABLE, $core);
                } else {
                    $memberId = $id;
                    Database::update(MEMBER_TABLE, $core, '`Member_ID` = ?', [$memberId]);
                }

                saveGroups($memberId, $wantGroups);
                saveContacts($memberId, $contactTypes);

                return $memberId;
            });

            Auth::audit($isNew ? 'member_added' : 'member_changed', 'Member ' . $newId);
            setFlash($isNew ? 'Member added.' : 'Changes saved.');
            redirect('member.php?id=' . $newId);
        }

        // Fall through to redisplay the form with what was typed.
        $member = array_merge($member ?? [], [
            'Member_ID'    => $id,
            'Given_Name'   => $given,
            'Family_Name'  => $family,
            'Organisation' => $org,
            'Date_Joined'  => $joined ?: null,
            'Date_Left'    => $left ?: null,
            'Notes'        => $notes,
        ]);
    }
}


/**
 * Replace a member's group memberships with exactly the ones given.
 */
function saveGroups(int $memberId, array $wantGroups): void
{
    $have = array_map('intval', Database::fetchList(
        'SELECT `Group_ID` FROM `' . MEMBER_GROUP_TABLE . '` WHERE `Member_ID` = ?', [$memberId]
    ));

    foreach (array_diff($wantGroups, $have) as $add) {
        Database::insert(MEMBER_GROUP_TABLE, [
            'Member_ID'     => $memberId,
            'Group_ID'      => $add,
            'Creation_Date' => nowSql(),
            'Created_By'    => Auth::memberId(),
            'Created_IP'    => clientIp(),
        ]);
    }

    foreach (array_diff($have, $wantGroups) as $remove) {
        Database::execute(
            'DELETE FROM `' . MEMBER_GROUP_TABLE . '` WHERE `Member_ID` = ? AND `Group_ID` = ?',
            [$memberId, $remove]
        );
        // A group that grants access may just have been taken away, so end
        // that member's sessions rather than leaving them logged in.
        Auth::revokeAll($memberId);
    }
}


/**
 * Apply the posted contact rows: update the ones that changed, delete the ones
 * emptied or ticked for removal, and add any new ones that were filled in.
 *
 * Clearing a value deletes the row.  That is deliberate: "remove this phone
 * number" and "blank out this phone number" are the same intention, and a row
 * holding an empty string would otherwise show up in mailing lists.
 */
function saveContacts(int $memberId, array $contactTypes): void
{
    $validTypes = array_map('intval', array_column($contactTypes, 'Contact_Type_ID'));

    $existing = Database::fetchAll(
        'SELECT * FROM `' . CONTACT_TABLE . '` WHERE `Member_ID` = ?', [$memberId]
    );

    $values    = (array) ($_POST['contact'] ?? []);
    $types     = (array) ($_POST['contact_type'] ?? []);
    $preferred = (array) ($_POST['preferred'] ?? []);
    $remove    = (array) ($_POST['remove_contact'] ?? []);

    foreach ($existing as $row) {
        $cid = (int) $row['Contact_ID'];

        if (!array_key_exists($cid, $values)) {
            continue;                       // not on the form at all
        }

        $value = trim((string) $values[$cid]);

        if ($value === '' || isset($remove[$cid])) {
            Database::execute('DELETE FROM `' . CONTACT_TABLE . '` WHERE `Contact_ID` = ?', [$cid]);
            continue;
        }

        $typeId = (int) ($types[$cid] ?? $row['Contact_Type_ID']);
        if (!in_array($typeId, $validTypes, true)) {
            $typeId = (int) $row['Contact_Type_ID'];
        }

        $isPreferred = isset($preferred[$cid]) ? 1 : 0;

        if ($value !== $row['Contact']
            || $typeId !== (int) $row['Contact_Type_ID']
            || $isPreferred !== (int) $row['Preferred']) {
            Database::update(CONTACT_TABLE, [
                'Contact'           => $value,
                'Contact_Type_ID'   => $typeId,
                'Preferred'         => $isPreferred,
                'Modification_Date' => nowSql(),
                'Modified_By'       => Auth::memberId(),
                'Modified_IP'       => clientIp(),
            ], '`Contact_ID` = ?', [$cid]);
        }
    }

    // New rows.
    $newTypes  = (array) ($_POST['new_contact_type'] ?? []);
    $newValues = (array) ($_POST['new_contact'] ?? []);

    foreach ($newValues as $i => $value) {
        $value = trim((string) $value);
        if ($value === '') {
            continue;
        }
        $typeId = (int) ($newTypes[$i] ?? 0);
        if (!in_array($typeId, $validTypes, true)) {
            continue;
        }
        Database::insert(CONTACT_TABLE, [
            'Member_ID'       => $memberId,
            'Contact_Type_ID' => $typeId,
            'Contact'         => $value,
            'Preferred'       => 0,
            'Creation_Date'   => nowSql(),
            'Created_By'      => Auth::memberId(),
            'Created_IP'      => clientIp(),
        ]);
    }

    enforceOnePreferredPerKind($memberId);
}


/**
 * Make sure each kind of contact detail has exactly one preferred entry.
 *
 * Two preferred email addresses leaves "which one do we write to" unanswered;
 * none at all leaves a mailing list with nothing to pick.  So among the ticked
 * ones the lowest Contact_ID wins, and a kind with nothing ticked has its first
 * entry promoted.  An editor who adds one email address and ticks nothing still
 * ends up with a record the mailing lists can use.
 */
function enforceOnePreferredPerKind(int $memberId): void
{
    $rows = Database::fetchAll(
        'SELECT c.`Contact_ID`, t.`Kind`, c.`Preferred`
           FROM `' . CONTACT_TABLE . '` c
           JOIN `' . CONTACT_TYPE_TABLE . '` t ON t.`Contact_Type_ID` = c.`Contact_Type_ID`
          WHERE c.`Member_ID` = ?
          ORDER BY c.`Contact_ID`',
        [$memberId]
    );

    // Gather the rows of each kind, in Contact_ID order.
    $byKind = [];
    foreach ($rows as $row) {
        $byKind[$row['Kind']][] = $row;
    }

    foreach ($byKind as $kindRows) {
        $winner = null;
        foreach ($kindRows as $row) {
            if ((int) $row['Preferred'] === 1) {
                $winner = (int) $row['Contact_ID'];
                break;
            }
        }
        if ($winner === null) {
            $winner = (int) $kindRows[0]['Contact_ID'];   // nothing ticked: promote the first
        }

        foreach ($kindRows as $row) {
            $should = ((int) $row['Contact_ID'] === $winner) ? 1 : 0;
            if ((int) $row['Preferred'] !== $should) {
                Database::update(CONTACT_TABLE, ['Preferred' => $should],
                                 '`Contact_ID` = ?', [$row['Contact_ID']]);
            }
        }
    }
}


/**
 * When a member's lockout expires, or null if they are not locked out.
 * Mirrors the rule in Auth::lockedOut(), which is private because nothing else
 * needs it; this is only here to tell the administrator what is going on.
 */
function lockedOutUntil(?array $member): ?int
{
    if (!$member || $member['Date_Last_Failed_Login'] === null) {
        return null;
    }
    $max = (int) config('max_failed_logins', 5);
    if ($max <= 0 || (int) $member['Failed_Logins'] < $max) {
        return null;
    }
    $until = strtotime($member['Date_Last_Failed_Login']) + (int) config('lockout_minutes', 15) * 60;
    return $until > time() ? $until : null;
}


// ===========================================================================
// Gather what the form needs
// ===========================================================================
$contacts = $isNew ? [] : Database::fetchAll(
    'SELECT c.*, t.`Description`, t.`Kind`, t.`Multiline`
       FROM `' . CONTACT_TABLE . '` c
       JOIN `' . CONTACT_TYPE_TABLE . '` t ON t.`Contact_Type_ID` = c.`Contact_Type_ID`
      WHERE c.`Member_ID` = ?
      ORDER BY t.`Sort_Order`, c.`Preferred` DESC, c.`Sort_Order`, c.`Contact_ID`',
    [$id]
);

$memberGroupIds = $isNew ? [] : array_map('intval', Database::fetchList(
    'SELECT `Group_ID` FROM `' . MEMBER_GROUP_TABLE . '` WHERE `Member_ID` = ?', [$id]
));

// Posted-but-rejected group ticks should survive a validation error.
if ($errors && isset($_POST['groups'])) {
    $memberGroupIds = array_map('intval', (array) $_POST['groups']);
}

$title = $isNew
    ? 'Add a member'
    : trim(($member['Given_Name'] ?? '') . ' ' . ($member['Family_Name'] ?? ''));
if ($title === '') {
    $title = (string) ($member['Organisation'] ?? 'Member');
}

Page::top($isNew ? 'Add a member' : $title, '');
?>
<p class="breadcrumb"><a href="members.php">&larr; All members</a></p>

<h1><?= he($title) ?></h1>

<?php foreach ($errors as $e): ?>
  <?php Page::notice($e, 'error'); ?>
<?php endforeach; ?>

<form method="post" action="member.php<?= $isNew ? '' : '?id=' . $id ?>" class="record">
  <?= csrfField() ?>
  <input type="hidden" name="action" value="save">

  <fieldset>
    <legend>Details</legend>

    <div class="grid-2">
      <p>
        <label for="given_name">Given name</label>
        <input type="text" id="given_name" name="given_name"
               value="<?= he($member['Given_Name'] ?? '') ?>" autocomplete="off">
      </p>
      <p>
        <label for="family_name">Family name</label>
        <input type="text" id="family_name" name="family_name"
               value="<?= he($member['Family_Name'] ?? '') ?>" autocomplete="off">
      </p>
    </div>

    <p>
      <label for="organisation">Organisation</label>
      <input type="text" id="organisation" name="organisation"
             value="<?= he($member['Organisation'] ?? '') ?>" autocomplete="off">
      <span class="hint">For institutional and corporate members. Leave blank for an individual.</span>
    </p>

    <div class="grid-2">
      <p>
        <label for="date_joined">Date joined</label>
        <input type="date" id="date_joined" name="date_joined"
               value="<?= he($member['Date_Joined'] ?? '') ?>">
      </p>
      <p>
        <label for="date_left">Date left</label>
        <input type="date" id="date_left" name="date_left"
               value="<?= he($member['Date_Left'] ?? '') ?>">
        <span class="hint">Leave blank for a current member.</span>
      </p>
    </div>

    <p>
      <label for="notes">Notes</label>
      <textarea id="notes" name="notes" rows="4"><?= he($member['Notes'] ?? '') ?></textarea>
    </p>
  </fieldset>

  <fieldset>
    <legend>Contact details</legend>

    <?php if ($contacts): ?>
      <table class="contacts">
        <thead>
          <tr><th>Type</th><th>Detail</th><th class="tick">Preferred</th><th class="tick">Remove</th></tr>
        </thead>
        <tbody>
        <?php foreach ($contacts as $c): ?>
          <?php $cid = (int) $c['Contact_ID']; ?>
          <tr>
            <td>
              <select name="contact_type[<?= $cid ?>]">
                <?php foreach ($contactTypes as $t): ?>
                  <option value="<?= (int) $t['Contact_Type_ID'] ?>"
                    <?= (int) $t['Contact_Type_ID'] === (int) $c['Contact_Type_ID'] ? ' selected' : '' ?>>
                    <?= he($t['Description']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </td>
            <td>
              <?php if ((int) $c['Multiline'] === 1): ?>
                <textarea name="contact[<?= $cid ?>]" rows="3"><?= he($c['Contact']) ?></textarea>
              <?php else: ?>
                <input type="text" name="contact[<?= $cid ?>]" value="<?= he($c['Contact']) ?>">
              <?php endif; ?>
            </td>
            <td class="tick">
              <input type="checkbox" name="preferred[<?= $cid ?>]" value="1"
                     <?= (int) $c['Preferred'] === 1 ? ' checked' : '' ?>
                     title="Use this one for mailings">
            </td>
            <td class="tick">
              <input type="checkbox" name="remove_contact[<?= $cid ?>]" value="1"
                     title="Delete this contact detail">
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <p class="hint">
        Clearing a detail removes it, the same as ticking Remove.
        Only one of each kind can be the preferred one.
      </p>
    <?php else: ?>
      <p class="hint">No contact details recorded yet.</p>
    <?php endif; ?>

    <table class="contacts new">
      <thead>
        <tr><th>Add</th><th>Detail</th></tr>
      </thead>
      <tbody>
      <?php for ($i = 0; $i < 3; $i++): ?>
        <tr>
          <td>
            <select name="new_contact_type[<?= $i ?>]">
              <?php foreach ($contactTypes as $t): ?>
                <option value="<?= (int) $t['Contact_Type_ID'] ?>"><?= he($t['Description']) ?></option>
              <?php endforeach; ?>
            </select>
          </td>
          <td><input type="text" name="new_contact[<?= $i ?>]" value=""
                     placeholder="Leave blank if not needed"></td>
        </tr>
      <?php endfor; ?>
      </tbody>
    </table>
  </fieldset>

  <fieldset>
    <legend>Groups</legend>
    <ul class="groups-list">
      <?php foreach ($allGroups as $g): ?>
        <li>
          <label>
            <input type="checkbox" name="groups[]" value="<?= (int) $g['Group_ID'] ?>"
              <?= in_array((int) $g['Group_ID'], $memberGroupIds, true) ? ' checked' : '' ?>>
            <?= he($g['Name']) ?>
            <?php if ($g['Description']): ?>
              <span class="hint"><?= he($g['Description']) ?></span>
            <?php endif; ?>
            <?php if ((int) $g['Grants_Login'] === 1): ?>
              <span class="badge">grants login</span>
            <?php endif; ?>
          </label>
        </li>
      <?php endforeach; ?>
    </ul>
  </fieldset>

  <p class="actions">
    <button type="submit" class="primary"><?= $isNew ? 'Add member' : 'Save changes' ?></button>
    <a class="clear" href="members.php">Cancel</a>
  </p>
</form>

<?php if (!$isNew): ?>

<section class="panel">
  <h2>Login</h2>

  <?php if ($member['Username'] === null): ?>
    <p class="hint">
      This member has no login. Give them a username and password to let them
      sign in &mdash; they will also need to be in a group that grants access.
    </p>
  <?php else: ?>
    <p class="hint">
      Signs in as <strong><?= he($member['Username']) ?></strong>.
      <?php if ($member['Date_Last_Login']): ?>
        Last signed in <?= he(showDate(substr($member['Date_Last_Login'], 0, 10))) ?>.
      <?php else: ?>
        Has never signed in.
      <?php endif; ?>
      <?php if (!Auth::grantsLogin($id)): ?>
        <br><strong>Note:</strong> not in any group that grants access, so cannot sign in yet.
      <?php endif; ?>
      <?php if (lockedOutUntil($member) !== null): ?>
        <br><strong>Locked out</strong> after <?= (int) $member['Failed_Logins'] ?>
        failed attempts, until <?= he(date('g:ia', lockedOutUntil($member))) ?>.
        Pressing <em>Save login</em> below clears it immediately.
      <?php endif; ?>
    </p>
  <?php endif; ?>

  <form method="post" action="member.php?id=<?= $id ?>" class="stack">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="set_login">

    <div class="grid-2">
      <p>
        <label for="username">Username</label>
        <input type="text" id="username" name="username"
               value="<?= he($member['Username'] ?? '') ?>" autocomplete="off" autocapitalize="none">
      </p>
      <p>
        <label>
          <input type="checkbox" name="blocked" value="1"
                 <?= (int) $member['Blocked'] === 1 ? ' checked' : '' ?>>
          Suspended
        </label>
        <span class="hint">Blocks signing in without removing the login.</span>
      </p>
    </div>

    <div class="grid-2">
      <p>
        <label for="password">New password</label>
        <input type="password" id="password" name="password" autocomplete="new-password">
        <span class="hint">Leave blank to keep the current one. At least 10 characters.</span>
      </p>
      <p>
        <label for="password_confirm">Repeat new password</label>
        <input type="password" id="password_confirm" name="password_confirm" autocomplete="new-password">
      </p>
    </div>

    <p><button type="submit">Save login</button></p>
  </form>

  <?php if ($member['Username'] !== null && $id !== Auth::memberId()): ?>
    <form method="post" action="member.php?id=<?= $id ?>" class="inline-form"
          onsubmit="return confirm('Remove this login? The member stays on the register but can no longer sign in.');">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="clear_login">
      <button type="submit" class="danger-link">Remove this login</button>
    </form>
  <?php endif; ?>
</section>

<?php if ($id !== Auth::memberId()): ?>
<section class="panel danger">
  <h2>Delete</h2>
  <p class="hint">
    Deletes the member and all their contact details and group memberships.
    This cannot be undone. Usually it is better to set a date left, which keeps
    the history.
  </p>
  <form method="post" action="member.php?id=<?= $id ?>"
        onsubmit="return confirm('Permanently delete <?= he(addslashes($title)) ?> and all their details?');">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="delete">
    <button type="submit" class="danger">Delete this member</button>
  </form>
</section>
<?php endif; ?>

<?php endif; ?>
<?php
Page::bottom();
