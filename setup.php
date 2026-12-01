<?php
/**
 * A hub for the reference data: the lists that the member records draw on.
 *
 * It exists so that the navigation stays short — three maintenance pages
 * behind one link rather than three links of their own.
 */
require_once __DIR__ . '/include/bootstrap.php';
require_once __DIR__ . '/include/Labels.php';

Auth::requireLogin();

$groupCount   = Database::count(GROUP_TABLE);
$grantingCount = Database::count(GROUP_TABLE, '`Grants_Login` = 1');
$typeCount    = Database::count(CONTACT_TYPE_TABLE);
$labelCount   = Database::count(LABEL_TABLE);
$loginCount   = Database::count(MEMBER_TABLE, '`Username` IS NOT NULL');

Page::top('Setup', '');
?>
<h1>Setup</h1>
<p class="count">
  The lists that member records draw on. Changing them here changes the choices
  offered everywhere.
</p>

<section class="panel">
  <h2><a href="groups.php">Groups</a></h2>
  <p class="hint">
    <?= $groupCount ?> group<?= $groupCount === 1 ? '' : 's' ?>,
    of which <?= $grantingCount ?>
    grant<?= $grantingCount === 1 ? 's' : '' ?> access to this system.
    Groups pick people out for a mailing; one or more of them also decides who
    may log in. <?= $loginCount ?> member<?= $loginCount === 1 ? '' : 's' ?>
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
  <h2><a href="label_setup.php">Label stationery</a></h2>
  <p class="hint">
    <?= $labelCount ?> kind<?= $labelCount === 1 ? '' : 's' ?> of label sheet.
    The exact geometry of each, in millimetres. This is where label alignment
    gets corrected.
  </p>
</section>
<?php
Page::bottom();
