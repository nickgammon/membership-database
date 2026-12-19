# CLAUDE.md

Guidance for Claude Code (claude.ai/code) when working in this repository.

## What this is

A membership register for a small society — built for the **Example Historical Society**, but
with nothing society-specific in the code. No framework, no Composer, no npm: plain PHP 8 with
PDO/MySQL, one stylesheet, and almost no JavaScript — two `confirm()` prompts, a clipboard button,
and the Ctrl+Enter binding described under **Keyboard** below. Nothing on any page needs script to
work.

**This project is standalone.** It shares no files, tables or database with the Heidelberg
Historical Society application in `/var/www/html/hhs`, or with the home management system in
`/var/www/html/hms`. Several of its patterns were copied from HHS; none of its code was. Never
`require` from those trees, never query their tables, and never assume a tool exists on the server
because it exists on this development machine — the deployment target is shared cPanel hosting
(see **Deployment target** below).

`README.md` documents the application for whoever maintains it and is kept current. Read it for
feature detail rather than re-deriving behaviour from the code. This file covers only what a
session needs that the code does not make obvious. `INSTALL.md` is the third: for whoever is
handed a copy and has to get it running. Keep both current — a new filter, page or Setup list
belongs in the README, and anything that changes what an installation needs belongs in
INSTALL.md.

**Licence: BSD 3-Clause**, `LICENSE` in the project root, copyright Nick Gammon 2026 — the year
it was written, matching the footer credit and deliberately not `date('Y')`. Every `.php` file in
the tree carries the same three-line header immediately after `<?php`, ending in
`SPDX-License-Identifier: BSD-3-Clause`, so **a new PHP file needs it too**:

```php
<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause
```

## Running and testing

There is no build step, no test suite and no linter. PHP is interpreted, so edits take effect on
save. Check syntax before considering a change done:

```bash
php -l member.php
```

Served by Apache from `/var/www/html/esa`, reachable at `http://10.0.0.2/esa/`.

**The invented demo members are gone from this machine.** As of 5 December 2026 the development
database holds the society's **real imported register** — 284 members from their Access files, see
**Importing the Access register** below. So:

- Do not use the demo register as a reference for what is there; query it.
- **Never use a real member's record as a write test.** Make a probe member, use it, delete it.
  `bin/demo_data.php` still works if invented people are wanted, but it refuses to run where
  members already exist unless forced, and forcing it mixes fiction into the real register.
- The administrators are `nick`, created by the importer, which printed the password once and
  stored only the hash; and five committee accounts carried over from Access with their own
  passwords. No password is written down in this repository, and none should be.
- Several guards only fire when acting on **somebody else's** record, so testing those needs two
  accounts. Make the second one as a probe rather than borrowing a committee member's.

`include/ErrorHandler.php` promotes **every** PHP warning and notice to an exception, so a page
that renders at all is a page with no warnings in it. That makes end-to-end checking with `curl`
worthwhile: if a page returns 200, its code ran clean. Set `'debug' => true` in the config to see
stack traces.

Apache's log is the other half of the picture:

```bash
grep -icE "php (warning|notice|fatal)" /var/log/apache2/error.log
```

**Editing `esa.css` means bumping the `?v=` on the `<link>` in `Page::top()`.** It is a plain
query-string cache-buster, currently `v=28`. Forget it and the change is invisible to anybody
whose browser already has the file, including the person who asked for it, which looks exactly
like the edit not working.

### Command-line tools

```bash
php bin/install_schema.php     # create or update the tables; safe to re-run
php bin/make_admin.php <given> <family> <username> [email]
php bin/make_admin.php --member=12 <username>     # a login for an existing member
php bin/demo_data.php          # seven invented members, refuses if >5 already exist
php bin/demo_data.php --force  # add them anyway
php bin/backup.php              # dated dump above the web root, oldest deleted
php bin/backup.php --list      # what dumps are there now
php bin/stamp_version.php      # write include/version.php for the footer's version line
php bin/stamp_version.php --hook   # ...and re-stamp after every commit
bin/pull_backup.sh             # mirror the host's dumps here over FTPS
bin/deploy.sh                  # what would be deployed; --go sends it
                               #   (both read hosts and paths from local.conf)
php bin/trim_activity.php      # event-log entries older than the register; --go removes them
php bin/map_interests.php      # propose how the Access interests map; writes a review CSV
php bin/import_access.php --wipe --admin=<username>   # load the Access register
```

### Importing the Access register

The society's register arrived as a split Access pair — `Ephemera2023.accdb` (forms, queries,
reports) and `Ephemera_BackEnd.accdb` (the data). Both live in **`/var/www/import/`**, outside the
web root and git-ignored, because they are member PII and Apache was serving the 7.8 MB front end
to anyone who could reach the box. `mdb-export` puts the tables in `/var/www/import/csv/`.

The order is: `mdb-export` → `map_interests.php` → read the map with the society →
`import_access.php --wipe`. It is a **replace, not a merge**, and refuses to run without `--wipe`
where members exist. Take a `mysqldump` first; the script deliberately does not, because on the
live host there may be no shell to take one from.

**The rule it follows: normalise formatting, never invent a value.** So 251 shouted names are
title-cased, because ALL CAPITALS is a typing convention nobody wants on a label; but a join date
of 2105-02-02 is imported exactly as it stands and reported, because only a person knows whether
that was 2005 or 2015. Everything uncertain goes in the review list the script prints rather than
into the data.

Eight things it decides that are not obvious from the code:

1. **Member ids are preserved from Access.** Their register has no separate member number, so the
   id *is* the member number as far as the committee is concerned, and keeping it means an
   imported row can still be checked against the `.accdb` file.
2. **Institutions have their name split across both name columns** — FNAME "NARRACAN HISTORICAL",
   SNAME "SOCIETY OF GIPPSLAND" — so a name containing an organisation word is rejoined into
   `Organisation` with the person columns left empty. 14 of 284, no false positives; the two
   people filed under an institution category stay people.
3. **`Date_Left` is the one place the rule is bent, knowingly.** Access records departure as
   `IsActive = 0` with no date anywhere, and this model reads a null `Date_Left` as "still a
   member" — so leaving it null would put 57 former members back on the mailing lists. The least
   bad date available is used and every one is reported.
4. **Title-casing is word by word, not string by string**, because the two name columns are often
   in different cases and get joined. "Is this word shouted" counts upper against lower rather
   than asking for no lower-case letter at all: `McROBERT` has one and is plainly still shouting.
   `Mc` and `O'` take the inner capital; **`Mac` does not**, because MacKay and Mackenzie are both
   ordinary, so it is reported instead of guessed.
5. **Interest notes are de-shouted too, by `readableNote()`.** Most of them
   arrive in capitals, and the note is shown in brackets after the interest
   wherever interests are listed, so shouting spreads across the whole
   application. Three things it has to get right, all found in their data:
   genuine initialisms are kept from a list (`NOTE_AS_IS`) because "Afl",
   "Fc" and "Racv" are worse than the shouting; the list is explicit rather
   than a rule like "keep short words", which would also keep DO, NOT and
   PRE; and `MB_CASE_TITLE` treats a digit as a word boundary, so "1950S"
   comes back "1950S" unless the letter after a digit is forced down. A note
   a member typed in lower case is left alone, exactly as a deliberately
   cased name is.
6. **Contact values are checked by `Contacts::clean()` but never rejected.** A bad value already
   in their register is a thing to report and fix, not a reason to drop a member's only phone
   number.
7. **The row-by-row change history is off for the whole run**, not just for
   the wipe — `ChangeLog::suspend()`, see rule 5 under **The change history**.
   The inserts are as little use in it as the deletes, and one event-log entry
   at the end says what was loaded.
8. **The Administrator group is created by the importer.** Nothing in the Access data grants any
   access at all — it had a `User` table and no permission model — so without this the imported
   database has no way to log in.

**On the Access passwords:** an Access `User` table may hold its logins in the
clear. They are carried over on request, through `Auth::hash()`, so nothing
readable is ever stored. Expect some to fall under whatever length
`Auth::passwordProblem()` asks for: that lets them log in but not re-set to the
same thing, which is the right way round. A login on a member who has left
cannot be used at all — `Auth::eligibleMember()` wants a null `Date_Left`,
re-checked every request — so the importer says so rather than quietly
clearing the register to suit a login.

`map_interests.php` is migration tooling, not part of the running application:
it reads the exported Access `MemberInterests` table and writes a file for a
person to go through. **It writes nothing to the database, and that is the
point** — its `HEADS` table is a proposal, the society has to settle its own
interest list, and the rows it cannot place are flagged rather than guessed.
Run it, read the output with them, correct it, import after.

`install_schema.php` applies every `schema/*.sql` in name order, substituting the configured table
prefix for `{PREFIX}`. **Re-running it is how a new schema file gets applied**, so every file has to
survive being applied twice. `CREATE TABLE IF NOT EXISTS` and `INSERT IGNORE` do that by
themselves; for the `ALTER TABLE` files the installer swallows exactly the errors that mean "that
is already there" (1060 duplicate column, 1061 duplicate key, 1091 nothing to drop, and MariaDB's
untidy 1005/errno 121 for a re-added foreign key) and reports them in the transcript. An `UPDATE`
in a schema file must therefore be written so that running it again is harmless — see
`009_group_permissions.sql`, which arranges its back-fill as a column default rather than an
`UPDATE ... WHERE` that would silently re-promote a group somebody had deliberately demoted.

Add schema changes as a new numbered file; do not edit the existing ones, because they have
already run everywhere.

**The first administrator can only be created from the command line.** The web pages cannot create
a login from nothing, by design. Do not add a web route that does.

## Configuration

Config lives **outside the web root** so it can never be served as text:

- `/var/www/config/esa.php` — society identity, database, table prefix, behaviour
- `/var/www/config/esa_passwords.php` — the database password only

`config-sample/` holds the templates to copy. `include/local-paths.php` (git-ignored) may define
`CONFIG_DIR` to point a particular machine elsewhere; on cPanel that is the account's home
directory, above `public_html`.

**Two traps when writing these files**, both hit during development:

1. Writing one with a shell command, or reading one with `cat`, can be refused by the permission
   classifier. Use the Write tool for the content, then `chgrp www-data` and `chmod 640`
   separately. An in-place `sed -i` on an existing file is fine.
2. A tool that recreates rather than truncates the file flips its group to `nick`, Apache can no
   longer read it, and the whole site returns 500.

They must end up `nick:www-data`, mode `0640`. Check with `ls -l /var/www/config/` afterwards.

Read config values with `config('society.name')` — a dotted path, with a default as the second
argument. Prefer a sensible default in the call over requiring every installation to add a key.

## Architecture

### Bootstrap chain

Every page starts with:

```php
require_once __DIR__ . '/include/bootstrap.php';
```

`bootstrap.php` does, in order: `ob_start()` so the error handler can discard a half-written page;
loads the helpers and classes; reads the config from outside the web root; sets the timezone to
Australia/Melbourne; registers the error handler; starts the PHP session; connects the database;
defines the table-name constants; and restores the login from its cookie. The session and the
login restore are skipped under `PHP_SAPI === 'cli'`.

### Static classes

Never instantiated.

| Class | Purpose |
|---|---|
| `Database` | PDO wrapper: `fetchOne`, `fetchAll`, `fetchColumn`, `fetchList`, `fetchPairs`, `execute`, `insert`, `insertIgnore`, `update`, `delete`, `count`, `exists`, `transaction` |
| `Auth` | Login, lockout, per-browser sessions, group eligibility, **who may do what**, audit log, password tidying and hashing |
| `ErrorHandler` | Promotes warnings to exceptions; discards buffered output and renders an error page |
| `Page` | The chrome: `Page::top()`, `Page::notice()`, `Page::bottom()` |
| `MemberQuery` | What the member-list filters mean, and the contact kinds |
| `Contacts` | Checking and tidying contact values by kind |
| `MemberTags` | Interests and skills, described as data so both are handled by one lot of code |
| `Membership` | The subscription year: where a payment moves `Paid_Until` to |
| `Baseline` | What an edit form loaded, so a save writes only what changed |
| `ChangeLog` | Which tables have a change history, and what goes in it |
| `Activity` | What the event log's entries mean: labels, families, which are worth a mark |
| `Labels` | Label-sheet geometry and rendering |
| `EmailList` | De-duplicating and batching email addresses |

`include/utils.php` holds the loose helpers: `he()`, `hebr()`, `lf()`, `config()`, `redirect()`,
`csrfToken()`, `csrfField()`, `requireCsrf()`, `setFlash()`, `takeFlash()`, `clientIp()`,
`nowSql()`, `showDate()`, and the request readers `postStr()`, `getStr()`, `reqInt()`,
`postDate()`. `postStr()` and `getStr()` trim what they return, which is why a password is read
straight from `$_POST` and tidied by `Auth::tidyPassword()` instead.

### Table names

Defined once in `bootstrap.php` from the configured `table_prefix`: `MEMBER_TABLE`,
`CONTACT_TABLE`, `CONTACT_TYPE_TABLE`, `GROUP_TABLE`, `MEMBER_GROUP_TABLE`, `SESSION_TABLE`,
`AUDIT_TABLE`, `LABEL_TABLE`, `CATEGORY_TABLE`, `INTEREST_TABLE`, `MEMBER_INTEREST_TABLE`,
`SKILL_TABLE`, `MEMBER_SKILL_TABLE`, `PAYMENT_TABLE`, `CHANGE_TABLE`. **No SQL anywhere hard-codes a table name** — the prefix exists so
two societies can share one database on a hosting plan that rations them. Add a constant here when
adding a table, and use `{PREFIX}` in the schema file.

### Page structure

Each page owns one job and follows the same shape: `require` bootstrap and what it needs,
`Auth::requireCan()`, read and validate the request, handle `POST` by action, then
`Page::top()` … content … `Page::bottom()`. Pages that both list and edit (`groups.php`,
`contact_types.php`, `label_setup.php`, `tags.php`, `member_categories.php`) handle the list,
`exit`, and fall through to the edit form.

The menu is Members, Add member, Email list, Labels, Summary, Audit, Setup, My account, Log out,
set in `Page::top()`, and each link is shown only to somebody who may reach it. A new page that the login
form may redirect to must also be added to `NEXT_PAGES` in `login.php`, which is a whitelist:
anything not on it falls back to `Auth::landingPage()`.

`Page::top()` takes an optional body class; `wide` widens the whole frame for table pages by
overriding one custom property, so the header stays aligned with the content.

### HTML escaping

`he()` is the universal escape. **Everything from a member or the database passes through it on
the way out.** `hebr()` is the same plus `nl2br`, for multi-line values such as addresses. There
are no pre-built-HTML exceptions in this application; if you add one, say so in a comment.

### CSRF

Every `POST` form includes `csrfField()` and every handler calls `requireCsrf()` first. There are
no exceptions. `logout.php` is POST-only so a stray link cannot log somebody out.

## Access control

A member may log in only if **all** of these hold:

1. `Username` and `Password_Hash` are both set — most members have neither;
2. `Blocked` is 0 and `Date_Left` is NULL;
3. they belong to at least one group whose `Grants_Login` flag is 1.

`Auth::eligibleMember()` is the single definition, and it is re-checked on **every request**, not
only at login. So removing somebody from the Administrator group signs them out everywhere on
their next click. Keep it that way; do not cache eligibility in the session.

Login persistence is the split-token pattern: the cookie holds `selector:verifier` and only the
SHA-256 of the verifier is stored, so a leaked copy of `esa_session` cannot be replayed. One row
per browser is what lets an administrator work from several machines and revoke any one from
`account.php`.

**Self-lockout guards.** The pages refuse to let the logged-in user remove their own
login-granting group, remove their own administration, set their own leaving date, delete their own
record, or take the login or administration flag off the only group granting it to them. Each
would take effect on their very next click. Any new destructive action needs the same
consideration.

### Who may do what

Being let in is one question; what you may then do is another. Three further flags on the group
row answer the second, OR'd across all the groups a member belongs to exactly as `Grants_Login`
is:

| Flag | What it allows |
|---|---|
| `Grants_Viewing` | Search and list members, read whole records, print labels, build email lists, read the summary. Changes nothing. |
| `Grants_Editing` | Members, contacts, payments, the mailing groups, `label_setup.php`, and reading the change history. |
| `Grants_Administration` | The Setup pages, the flags themselves, and handing out access: anybody's username and password, and the groups that grant any of this. |

`Auth::can('view'|'edit'|'admin')` is the single definition and `Auth::requireCan()` the gate.
Five rules hold this together, and all five exist because of a way it can go wrong:

1. **The higher powers imply the lower, resolved in `Auth::powersOf()`, not on the groups page.**
   Four flags make sixteen combinations and most are nonsense. Doing it here means a group ticked
   for editing alone is a working editor rather than an account that can change records it cannot
   see.
2. **Setting a password is administration, never editing.** It is the ability to become somebody,
   so an editor who could set the password of a member in the Administrator group would be an
   administrator in two clicks. That is why `set_login` and `clear_login` in `member.php` are
   gated apart from everything else on the page.
3. **You cannot hand out a power you do not hold** — `Auth::mayAssignGroup()`. An editor may tick
   Volunteer but not Administrator, and access itself is an administrator's gift whatever else the
   editor holds. A flag added later is covered by this without a code change.
4. **A disabled tick box posts nothing at all**, so a locked group must be re-imposed from what is
   stored before the save, or an editor pressing Save would quietly take the member *out* of the
   Administrator group. `holdLockedGroups()` does it to the submitted set and to the baseline
   both, so no delta can move a locked group however stale the form is. This was the sharpest
   edge in the whole change.
5. **Never nought administrators.** Setup would be unreachable and the only way back would be
   `bin/make_admin.php` — which on the society's hosting means no shell and a trip through
   phpMyAdmin. Guarded by refusing to let the last administrator drop their own administration,
   in `member.php` and in `groups.php`; `Auth::otherAdministratorsExist()` is there for the
   wording and for any new case.

**The gate goes on the POST handler, not on the button.** Hiding a menu item or a Save button is a
courtesy; `member.php` checks `Auth::requireCan()` once at the top of its POST block, before it
looks at `$action` at all. Powers are re-read every request and never cached in the session, like
eligibility, so withdrawing one takes effect on the holder's next click.

A viewer gets the real member form inside a `<fieldset class="read-only" disabled>` rather than a
second read-only rendering of the same record — one page to keep correct instead of two. The CSS
for it has to force colour, `opacity` and `-webkit-text-fill-color`, because a browser's default
greyed-out control is unreadable and this one exists to be read. `csrfField()` and the baseline
hidden fields are emitted *outside* that wrapper, since a disabled fieldset submits nothing: with
them inside, a viewer's refused POST would fail CSRF before it reached the honest 403.

An account with `Grants_Login` and nothing else is not an error — it is what member self-service
would need — so it lands on `Auth::landingPage()` rather than a refusal.

### Passwords

`Auth::tidyPassword()` drops leading and trailing whitespace, and it is applied **at both ends** —
`Auth::hash()` tidies on the way in, `Auth::login()` tidies before verifying — so the two cannot
disagree. The pages that read a password (`login.php`, `account.php`, `member.php`) and
`bin/make_admin.php` tidy at the point of reading as well, so the length rule and the
repeat-to-confirm comparison measure the value that will actually be stored rather than one a
space longer. A space on the end is invisible and arrives by accident; spaces in the middle are
kept, because those were meant.

**It is deliberately not `trim()`.** `trim()` works on bytes, so adding the non-breaking space to
its character list would chop the second byte off a password ending in an accented letter and lock
that member out. The pattern is UTF-8 aware, with `trim()` as the fallback for input that is not
valid UTF-8, where there is no character left to damage.

Hashing is `password_hash()` with `PASSWORD_DEFAULT` and no cost tuning. `Auth::passwordProblem()`
holds the only rules: at least ten characters, and not all one character repeated. Length is what
helps; composition rules are not worth imposing on a committee.

Setting *somebody else's* password needs `Grants_Administration`, not editing — see
**Who may do what** above for why.

### Guessing at passwords

Two counters, because one of them cannot see the attack that matters. Both use `lockout_minutes`,
15 by default, and both are read through `Auth::lockoutMinutes()` so the three messages and the two
windows cannot disagree.

| | |
|---|---|
| `max_failed_logins`, 5 | per **account**, from `esa_member.Failed_Logins` |
| `max_failed_logins_address`, 20 | per **address**, counted from the event log |

**`lockedOut()` is checked before `password_verify()`, and a refused attempt does not increment
the counter.** So the five failures leave the count at five, the next wrong guess a quarter of an
hour later makes it six and re-locks immediately, and the account settles at **one guess per
fifteen minutes** until a correct password resets it. Measuring from the last *counted* failure
rather than the last attempt is what makes that true; measuring from the last attempt would let a
patient attacker keep the window open for ever without ever being let in, and would also mean an
honest member who kept clicking could never wait it out.

**`addressLockedOut()` exists because the per-account counter is blind to a spray** — one likely
password tried against every username touches a different counter each time and none of them
reaches five. The committee's usernames are their first names, which is exactly the guessable
shape. It is checked **before the username is looked up**, so a spray costs one indexed count.

Three things about it are load-bearing:

1. **It counts `esa_audit` rather than keeping a tally of its own.** The rows are written there on
   every failure already, so a second store would be a second place for the same truth to live
   and to drift. `schema/012_audit_ip_index.sql` is what keeps that a count rather than a scan.
2. **It counts `login_failed` only, never the `login_ip_locked` rows it causes.** Counting those
   would make every refusal extend the block and the address would never be let back in — the
   same trap as measuring the account window from the last attempt.
3. **The threshold is deliberately four times the per-account one, and `0` switches it off.** A
   whole committee can sit behind one office or mobile-network address, and locking the room out
   would be a worse outage than the attack. It also locks out a *correct* password from that
   address while it holds, which is the point and is why the number must be generous.

**`Auth::NO_SUCH_HASH` closes the timing oracle the vague message would otherwise leave open.**
An unknown username used to return before any hashing, answering in about two milliseconds where
a real one takes forty — a username oracle anybody can read with a stopwatch, and it undid the
whole reason the message is the same for both. The unknown branch now verifies against a bcrypt
hash of a random string nobody has. Measured, with the account counter reset between runs so the
lockout could not short-circuit: **43.4 ms median against 42.0 ms**, where the gap had been the
whole cost of a hash. **Its cost must match what `password_hash(PASSWORD_DEFAULT)` produces** —
both bcrypt cost 10 — or the timings diverge again in the other direction.

Two channels are left open knowingly. A **locked account answers fast**, because `lockedOut()`
returns before the hashing; that tells an attacker the username exists, but so does the lockout
message itself, in plain words, and making that message vague would leave a committee member
whose password is right staring at "not recognised". And the **address-locked message names the
reason**, for the same reason: a refusal nobody can act on generates a phone call.

**Every refusal is audited with the attempted username and the address**, which is the half that
says an attack is happening — `login_failed`, `login_locked`, `login_ip_locked`, `login_blocked`,
`login_denied`, all in the *Refused sign-ins* family on `activity.php`. Adding another needs a
label in `Activity`, as ever.

## The contact model

Contact details are **not** columns on the member row. `esa_contact` holds one row per detail,
tagged with a `esa_contact_type`, so a member may have three email addresses and two phone
numbers. This follows the `person_contact` pattern in the home management system.

**A contact type's `Kind` drives behaviour; its `Description` is free text and safe to rename.**
The kinds live in `MemberQuery::KINDS`:

| Kind | What it makes happen |
|---|---|
| `salutation` | Goes in front of a personal name on labels and in email display names; no validation |
| `email` | Feeds email lists; shown in the Email column |
| `phone` | Shown in the Phone column |
| `address` | What the label printer looks for |
| `date` | Checked and stored as `YYYY-MM-DD`; the form offers a date picker |
| `url`, `handle`, `other` | Recorded, nothing special |

So adding a contact type gets the right validation and the right behaviour with no code change.
Validation lives in `Contacts::clean()`, keyed on Kind, and is forgiving about format but strict
about sense. Everything on a form is checked **before anything is written**, so one bad value does
not discard the good ones beside it, and the form redisplays what was typed with the offending row
marked.

**Which of several contacts is used: the TYPE decides, then the tick.** Ordering is always
`t.Sort_Order` first, then `c.Preferred DESC`. This matters and was once the other way round,
which was a bug: `Preferred` is auto-elected as the first entry of a type recorded, so a member
whose street address was typed in before their postal one had the street address printed on their
label. Type precedence is visible and editable on the contact types page; the tick is a
side-effect of data entry order. `Preferred` is elected once per **type**, not per kind, so that
ticking a street address does not silently un-tick a postal one.

## Choosing who

Both output pages work on whatever selection is on the member list. `MemberQuery::where()` owns
what the filters mean, so the list, the label printer and the email list cannot disagree about who
is included — put any new filter there rather than in a page.

Groups, interests and skills are each multi-select with any/all semantics (`group[]=` plus
`groupmatch`, and the same for `interest` and `skill`), rendered by one `filterTicks()` call
each so they cannot drift apart. Interests carry one filter more: `interestdetail`, a
substring search over the note a member wrote beside an interest of theirs. It is its own
`EXISTS`, **narrowed to the ticked interests when there are any**, so Postcards plus
"Gippsland" means one interest row that is both rather than a member who collects postcards
and wrote Gippsland against something else. It is deliberately not folded into the per-interest
tests, where `interestmatch=all` would turn it into "every chosen interest mentions Gippsland".
It is one substring, not split into words as `q` is, because these are short phrases and
"beer bottle" should not match a note saying beer in one place and bottle in another. Any-of is one `EXISTS` with an `IN` list rather than a join,
so a member in three chosen groups still yields one row. A bare `group=5` is still accepted so older links keep working, and ids of deleted groups are
dropped.

**Every list a person picks from is alphabetical**, whatever order the rows come out of the
database in: the tick boxes and dropdowns on the member form, the search filters, the summary.
These are lists you find a name in by eye, and a curated order is no help at all — asked for
Trade cards, nobody scans eleven interests in the order somebody once seeded them. `filterTicks()`
sorts in the renderer, so the three filter lists cannot drift apart; `MemberQuery::all()` and
`member.php`'s own queries order by name at the source. It is `strnatcasecmp` where it is done in
PHP, not `Collator`: `intl` is not among the extensions the live host promises.

`Sort_Order` survives in exactly two places, and both are deliberate:

1. **The maintenance pages** — `groups.php`, `tags.php`, `contact_types.php`,
   `member_categories.php` — show it, because they are where it is set. A page that let you
   reorder a list but would not show you that order would be useless.
2. **Contact-type precedence**, `ORDER BY t.Sort_Order, c.Preferred DESC`, which decides *which*
   of several details a label or an email list uses. That is behaviour, not presentation; see
   **The contact model**. Do not alphabetise it.

One trap when reordering a list that feeds a `<select>` with no blank option: the first entry is
what a new row defaults to. Alphabetising the contact types would have moved the default from
Salutation to Business phone as a side effect, so `member.php` pins `$defaultContactType` from
`Sort_Order` instead of letting it fall out of the display order.

Reachability is two independent filters, `email=yes|no` and `post=yes|no`,
each a dropdown on the member list. `post` is defined with the same
"present and not just whitespace" test the label printer uses, via the one
private `hasContact()` helper, so "has a postal address" and the number of
labels that come out of the printer agree. The long-standing `noemail=1` is a
second spelling of `email=no`; `MemberQuery::noEmailOnly()` is the one reader
of both, and `selectionParams()` emits `noemail=1`, so links already in the
wild keep working. Do not add a third spelling.

`MemberQuery::selectionParams()` builds the query string that carries a selection between
pages, and `selectionHiddenFields()` the hidden inputs that carry it through a form on one.
**Use them rather than listing fields by hand.** Forgetting one silently widens the
selection, which has been the same bug three times: a link or a form that drops a filter
prints labels for everybody when it promised a few.
**Every page that reads a selection must honour every part of it.** A page that quietly drops
one filter turns a link between pages into a wider selection than the wording promises — which
is exactly how the email list's "print labels for those who missed out" came to print labels
for everybody.

**The order is `MemberQuery::nameOrder()`, and never `Family_Name, Given_Name`.** An
institutional member has no personal name at all — theirs lives in `Organisation` — so those
two columns tie across every organisation and leave them in primary-key order: the Royal
Historical Society of Victoria came out ahead of the Beaumaris Philatelic Society, and the member list,
the label sheet and the email list all did it. Sorting on the name actually displayed files
each organisation under its own letter, among the surnames, which is where somebody looking
for it will go. One definition, used by all three, for the same reason `where()` is one
definition. It also pushes a member with no name of any kind to the end; there is one in the
imported register, and an empty sort key otherwise parks it at the top of page one for ever.

## Who changed what

`clientIp()` records the literal string `cli` when there is no remote address, which is to
say a command-line script rather than a browser. The member page spells that out rather
than printing "from cli" at a committee member.

**A script that stamps `Modification_Date` must stamp `Modified_By` too**, explicitly to
null when nobody is logged in. Setting the date and leaving the old name in place pairs a
fresh timestamp with a stale attribution, and the record then claims somebody made a change
they had nothing to do with. `bin/make_admin.php` did exactly that.

**A save writes only the columns the editor actually changed**, and stamps
`Modification_Date` only if something really changed. Saving a form nobody
altered used to bump the stamp and claim an amendment that never happened.

The stamps say only who touched the row last. **The full field-by-field history
is a separate thing** — see **The change history** below.

## Backups

`bin/backup.php` writes the dump; cron runs it; INSTALL.md has the cPanel
line and the restore. Four decisions in it worth not undoing:

1. **It is PHP, not `mysqldump`.** The binary need not exist on shared
   hosting — the same rule that keeps the label printer off Inkscape — a cron
   command naming the password puts it on a command line cPanel displays and
   emails, and MariaDB's own dump opens with a sandbox-mode comment that MySQL
   and phpMyAdmin have both been seen to reject. Reading the password from the
   config file it is already in beats all three.
2. **It asks `information_schema` for `BASE TABLE`,** not `SHOW TABLES LIKE`.
   A `SHOW` pattern cannot be a placeholder, `LIKE 'esa_%'` would treat the
   underscore as a wildcard, and `BASE TABLE` makes "this schema has no views,
   triggers or routines, so tables and rows are the whole backup" enforced
   rather than asserted. **Add any of those and this stops being a backup**
   without complaining.
3. **It writes to `.part` and renames.** A failure half way through must not
   replace yesterday's good dump with a truncated one.
4. **It prints one line and cron emails it.** Redirecting that to
   `/dev/null` is how a backup that stopped working two months ago goes
   unnoticed; the line is the heartbeat, not a progress report.

Values are quoted through `Database::pdo()->quote()` rather than any escaping
of its own. Verified by round-tripping a probe member holding accents, CJK,
both quote characters, a backslash, a newline, a tab and the two SQL
wildcards: 72 bytes, 65 characters, identical after a restore. The register
itself holds no multibyte characters at all, so without that probe the
charset path would have been untested.

`backups.php`, under Setup, hands one to an administrator over HTTPS — custody
of the register spread over more than one person, without an FTP client or a
second password. Four things in it are load-bearing:

1. **It is `Auth::requireCan('admin')`, and that line is also the whole of the
   "check at the last moment" question.** Powers are re-read from the groups
   every request and never cached, so the gate answers what this person may do
   *now*, in the same request that streams the bytes. A dump is every member's
   details plus the password hashes, so handing one over is the same kind of
   act as setting somebody's password — never editing, never viewing.
2. **The servable set is built from the directory, not from the request.** The
   requested name is `basename()`d, matched against `DUMP_NAME`, *and* required
   to be in the `glob()` listing. `DUMP_NAME` builds the list as well as
   validating against it, which is what excludes `backup.php`'s half-written
   `.part` file: a truncated dump under a name that looks finished is worse
   than no dump.
3. **The output buffer must be fully unwound before the first byte.**
   `bootstrap.php` holds the page in `ob_start()`; a dump with HTML on the
   front will not restore, and nothing would say why.
4. **"Cannot read the backups" is told apart from "there are no backups".**
   `0600` dumps in a `0700` directory are right where PHP *is* the owning
   account — cPanel, so the live site — but on a box where Apache is `www-data`
   the page can see nothing, and calling that "none yet" would be a lie about
   the one thing the page exists to be truthful about. It names the user that
   needs access instead. **Do not loosen `backup.php`'s modes to suit a
   development machine**; INSTALL.md has the group-access recipe.

It can only list and download. Making and deleting dumps stays with cron and
`bin/backup.php` — **do not add a web route that deletes one**, by the same
reasoning as `ChangeLog::suspend()`: it would be the first thing worth doing
with a stolen administrator's login.

## Which code is running

The footer ends with `Code last updated <date> with commit <id>`, from
`Page::codeVersion()`. It exists so a bug report can name a version and so an
upload that did not land is visible.

**It must never print a date it is not sure of.** A footer that is sometimes
wrong makes every report quoting it misleading, so when neither source can
answer, the line is omitted entirely.

`git log` is not one of the sources, and cannot be. The host does have a shell
now — see **Deployment target** — but the footer is drawn by a *web request*,
where `exec()` is still assumed unavailable, and a page that shelled out would
in any case be guessing at a `git` the jail need not show. Both sources are
plain file reads, and there are two because the two ways this is deployed each
leave exactly one behind:

- **`.git`, read as files** — `HEAD`, then the loose ref, then `packed-refs`
  for a tree that has been through `git gc`. Present on this machine and on a
  cPanel Git deployment. It cannot go stale, so **it decides the commit id**.
- **`include/version.php`**, written by `bin/stamp_version.php` from its
  post-commit hook, and **git-ignored**: stamping names the commit you have,
  so committing the stamp would make a commit the stamp does not name. It is
  the only thing that survives an upload of the files alone.

Where both exist they are **combined, not ranked**, which is the point of the
pairing: `.git` gives the id, and the stamp gives the true commit date — but
only if it names that same commit. The fallback date is the ref's mtime, which
is when the commit arrived in that copy of the tree. A stale stamp is
therefore ignored rather than believed, so a forgotten hook cannot put a wrong
date in a footer.

**`.htaccess` denies `.git` over HTTP**, added with this: the footer reading
those files is a reason to be certain the web cannot. Before that rule
`/esa/.git/config` returned 200 on the development box, which is the remote
URL and, file by file, every version of every file.

## Appearance

Light and dark come from CSS custom properties, and each member's choice lives in
`esa_member.Theme` — `light`, `dark`, or NULL for follow-the-device. `Auth::theme()` returns only
values it recognises, and `Page::top()` writes it as `data-theme` on `<html>`, so the page paints
in the right colours first time. **Do not move this to JavaScript**: a preference read after the
page has painted gives a visible flash of the wrong theme.

**The dark palette is named once**, as `--dark-*` tokens, with two short rules re-pointing the
tokens — one inside `@media (prefers-color-scheme: dark)` guarded by `:not([data-theme="light"])`,
one on `[data-theme="dark"]`. Writing the colours out twice is how light and dark drift apart, and
this stylesheet has already been bitten by exactly that: the error page's `pre` had a dark
override above the light base rule of equal specificity, so the later one won and the "something
went wrong" message came out grey on white. Base rules first, override last, and state both colour
and background in each.

Set `color-scheme` wherever a theme is chosen, or date pickers, scrollbars and spin buttons keep
the other theme's look. For the same reason form controls are matched **by exclusion** —
`input:not([type="checkbox"]):not([type="radio"])…` — rather than by listing the types that want
styling: that list missed `tel`, `url` and `number`, and a phone field came out black on white in
dark mode.

**That exclusion list has a sting: six attribute `:not()`s give the rule specificity (0,6,1),
which no class selector can beat.** So restyling one input's padding or font silently does
nothing, and the symptom is a control that renders at the default size with no error anywhere.
`.inline-select` looks like a counter-example and is not — it overrides the `select` branch of
the same rule, which is only (0,0,1). The stylesheet's **one `!important`**, on
`.tag-list-detailed .tag-detail`, is there for exactly this and says so in a comment. Prefer
that to wrapping the exclusions in `:where()` to lower the global rule: that would also hand the
win to every rule currently losing to it, including the row-error and read-only ones, and the
cascade in this file has already produced one shipped bug.

**`:has()` is used, once, and is worth reaching for before JavaScript.**
`.tag-list-detailed li:not(:has(input[type="checkbox"]:checked)) .tag-detail` hides an
interest's note box until the interest is ticked. `:checked` is live, so it reveals and hides
as the box is ticked with no script, no handler to bind, and no flash of boxes being hidden
after the page has painted. A browser too old for `:has()` shows every box, which is how the
page behaved before it existed — the fallback is the previous design, not a broken one. That is
the test to apply to any `:has()` added later.

The login page and the error page follow the device, having no member to ask. The error page in
particular can run before the database is reachable.

## Keyboard

**Ctrl+Enter (or Cmd+Enter) presses Save changes** on the member form. It earns its keep in the
textareas — Notes, and the addresses — where a plain Enter has to go on inserting a line break;
every other field on that form already submits on Enter by itself.

Three things about the binding are deliberate, and a second shortcut should copy all three:

1. **It is bound to the one form, not to the document.** `member.php` carries six forms, two of
   which delete things. A shortcut that walked up to the nearest form, or guessed at the first
   submit button, could reach *Delete this member* — and it would do it without the `confirm()`
   that guards the button.
2. **It submits the form rather than clicking a button.** The action travels in a hidden
   `action` field on every form here, so there is no button value to carry and nothing to look
   up. It is `requestSubmit()`, not `submit()`: the first runs the browser's own field validation,
   the second skips it and posts a bad date the long way round to the same complaint.
3. **It is only emitted when the viewer may edit.** A viewer gets no Save button, so a shortcut
   that submitted anyway would earn them an honest-but-baffling 403 from a key they did not know
   they had pressed.

## The change history

Two logs, answering different questions, and they must not be merged:

| | |
|---|---|
| `esa_audit`, via `Auth::audit()` | what people **did** — logged in, failed to log in, exported an email list, deleted a member |
| `esa_db_audit`, via `ChangeLog` | what the data **was** — one row per inserted, amended or deleted row, with a JSON snapshot either side |

**Each has its own page, behind one menu item**, through `Page::views()`:
`audit.php` reads the change history, `activity.php` reads the event log. Two
pages over two tables rather than one merged view — they answer different
questions, and the filters have almost nothing in common. `Page::views()`
renders only the views it is given, so `audit.php` offers an editor no tab to
the other one: a tab that answers with 403 is worse than no tab.

The event log went **undisplayed from the first commit until 11 December 2026**,
which made three things invisible that are the reason for keeping it: refused
sign-ins, every time member details left by email list, label sheet or backup,
and the `change_log_suspended` entry that exists so a gap in the change history
is explained rather than merely puzzling — a safeguard that only works if
somebody can read it. **Adding an `Auth::audit()` event therefore means giving
it a label in `Activity`**, or it shows as tidied-up snake case.

**Both pages answer two questions about people, and both filters are
dropdowns.** Who *did* it — *Changed by* on `audit.php`, *Who* on
`activity.php` — and who it was *about*, which is *Member* on both and uses
the same `member=` parameter. Neither page has a per-row "only this person"
link any more: those were a second way to reach a filter that is now in the
filter row, and on the change history the link was the *only* way, which is
why the hidden field and the "Showing one member only" hint went with it.
Each list holds everybody who actually appears, plus whatever id arrived in
the query string, so the dropdown never reads *Anybody* over a filtered table.

`activity.php` needs **administer**, where `audit.php` needs editing: the rows
carry attempted usernames from failed sign-ins and lock-outs, and the login
panel is administrators-only on purpose. Two rules in it are load-bearing.
**An event name is an open vocabulary** — the literals live in a dozen pages,
with no table defining them — so the *Event* filter is built from
`SELECT DISTINCT Event` and `Activity::label()` tidies a name it does not know
rather than dropping the row; the live log already holds a
`change_history_cleared` that no current code writes. And **an unrecognised
filter value matches nothing, never everything**: dropping it is how a stale
link turns "show me the refused sign-ins" into every entry there is, which is
the silently-widened selection warned about under **Choosing who**, and worse
here because the wrong number is evidence.

**On `activity.php` the *Member* filter reads the detail text, because there is
no column for it.** `Activity::aboutSql()` is that test, and it is two bounded
`LIKE`s rather than one loose pattern — a bare `'%member 21%'` would also match
member 210, and a filter that quietly takes in more than it says is the
silently-widened selection warned about under **Choosing who**. Reading text is
acceptable here *only because the same convention names the member in the
Detail column*: a writer that spelled it differently would stop resolving on
screen in the same release that broke the filter, so the failure is visible
rather than silent. A log big enough for the scan to hurt wants a real column
on the table, not a cleverer query; `esa_db_audit` has had `member_id` from
the start for exactly this question.

**A detail stores a member number; the page resolves it to a name.** Every
writer spells it `member <id>` — see the `Auth::audit()` calls in `member.php`
and `Auth.php` — so `activity.php` reads the ids out of the details on the page,
looks the names up in one query, and renders each as a link. Storing the number
rather than the name is deliberate and should stay that way: a name moves, and
the commonest such entry is somebody correcting one. Resolving at render time
also means entries written before the page existed are named too.

`detailParts()` returns **pieces, not HTML** — `['text' => …]` or
`['id' => …, 'name' => …]` — and the template escapes each one. That keeps the
`he()`-everything rule intact, and is the pattern to copy rather than adding a
helper that builds markup.

**An id outlives the member, and an import can hand it to somebody else.**
There is no foreign key from `esa_audit` to the member table, deliberately: what
a member did before they were deleted is exactly what gets looked up later, so
the entry stays and `whoActed()` says "member 129, no longer in the register"
rather than naming nobody. But `import_access.php --wipe` preserves the member
numbers Access gave, so after a load some of those ids resolve again — to
different people. The live log held 38 such entries, among them a lock-out
sequence and a password change reading as two named members who had nothing to
do with either: the false attribution forbidden for `Modified_By`, arriving by
another road.

`bin/trim_activity.php` is the answer, and it follows `ChangeLog::suspend()`'s
three rules for the same reasons: **refused outside `PHP_SAPI === 'cli'`** — a
web route that could erase the record of what people did would be the first
thing worth a stolen administrator's login, so **do not add a page that does
this**; it **writes one entry of its own**, after the delete, so the log
explains its own earliest date; and it **reports before it removes anything**,
because the cutoff is a judgement. Its default cutoff is derived — the oldest
member record's `Creation_Date`, which is when the register was loaded — so it
cannot be run with a stale date in the command, and a cutoff in the future is
refused outright. Nothing can tell a correctly-kept id from a reused one, the
import having reset the dates that would say, which is why the affected members
are listed rather than counted.

`audit.php` needs **editing**, not administration: "who changed this address"
is an editing question and the people who need the answer are the ones
maintaining the register. Two things are withheld from anybody
who is not an administrator, both because the login panel is administrators-only
on purpose — `ChangeLog::ADMIN_ONLY` (currently just `Username`) renders as
`(not shown)`, and `whoDid()` stops falling back to a username for a member
with no name recorded. The entry itself still shows: somebody did change the
record, and hiding that would be a lie. Password hashes need no such rule,
being redacted when written.

The columns are the Heidelberg `db_audit` table's, plus `member_id`, because
the question is nearly always "what happened to this person" and that spans six
tables whose own ids are no help.

**A value typed on several lines keeps them, and is drawn as one bordered
block — and so is an address on a single line.** `auditValue()` used to
collapse all whitespace, which made the postal address — the commonest
multi-line value and the one most worth reading — the least readable thing on
the page. Deciding by "does it contain a newline" was then not enough either:
three addresses in the society's register were entered on one line, and
drawing those as a run of text hid a fact worth seeing, since they print on a
label the same way. So the contact type's **`Kind`** decides, not the
`Description`, which is free text and may be renamed. The row is also a flex row rather than
inline text: inline, a value too long for the line wrapped back under the
field's *name*, so the name read as part of the value. Both are in `audit.php`
and `.audit-fields` in the stylesheet; `hebr()` is not used here because
`white-space: pre-wrap` keeps the lines without putting markup in the value.

**It is written from PHP, not from triggers**, and the reasons are worth keeping
because triggers look like the obvious answer and HHS does use them:

- **MariaDB does not fire triggers on cascaded foreign keys**, and every child
  of `esa_member` is `ON DELETE CASCADE`. Deleting a member would have logged
  the member row and silently lost the address history — the case the log is
  most wanted for. `Database::delete()` instead reads the children, declared in
  `ChangeLog::cascades()`, and records them before the parent goes.
- **A trigger cannot see who is logged in.** It needs a session variable set on
  every connection, and the usual fallback of blaming a default user is the
  false attribution CLAUDE.md already forbids for `Modified_By`.
- **They cannot travel in a schema file**, because `install_schema.php` splits
  on `;`, and they would need regenerating after every schema change or new
  columns would quietly stop being recorded.

The cost, stated on the page itself: a write made in phpMyAdmin leaves no entry.

Everything hangs off `Database::insert()`, `insertIgnore()`, `update()` and
`delete()` — the only places that name a table and a set of values together.
**So a write worth remembering must go through one of those, not
`execute('DELETE ...')`.** `update()` reads the rows first, because afterwards
there is no way to know what they held.

Four rules in `ChangeLog`, each there because of something that would otherwise
have gone wrong:

1. **`REDACTED` never records a password hash.** The member row carries one,
   and a history table full of hashes, rendered on a page, would be a worse
   leak than anything it could tell you. There is no plain text to worry
   about: the database never holds one. The column is kept as a marker so that
   "a password was set here" still shows — and **which marker matters.** The
   page diffs the two snapshots, so when a replaced hash and an untouched one
   both read `(not recorded)`, resetting somebody's password shows as no change
   at all, while setting a first one (from null) shows up fine. That was a bug.
   `encode()` therefore takes the columns that really moved, judged before
   redaction, and marks the after side `(set, not recorded)`.
2. **`BOOKKEEPING` drops an update that moved only login machinery.** Every
   login writes `Date_Last_Login`; every mistype writes `Failed_Logins`. Left
   in, they would be most of the table and would push real amendments off the
   first page. Only when they are the *only* thing that moved.
3. **An update that moved nothing is not recorded at all**, the same reasoning.
4. **It never throws.** A register that cannot save a member because the
   history table is missing would be a self-inflicted outage, so the write is
   wrapped and failure is silent by design.
5. **`suspend()` turns it off for a bulk load, and only from the command
   line.** `import_access.php --wipe` wrote **50,875 entries in one run** —
   26,439 inserts and 24,342 deletes — and none of them answers a question
   anybody has: "the importer loaded the register" is one fact, the `.accdb`
   files are the record of what it loaded, and fifty thousand rows bury every
   real amendment that follows. Three things hold it together, and a second
   caller must keep all three. It is **refused outside `PHP_SAPI === 'cli'`**,
   because if a web request could switch the history off, the first thing
   worth doing with a stolen editor's login would be to switch it off and then
   make the change — **do not add a page that calls it.** The suspension is
   **recorded in the event log** by `Auth::audit()`, which is not a watched
   table, so a gap in the history is explained rather than merely puzzling.
   And the caller **writes one entry of its own** saying what the load did.
   Suspending also skips the read-the-old-row `SELECT`s in `update()` and
   `delete()`, which makes a bulk load much faster; that is a side effect, not
   the reason.

`ChangeLog::cascades()` has to be kept in step with the foreign keys in
`schema/`. A cascade that is not listed is a silent hole in the history, and
nothing will complain.

## The summary page

`summary.php` counts every line through `MemberQuery::where()` and links every
line to `members.php` with the matching parameters. **Do not replace those
counts with a hand-written `GROUP BY`**, however many queries it saves: the
numbers would then be free to disagree with the list they claim to summarise,
and a statistic nobody can click through to check is a statistic nobody can
trust. The register is a few hundred rows; forty indexed `COUNT(*)`s cost
nothing.

Adding a filter to `MemberQuery` therefore means adding a box here too, or the
page quietly stops being a summary of the filters.

**One filter is exempt, and only one:** `interestdetail`, the free-text search
over the note beside an interest. Every other filter is a closed set of
choices, so it yields a fixed list of lines to count; that one takes any string
anybody might type, and the honest summary would be a count per distinct note —
a few hundred lines of one, which is a dump of the data rather than a summary of
the filters. A filter added later still needs a box unless it is free text too.

## Two people editing at once

The member form posts every field, so saving it used to write every column —
and the second of two editors quietly undid the first. `include/Baseline.php`
is the fix: the form carries what it loaded, in hidden fields, and the save
writes only the difference.

**The comparison must be against what the form loaded, not against the row as
it now stands.** The stale form posts the old paid-until date, which differs
from the current row, so comparing against the current row would write it back
— the very bug. Only the loaded value says whether this editor touched the
field. This is the one thing to get right here.

That gives three states per field, treated differently:

| | |
|---|---|
| Not changed by this editor | left alone, whatever anybody else did to it |
| Changed by this editor only | written |
| Changed by both | refused, with a message naming the field and who moved it |

A refusal **re-baselines on what is stored now**, so pressing Save again goes
through: the editor has been told what they would overwrite and may insist.
Any new conflict check must do the same, or the message is a lie and the row
can never be saved. That was a bug in the first draft of this, for contacts.

Ticked lists — groups, interests, skills — merge as two sets of deltas (what
this editor ticked, what they un-ticked) applied to what is there now, rather
than the submitted set replacing it. Otherwise a group added by somebody else
is removed again by a form that never knew about it. `saveGroups()` and
`MemberTags::save()` both take the loaded set and fall back to replacement when
it is null, which is right for a caller with no form behind it.

**The free-text note beside an interest needs the same treatment, and it is
easy to miss** because it rides on a ticked list rather than being a column of
its own. A note is written only where *this* editor moved it, judged against
`Baseline::postedDetails()`; without that, protecting the ticks and not the
words beside them would leave the original bug intact for the one field most
likely to hold a long sentence somebody just typed.

**A missing baseline means "write everything", never "nothing changed".** A
form rendered before this existed, or a request made by hand, must still save;
reading an absent baseline as "they had nothing ticked" would delete every
group on the record.

**Line endings have to be normalised at every reader, or there are no two
editors at all — just one being told they are two.** A browser submits a
textarea as CRLF whatever the value it was given held; the database holds LF.
So the baseline for a multi-line field came back differing from the row it had
just been read from, and the first person to amend an address was told
somebody else had changed it. `lf()` is applied in `postStr()`, in
`Baseline::posted()`, in `Contacts::clean()` and to `was_contact`, which is
every path by which a posted string reaches a comparison.

It stayed hidden through a lot of testing because a `curl` or script POST
sends whatever newline the test author typed, which is LF, and then everything
matches. **Only a real browser reproduces it.** It also healed itself: pressing
Save again stored the CRLF, after which that row compared equal and the fault
looked intermittent. Two addresses in the demo data had acquired CRLF that
way.

Residual limits, both accepted: two editors changing *different* fields that
only make sense together — a leaving date and a renewal — still merge into a
combination neither intended, and the member list's inline edits are not
covered because there are none.

## Interests, skills and categories

Interests and skills are two reference tables of identical shape with
many-to-many link tables. `include/MemberTags.php` describes them as data and
handles both, so a third such list is an entry in `KINDS`, a schema file, and
nothing else; `tags.php?kind=…` is the one maintenance page for them.

Groups are deliberately **not** handled by MemberTags. They look identical but
carry `Grants_Login` and the self-lockout guards, so they keep their own page
where that logic is visible.

### The note beside an interest

`esa_member_interest.Detail` is a free-text note on the **link row** — this
member's words about this interest, "Postcards: Gippsland", not a property of
Postcards. It is a per-kind flag (`detail` in `MemberTags::kinds()`), set for
interests and null for skills, so a third list can have one or not.

It exists because the society's Access register proves the alternative does not
work: 360 distinct "interests" across 284 members, **311 of them held by
exactly one person**. That was free text with a lookup table wrapped round it,
and the tick-box list it implies would be unusable. A parent/child taxonomy was
the other candidate and is worse, because the 360 strings run along six axes at
once — format (Postcards), subject (Royalty), brand (Cadbury), place
(Wangaratta), period (1950s), person (Norman Lindsay). A tree holds one axis; a
free-text qualifier holds all six. So **keep the curated interest list coarse**
and let the note carry the detail.

Four things about it that are load-bearing:

1. **The note is searched**, through `interestdetail` — see **Choosing who**.
   After the import, "Cadbury" and "Wangaratta" live only in that column, so a
   field that could not be searched would be decorative and the question the
   membership secretary actually gets, who collects X, would have no answer.
2. **One note per member per interest**, which keeps the existing primary key.
   Somebody with two things to say writes "Gippsland, 1900–1990".
3. **Notes merge as deltas, like the ticks** — see **Two people editing at
   once**. `Baseline::hidden()` carries them and `Baseline::postedDetails()`
   reads them back; presence is judged on the *ids* baseline, because a member
   with ticks and no notes posts no note fields at all.
4. The note is shown in brackets after the name wherever a member's interests
   are listed — `MemberTags::label()`. The note is the point of the entry as
   often as the bucket is.

On the form, **a note box appears only once its interest is ticked**, done in
CSS with `:has()` rather than script — see **Appearance**. Every box is in the
markup regardless, so an un-ticked box keeps what was typed in it and
re-ticking brings the words back; `MemberTags::save()` ignores a note whose
interest is not ticked, so nothing hidden can be written by accident. There is
no placeholder in the box: the word "Details" repeated down twelve rows was
clutter, and the hint above the list already says what they are for. The
`aria-label` is what names each box, and must stay.

**The box sits beside its label, not under it, and the label has a fixed
width.** Both halves are load-bearing and the first version had neither. Under
the label, a shown note made its grid row two lines tall while its neighbours
stayed one, so the rows came out at two different heights in no pattern and
the list read as misaligned — because it was. Beside the label every row is
one line whether the note shows or not. The fixed label width (`10.5rem`, the
longest seeded name plus the box) is what lines the note boxes up with each
other across the columns; without it each would start wherever its own label
happened to end. An interest renamed to something longer wraps and makes that
one row taller, which is the right failure: visible to whoever renamed it,
and costing nothing anywhere else.

The cost is a narrower box — about 15 characters at three columns, against a
median note of 9 and a 90th percentile of 18. The rest scroll; nothing is
lost. Widening it means two columns and half as many interests on a screen,
which is the wrong trade for a list whose job is ticking.

**One trap, and it cost real time here.** `member.php` saves inside a
`Database::transaction(function () use (…))` with an explicit capture list.
Reading an uncaptured variable as `$x[$k] ?? []` raises **no notice**, so
`ErrorHandler` has nothing to promote: the save succeeded and silently stopped
writing the notes. Anything new the save needs must go in that `use` list, and
a `??` on it will not tell you when it did not.

Member category is single-select on the member row (`Category_ID`), with a
foreign key that would `SET NULL` on delete — which is why the page refuses to
delete a category in use rather than letting members quietly lose theirs.

`Paid_Until` is a plain column, not derived from the payments table. The
society has not said how a payment maps to a period, and an imported register
will arrive with a paid-to date and no payment history at all to derive one
from. Recording a payment offers to advance it; it does not do so behind the
editor's back, and removing a payment deliberately leaves it alone.

## Labels

`esa_label` holds the geometry of each kind of label sheet in millimetres, one row per stationery,
seeded with the common Avery A4 sheets. The idea comes from HHS's `hhs_label`; nothing is shared
with it, and the barcode columns it carries were left out as belonging to accessioning.

**Rendering is HTML and CSS printed by the browser — deliberately not SVG through Inkscape and
qpdf as HHS does.** Both binaries exist on this development machine and neither will exist on
shared cPanel hosting, where `exec()` is normally disabled as well. Do not "improve" this into a
server-side toolchain. The cost is that the browser's print settings matter, so the sheet carries
a banner — which does not itself print — saying margins None and scale 100%.

`label_setup.php` edits the measurements, because label alignment never works first time and the
fix is a millimetre or two on the top or left margin. The outline option prints the whole grid,
including empty positions, for a test page on plain paper.

## Email lists

Shown in batches, because mail providers cap recipients per hour. The size comes from
`email_batch_size` in the config (90 by default), **not a constant**, because the right number
depends on the provider. All batches are shown at once, each with its own Copy button, and a
`mailto:` link only where the URL is short enough to be safe — browsers truncate long ones
silently, which would drop recipients without saying so.

Addresses are de-duplicated case-insensitively because households share them, and which members
shared one is reported so a count lower than the number of members is explained. Members with no
address are **named, never silently dropped** — the gaps are what the secretary needs to chase.

## Portability

The live host's MySQL flavour is not known in advance: development here is MariaDB 10.11 and the
server may be either. Stick to constructs both accept. In particular:

- TEXT columns carry no `DEFAULT` clause, because MySQL rejects defaults on TEXT.
- `utf8mb4` with `utf8mb4_unicode_ci` explicitly, since MySQL 8's default collation does not exist
  in MariaDB.
- `LIMIT` and `OFFSET` are interpolated as validated integers, not bound — placeholders there are
  sent as strings and rejected.

## Deployment target

To be deployed into the society's **existing the hosting company cPanel account** as a subdomain with its
own MySQL database, alongside their WordPress site. The deciding reason is email: mail then
originates from the IP their SPF record already authorises, so password resets deliver with no
SPF/DKIM work. The accepted cost is that a WordPress compromise reaches the same filesystem,
limited by a separate MySQL user, config above the document root, and not sharing their database.

The HHS `copy_hhs_stuff_TO_hhs.sh` script does not apply to a different host and account.

**What that account actually has**, measured on 10 December 2026 from inside it, and in more
detail under *What the society's host turned out to have* in INSTALL.md:

| | |
|---|---|
| SSH | **a non-standard port**, key-only (`publickey`; no password authentication offered) |
| Shell | cPanel **jailshell**, not bash — see below |
| PHP (CLI) | 8.1.35, with `pdo_mysql`, `mbstring`, `openssl`, `curl`, `gd`, `zlib`, `json` |
| Transfer | `tar` 1.30, `scp`, `sftp` — **no `rsync`** |
| Also present | `git`, `mysql`, `mysqldump`, `gzip`, `zip`, `unzip`, `crontab` |
| cPanel | 2083; FTP on 21 with TLS; cron; no Terminal tile |

The earlier note in this file that there was **no SSH** was true when written — 22 and nine common
alternates were all silent, and the host opened one later on request. The firewall DROPs rather
than refusing, so a closed port and a filtered one are indistinguishable from outside: scanning
cannot answer "is it enabled", only the host can.

Five things follow, and they change what may be assumed here:

- **It is a jailed shell, and `$SHELL` lies about it.** `echo $SHELL` answers `/bin/bash`; the
  process is `jailshell` and `/etc/passwd` says `/usr/local/cpanel/bin/jailshell`. 496 binaries
  are visible and `/home` shows one entry, this account's. So **"the server does not have X" can
  only ever mean "the jail does not show X"** — do not conclude anything about the machine from
  in there. It also means a jailed neighbour cannot reach this account's files at all, which
  limits, without removing, the shared-filesystem risk above.
- **No `rsync`, because it is not in the jail**, and rsync needs the binary at both ends.
  Deployment is therefore `bin/deploy.sh`, which is **tar over SSH**: one stream, one remote
  extraction, so a dropped connection leaves either the old tree or the new one.
- **A real command line exists now, so the cron-scheduled-a-minute-ahead trick is a fallback
  rather than the only way.** `install_schema.php` and `make_admin.php` can simply be run —
  which matters for `make_admin.php`, whose password comes from standard input and which
  therefore never worked through cron at all. A password must still never appear in a cron
  command, which cPanel displays and emails.
- **`exec()` is still assumed unavailable in a web request.** `disable_functions` is empty and
  `exec()` works from the CLI, but that is the CLI's php.ini, measured inside the jail; the web
  SAPI is a different switch and its PHP version has not been confirmed either. The label
  printer stays HTML-and-CSS and `import_access.php` stays a tool run by a person — and those
  decisions never rested on `exec()` alone, since the jail has neither Inkscape nor qpdf.
- **`intl` turns out to be present, and nothing should start relying on it.** The sorting uses
  `strnatcasecmp` because an extension that happens to be installed today is not a promise, and
  a host that loses it would otherwise silently change the order of every list.

## Not built, deliberately

Family memberships, subscription payments and member self-service are absent until the society
says how they want them to work. The existing register is expected to arrive as an **Access
database** import. Online payment would be **PayPal**, not Square, so HHS's `renew.php` and
`square_webhook.php` are a structural reference only and need credentials the treasurer may
refuse.

Do not build these speculatively.
