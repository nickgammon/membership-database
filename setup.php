<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * A hub for the reference data: the lists that the member records draw on.
 *
 * It exists so that the navigation stays short — three maintenance pages
 * behind one link rather than three links of their own.
 */
require_once __DIR__ . '/include/bootstrap.php';
require_once __DIR__ . '/include/Labels.php';
require_once __DIR__ . '/include/MemberTags.php';

Auth::requireCan('admin');

$groupCount   = Database::count(GROUP_TABLE);
$grantingCount = Database::count(GROUP_TABLE, '`Grants_Login` = 1');
$adminCount   = Database::count(GROUP_TABLE, '`Grants_Administration` = 1');
$typeCount    = Database::count(CONTACT_TYPE_TABLE);
$labelCount   = Database::count(LABEL_TABLE);
$loginCount   = Database::count(MEMBER_TABLE, '`Username` IS NOT NULL');
$categoryCount = Database::count(CATEGORY_TABLE);
$uncategorised = Database::count(MEMBER_TABLE, '`Category_ID` IS NULL');
$interestCount = Database::count(INTEREST_TABLE);
$skillCount    = Database::count(SKILL_TABLE);

Page::top('Setup', '');
?>
<h1>Setup</h1>
<p class="count">
  The lists that member records draw on, and a copy of the database to take
  away. Changing a list here changes the choices offered everywhere.
</p>

<section class="panel">
  <h2><a href="groups.php">Groups</a></h2>
  <p class="hint">
    <?= $groupCount ?> group<?= $groupCount === 1 ? '' : 's' ?>,
    of which <?= $grantingCount ?>
    grant<?= $grantingCount === 1 ? 's' : '' ?> access to this system
    and <?= $adminCount ?> grant<?= $adminCount === 1 ? 's' : '' ?>
    administration. Groups pick people out for a mailing; they also decide who
    may log in, and whether they may look, edit or administer.
    <?= $loginCount ?> member<?= $loginCount === 1 ? '' : 's' ?>
    <?= $loginCount === 1 ? 'has' : 'have' ?> a login.
  </p>
</section>

<section class="panel">
  <h2><a href="contact_types.php">Contact types</a></h2>
  <p class="hint">
    <?= $typeCount ?> type<?= $typeCount === 1 ? '' : 's' ?>.
    The kinds of contact detail a member can have. Each one's <em>kind</em>
    decides how the value is checked and what the rest of the system does with
    it — which addresses get printed on labels, which values are treated as
    dates, and so on.
  </p>
</section>

<section class="panel">
  <h2><a href="member_categories.php">Member categories</a></h2>
  <p class="hint">
    <?= $categoryCount ?> categor<?= $categoryCount === 1 ? 'y' : 'ies' ?>.
    What kind of membership someone holds — a member is in one, or none.
    <?php if ($uncategorised > 0): ?>
      <?= $uncategorised ?> member<?= $uncategorised === 1 ? ' has' : 's have' ?> none yet.
    <?php endif; ?>
  </p>
</section>

<section class="panel">
  <h2><a href="tags.php?kind=interest">Interests</a></h2>
  <p class="hint">
    <?= $interestCount ?> interest<?= $interestCount === 1 ? '' : 's' ?>.
    What members collect or care about. A member may have any number, and the
    member list can be searched by one.
  </p>
</section>

<section class="panel">
  <h2><a href="tags.php?kind=skill">Skills</a></h2>
  <p class="hint">
    <?= $skillCount ?> skill<?= $skillCount === 1 ? '' : 's' ?>.
    What members can help with, searchable the same way.
  </p>
</section>

<section class="panel">
  <h2><a href="label_setup.php">Label stationery</a></h2>
  <p class="hint">
    <?= $labelCount ?> kind<?= $labelCount === 1 ? '' : 's' ?> of label sheet.
    The exact geometry of each, in millimetres. This is where label alignment
    gets corrected.
  </p>
</section>

<section class="panel">
  <h2><a href="backups.php">Backups</a></h2>
  <p class="hint">
    A copy of the whole register is saved every night. Download a recent one to
    keep somewhere safe — on a USB stick rather than left on a computer, since
    it holds every member's details. The page also says how old the newest one
    is, which is how you would notice if they had stopped being made.
  </p>
</section>
<?php
Page::bottom();
