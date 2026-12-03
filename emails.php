<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Email lists for whatever selection of members is in hand.
 *
 * The selection comes from the member list's filters, exactly as the label
 * printer's does, so there is no separate set of named lists to keep in step:
 * search on the member list, then press Email list.
 *
 * Addresses are shown in batches, because mail providers cap how many
 * recipients you may send to in an hour. All the batches are shown at once —
 * you send one, wait, and come back for the next.
 */
require_once __DIR__ . '/include/bootstrap.php';
require_once __DIR__ . '/include/MemberQuery.php';
require_once __DIR__ . '/include/EmailList.php';

Auth::requireCan('view');

// ---- The selection, carried from the member list -------------------------
$query   = getStr('q');
$groupIds   = MemberQuery::groupIds();
$groupMatch = MemberQuery::groupMatch();
$noEmailOnly = MemberQuery::noEmailOnly();
$extra       = MemberQuery::extraFilters();
$status  = MemberQuery::status(getStr('status', 'current'));

// ---- Options -------------------------------------------------------------
$scope     = getStr('scope') === 'all' ? 'all' : 'preferred';
$separator = getStr('separator') === ';' ? ';' : ',';
$withNames = getStr('names') !== '';

$batchSize = EmailList::batchSize();

// ---- Who is on the list --------------------------------------------------
$params   = [];
$whereSql = MemberQuery::where($query, $groupIds, $status, $params, $groupMatch, $noEmailOnly, $extra);

$members = Database::fetchAll(
    'SELECT m.`Member_ID`, m.`Given_Name`, m.`Family_Name`, m.`Organisation`,
            ' . MemberQuery::salutationSubselect() . ' AS `Salutation`
       FROM `' . MEMBER_TABLE . '` m
      WHERE ' . $whereSql . '
      ORDER BY m.`Family_Name`, m.`Given_Name`',
    $params
);

// Their addresses, preferred first, in one query rather than one per member.
if ($members) {
    $ids   = array_column($members, 'Member_ID');
    $holes = implode(',', array_fill(0, count($ids), '?'));

    $byMember = [];
    foreach (Database::fetchAll(
        'SELECT c.`Member_ID`, c.`Contact`
           FROM `' . CONTACT_TABLE . '` c
           JOIN `' . CONTACT_TYPE_TABLE . '` t ON t.`Contact_Type_ID` = c.`Contact_Type_ID`
          WHERE c.`Member_ID` IN (' . $holes . ') AND t.`Kind` = \'email\'
          ORDER BY t.`Sort_Order`, c.`Preferred` DESC, c.`Sort_Order`, c.`Contact_ID`',
        $ids
    ) as $row) {
        $byMember[(int) $row['Member_ID']][] = $row['Contact'];
    }

    foreach ($members as &$m) {
        $m['Emails'] = $byMember[(int) $m['Member_ID']] ?? [];
    }
    unset($m);
}

['entries' => $entries, 'noEmail' => $noEmail, 'shared' => $shared]
    = EmailList::build($members, $scope);

$total   = count($entries);
$batches = $total > 0 ? (int) ceil($total / $batchSize) : 0;

if ($total > 0) {
    Auth::audit('email_list', sprintf(
        '%d addresses in %d batch%s, %s',
        $total, $batches, $batches === 1 ? '' : 'es',
        MemberQuery::describe($query, $groupIds, $status, $groupMatch, $noEmailOnly, $extra)
    ));
}

Page::top('Email list', '', 'wide');
?>
<p class="breadcrumb"><a href="<?= he('members.php?' . http_build_query(MemberQuery::selectionParams($query, $groupIds, $status, $groupMatch, $noEmailOnly, $extra))) ?>">&larr; Back to the member list</a></p>

<h1>Email list</h1>

<section class="panel">
  <h2>Who</h2>
  <p><strong><?= he(MemberQuery::describe($query, $groupIds, $status, $groupMatch, $noEmailOnly, $extra)) ?></strong></p>
  <dl class="facts">
    <dt>Selected</dt><dd><?= count($members) ?></dd>
    <dt>Addresses to send to</dt>
    <dd><?= $total ?><?= $total ? '' : ' — nothing to send' ?></dd>
    <?php if ($noEmail): ?>
      <dt>No email address</dt>
      <dd>
        <?= count($noEmail) ?> will not receive it:
        <?php
          $names = [];
          foreach (array_slice($noEmail, 0, 10) as $m) {
              $n = trim($m['Given_Name'] . ' ' . $m['Family_Name']) ?: (string) $m['Organisation'];
              $names[] = '<a href="member.php?id=' . (int) $m['Member_ID'] . '">' . he($n) . '</a>';
          }
          echo implode(', ', $names);
          if (count($noEmail) > 10) {
              echo ' and ' . (count($noEmail) - 10) . ' more';
          }
        ?>
        <br>
        <?php
          // true, not $noEmailOnly: this link must narrow to the very people
          // this sentence is about, or it would post the newsletter to
          // everybody who has just received it by email.
          $postUrl = 'labels.php?' . http_build_query(
              MemberQuery::selectionParams($query, $groupIds, $status, $groupMatch, true, $extra));
        ?>
        <a href="<?= he($postUrl) ?>">Print labels for
          <?= count($noEmail) === 1 ? 'that one' : 'those ' . count($noEmail) ?></a>
        if they are to get it by post instead.
      </dd>
    <?php endif; ?>
    <?php if ($shared): ?>
      <dt>Shared addresses</dt>
      <dd>
        <?= count($shared) ?> address<?= count($shared) === 1 ? '' : 'es' ?>
        belong<?= count($shared) === 1 ? 's' : '' ?> to more than one member and
        appear<?= count($shared) === 1 ? 's' : '' ?> once:
        <?php
          $bits = [];
          foreach (array_slice($shared, 0, 5, true) as $addr => $who) {
              $bits[] = he($addr) . ' (' . he(implode(' and ', $who)) . ')';
          }
          echo implode('; ', $bits);
          if (count($shared) > 5) {
              echo '; and ' . (count($shared) - 5) . ' more';
          }
        ?>
      </dd>
    <?php endif; ?>
  </dl>
  <p class="hint">
    To change who is included, go back to the member list, search or filter
    there, and press <em>Email list</em> again.
  </p>
</section>

<form method="get" action="emails.php" class="record">
  <?= MemberQuery::selectionHiddenFields($query, $groupIds, $status, $groupMatch,
                                         $noEmailOnly, $extra) ?>

  <fieldset>
    <legend>How to list them</legend>
    <div class="grid-2">
      <p>
        <label for="scope">Addresses per member</label>
        <select id="scope" name="scope">
          <option value="preferred"<?= $scope === 'preferred' ? ' selected' : '' ?>>
            The preferred one only
          </option>
          <option value="all"<?= $scope === 'all' ? ' selected' : '' ?>>
            Every address they have
          </option>
        </select>
        <span class="hint">
          One each is usually right. Use every address when it matters that the
          message is seen, such as a renewal notice.
        </span>
      </p>
      <p>
        <label for="separator">Separator</label>
        <select id="separator" name="separator">
          <option value=","<?= $separator === ',' ? ' selected' : '' ?>>Comma</option>
          <option value=";"<?= $separator === ';' ? ' selected' : '' ?>>Semicolon</option>
        </select>
        <span class="hint">Outlook wants semicolons; almost everything else takes commas.</span>
      </p>
    </div>
    <p>
      <label>
        <input type="checkbox" name="names" value="1"<?= $withNames ? ' checked' : '' ?>>
        Include names
      </label>
      <span class="hint">
        As <code>"Marjorie Haldane" &lt;m@example.com&gt;</code>. Easier to check,
        but a few older mail programs mangle it.
      </span>
    </p>
    <p><button type="submit">Update the list</button></p>
  </fieldset>
</form>

<?php if (!$entries): ?>
  <?php Page::notice(
    $members
      ? 'None of the members in this selection has an email address.'
      : 'No members match that selection.', 'warn'); ?>
<?php else: ?>

  <?php if ($batches > 1): ?>
    <?php Page::notice(sprintf(
      '%d addresses, split into %d batches of up to %d. Send one batch, wait for '
      . 'your mail provider\'s hourly limit to clear, then come back for the next. '
      . 'The batch size comes from email_batch_size in the configuration file.',
      $total, $batches, $batchSize
    ), 'warn'); ?>
  <?php endif; ?>

  <?php for ($b = 0; $b < $batches; $b++): ?>
    <?php
      $chunk = array_slice($entries, $b * $batchSize, $batchSize);
      $text  = EmailList::format($chunk, $separator, $withNames);
      $mailto = EmailList::mailtoLink($chunk, (string) config('society.email', ''));
    ?>
    <section class="panel batch">
      <h2>
        <?= $batches > 1 ? 'Batch ' . ($b + 1) . ' of ' . $batches . ' — ' : '' ?>
        <?= count($chunk) ?> address<?= count($chunk) === 1 ? '' : 'es' ?>
      </h2>
      <p class="batch-actions">
        <button type="button" class="copy-batch">Copy to clipboard</button>
        <?php if ($mailto !== null): ?>
          <a class="button plain" href="<?= he($mailto) ?>">Open in your mail program</a>
        <?php endif; ?>
        <span class="hint">Paste into the <strong>BCC</strong> field.</span>
      </p>
      <pre class="addresses"><?= he($text) ?></pre>
    </section>
  <?php endfor; ?>

  <?php Page::notice(
    'Put these in BCC, not To or CC, so that members do not see each other\'s '
    . 'addresses. Address the message itself to the society, so that any bounces '
    . 'come back to you.', 'ok'); ?>

<?php endif; ?>

<script>
// Copy one batch. Uses the modern clipboard API where it is available and
// falls back to a hidden textarea, because the page may be served over plain
// HTTP on a local network, where navigator.clipboard is not offered.
document.querySelectorAll('.copy-batch').forEach(function (button) {
  button.addEventListener('click', function () {
    var text = button.closest('.batch').querySelector('.addresses').innerText;

    function done() {
      var was = button.textContent;
      button.textContent = 'Copied';
      button.classList.add('copied');
      setTimeout(function () {
        button.textContent = was;
        button.classList.remove('copied');
      }, 1500);
    }

    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(done, fallback);
    } else {
      fallback();
    }

    function fallback() {
      var box = document.createElement('textarea');
      box.value = text;
      box.setAttribute('readonly', '');
      box.style.position = 'fixed';
      box.style.opacity = '0';
      document.body.appendChild(box);
      box.select();
      try { document.execCommand('copy'); done(); } catch (e) { /* leave it to the user */ }
      document.body.removeChild(box);
    }
  });
});
</script>
<?php
Page::bottom();
