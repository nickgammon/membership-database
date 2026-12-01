<?php
/**
 * The member list: search, filter and page through the register.
 */
require_once __DIR__ . '/include/bootstrap.php';

Auth::requireLogin();

$query    = getStr('q');
$groupId  = reqInt('group');
$status   = getStr('status', 'current');
$sort     = getStr('sort', 'name');
$page     = max(1, reqInt('page') ?? 1);
$pageSize = max(10, (int) config('page_size', 50));

if (!in_array($status, ['current', 'left', 'all'], true)) {
    $status = 'current';
}
if (!in_array($sort, ['name', 'joined', 'left'], true)) {
    $sort = 'name';
}

$allGroups = Database::fetchAll(
    'SELECT * FROM `' . GROUP_TABLE . '` ORDER BY `Sort_Order`, `Name`'
);

// ---------------------------------------------------------------------------
// Build the WHERE clause.  Every search word must match somewhere about the
// member — their name, their organisation, or any one of their contact
// details — so "smith kew" finds the Smith who lives in Kew.
// ---------------------------------------------------------------------------
$where  = ['1'];
$params = [];

if ($status === 'current') {
    $where[] = 'm.`Date_Left` IS NULL';
} elseif ($status === 'left') {
    $where[] = 'm.`Date_Left` IS NOT NULL';
}

if ($groupId !== null) {
    $where[] = 'EXISTS (SELECT 1 FROM `' . MEMBER_GROUP_TABLE . '` mg
                         WHERE mg.`Member_ID` = m.`Member_ID` AND mg.`Group_ID` = ?)';
    $params[] = $groupId;
}

foreach (preg_split('/\s+/', $query, -1, PREG_SPLIT_NO_EMPTY) as $word) {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $word) . '%';
    $where[] = '(m.`Given_Name` LIKE ? OR m.`Family_Name` LIKE ? OR m.`Organisation` LIKE ?
                 OR EXISTS (SELECT 1 FROM `' . CONTACT_TABLE . '` c
                             WHERE c.`Member_ID` = m.`Member_ID` AND c.`Contact` LIKE ?))';
    array_push($params, $like, $like, $like, $like);
}

$whereSql = implode("\n       AND ", $where);

$total = (int) Database::fetchColumn(
    'SELECT COUNT(*) FROM `' . MEMBER_TABLE . '` m WHERE ' . $whereSql, $params
);

$pages  = max(1, (int) ceil($total / $pageSize));
$page   = min($page, $pages);
$offset = ($page - 1) * $pageSize;

$orderBy = match ($sort) {
    'joined' => 'm.`Date_Joined` DESC, m.`Family_Name`, m.`Given_Name`',
    'left'   => 'm.`Date_Left` DESC, m.`Family_Name`, m.`Given_Name`',
    default  => 'm.`Family_Name`, m.`Given_Name`',
};

// The preferred email and phone come from correlated sub-selects rather than
// joins, so a member with three email addresses still yields one row.
// LIMIT values are interpolated because they are integers this script
// computed, not input: placeholders in LIMIT are sent as strings and rejected.
$members = Database::fetchAll(
    'SELECT m.*,
            (SELECT c.`Contact` FROM `' . CONTACT_TABLE . '` c
               JOIN `' . CONTACT_TYPE_TABLE . '` t ON t.`Contact_Type_ID` = c.`Contact_Type_ID`
              WHERE c.`Member_ID` = m.`Member_ID` AND t.`Kind` = \'email\'
              ORDER BY c.`Preferred` DESC, c.`Sort_Order`, c.`Contact_ID` LIMIT 1) AS `Email`,
            (SELECT c.`Contact` FROM `' . CONTACT_TABLE . '` c
               JOIN `' . CONTACT_TYPE_TABLE . '` t ON t.`Contact_Type_ID` = c.`Contact_Type_ID`
              WHERE c.`Member_ID` = m.`Member_ID` AND t.`Kind` = \'phone\'
              ORDER BY c.`Preferred` DESC, c.`Sort_Order`, c.`Contact_ID` LIMIT 1) AS `Phone`
       FROM `' . MEMBER_TABLE . '` m
      WHERE ' . $whereSql . '
      ORDER BY ' . $orderBy . '
      LIMIT ' . (int) $pageSize . ' OFFSET ' . (int) $offset,
    $params
);

// Group names for everybody on this page, in one query rather than one each.
$groupsByMember = [];
if ($members) {
    $ids = array_column($members, 'Member_ID');
    $rows = Database::fetchAll(
        'SELECT mg.`Member_ID`, g.`Name`
           FROM `' . MEMBER_GROUP_TABLE . '` mg
           JOIN `' . GROUP_TABLE . '` g ON g.`Group_ID` = mg.`Group_ID`
          WHERE mg.`Member_ID` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
          ORDER BY g.`Sort_Order`, g.`Name`',
        $ids
    );
    foreach ($rows as $row) {
        $groupsByMember[(int) $row['Member_ID']][] = $row['Name'];
    }
}

/**
 * A link to this same list with one parameter changed.
 */
function listUrl(array $changes = []): string
{
    $params = array_merge([
        'q'      => getStr('q'),
        'group'  => reqInt('group'),
        'status' => getStr('status', 'current'),
        'sort'   => getStr('sort', 'name'),
        'page'   => reqInt('page'),
    ], $changes);

    $params = array_filter($params, fn($v) => $v !== null && $v !== '' && $v !== 0);
    return 'members.php' . ($params ? '?' . http_build_query($params) : '');
}

Page::top('Members', '', 'wide');
?>
<div class="page-head">
  <h1>Members</h1>
  <p class="count">
    <?= number_format($total) ?> <?= $total === 1 ? 'member' : 'members' ?>
    <?= $status === 'current' ? 'currently on the register' : ($status === 'left' ? 'who have left' : 'in total') ?>
  </p>
</div>

<form method="get" action="members.php" class="filters">
  <p class="search-field">
    <label for="q" class="visually-hidden">Search</label>
    <input type="search" id="q" name="q" value="<?= he($query) ?>"
           placeholder="Name, organisation, email, phone, address&hellip;" autofocus>
  </p>

  <p>
    <label for="group">Group</label>
    <select id="group" name="group">
      <option value="">Any group</option>
      <?php foreach ($allGroups as $g): ?>
        <option value="<?= (int) $g['Group_ID'] ?>"
          <?= $groupId === (int) $g['Group_ID'] ? ' selected' : '' ?>><?= he($g['Name']) ?></option>
      <?php endforeach; ?>
    </select>
  </p>

  <p>
    <label for="status">Showing</label>
    <select id="status" name="status">
      <option value="current"<?= $status === 'current' ? ' selected' : '' ?>>Current members</option>
      <option value="left"<?= $status === 'left' ? ' selected' : '' ?>>Members who have left</option>
      <option value="all"<?= $status === 'all' ? ' selected' : '' ?>>Everybody</option>
    </select>
  </p>

  <p>
    <button type="submit">Search</button>
    <?php if ($query !== '' || $groupId !== null || $status !== 'current'): ?>
      <a class="clear" href="members.php">Clear</a>
    <?php endif; ?>
  </p>
</form>

<?php if (!$members): ?>
  <p class="empty">
    <?= $query !== '' || $groupId !== null
          ? 'No members match that search.'
          : 'There are no members on the register yet.' ?>
    <a href="member.php?new=1">Add the first one</a>.
  </p>
<?php else: ?>

<table class="members">
  <thead>
    <tr>
      <th><a href="<?= he(listUrl(['sort' => 'name', 'page' => null])) ?>">Name</a></th>
      <th>Email</th>
      <th>Phone</th>
      <th>Groups</th>
      <th><a href="<?= he(listUrl(['sort' => 'joined', 'page' => null])) ?>">Joined</a></th>
      <?php if ($status !== 'current'): ?>
        <th><a href="<?= he(listUrl(['sort' => 'left', 'page' => null])) ?>">Left</a></th>
      <?php endif; ?>
    </tr>
  </thead>
  <tbody>
    <?php foreach ($members as $m): ?>
      <?php
        $id   = (int) $m['Member_ID'];
        $name = trim($m['Given_Name'] . ' ' . $m['Family_Name']);
        if ($name === '') {
            $name = (string) $m['Organisation'];
        }
      ?>
      <tr<?= $m['Date_Left'] !== null ? ' class="left"' : '' ?>>
        <td>
          <a href="member.php?id=<?= $id ?>" class="member-name"><?= he($name) ?></a>
          <?php if ($m['Organisation'] !== null && $m['Organisation'] !== '' && $name !== $m['Organisation']): ?>
            <span class="org"><?= he($m['Organisation']) ?></span>
          <?php endif; ?>
          <?php if ($m['Username'] !== null): ?>
            <span class="badge" title="Has a login">login</span>
          <?php endif; ?>
        </td>
        <td><?php if ($m['Email']): ?>
              <a href="mailto:<?= he($m['Email']) ?>"><?= he($m['Email']) ?></a>
            <?php endif; ?></td>
        <td class="phone"><?= he((string) $m['Phone']) ?></td>
        <td class="groups"><?= he(implode(', ', $groupsByMember[$id] ?? [])) ?></td>
        <td class="date"><?= he(showDate($m['Date_Joined'])) ?></td>
        <?php if ($status !== 'current'): ?>
          <td class="date"><?= he(showDate($m['Date_Left'])) ?></td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
  </tbody>
</table>

<?php if ($pages > 1): ?>
  <nav class="pager">
    <?php if ($page > 1): ?>
      <a href="<?= he(listUrl(['page' => $page - 1])) ?>">&larr; Previous</a>
    <?php endif; ?>
    <span>Page <?= $page ?> of <?= $pages ?></span>
    <?php if ($page < $pages): ?>
      <a href="<?= he(listUrl(['page' => $page + 1])) ?>">Next &rarr;</a>
    <?php endif; ?>
  </nav>
<?php endif; ?>

<?php endif; ?>

<p class="actions"><a class="button" href="member.php?new=1">Add a member</a></p>
<?php
Page::bottom();
