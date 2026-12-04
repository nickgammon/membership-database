<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * View, add and edit one member: their details, their contact details and
 * which groups they belong to.
 *
 * The core fields, the groups and the existing contact rows are all in one
 * form and saved by one POST, so an editor can change a surname, correct an
 * email address and tick a group in a single action.  The login credentials
 * are a separate form, so that a password can never be changed by accident
 * while fixing a phone number.
 *
 * Three levels of access meet on this page, so they are named once here and
 * used throughout:
 *
 *   viewing   the whole record, read-only, including the payment history
 *   editing   the details form, the contacts, the groups and the payments
 *   admin     the login panel, and the groups that grant access
 *
 * The login panel is deliberately not an editing power.  Setting somebody's
 * password is the ability to become them, so an editor who could set the
 * password of a member in the Administrator group would be an administrator
 * in two clicks.
 */
require_once __DIR__ . '/include/bootstrap.php';
require_once __DIR__ . '/include/MemberTags.php';
require_once __DIR__ . '/include/Baseline.php';

Auth::requireCan('view');

$id    = reqInt('id');
$isNew = $id === null;

// Adding a member is an edit, so refuse before drawing an empty form that
// could not be saved.
if ($isNew) {
    Auth::requireCan('edit');
}

$mayEdit  = Auth::can('edit');
$mayAdmin = Auth::can('admin');

// Alphabetical, these being lists to find a name in by eye.  The curated
// Sort_Order is still what the maintenance pages show, being where it is set,
// and for contact types it still decides which of several details gets used
// on a label or in an email list -- see MemberQuery.
$contactTypes = Database::fetchAll(
    'SELECT * FROM `' . CONTACT_TYPE_TABLE . '` ORDER BY `Description`'
);
$allGroups = Database::fetchAll(
    'SELECT * FROM `' . GROUP_TABLE . '` ORDER BY `Name`'
);

// What a fresh contact row starts on, pinned rather than left to fall out as
// whatever happens to be the first option: alphabetising the list above would
// otherwise have quietly moved the default from Salutation to Business phone.
$defaultContactType = (int) Database::fetchColumn(
    'SELECT `Contact_Type_ID` FROM `' . CONTACT_TYPE_TABLE . '`
      ORDER BY `Sort_Order`, `Description` LIMIT 1'
);
$allCategories = Database::fetchAll(
    'SELECT * FROM `' . CATEGORY_TABLE . '` ORDER BY `Name`'
);
$allInterests  = MemberTags::all('interest');
$allSkills     = MemberTags::all('skill');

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

    // Nothing on this page may be written by somebody who may only look, and
    // the login panel needs more than editing.  Checked here, before any
    // action runs, rather than trusting that every button was hidden.
    Auth::requireCan(in_array($action, ['set_login', 'clear_login'], true) ? 'admin' : 'edit');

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
            Database::delete(MEMBER_TABLE, '`Member_ID` = ?', [$id]);
            Auth::audit('member_deleted', "Deleted member {$id}: {$name}");
            setFlash("Deleted {$name}.", 'warn');
            redirect('members.php');
        }
    }

    // -----------------------------------------------------------------
    // Record a payment.
    // -----------------------------------------------------------------
    if ($action === 'add_payment' && !$isNew) {
        $paidOn   = postDate('payment_date');
        $amountIn = postStr('amount');
        $periodTo = postDate('period_to');

        if ($paidOn === false || $paidOn === null) {
            $errors[] = 'A payment needs a date. Use the date picker, or YYYY-MM-DD.';
        }
        if ($periodTo === false) {
            $errors[] = 'The period-to date is not a valid date.';
        }
        if ($amountIn === '' || !is_numeric($amountIn)) {
            $errors[] = 'A payment needs an amount. Use a negative amount for a refund.';
        }

        if (!$errors) {
            Database::insert(PAYMENT_TABLE, [
                'Member_ID'     => $id,
                'Payment_Date'  => $paidOn,
                'Amount'        => round((float) $amountIn, 2),
                'Method'        => postStr('method') !== '' ? postStr('method') : null,
                'Reference'     => postStr('reference') !== '' ? postStr('reference') : null,
                'Period_To'     => $periodTo,
                'Notes'         => postStr('payment_notes') !== '' ? postStr('payment_notes') : null,
                'Creation_Date' => nowSql(),
                'Created_By'    => Auth::memberId(),
                'Created_IP'    => clientIp(),
            ]);

            // Recording a payment that covers a period is also the moment the
            // member becomes financial to that date, so offer to move it
            // rather than making the editor remember two steps.
            $wantedAdvance = postStr('advance_paid_until') !== '';
            $advanced      = $wantedAdvance && $periodTo !== null;

            if ($advanced) {
                Database::update(MEMBER_TABLE, [
                    'Paid_Until'        => $periodTo,
                    'Modification_Date' => nowSql(),
                    'Modified_By'       => Auth::memberId(),
                    'Modified_IP'       => clientIp(),
                ], '`Member_ID` = ?', [$id]);
            }

            Auth::audit('payment_added', sprintf('Member %d: %s on %s', $id, $amountIn, $paidOn));

            // Report what happened to the paid-until date either way.  The
            // tick box is on by default, so a payment entered without a
            // period used to move nothing and say nothing, which is how a
            // treasurer ends up believing somebody is financial when the
            // register still says otherwise.
            if ($advanced) {
                setFlash('Payment recorded, and paid until is now '
                       . showDate($periodTo) . '.');
            } elseif ($wantedAdvance) {
                setFlash('Payment recorded. Paid until was left at '
                       . (showDate($member['Paid_Until']) ?: 'nothing')
                       . ', because no "covers membership to" date was given.', 'warn');
            } else {
                setFlash('Payment recorded. Paid until was left at '
                       . (showDate($member['Paid_Until']) ?: 'nothing') . '.');
            }

            redirect('member.php?id=' . $id);
        }
    }

    // -----------------------------------------------------------------
    // Remove a payment recorded in error.
    // -----------------------------------------------------------------
    if ($action === 'delete_payment' && !$isNew) {
        $paymentId = reqInt('payment_id');
        if ($paymentId !== null) {
            // Scoped to this member, so an id from elsewhere cannot be used.
            $n = Database::delete(
                PAYMENT_TABLE, '`Payment_ID` = ? AND `Member_ID` = ?', [$paymentId, $id]
            );
            if ($n) {
                Auth::audit('payment_deleted', 'Deleted payment ' . $paymentId . ' of member ' . $id);
                setFlash('Payment removed. The paid-until date was left alone.', 'warn');
            }
        }
        redirect('member.php?id=' . $id);
    }

    // -----------------------------------------------------------------
    // Set or change the login.
    // -----------------------------------------------------------------
    if ($action === 'set_login' && !$isNew) {
        $username = postStr('username');
        // Tidied here, not just in Auth, so that the match and the length
        // check see the value that will actually be stored.
        $password = Auth::tidyPassword((string) ($_POST['password'] ?? ''));
        $confirm  = Auth::tidyPassword((string) ($_POST['password_confirm'] ?? ''));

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

        $paidUntil   = postDate('paid_until');
        $welcomePack = postDate('welcome_pack_sent');

        $categoryId = reqInt('category_id');
        if ($categoryId !== null
            && !in_array($categoryId, array_map('intval', array_column($allCategories, 'Category_ID')), true)) {
            $categoryId = null;
        }

        if ($paidUntil === false) {
            $errors[] = 'The paid-until date is not a valid date. Use the date picker, or YYYY-MM-DD.';
        }
        if ($welcomePack === false) {
            $errors[] = 'The welcome pack date is not a valid date. Use the date picker, or YYYY-MM-DD.';
        }

        // Which interests and skills were ticked.  MemberTags::save() drops
        // anything that is not a real id, so a tampered form cannot create
        // dangling links; this only has to gather them.
        //
        // Notes are gathered for every id the form offered, not only the
        // ticked ones, and MemberTags::save() keeps the ones that matter:
        // somebody who un-ticks an interest by mistake and ticks it again
        // before saving still has what they had typed beside it.
        $wantTags       = [];
        $wantTagDetails = [];
        foreach (['interest' => 'interests', 'skill' => 'skills'] as $kind => $field) {
            $wantTags[$kind] = [];
            foreach ((array) ($_POST[$field] ?? []) as $v) {
                if (preg_match('/^\d+$/', (string) $v)) {
                    $wantTags[$kind][] = (int) $v;
                }
            }

            $wantTagDetails[$kind] = [];
            if (MemberTags::hasDetail($kind)) {
                foreach ((array) ($_POST[$field . '_detail'] ?? []) as $tagId => $note) {
                    if (preg_match('/^\d+$/', (string) $tagId) && is_string($note)) {
                        $wantTagDetails[$kind][(int) $tagId] = $note;
                    }
                }
            }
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

        // Groups this editor may not hand out keep exactly what the member
        // already had, whatever came back in the form.  Their tick boxes are
        // rendered disabled, and a disabled tick box posts nothing at all, so
        // without this an ordinary editor pressing Save would quietly take the
        // member out of the Administrator group.
        $storedGroups = $isNew ? [] : array_map('intval', Database::fetchList(
            'SELECT `Group_ID` FROM `' . MEMBER_GROUP_TABLE . '` WHERE `Member_ID` = ?',
            [$id]
        ));
        $lockedGroups = [];
        foreach ($allGroups as $g) {
            if (!Auth::mayAssignGroup($g)) {
                $lockedGroups[] = (int) $g['Group_ID'];
            }
        }
        $wantGroups = holdLockedGroups($wantGroups, $lockedGroups, $storedGroups);

        // Guard against locking yourself out: editing your own record and
        // un-ticking every group that grants access, or marking yourself as
        // having left, would end the session on the next click.
        if (!$isNew && $id === Auth::memberId()) {
            $grantingIds = [];
            $adminIds    = [];
            foreach ($allGroups as $g) {
                if ((int) $g['Grants_Login'] === 1) {
                    $grantingIds[] = (int) $g['Group_ID'];
                }
                if ((int) $g['Grants_Administration'] === 1) {
                    $adminIds[] = (int) $g['Group_ID'];
                }
            }
            if (!array_intersect($wantGroups, $grantingIds)) {
                $errors[] = 'You cannot remove the group that lets you log in — you would be locked out immediately. Ask another administrator to do it.';
            }
            // Dropping your own administration would take the Setup pages and
            // the login panels away from you on the next click, and if you are
            // the last administrator there would be nobody left who could give
            // them back.
            if ($mayAdmin && !array_intersect($wantGroups, $adminIds)) {
                $errors[] = Auth::otherAdministratorsExist($id)
                    ? 'You cannot remove your own administrator group. Ask another administrator to do it.'
                    : 'You cannot remove your own administrator group: you are the only administrator left, and nobody else could put it back.';
            }
            if ($left !== null) {
                $errors[] = 'You cannot set a leaving date on your own record while you are logged in as that member.';
            }
        }

        // Check every contact value against the kind its type declares,
        // before anything is written, so one bad email address does not
        // discard the good phone number typed in the same form.
        $contactRows = collectContacts($contactTypes, $errors);

        // What the form loaded.  Only the difference between that and what
        // came back is written, so two people with the same record open no
        // longer undo each other's work: see include/Baseline.php.
        $was       = Baseline::posted();
        $wasGroups = Baseline::postedIds('groups');
        if ($wasGroups !== null) {
            // Same treatment for the baseline, so a locked group cannot be
            // moved by a delta either way, however stale the form is.
            $wasGroups = holdLockedGroups($wasGroups, $lockedGroups, $storedGroups);
        }
        $wasTags   = [
            'interest' => Baseline::postedIds('interests'),
            'skill'    => Baseline::postedIds('skills'),
        ];
        $wasTagDetails = [
            'interest' => Baseline::postedDetails('interests'),
            'skill'    => Baseline::postedDetails('skills'),
        ];

        $core = [
            'Given_Name'        => $given,
            'Family_Name'       => $family,
            'Organisation'      => $org !== '' ? $org : null,
            'Date_Joined'       => $joined,
            'Date_Left'         => $left,
            'Paid_Until'        => $paidUntil,
            'Welcome_Pack_Sent' => $welcomePack,
            'Category_ID'       => $categoryId,
            'Notes'             => $notes !== '' ? $notes : null,
        ];

        // Without a baseline — a form rendered before this existed, or a new
        // member — every column is written, as it always was.
        $changes = $core;

        if (!$errors && !$isNew && $was !== null) {
            $current = Database::fetchOne(
                'SELECT * FROM `' . MEMBER_TABLE . '` WHERE `Member_ID` = ?', [$id]) ?: [];

            $changes = Baseline::changes($was, $core);

            // A field this editor changed that somebody else has also moved
            // is a real disagreement.  Refuse the save and say what it would
            // overwrite, rather than picking a winner in silence.
            $clashes = Baseline::conflicts($was, $changes, $current);
            $byWhom  = memberName($current['Modified_By'] ?? null);

            foreach ($clashes as $column => $c) {
                $errors[] = sprintf(
                    'The %s was changed to %s %s while you had this record open, so '
                    . 'your %s has not been saved. Press Save again to overwrite '
                    . 'theirs, or reload the page to keep it.',
                    Baseline::LABELS[$column] ?? $column,
                    describeValue($column, $c['theirs'], $allCategories),
                    $byWhom === null ? 'by somebody else' : 'by ' . $byWhom,
                    describeValue($column, $c['mine'], $allCategories)
                );
            }

            foreach (contactClashes($id, $contactRows) as $message) {
                $errors[] = $message;
                $clashes['contact'] = true;
            }

            if ($clashes) {
                // Re-baseline on what is stored now, so pressing Save again
                // goes through.  They have been told what they would be
                // overwriting and may legitimately insist.
                $was = Baseline::ofMember($current);
            }
        }

        if (!$errors) {
            [$newId, $touched] = Database::transaction(function () use (
                $core, $changes, $id, $isNew, $wantGroups, $wasGroups,
                $contactRows, $wantTags, $wasTags, $wantTagDetails, $wasTagDetails
            ) {
                $touched = 0;

                if ($isNew) {
                    $core['Creation_Date'] = nowSql();
                    $core['Created_By']    = Auth::memberId();
                    $core['Created_IP']    = clientIp();
                    $memberId = Database::insert(MEMBER_TABLE, $core);
                    $touched++;
                } else {
                    $memberId = $id;
                }

                // The children first, because whether the member row needs an
                // amendment stamp depends on whether they changed anything.
                $touched += saveGroups($memberId, $wantGroups, $wasGroups);
                $touched += applyContacts($memberId, $contactRows);
                foreach ($wantTags as $kind => $ids) {
                    // Both detail arrays must be in the closure's use list
                    // above.  Reading them with ?? on a variable that is not
                    // captured is silent — no notice for ErrorHandler to
                    // promote — so a missing capture here does not fail, it
                    // just quietly stops saving the notes.
                    $touched += MemberTags::save(
                        $kind, $memberId, $ids, $wasTags[$kind] ?? null,
                        $wantTagDetails[$kind] ?? [], $wasTagDetails[$kind] ?? null
                    );
                }

                // Stamp only a real amendment.  Saving a form nobody altered
                // used to bump the stamp and claim a change that never
                // happened; a contact or a group counts, since those are part
                // of the record as the editor sees it.
                if (!$isNew && ($changes || $touched > 0)) {
                    Database::update(MEMBER_TABLE, $changes + [
                        'Modification_Date' => nowSql(),
                        'Modified_By'       => Auth::memberId(),
                        'Modified_IP'       => clientIp(),
                    ], '`Member_ID` = ?', [$memberId]);
                    $touched++;
                }

                return [$memberId, $touched];
            });

            if ($touched === 0) {
                setFlash('Nothing had changed, so nothing was saved.');
                redirect('member.php?id=' . $newId);
            }

            Auth::audit($isNew ? 'member_added' : 'member_changed',
                        'Member ' . $newId . ($isNew ? '' : ': ' . describeChanges($changes)));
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
            'Paid_Until'        => $paidUntil ?: null,
            'Welcome_Pack_Sent' => $welcomePack ?: null,
            'Category_ID'       => $categoryId,
            'Notes'        => $notes,
        ]);
    }
}


/**
 * Replace this editor's opinion of the groups they may not hand out with what
 * the member actually has.
 *
 * Applied to both the submitted set and the loaded baseline, so that whatever
 * the form said — including saying nothing, which is what a disabled tick box
 * posts — the delta for a locked group is empty and it cannot move.
 */
function holdLockedGroups(array $ids, array $locked, array $stored): array
{
    if (!$locked) {
        return $ids;
    }
    return array_values(array_unique(array_merge(
        array_diff($ids, $locked),
        array_intersect($stored, $locked)
    )));
}


/**
 * Put a member in the groups that were ticked.
 *
 * $was is what the form had ticked when it loaded.  With it, only this
 * editor's own ticks and un-ticks are applied, so a group somebody else added
 * meanwhile is not removed again by a form that never knew about it.  Without
 * it the submitted set simply replaces what is there, as it used to.
 *
 * Returns how many rows it actually changed, which is how the caller knows
 * whether the record deserves an amendment stamp.
 */
function saveGroups(int $memberId, array $wantGroups, ?array $was = null): int
{
    $have = array_map('intval', Database::fetchList(
        'SELECT `Group_ID` FROM `' . MEMBER_GROUP_TABLE . '` WHERE `Member_ID` = ?', [$memberId]
    ));

    $wantAdded   = $was === null ? $wantGroups : array_diff($wantGroups, $was);
    $wantRemoved = $was === null ? $have       : array_diff($was, $wantGroups);

    $toAdd    = array_diff($wantAdded, $have);          // not already there
    $toRemove = array_intersect($wantRemoved, $have);   // there to be removed
    $toRemove = array_diff($toRemove, $wantGroups);     // never a ticked one
    $changed  = 0;

    foreach ($toAdd as $add) {
        Database::insert(MEMBER_GROUP_TABLE, [
            'Member_ID'     => $memberId,
            'Group_ID'      => $add,
            'Creation_Date' => nowSql(),
            'Created_By'    => Auth::memberId(),
            'Created_IP'    => clientIp(),
        ]);
        $changed++;
    }

    foreach ($toRemove as $remove) {
        Database::delete(
            MEMBER_GROUP_TABLE, '`Member_ID` = ? AND `Group_ID` = ?', [$memberId, $remove]
        );
        $changed++;
        // A group that grants access may just have been taken away, so end
        // that member's sessions rather than leaving them logged in.
        Auth::revokeAll($memberId);
    }

    return $changed;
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

    // What each row held when the form loaded, so an untouched row is left
    // alone however it may have changed since.
    $wasValues = (array) ($_POST['was_contact'] ?? []);
    $wasTypes  = (array) ($_POST['was_contact_type'] ?? []);
    $wasPref   = (array) ($_POST['was_preferred'] ?? []);
    $hasWas    = isset($_POST['was_contact']);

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
            $errors,
            $hasWas ? [
                'Contact'         => lf((string) ($wasValues[$cid] ?? '')),
                'Contact_Type_ID' => (int) ($wasTypes[$cid] ?? 0),
                'Preferred'       => (int) ($wasPref[$cid] ?? 0),
            ] : null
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
            $errors,
            null                             // a new row has no baseline
        );
    }

    return $rows;
}


/**
 * One posted contact row, checked.  Shared by the existing and the new rows so
 * that both are held to the same rules.
 */
function contactRow(?int $cid, int $typeId, string $raw, int $isPreferred,
                     bool $delete, array $typesById, array &$errors,
                     ?array $was = null): array
{
    $type = $typesById[$typeId] ?? null;

    $row = [
        'Contact_ID'      => $cid,
        'Was'             => $was,             // as the form loaded it
        'Contact_Type_ID' => $typeId,
        'Contact'         => lf(trim($raw)),   // as typed, for redisplay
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
/**
 * Write the contact rows, and return how many were actually touched.
 *
 * A row is written only where this editor changed it, judged against what the
 * form loaded rather than against the row as it now stands — the whole point
 * being that the form may be posting a value somebody else has since moved on.
 */
function applyContacts(int $memberId, array $rows): int
{
    $changed = 0;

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
            $changed++;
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

        $cid    = (int) $row['Contact_ID'];
        $stored = $existing[$cid] ?? null;
        if ($stored === null) {
            continue;                        // deleted by somebody else meanwhile
        }

        if ($row['Delete'] || $row['Clean'] === '') {
            Database::delete(CONTACT_TABLE, '`Contact_ID` = ?', [$cid]);
            $changed++;
            continue;
        }

        // Against the baseline where the form carried one, against the stored
        // row otherwise.
        $base = $row['Was'] ?? $stored;

        if (!contactRowSame($row, $base)) {
            Database::update(CONTACT_TABLE, [
                'Contact'           => $row['Clean'],
                'Contact_Type_ID'   => $row['Contact_Type_ID'],
                'Preferred'         => $row['Preferred'],
                'Modification_Date' => nowSql(),
                'Modified_By'       => Auth::memberId(),
                'Modified_IP'       => clientIp(),
            ], '`Contact_ID` = ?', [$cid]);
            $changed++;
        }
    }

    // Not counted: this only tidies what the writes above imply, and
    // counting it would stamp a record nobody actually amended.
    enforceOnePreferredPerType($memberId);

    return $changed;
}


/**
 * Does a submitted contact row hold what $base holds?  $base is either the
 * baseline the form carried or the row as stored.
 */
function contactRowSame(array $row, array $base): bool
{
    return (string) $row['Clean'] === (string) $base['Contact']
        && (int) $row['Contact_Type_ID'] === (int) $base['Contact_Type_ID']
        && (int) $row['Preferred'] === (int) $base['Preferred'];
}


/**
 * Contact rows this editor changed that somebody else has changed too.
 * Returns a message for each; an empty list means the save may proceed.
 *
 * Takes $rows by reference to re-baseline the rows that clashed on what is
 * stored now, so that pressing Save again goes through — which is what the
 * message tells the editor to do, and it has to be true.
 */
function contactClashes(int $memberId, array &$rows): array
{
    $stored = [];
    foreach (Database::fetchAll(
        'SELECT c.*, t.`Description`
           FROM `' . CONTACT_TABLE . '` c
           JOIN `' . CONTACT_TYPE_TABLE . '` t ON t.`Contact_Type_ID` = c.`Contact_Type_ID`
          WHERE c.`Member_ID` = ?', [$memberId]
    ) as $row) {
        $stored[(int) $row['Contact_ID']] = $row;
    }

    $messages = [];

    foreach ($rows as $i => $row) {
        $was = $row['Was'] ?? null;
        if ($row['Contact_ID'] === null || $was === null) {
            continue;                        // a new row cannot clash
        }

        $now = $stored[(int) $row['Contact_ID']] ?? null;
        if ($now === null) {
            continue;                        // deleted meanwhile; handled below
        }

        // Untouched by this editor, so whatever happened to it is not our
        // business.  Removing a row is not a clash either: it goes either way.
        if (contactRowSame($row, $was) || $row['Delete'] || $row['Clean'] === '') {
            continue;
        }

        $stored_as_row = ['Clean'           => $now['Contact'],
                          'Contact_Type_ID' => $now['Contact_Type_ID'],
                          'Preferred'       => $now['Preferred']];

        if (!contactRowSame($stored_as_row, $was)) {
            $rows[$i]['Was'] = [
                'Contact'         => $now['Contact'],
                'Contact_Type_ID' => (int) $now['Contact_Type_ID'],
                'Preferred'       => (int) $now['Preferred'],
            ];
            $messages[] = sprintf(
                'The %s was changed to "%s" by somebody else while you had this '
                . 'record open, so your "%s" has not been saved. Press Save again to '
                . 'overwrite theirs, or reload the page to keep it.',
                lcfirst((string) $now['Description']),
                $now['Contact'],
                $row['Clean']
            );
        }
    }

    return $messages;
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
/**
 * A member's name, for an audit line or a message about who changed what.
 */
function memberName(?int $memberId): ?string
{
    if ($memberId === null) {
        return null;
    }

    $name = Database::fetchColumn(
        'SELECT TRIM(CONCAT(COALESCE(`Given_Name`, \'\'), \' \',
                            COALESCE(`Family_Name`, \'\')))
           FROM `' . MEMBER_TABLE . '` WHERE `Member_ID` = ?',
        [$memberId]
    );

    return ($name === null || $name === '') ? null : (string) $name;
}


/**
 * One member column's value, worded for a message rather than for storage.
 */
function describeValue(string $column, mixed $value, array $categories): string
{
    if ($value === null || $value === '') {
        return 'blank';
    }

    if ($column === 'Category_ID') {
        foreach ($categories as $c) {
            if ((int) $c['Category_ID'] === (int) $value) {
                return '"' . $c['Name'] . '"';
            }
        }
        return 'another category';
    }

    if (in_array($column, ['Date_Joined', 'Date_Left', 'Paid_Until', 'Welcome_Pack_Sent'], true)) {
        return showDate((string) $value);
    }

    $flat = trim(preg_replace('/\s+/', ' ', (string) $value));
    if (mb_strlen($flat) > 60) {
        $flat = mb_substr($flat, 0, 57) . '...';
    }
    return '"' . $flat . '"';
}


/**
 * Which columns a save actually altered, for the audit log.  "Member 12"
 * on its own never said what had been done to member 12.
 */
function describeChanges(array $changes): string
{
    if (!$changes) {
        return 'contacts, groups or tags only';
    }

    $names = [];
    foreach (array_keys($changes) as $column) {
        $names[] = Baseline::LABELS[$column] ?? $column;
    }
    return implode(', ', $names);
}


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

$memberTagIds     = [];
$memberTagDetails = [];
foreach (['interest', 'skill'] as $kind) {
    $memberTagIds[$kind]     = $isNew ? [] : MemberTags::forMember($kind, $id);
    $memberTagDetails[$kind] = $isNew ? [] : MemberTags::detailsForMember($kind, $id);
}
// Ticks and notes that were rejected by validation should survive the
// redisplay, or an editor loses typing they cannot get back.
if ($errors) {
    foreach (['interest' => 'interests', 'skill' => 'skills'] as $kind => $field) {
        if (isset($_POST[$field])) {
            $memberTagIds[$kind] = array_map('intval', (array) $_POST[$field]);
        }
        if (isset($_POST[$field . '_detail']) && MemberTags::hasDetail($kind)) {
            $memberTagDetails[$kind] = [];
            foreach ((array) $_POST[$field . '_detail'] as $tagId => $note) {
                if (preg_match('/^\d+$/', (string) $tagId) && is_string($note)) {
                    $memberTagDetails[$kind][(int) $tagId] = trim(lf($note));
                }
            }
        }
    }
}

$memberGroupIds = $isNew ? [] : array_map('intval', Database::fetchList(
    'SELECT `Group_ID` FROM `' . MEMBER_GROUP_TABLE . '` WHERE `Member_ID` = ?', [$id]
));

// The baseline this form will carry, so that saving it writes only what the
// editor changes.  Three cases, in this order of precedence:
//
//   - after a clash, the record as it now stands, so a second Save goes
//     through once they have been told what they are overwriting;
//   - after any other rejected save, whatever the form arrived with, which
//     must survive unchanged or the redisplayed form would treat the
//     editor's own unsaved typing as the starting point;
//   - otherwise the record as just loaded.
//
// $was is only set when the save action ran, hence the null coalescing.
$formBaseline = $was ?? Baseline::posted() ?? Baseline::ofMember($member ?? []);
$formSets = [
    'groups'    => Baseline::postedIds('groups')    ?? $memberGroupIds,
    'interests' => Baseline::postedIds('interests') ?? $memberTagIds['interest'],
    'skills'    => Baseline::postedIds('skills')    ?? $memberTagIds['skill'],
];
// The notes the form started with, on the same three rules as $formBaseline
// above.  Only kinds that have notes appear.
$formDetails = [
    'interests' => Baseline::postedDetails('interests')
                   ?? ($isNew ? [] : MemberTags::detailsForMember('interest', $id)),
];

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

<?php if (!$mayEdit): ?>
  <p class="hint read-only-note">
    You can look at everything here but not change it. Your groups do not
    include editing.
  </p>
<?php endif; ?>

<form method="post" action="member.php<?= $isNew ? '' : '?id=' . $id ?>" class="record">
  <?= csrfField() ?>
  <input type="hidden" name="action" value="save">
<?= Baseline::hidden($formBaseline, $formSets, $formDetails) ?>
<?php
  // One disabled wrapper rather than an attribute on every control, and a
  // separate read-only rendering of the whole record would be a second thing
  // to keep in step with this one.  Disabling is the appearance; the POST
  // handler is the actual gate.
  if (!$mayEdit) { echo '<fieldset class="read-only" disabled>', "\n"; }
?>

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

    <div class="grid-2">
      <p>
        <label for="category_id">Member category</label>
        <select id="category_id" name="category_id">
          <option value="">Not set</option>
          <?php foreach ($allCategories as $c): ?>
            <option value="<?= (int) $c['Category_ID'] ?>"
              <?= (int) ($member['Category_ID'] ?? 0) === (int) $c['Category_ID'] ? ' selected' : '' ?>>
              <?= he($c['Name']) ?><?= (int) $c['Complimentary'] === 1
                    ? ' (complimentary)'
                    : ' — $' . number_format((float) $c['Fee'], 2) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </p>
      <p>
        <label for="paid_until">Paid until</label>
        <input type="date" id="paid_until" name="paid_until"
               value="<?= he($member['Paid_Until'] ?? '') ?>">
        <span class="hint">The date their membership runs to.</span>
      </p>
    </div>

    <p>
      <label for="welcome_pack_sent">Welcome pack sent</label>
      <input type="date" id="welcome_pack_sent" name="welcome_pack_sent"
             value="<?= he($member['Welcome_Pack_Sent'] ?? '') ?>">
      <span class="hint">Leave blank if it has not gone out.</span>
    </p>

    <p>
      <label for="notes">Notes</label>
      <textarea id="notes" name="notes" rows="4"><?= he($member['Notes'] ?? '') ?></textarea>
    </p>

    <?php if (!$isNew): ?>
      <?php
        // Who last touched this record, and when.  Falls back to the creation
        // stamp for a record nobody has edited since; the demonstration data
        // was loaded from the command line, so those show no name.
        $stampWhen = $member['Modification_Date'] ?? $member['Creation_Date'] ?? null;
        $stampWho  = ($member['Modification_Date'] ?? null) !== null
                       ? ($member['Modified_By'] ?? null)
                       : ($member['Created_By'] ?? null);
        $stampIP   = ($member['Modification_Date'] ?? null) !== null
                       ? ($member['Modified_IP'] ?? null)
                       : ($member['Created_IP'] ?? null);
        $stampWord = ($member['Modification_Date'] ?? null) !== null ? 'Last amended' : 'Created';

        $stampName = memberName($stampWho === null ? null : (int) $stampWho);
      ?>
      <?php if ($stampWhen !== null): ?>
        <?php
          // clientIp() records the literal 'cli' when there is no remote
          // address, which is to say the change came from a command-line
          // script rather than a browser.  Spell that out: "from cli" means
          // nothing to a committee member.
          $fromCli = $stampIP === 'cli';
        ?>
        <p class="saved-stamp">
          <span class="saved-label"><?= he($stampWord) ?></span>
          <?php if ($stampName): ?>
            by <strong><?= he($stampName) ?></strong>
          <?php elseif ($fromCli): ?>
            by a <strong>command-line script</strong>
          <?php endif; ?>
          on <strong><?= he(date('j M Y \a\t g:ia', strtotime($stampWhen))) ?></strong>
          <?php if ($stampIP && !$fromCli): ?>
            <span class="hint-inline">from <?= he($stampIP) ?></span>
          <?php endif; ?>
        </p>
      <?php endif; ?>
    <?php endif; ?>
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

            // What this row held when the form loaded: the row itself on a
            // fresh load, and the baseline it arrived with after a rejected
            // save, where $val is the editor's own typing instead.
            $cwas = is_array($c['Was'] ?? null) ? $c['Was'] : [
                'Contact'         => $val,
                'Contact_Type_ID' => $c['Contact_Type_ID'],
                'Preferred'       => $c['Preferred'],
            ];
          ?>
          <tr<?= $err ? ' class="row-error"' : '' ?>>
            <td>
              <input type="hidden" name="was_contact[<?= $cid ?>]"
                     value="<?= he((string) $cwas['Contact']) ?>">
              <input type="hidden" name="was_contact_type[<?= $cid ?>]"
                     value="<?= (int) $cwas['Contact_Type_ID'] ?>">
              <input type="hidden" name="was_preferred[<?= $cid ?>]"
                     value="<?= (int) $cwas['Preferred'] ?>">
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
          $pType = $pendingRow ? (int) $pendingRow['Contact_Type_ID'] : $defaultContactType;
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

  <?php foreach (['interest' => $allInterests, 'skill' => $allSkills] as $kind => $available): ?>
    <?php $k = MemberTags::kind($kind); ?>
    <fieldset>
      <legend><?= he($k['heading']) ?></legend>
      <?php if (!$available): ?>
        <p class="hint">
          No <?= he($k['many']) ?> have been set up yet.
          <a href="tags.php?kind=<?= he($kind) ?>">Add some</a>.
        </p>
      <?php else: ?>
        <?php if ($k['detail'] !== null): ?>
          <?php // NOT escaped, and the only such exception on this page: the hint
                // is a fixed string in MemberTags::kinds() carrying <em> and an
                // mdash, not anything a member or the database supplied.  If it
                // ever becomes editable it must go through he() like the rest. ?>
          <p class="hint"><?= $k['detail_hint'] ?></p>
        <?php endif; ?>
        <ul class="groups-list tag-list<?= $k['detail'] !== null ? ' tag-list-detailed' : '' ?>">
          <?php foreach ($available as $t): ?>
            <?php $tagId = (int) $t[$k['key']]; ?>
            <li>
              <label>
                <input type="checkbox" name="<?= he($k['many']) ?>[]"
                       value="<?= $tagId ?>"
                  <?= in_array($tagId, $memberTagIds[$kind], true) ? ' checked' : '' ?>>
                <?= he($t['Name']) ?>
              </label>
              <?php if ($k['detail'] !== null): ?>
                <?php // Always shown, not revealed by the tick: this has to work
                      // with no JavaScript, and a field that appears only once
                      // the box is ticked needs script to appear. ?>
                <?php // No placeholder.  The word "Details" repeated down every box
                      // on the list was clutter, and the hint above the list
                      // already says what these are for.  aria-label stays: it
                      // names the box for a screen reader without showing. ?>
                <input type="text" class="tag-detail"
                       name="<?= he($k['many']) ?>_detail[<?= $tagId ?>]"
                       maxlength="255"
                       aria-label="<?= he($k['detail'] . ' for ' . $t['Name']) ?>"
                       value="<?= he((string) ($memberTagDetails[$kind][$tagId] ?? '')) ?>">
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </fieldset>
  <?php endforeach; ?>

  <fieldset>
    <legend>Groups</legend>
    <ul class="groups-list">
      <?php foreach ($allGroups as $g): ?>
        <?php $mayAssign = Auth::mayAssignGroup($g); ?>
        <li>
          <label<?= $mayAssign ? '' : ' class="locked"' ?>>
            <input type="checkbox" name="groups[]" value="<?= (int) $g['Group_ID'] ?>"
              <?= in_array((int) $g['Group_ID'], $memberGroupIds, true) ? ' checked' : '' ?>
              <?= $mayAssign ? '' : ' disabled' ?>>
            <?= he($g['Name']) ?>
            <?php if ($g['Description']): ?>
              <span class="hint"><?= he($g['Description']) ?></span>
            <?php endif; ?>
            <?php foreach (Auth::groupBadges($g) as $badge): ?>
              <span class="badge"><?= he($badge) ?></span>
            <?php endforeach; ?>
          </label>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($mayEdit && !$mayAdmin): ?>
      <p class="hint">
        The groups that grant access to this system can only be changed by an
        administrator, so that an editor cannot promote anybody &mdash;
        themselves included.
      </p>
    <?php endif; ?>
  </fieldset>

<?php if (!$mayEdit) { echo '</fieldset>', "\n"; } ?>

  <p class="actions">
    <?php if ($mayEdit): ?>
      <button type="submit" class="primary"><?= $isNew ? 'Add member' : 'Save changes' ?></button>
      <a class="clear" href="members.php">Cancel</a>
    <?php else: ?>
      <a class="button" href="members.php">Back to the member list</a>
    <?php endif; ?>
  </p>
</form>

<?php if (!$isNew): ?>

<?php if (!$isNew): ?>

<?php
  $payments = Database::fetchAll(
      'SELECT p.*,
              TRIM(CONCAT(COALESCE(w.`Given_Name`, \'\'), \' \',
                          COALESCE(w.`Family_Name`, \'\'))) AS `By_Name`
         FROM `' . PAYMENT_TABLE . '` p
         LEFT JOIN `' . MEMBER_TABLE . '` w ON w.`Member_ID` = p.`Created_By`
        WHERE p.`Member_ID` = ?
        ORDER BY p.`Payment_Date` DESC, p.`Payment_ID` DESC',
      [$id]
  );
  $paidTotal = 0.0;
  foreach ($payments as $p) { $paidTotal += (float) $p['Amount']; }
?>

<section class="panel">
  <h2>Payments</h2>

  <?php if (!$payments): ?>
    <p class="hint">No payments recorded.</p>
  <?php else: ?>
    <table class="payments">
      <thead>
        <tr><th>Date</th><th class="money">Amount</th><th>Method</th>
            <th>Reference</th><th>Covers to</th><th>Recorded by</th><th></th></tr>
      </thead>
      <tbody>
      <?php foreach ($payments as $p): ?>
        <tr>
          <td class="date"><?= he(showDate($p['Payment_Date'])) ?></td>
          <td class="money<?= (float) $p['Amount'] < 0 ? ' negative' : '' ?>">
            <?= he(($p['Amount'] < 0 ? '-$' : '$') . number_format(abs((float) $p['Amount']), 2)) ?>
          </td>
          <td><?= he((string) $p['Method']) ?></td>
          <td><?= he((string) $p['Reference']) ?>
            <?php if ($p['Notes']): ?><span class="org"><?= he($p['Notes']) ?></span><?php endif; ?>
          </td>
          <td class="date"><?= he(showDate($p['Period_To'])) ?></td>
          <td class="date"><?= he($p['By_Name'] ?: '') ?></td>
          <td class="date">
            <?php if ($mayEdit): ?>
            <form method="post" action="member.php?id=<?= $id ?>" class="inline-form"
                  onsubmit="return confirm('Remove this payment from the record?');">
              <?= csrfField() ?>
              <input type="hidden" name="action" value="delete_payment">
              <input type="hidden" name="payment_id" value="<?= (int) $p['Payment_ID'] ?>">
              <button type="submit" class="danger-link">remove</button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr>
          <th>Total</th>
          <th class="money"><?= he(($paidTotal < 0 ? '-$' : '$') . number_format(abs($paidTotal), 2)) ?></th>
          <th colspan="5"></th>
        </tr>
      </tfoot>
    </table>
  <?php endif; ?>

  <?php if ($mayEdit): ?>
  <form method="post" action="member.php?id=<?= $id ?>" class="stack payment-form">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="add_payment">

    <div class="grid-2">
      <p>
        <label for="payment_date">Date received</label>
        <input type="date" id="payment_date" name="payment_date"
               value="<?= he(date('Y-m-d')) ?>" required>
      </p>
      <p>
        <label for="amount">Amount</label>
        <input type="number" id="amount" name="amount" step="0.01"
               value="<?= he($member['Category_ID'] !== null
                   ? (string) (float) (Database::fetchColumn(
                       'SELECT `Fee` FROM `' . CATEGORY_TABLE . '` WHERE `Category_ID` = ?',
                       [$member['Category_ID']]) ?? '')
                   : '') ?>" required>
        <span class="hint">
          Pre-filled from their category's fee. A refund is a negative amount.
        </span>
      </p>
    </div>

    <div class="grid-2">
      <p>
        <label for="method">Method</label>
        <input type="text" id="method" name="method" maxlength="40"
               placeholder="PayPal, EFT, PayID, cheque&hellip;">
      </p>
      <p>
        <label for="reference">Reference</label>
        <input type="text" id="reference" name="reference" maxlength="100"
               placeholder="Bank reference, receipt number&hellip;">
      </p>
    </div>

    <div class="grid-2">
      <p>
        <label for="period_to">Covers membership to</label>
        <input type="date" id="period_to" name="period_to"
               value="<?= he(Membership::suggestedPeriodEnd($member['Paid_Until'])) ?>">
        <span class="hint">
          Suggested from the end of the membership year and what they have
          already paid to. <strong>Clear it</strong> for a donation or a part
          payment that buys no further membership.
        </span>
      </p>
      <p>
        <label>
          <input type="checkbox" name="advance_paid_until" value="1" checked>
          Also set "paid until" to that date
        </label>
        <span class="hint">
          Ignored if no date is given above. Currently
          <?= he(showDate($member['Paid_Until']) ?: 'not set') ?>.
        </span>
      </p>
    </div>

    <p>
      <label for="payment_notes">Notes</label>
      <input type="text" id="payment_notes" name="payment_notes" maxlength="255">
    </p>

    <p><button type="submit">Record payment</button></p>
  </form>
  <?php endif; ?>
</section>

<?php endif; ?>
<?php if ($mayAdmin): ?>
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
<?php endif; ?>

<?php if ($mayEdit && $id !== Auth::memberId()): ?>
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

<?php if ($mayEdit): ?>
<script>
  // Ctrl+Enter saves, which matters only in the textareas -- Notes and the
  // addresses -- where a plain Enter has to go on inserting a line break.
  // Every other field on this form already submits on Enter by itself.
  //
  // Bound to the one form on purpose, not to the document. This page carries
  // five other forms, two of which delete things, and a shortcut that could
  // reach "Delete this member" would be a trap. The action travels in a
  // hidden field rather than on the button, so submitting the form is enough.
  //
  // requestSubmit() rather than submit(): it runs the browser's own field
  // validation, where submit() would skip it and post an invalid date the
  // long way round to the same complaint.
  document.querySelector('form.record').addEventListener('keydown', function (e) {
    if (e.key !== 'Enter' || !(e.ctrlKey || e.metaKey) || e.altKey || e.shiftKey) {
      return;
    }
    e.preventDefault();
    if (this.requestSubmit) {
      this.requestSubmit();
    } else {
      this.submit();
    }
  });
</script>
<?php endif; ?>
<?php
Page::bottom();
