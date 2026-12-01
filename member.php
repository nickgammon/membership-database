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

        // Check every contact value against the kind its type declares,
        // before anything is written, so one bad email address does not
        // discard the good phone number typed in the same form.
        $contactRows = collectContacts($contactTypes, $errors);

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
                $core, $id, $isNew, $wantGroups, $contactRows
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
                applyContacts($memberId, $contactRows);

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
 * Read the posted contact rows, check every value against the kind its type
 * declares, and return them in one shape the saver and the form both use.
 *
 * Checking happens before anything is written, so a mistyped email address
 * does not get stored while the good phone number typed in the same form is
 * thrown away.  Each row carries the value as typed, the cleaned value to
 * store, and the complaint if there is one, so the form can redisplay exactly
 * what the editor wrote with the problem marked beside it.
 *
 * Clearing a value removes the row. That is deliberate: "remove this phone
 * number" and "blank out this phone number" are the same intention, and a row
 * holding an empty string would otherwise turn up in a mailing list.
 */
function collectContacts(array $contactTypes, array &$errors): array
{
    $byId = [];
    foreach ($contactTypes as $t) {
        $byId[(int) $t['Contact_Type_ID']] = $t;
    }

    $values    = (array) ($_POST['contact'] ?? []);
    $types     = (array) ($_POST['contact_type'] ?? []);
    $preferred = (array) ($_POST['preferred'] ?? []);
    $remove    = (array) ($_POST['remove_contact'] ?? []);
    $newTypes  = (array) ($_POST['new_contact_type'] ?? []);
    $newValues = (array) ($_POST['new_contact'] ?? []);

    $rows = [];

    foreach ($values as $cid => $raw) {
        if (!is_scalar($raw) || !preg_match('/^\d+$/', (string) $cid)) {
            continue;
        }
        $rows[] = contactRow(
            (int) $cid,
            (int) ($types[$cid] ?? 0),
            (string) $raw,
            isset($preferred[$cid]) ? 1 : 0,
            isset($remove[$cid]),
            $byId,
            $errors
        );
    }

    foreach ($newValues as $i => $raw) {
        if (!is_scalar($raw) || trim((string) $raw) === '') {
            continue;                        // a blank Add row is not an entry
        }
        $rows[] = contactRow(
            null,
            (int) ($newTypes[$i] ?? 0),
            (string) $raw,
            0,
            false,
            $byId,
            $errors
        );
    }

    return $rows;
}


/**
 * One posted contact row, checked.  Shared by the existing and the new rows so
 * that both are held to the same rules.
 */
function contactRow(?int $cid, int $typeId, string $raw, int $isPreferred,
                     bool $delete, array $typesById, array &$errors): array
{
    $type = $typesById[$typeId] ?? null;

    $row = [
        'Contact_ID'      => $cid,
        'Contact_Type_ID' => $typeId,
        'Contact'         => trim($raw),       // as typed, for redisplay
        'Clean'           => null,             // what to store
        'Preferred'       => $isPreferred,
        'Delete'          => $delete,
        'Description'     => $type['Description'] ?? '',
        'Kind'            => $type['Kind'] ?? 'other',
        'Multiline'       => (int) ($type['Multiline'] ?? 0),
        'Error'           => null,
    ];

    if ($type === null) {
        $row['Error'] = 'has no valid contact type';
        $errors[] = 'One of the contact details has no valid type. Please choose one.';
        return $row;
    }

    // A row being removed, or emptied, needs no checking.
    if ($delete || $row['Contact'] === '') {
        $row['Clean'] = '';
        return $row;
    }

    $problem = null;
    $clean = Contacts::clean($row['Kind'], $row['Contact'], $problem);

    if ($clean === null) {
        $row['Error'] = $problem;
        $errors[] = 'The ' . lcfirst($type['Description']) . ' "' . $row['Contact'] . '" ' . $problem . '.';
    } else {
        $row['Clean'] = $clean;
    }

    return $row;
}


/**
 * Write the checked rows: delete the ones emptied or ticked for removal,
 * update the ones that changed, insert the new ones.
 */
function applyContacts(int $memberId, array $rows): void
{
    $existing = [];
    foreach (Database::fetchAll(
        'SELECT * FROM `' . CONTACT_TABLE . '` WHERE `Member_ID` = ?', [$memberId]
    ) as $row) {
        $existing[(int) $row['Contact_ID']] = $row;
    }

    foreach ($rows as $row) {
        // New row.
        if ($row['Contact_ID'] === null) {
            if ($row['Clean'] === null || $row['Clean'] === '') {
                continue;
            }
            Database::insert(CONTACT_TABLE, [
                'Member_ID'       => $memberId,
                'Contact_Type_ID' => $row['Contact_Type_ID'],
                'Contact'         => $row['Clean'],
                'Preferred'       => 0,
                'Creation_Date'   => nowSql(),
                'Created_By'      => Auth::memberId(),
                'Created_IP'      => clientIp(),
            ]);
            continue;
        }

        $cid = (int) $row['Contact_ID'];
        $was = $existing[$cid] ?? null;
        if ($was === null) {
            continue;                        // deleted by somebody else meanwhile
        }

        if ($row['Delete'] || $row['Clean'] === '') {
            Database::execute('DELETE FROM `' . CONTACT_TABLE . '` WHERE `Contact_ID` = ?', [$cid]);
            continue;
        }

        if ($row['Clean'] !== $was['Contact']
            || $row['Contact_Type_ID'] !== (int) $was['Contact_Type_ID']
            || $row['Preferred'] !== (int) $was['Preferred']) {
            Database::update(CONTACT_TABLE, [
                'Contact'           => $row['Clean'],
                'Contact_Type_ID'   => $row['Contact_Type_ID'],
                'Preferred'         => $row['Preferred'],
                'Modification_Date' => nowSql(),
                'Modified_By'       => Auth::memberId(),
                'Modified_IP'       => clientIp(),
            ], '`Contact_ID` = ?', [$cid]);
        }
    }

    enforceOnePreferredPerType($memberId);
}


/**
 * Make sure each contact TYPE has exactly one preferred entry.
 *
 * Per type, not per kind.  Postal address and Street address are both of kind
 * 'address', so electing one preferred per kind meant that ticking a street
 * address silently un-ticked the postal one — a tick that appeared to mean
 * "post here" while the label printer took no notice.  Now each type keeps its
 * own tick, and which TYPE a label prefers is decided by the type's Sort_Order
 * on the contact types page, where it is visible and editable.
 *
 * Within a type the tick still earns its keep: two preferred email addresses
 * would leave "which one do we write to" unanswered, and none at all would
 * leave a mailing list with nothing to pick.  So among the ticked ones the
 * lowest Contact_ID wins, and a type with nothing ticked has its first entry
 * promoted — an editor who adds one address and ticks nothing still ends up
 * with a record the mailing lists can use.
 */
function enforceOnePreferredPerType(int $memberId): void
{
    $rows = Database::fetchAll(
        'SELECT c.`Contact_ID`, c.`Contact_Type_ID`, c.`Preferred`
           FROM `' . CONTACT_TABLE . '` c
          WHERE c.`Member_ID` = ?
          ORDER BY c.`Contact_ID`',
        [$memberId]
    );

    // Gather the rows of each type, in Contact_ID order.
    $byType = [];
    foreach ($rows as $row) {
        $byType[(int) $row['Contact_Type_ID']][] = $row;
    }

    foreach ($byType as $typeRows) {
        $winner = null;
        foreach ($typeRows as $row) {
            if ((int) $row['Preferred'] === 1) {
                $winner = (int) $row['Contact_ID'];
                break;
            }
        }
        if ($winner === null) {
            $winner = (int) $typeRows[0]['Contact_ID'];   // nothing ticked: promote the first
        }

        foreach ($typeRows as $row) {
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

// Normally the contact rows come from the database.  After a rejected save
// they come back from what was posted instead, complete with the complaint
// against each one, so the editor sees their own typing with the problem
// marked rather than having their work silently reverted.
if ($errors && isset($contactRows)) {
    $contacts = array_values(array_filter($contactRows, fn($r) => $r['Contact_ID'] !== null));
    $pending  = array_values(array_filter($contactRows, fn($r) => $r['Contact_ID'] === null));
} else {
    $pending  = [];
    $contacts = $isNew ? [] : Database::fetchAll(
        'SELECT c.*, t.`Description`, t.`Kind`, t.`Multiline`
           FROM `' . CONTACT_TABLE . '` c
           JOIN `' . CONTACT_TYPE_TABLE . '` t ON t.`Contact_Type_ID` = c.`Contact_Type_ID`
          WHERE c.`Member_ID` = ?
          ORDER BY t.`Sort_Order`, c.`Preferred` DESC, c.`Sort_Order`, c.`Contact_ID`',
        [$id]
    );
}

// Always offer three blank Add rows beyond anything already pending.
$addRows = array_pad($pending, count($pending) + 3, null);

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
          <?php
            $cid  = (int) $c['Contact_ID'];
            $kind = (string) ($c['Kind'] ?? 'other');
            $val  = (string) $c['Contact'];
            $err  = $c['Error'] ?? null;
          ?>
          <tr<?= $err ? ' class="row-error"' : '' ?>>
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
              <?php if ((int) ($c['Multiline'] ?? 0) === 1): ?>
                <textarea name="contact[<?= $cid ?>]" rows="3"><?= he($val) ?></textarea>
              <?php else: ?>
                <input type="<?= he(Contacts::inputType($kind, $val)) ?>"
                       name="contact[<?= $cid ?>]" value="<?= he($val) ?>">
              <?php endif; ?>
              <?php if ($err): ?>
                <span class="field-error">This <?= he($err) ?>.</span>
              <?php elseif ($kind === 'date' && $val !== ''): ?>
                <span class="hint"><?= he(Contacts::display($kind, $val)) ?></span>
              <?php endif; ?>
            </td>
            <td class="tick">
              <input type="checkbox" name="preferred[<?= $cid ?>]" value="1"
                     <?= (int) $c['Preferred'] === 1 ? ' checked' : '' ?>
                     title="Use this one for mailings">
            </td>
            <td class="tick">
              <input type="checkbox" name="remove_contact[<?= $cid ?>]" value="1"
                     <?= !empty($c['Delete']) ? ' checked' : '' ?>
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
      <?php foreach ($addRows as $i => $pendingRow): ?>
        <?php
          $pKind = $pendingRow ? (string) $pendingRow['Kind'] : '';
          $pVal  = $pendingRow ? (string) $pendingRow['Contact'] : '';
          $pErr  = $pendingRow['Error'] ?? null;
          $pType = $pendingRow ? (int) $pendingRow['Contact_Type_ID'] : 0;
        ?>
        <tr<?= $pErr ? ' class="row-error"' : '' ?>>
          <td>
            <select name="new_contact_type[<?= $i ?>]">
              <?php foreach ($contactTypes as $t): ?>
                <option value="<?= (int) $t['Contact_Type_ID'] ?>"
                  <?= (int) $t['Contact_Type_ID'] === $pType ? ' selected' : '' ?>>
                  <?= he($t['Description']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </td>
          <td>
            <input type="<?= he($pKind !== '' ? Contacts::inputType($pKind, $pVal) : 'text') ?>"
                   name="new_contact[<?= $i ?>]" value="<?= he($pVal) ?>"
                   placeholder="Leave blank if not needed">
            <?php if ($pErr): ?>
              <span class="field-error">This <?= he($pErr) ?>.</span>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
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
