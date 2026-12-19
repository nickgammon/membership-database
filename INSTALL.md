# Installing

This is for somebody setting up a fresh copy of the membership register — on
shared hosting for a society, or on a machine at home to try it out. It assumes
no knowledge of the code. `README.md` says what the thing does once it is
running; `CLAUDE.md` is for whoever changes it.

Nothing here takes long. There is no build step, no Composer, no npm and no
test suite: PHP is interpreted, so the files you upload are the program.

## What you need

- **PHP 8.1 or later**, with `pdo_mysql` and `mbstring`. Nothing else: not
  `intl`, not `exec()`, no image libraries. Developed on PHP 8.3.
- **MySQL or MariaDB.** Either will do — MySQL 5.7 or 8, MariaDB 10.4 or
  later. Development is on MariaDB 10.11 and the schema sticks to constructs
  both flavours accept.
- **A web server that runs PHP** and serves `index.php` for a directory.
  Apache with `AllowOverride All` picks up the supplied `.htaccess`; on nginx
  you must write the equivalent rules yourself (see
  **If you are not using Apache** below).
- **Command-line PHP, once.** Two short scripts create the tables and the
  first administrator. If the hosting plan gives you no shell at all, see
  **If you have no shell access**.
- **HTTPS**, on anything but a test machine. Passwords and the login cookie
  cross the wire on every request.

## The whole thing, if you are in a hurry

```bash
# 1. the files, at the document root of a subdomain
git clone <wherever-you-got-this> /path/to/docroot
cd /path/to/docroot

# 2. an empty database and a user with rights on it
mysql -u root -p -e "CREATE DATABASE esa CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"

# 3. the configuration, above the document root, then edit both files
mkdir -p /path/above/docroot/config
cp config-sample/esa.php config-sample/esa_passwords.php /path/above/docroot/config/
$EDITOR /path/above/docroot/config/esa.php /path/above/docroot/config/esa_passwords.php
echo "<?php define('CONFIG_DIR', '/path/above/docroot/config');" > include/local-paths.php

php bin/install_schema.php                        # 4. the tables
php bin/make_admin.php Marjorie Haldane marjorie  # 5. the first administrator
```

Then visit the site and log in. The rest of this file explains each step and
what to do when one of them does not work.

---

## 1. The files

Put the whole project at the **document root** of its own subdomain or
directory — for example `admin.examplesociety.org.au`, or
`https://example.org/members/`. Either works; the application does not care
what path it lives at, and the login cookie's path is derived from it.

Only the top-level `.php` files and `esa.css` are meant to be fetched over the
web. The supplied `.htaccess` turns off directory listings, returns 404 for
anything under `include/`, `bin/`, `schema/` and `config-sample/`, and refuses
`.sql` and `.md` files — so this file and the README are not readable by
strangers either.

On cPanel the usual arrangement is **Domains → Create a subdomain**, which
makes a directory such as `/home/<account>/admin.example.org`, and then
either cPanel's Git Version Control pointing at that directory, or SFTP of the
whole tree into it.

### Installed inside a WordPress site

Put it in a subdirectory of a WordPress document root — `public_html/members`,
say — and the WordPress rewrite rules in the parent `.htaccess` apply to
requests for your directory as well. WordPress's own rules exclude real files
and directories, so this normally works; but when it does not, the symptom is
confusing enough to be worth naming:

| what you see | what it means |
|---|---|
| A **301 to some unrelated page** of theirs, with `X-Redirect-By: WordPress` in the response headers | Apache found nothing at that path, so WordPress answered and its 404 guesser redirected to the page slug it thought closest. **The files are not where you think they are** — check for a folder left in the home directory instead of in `public_html`, or a wrapper folder left by the zip. |
| A **404 for a file you can see** in File Manager | The same thing: a real file is served by Apache, so if WordPress is answering, Apache is not finding it. |
| **403** on the directory | Apache *did* find it, but there is no `index.php` at that level — so there is a wrapper folder in the way. |

The supplied `.htaccess` turns the rewrite engine on and passes everything
through, which replaces the inherited rules rather than adding to them, so a
redirect or SEO plugin in the parent cannot reach these pages. Keep that
block: it is the only thing in the file that is about the neighbours rather
than about this application.

**That is also why the same block forces HTTPS itself.** Replacing the
parent's rules means replacing *all* of them, a force-HTTPS redirect in the
WordPress `.htaccess` included — so this directory cannot rely on the
neighbours for it. And it must not: the login form posts a password, and
`Auth::secure()` sets the cookie's Secure flag per request, so a session begun
over plain HTTP gets a cookie without it and the token then travels in clear
text every time. the society's own site showed exactly this, WordPress doing its
HTTP→HTTPS redirect in PHP so that the home page redirected and
`/members/login.php` answered happily on port 80.

The rule skips `localhost`, `127.*`, `10.*` and `192.168.*`, so a development
copy on a private network still works without a certificate. Turning cPanel's
*Domains → Force HTTPS Redirect* on as well is worth doing — it is one switch,
it needs no Save, and it catches anything outside this directory — but it is
belt and braces, not the mechanism.

**SFTP is SSH**, so a host that does not give you SSH does not give you SFTP
either. Where that is the case — the society's is one; see **What the society's host turned
out to have** — the ways in are explicit FTPS on port 21, cPanel's File
Manager (upload one zip and extract it, which is also much faster than a few
hundred separate file transfers), or Git Version Control if the plan has it.

## 2. The database

Create an empty database and a user with full rights on it. The application
creates its own tables; it never needs permission to create *databases*.

**On cPanel:** *MySQL Databases* → create the database, create the user, then
*Add User To Database* and tick **ALL PRIVILEGES**. cPanel prefixes both names
with the account name, so what you asked to call `esa` arrives as
`ephemer_esa`. Use the prefixed names in the config file.

**On your own machine:**

```sql
CREATE DATABASE esa CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'esa_app'@'localhost' IDENTIFIED BY 'a-long-random-password';
GRANT ALL ON esa.* TO 'esa_app'@'localhost';
```

Use a **separate database and a separate user** from anything else on the
hosting account. If this runs alongside a WordPress site, as it does for the
Beaumaris Philatelic Society, that separation is most of what stops a WordPress
compromise reaching the membership register.

The register may share one database with another society if the hosting plan
rations them: give each a different `table_prefix` and run the installer once
per prefix. No SQL anywhere in the application hard-codes a table name.

## 3. The configuration, outside the web root

Two files, and **both belong above the document root**, where the web server
can read them but cannot serve them. If they sat beside the PHP files, a
server misconfiguration that stopped interpreting PHP would hand out the
database password as plain text.

Copy the templates. **`<account>` throughout this file is a placeholder** for
your cPanel account name, not something to type literally: File Manager's path
at the top of the tree reads `/home/something`, and cPanel's *General
Information* panel names the same directory.

```bash
mkdir -p /home/<account>/config
cp config-sample/esa.php           /home/<account>/config/esa.php
cp config-sample/esa_passwords.php /home/<account>/config/esa_passwords.php
```

Edit `esa.php`. Every society-specific value is in it and the code contains no
reference to any particular society, so this file is the whole of what makes
the installation yours:

| Setting | What to put |
|---|---|
| `society.name`, `short_name` | Appear in the page title and heading. |
| `society.email`, `web_site` | The society's own, shown to members. |
| `society.webmaster` | Where an error page tells people to write. |
| `db.host`, `name`, `user` | From step 2. `localhost` is right on cPanel. |
| `table_prefix` | `esa_` unless you are sharing a database. |
| `timezone` | A PHP timezone name, e.g. `Australia/Melbourne`. Without the right one an evening edit is stamped with tomorrow's date. |
| `debug` | **`false`** on anything reachable from the internet. `true` renders the exception message, the absolute file path and the line number to whoever triggered the error, so a malformed request becomes a way to map the server and read SQL error text. The sample ships with it `false`; it was nevertheless `true` on the live site for the first four days, having been turned on to chase a fault and not turned back off. Check it after any config edit. |
| `session_days` | How long a remembered browser stays logged in. |
| `max_failed_logins`, `lockout_minutes` | How many wrong passwords before the account locks, and for how long. |
| `max_failed_logins_address` | Wrong passwords from one address, whatever usernames they were aimed at, before that address is refused for the same `lockout_minutes`. 20 by default, deliberately well above the per-account figure because a committee can share one office or mobile address; `0` switches it off. |
| `email_batch_size` | Addresses per batch on the email list page; 90 is safe. |
| `membership_year_end` | `MM-DD`. Only used to *suggest* a period when a payment is recorded. |
| `trust_proxy` | `true` only if the site really is behind a reverse proxy. Otherwise a visitor could forge their own address in the audit log. |

Put the real database password in `esa_passwords.php` and nothing else. It is
merged over `esa.php`, so the nesting has to match: the password sits under
`'db'`.

Then tell the application where to look, unless the default
`/var/www/config` happens to be right:

```bash
echo "<?php define('CONFIG_DIR', '/home/<account>/config');" > include/local-paths.php
```

`include/local-paths.php` is deliberately git-ignored: it is the one file that
differs between the development machine and the live host, so it never travels
in a deployment and never overwrites the other machine's copy.

**Permissions.** The config files must be readable by the user the web server
runs as and by nobody else. On cPanel, where PHP runs as your own account
user, `chmod 600` is both sufficient and right. On a shared Apache where PHP
runs as `www-data`:

```bash
chgrp www-data /home/<account>/config/esa*.php
chmod 640      /home/<account>/config/esa*.php
```

If the site comes up as a bare "Configuration file not readable" message, this
is what it is: the path in `local-paths.php` is wrong, or Apache cannot read
the file.

## 4. The tables

```bash
php bin/install_schema.php
```

It applies every file in `schema/` in name order, substituting your
`table_prefix` for `{PREFIX}`, and prints a line per statement. Expect to see
the tables created and the seed data inserted — the standard contact types,
the five groups, the Avery label stationery, and a starter set of categories,
interests and skills.

**It is safe to run again, and running it again is how you apply a later
version's schema.** Anything already in place is reported as such and skipped.
Do not run the `.sql` files through the `mysql` client yourself: the
`{PREFIX}` placeholders would be taken literally.

## 5. The first administrator

Nobody can log in until there is one, and **the web pages cannot create one**
— that is deliberate, so that an installation with no accounts is not a way
in. Only this script can, and only from a command line:

```bash
php bin/make_admin.php Marjorie Haldane marjorie marjorie@example.com
```

It creates the member if that username is new, asks twice for a password
(without echoing it; at least ten characters), and puts them in the first group
that grants both login and administration — the seeded **Administrator**
group. The email address is optional and is recorded as an ordinary email
contact detail.

To give a login to somebody already on the register, pass their member number,
which is in the URL of their record:

```bash
php bin/make_admin.php --member=12 keith
```

**Run with a username that already exists, it resets that password** and puts
the member back in the Administrator group, rather than making a second
account. The names you pass are then ignored, so

```bash
php bin/make_admin.php Marjorie Haldane marjorie
```

is the way back in when the only administrator has forgotten their password or
locked themselves out. `--member=` does the same for a member you know the
number of.

## 6. Check it

- Visit the site over HTTPS and log in.
- Confirm that `https://your.site/include/bootstrap.php` returns **404**, not
  source code, and that `https://your.site/README.md` does too.
- Open *Setup*. If the menu has no Setup entry, the account you logged in with
  is not in a group that grants administration.
- Record a payment or amend a member, then open *Audit*: the change should be
  listed with your name against it. That proves the whole stack — the
  database write, the change log, and the clock.

## Demonstration data

```bash
php bin/demo_data.php
```

Seven invented members with contact details and group memberships, so
the pages can be shown to a committee before any real data exists. It refuses
to run if more than five members are already present; `--force` overrides
that. Do not run it on a live register — there is no undo, and the members it
adds look plausible enough to be mistaken for real ones.

---

## If you are not using Apache

The `.htaccess` file does four things, and an nginx or Caddy site needs the
equivalent of all of them:

1. `index.php` as the directory index.
2. No directory listings.
3. 404 (not 403, which confirms the path exists) for anything under
   `include/`, `bin/`, `schema/` and `config-sample/`, and for any `.sql` or
   `.md` file.
4. `X-Content-Type-Options: nosniff` and `X-Frame-Options: SAMEORIGIN`.

In nginx:

```nginx
index index.php;
autoindex off;

location ~ ^/(include|bin|schema|config-sample)/ { return 404; }
location ~ \.(sql|md)$                           { return 404; }

add_header X-Content-Type-Options nosniff always;
add_header X-Frame-Options        SAMEORIGIN always;
```

Nothing in the application depends on Apache otherwise. There are no rewrite
rules: every page is a real file.

## If you have no shell access

Steps 4 and 5 are the only ones that need a command line. In order of
preference:

1. **cPanel's Terminal**, if the plan includes it. It is a real shell in the
   browser and both scripts run there unchanged. the society's plan does **not** have
   it, and SSH is not reachable either (see **What the society's host turned out to
   have** below), so for that installation start at 2.
2. **A cron job, used once.** A cron job *is* a command line, and cPanel's
   Cron Jobs page has a field for the address to send each run's output to —
   which is how you read the transcript. Schedule it a minute or two ahead,
   let it fire once, read the email, then delete the job:

   ```
   /usr/local/bin/php /home/<account>/<docroot>/bin/install_schema.php
   ```

   `/usr/local/bin/php` is the usual path to the account's chosen PHP on
   cPanel; *MultiPHP Manager* says which version that is, and
   `/opt/cpanel/ea-php82/root/usr/bin/php` is the explicit form if the symlink
   is not there. **This works for `install_schema.php` and for
   `stamp_version.php`, but not for `make_admin.php`**, which asks for the
   password on standard input and cron has none to give: it would exit
   complaining the password was too short. Do not work around that by putting
   a password in the cron command — the command line is listed in cPanel and
   emailed with every run.
3. **Run them locally against the live database.** Install the files on your
   own machine, put the live host's details in your local config — the host
   must allow remote MySQL from your address, which cPanel's *Remote MySQL*
   page controls — and run the two scripts from there. They only write to the
   database, so it does not matter which machine they run on. This is the only
   no-shell route that creates the first administrator without hand-written
   SQL, so it is the one to try for ESA.
4. **By hand in phpMyAdmin**, which is tedious but always possible:
   - Run the contents of each `schema/*.sql` file in order, with every
     `{PREFIX}` replaced by your table prefix. Watch for the files that are
     `ALTER TABLE`s; they must be applied after the table they alter exists.
   - Generate a password hash somewhere you do have PHP — any machine, it need
     not be the server:
     `php -r 'echo password_hash("the-password", PASSWORD_DEFAULT), "\n";'`
   - Insert a member row, then set its `Username` and `Password_Hash`, then add
     a row to `esa_member_group` joining that `Member_ID` to the
     `Group_ID` of the Administrator group.

   Nothing you do this way appears in the change history, which only records
   writes made through the application. That is worth knowing before you do it
   to a register that is already in use.

### What the society's host turned out to have

Measured on 10 December 2026 from inside the society's cPanel account, after
they enabled SSH on request. The host's own machine name is written here as
`web01.example-host.net` and its SSH port as `<port>`: the real ones are an
installation's business and not this document's, and they are in `local.conf`
and `~/.ssh/config` on the machine that deploys.

| | |
|---|---|
| cPanel | port 2083, works |
| SSH | **a non-standard port**, key-only. The server offers `publickey,gssapi-keyex,gssapi-with-mic` and no password method, so a key must be authorised before anything works. |
| Shell | cPanel **jailshell**, not bash. `echo $SHELL` claims `/bin/bash` and is wrong: `ps` says `jailshell` and the passwd entry is `/usr/local/cpanel/bin/jailshell`. 496 binaries are visible and `/home` lists only this account. |
| PHP (CLI) | 8.1.35, with `pdo_mysql`, `mbstring`, `openssl`, `curl`, `gd`, `zlib`, `json`. `intl` is there too; nothing relies on it. |
| Transfer | `tar` 1.30, `scp`, `sftp`. **No `rsync`** in the jail, which rules out rsync deployment — it needs the binary at both ends. |
| Also present | `git`, `mysql`, `mysqldump`, `gzip`, `zip`, `unzip`, `crontab` |
| Cron Jobs | present, and still the mechanism for the nightly backup |
| FTP | port 21 (Pure-FTPd, TLS). Its certificate is the **server's**, `web01.example-host.net` — see *Getting a copy off the host*. |
| Disk | the shared filesystem was **94% full** (637G of 709G). Not this account's quota, but worth watching: a full disk is how a backup silently stops being written. |

**Two traps when first connecting**, both hit here:

- `~/.ssh/config` matching only an alias means `ssh user@realhost -p <port>`
  ignores every setting in it, including `IdentityFile`, and fails with
  `Permission denied (publickey)` while looking exactly like a key problem.
  Put both names on the `Host` line.
- cPanel's *Manage SSH Keys* has **Import** and **Generate**, and importing is
  not authorising: the key list has a separate *Manage → Authorize* step, and
  an imported-but-unauthorised key is rejected indistinguishably from an
  absent one. `ssh -v` showing `Offering public key: …` followed by another
  `Authentications that can continue` is the signature of exactly that.

Still unestablished: whether the **web** PHP is the same 8.1.35 as the CLI
(*MultiPHP Manager* will say, and the two are separate settings with separate
`php.ini` files), whether *Remote MySQL* will allow an outside address, and
whether `mail()` delivers.

## Deploying over SSH

`bin/deploy.sh` sends the committed tree to the host. It is **tar over SSH**
rather than rsync, which is not in the jail.

Write this installation's settings into **`local.conf`** in the project root
once, and the everyday commands take no arguments at all:

```
# local.conf -- git-ignored, like include/local-paths.php
DEPLOY_HOST=esa
DEPLOY_TO=public_html/members
DEPLOY_URL=https://example.org/members/login.php
```

The same file carries the backup mirror's settings — `PULL_HOST`, `PULL_TO`
and the rest, further down this file — so that "where are this copy's
settings" has one answer rather than one per script. Nothing secret goes in
it: the ssh port, user and key are in `~/.ssh/config`, and the FTPS password
is in the netrc.

```bash
bin/deploy.sh          # report: what would be sent, and anything stale there
bin/deploy.sh --go     # send it, and check the footer afterwards
```

Arguments still work and override the file (`--host=`, `--to=`, `--url=`),
which is what a second installation would use. Keeping them in the file is
the point, though: a deployment command nobody can remember in six months
gets done by hand instead, and by hand is how a half-copied tree happens.

`HOST` is best given as an alias in `~/.ssh/config`, so the port, user and
key live in one place:

```
Host esa web01.example-host.net
    HostName web01.example-host.net
    Port <port>
    User <account>
    IdentityFile ~/.ssh/<yourkey>
    IdentitiesOnly yes
```

`IdentitiesOnly` stops ssh offering every key the agent holds, which can
exhaust the server's `MaxAuthTries` before it reaches the right one.

Four things it does deliberately:

- **It sends what git has committed**, plus `include/version.php`. The working
  tree would include a file you were halfway through editing; `git archive`
  alone would miss the version stamp, which is git-ignored and is the only
  thing that tells the footer when the code changed.
- **It sends nothing without `--go`.** The default is a report.
- **It refuses a target that does not already hold `include/bootstrap.php`**,
  unless `--init` says it is new. A `--to` of `public_html` with `--prune`
  would otherwise delete a WordPress site.
- **`--prune` is separate**, and lists what it would delete first. Stale files
  matter — an orphaned `.php` from an older version still executes — but
  deleting remote files should not be a side effect of an upload.
  `include/local-paths.php` is never pruned; it belongs to the installation.

Given `--url`, it then reads the deployed footer and compares the commit id
with the one it just sent, which is what the footer is for: an upload that
did not land is otherwise invisible.

## Upgrading an installation that already exists

1. Take a database dump first. With a shell on the host, the application's
   own `php bin/backup.php` is the one to use — it reads the password from
   the config file rather than a command line. Otherwise
   `mysqldump -u … esa > esa-before.sql`, or phpMyAdmin's Export.
2. Replace the files. **With SSH, that is one command** — see *Deploying over
   SSH* above:

   ```bash
   bin/deploy.sh --host=esa --to=public_html/members --go \
                 --url=https://example.org/members/login.php
   ```

   It sends the committed tree, leaves `include/local-paths.php` alone, and
   checks the footer afterwards. Without SSH, upload the files by whatever
   means the host gives you; everything except `include/local-paths.php` can
   be overwritten, that one file being yours and git-ignored for exactly this
   reason.
3. `php bin/install_schema.php` again, to apply any new schema file. With a
   shell: `ssh esa 'cd public_html/members && php bin/install_schema.php'`.
4. If the stylesheet changed, the `?v=` number on its `<link>` changed with it
   in the same commit, so browsers pick it up without anybody clearing a
   cache.
5. Check the footer of any page. It ends with the date and commit the code
   came from, so if it still names the old one, the upload did not land.
   `deploy.sh --url=…` does this for you and exits non-zero if it disagrees.

**If you deploy by uploading files rather than by git**, run
`php bin/stamp_version.php` on the machine you upload from, before uploading,
and include `include/version.php` in what you upload — it is the only thing
that can tell the footer which commit it is, since an upload leaves no `.git`
behind. `php bin/stamp_version.php --hook` installs a post-commit hook so you
cannot forget. A stamp naming any other commit than the one deployed is
ignored rather than believed, so the footer will not lie to you; it just falls
back to the date the files arrived. Deploying with cPanel's Git Version
Control needs none of this, because `.git` goes with it.

No downtime step is needed — there are no migrations that rewrite data, and
the schema files are written so that applying them twice is harmless.

## Backups

The host's own backups are a copy on the host's own infrastructure. A few
hundred member records with no independent backup, on shared hosting, is the
likeliest way this ends badly — **the files are in git; the data is not.**

`bin/backup.php` writes a dated, gzipped dump and deletes the ones past
`backup.keep` (60 by default — about 2.5 MB in all, and chosen for how long
somebody might take to notice a problem rather than for disk). Run it from
cron:

```
15 2 * * *   /usr/local/bin/php /home/<account>/public_html/members/bin/backup.php
```

Set cPanel's *Cron Jobs → Email* field to a real address and **leave the
output alone** — no `>/dev/null`. One line a day is the heartbeat that tells
you it is still running, and silence is how a backup that stopped working two
months ago goes unnoticed:

```
esa-2026-12-08.sql.gz: 15 tables, 2589 rows, 42.6K gzipped. Keeping 1 of 1.
```

The dump lands in `backup.dir`, which defaults to a `backups` directory beside
the configuration one — `/home/<account>/backups`, above the web root, created
0700, each file 0600. **It must stay above the web root**: it holds every
member's details and every password hash.

To check the cron line before trusting it, schedule it two minutes ahead, let
it fire once, read the email, then set the real schedule. If the email says
*"This script runs from the command line only"*, cron is using a CGI PHP
binary — *MultiPHP Manager* names your version, and the explicit CLI path is
`/opt/cpanel/ea-php82/root/usr/bin/php`.

**It is deliberately not `mysqldump`**, for three reasons that are all about
the live host: that binary need not exist on shared hosting; a cron command
naming the database password puts it on a command line cPanel displays and
emails; and MariaDB's own dump begins with a sandbox-mode comment that MySQL
and phpMyAdmin have both been seen to reject. The script reads the password
from the configuration file, where it already is, and needs nothing but
`pdo_mysql`. The cost is that it handles tables and rows only — no views,
triggers, routines or events. This schema has none, and the script asks
`information_schema` for `BASE TABLE` so that stays true rather than assumed;
add any of those and it quietly stops being a complete backup.

### Letting administrators fetch one

*Setup → Backups* (`backups.php`) lists the dumps and downloads one, for anybody
with **administer**. It is how a committee member keeps a copy without an FTP
client or a second password, and every download is recorded in the event log.

**It needs the web server to be able to read `backup.dir` and the files in
it.** On cPanel that is automatic and nothing has to be done: PHP runs as the
account that owns the dumps, so `0700` on the directory and `0600` on the files
are already readable by it, and they should stay that way.

Where the web server runs as a **different** user — Apache as `www-data` on a
Debian or Ubuntu box, which is the usual development arrangement — it cannot,
and the page will say so, naming the user that needs access. Give that user
group access, the same way the configuration directory already does:

```bash
sudo chgrp -R www-data /var/www/backups
sudo chmod 750 /var/www/backups
sudo chmod 640 /var/www/backups/*.sql.gz
```

`bin/backup.php` writes each new dump `0600`, so on such a box a fresh dump
needs the group bit again. That is the right default for the live host and
wrong only here, which is the trade made deliberately: the strict mode suits
the machine holding the real register, and the development box is the one that
gets the extra step.

### Getting a copy off the host

A dump that only exists on the server it came from does not protect you from
losing the server. `bin/pull_backup.sh` is the other half: it runs on a
machine of yours, mirrors whatever dumps are on the host over FTPS, and keeps
the last `--keep` of them.

With its settings in `local.conf` (`PULL_HOST`, `PULL_DIR`, `PULL_TO`,
`PULL_KEEP`, and `PULL_NETRC` if the credentials are not in
`~/.esa-netrc`), it needs no arguments — which is what makes it usable by
hand six months from now, not just from cron:

```bash
bin/pull_backup.sh
```

```
30 3 * * *  /path/to/bin/pull_backup.sh
```

Arguments still override the file: `--host=`, `--dir=`, `--to=`, `--keep=`,
`--stale=`, `--netrc=`.

Run it after the host's own job, and keep more copies here than there: depth
is what the offsite copy is for.

**Make a dedicated FTP account in cPanel whose Directory is `backups`.** Then
the credential reaches the dumps and nothing else, and the remote path is the
account's root, so no `--dir` is needed. An account rooted at the home
directory instead needs `--dir=backups`.

**`~/config` and `~/backups` should both be `0700`, and the files inside them
`0600`.** cPanel's File Manager creates files `0644`, so this wants checking
rather than assuming; `esa_passwords.php` at `0644` is a database password
that any unjailed process on the box can read. `0700` on the directories was
verified here not to break anything: PHP, cron and a cPanel **FTP
sub-account** all run as the owning account, so the nightly dump is still
written, the mirror below still reads it, and *Setup → Backups* can still serve
one. That last one is why a host where the web server is a *different* user
needs the group access described above — but on cPanel it does not.

The credentials go in a netrc file, mode 0600, never in the repository:

```
machine example.org login backup@example.org password the-password
```

`machine` must be spelled exactly as `--host=`, since that is how curl matches
the two. A cPanel FTP account's username is usually `name@domain`, and the `@`
needs no quoting. It cannot hold a password containing a space, netrc being
whitespace-separated — a reason to generate passwords from letters and digits
only and make them longer instead.

**`--host=` is the name on the FTP server's certificate, which is usually not
your domain.** Shared hosting presents the machine's own certificate for FTPS,
so the society's connects to `web01.example-host.net` while the website is
`examplesociety.org.au` — which is not in that certificate's SAN list, and
therefore can never verify. Ask the server which name it answers to:

```bash
echo | openssl s_client -starttls ftp -connect example.org:21 2>/dev/null \
     | openssl x509 -noout -subject -ext subjectAltName
```

Use that name for `--host=` and in the netrc's `machine`; the FTP *username*
still carries your own domain, since that is what identifies the account.
**Do not reach for `--insecure` instead.** What is being protected is a
password and a file holding every member's details and every password hash,
which is exactly what certificate verification is for. The trade is that this
name belongs to the hosting company, so if the account ever moves, the cron
line and the netrc both change.

Three things it does that a one-line `curl` would not, each because of a way
this fails quietly:

- **It mirrors rather than naming today's file.** The server's clock, its
  timezone and the hour this runs need not agree, and a missed day must not go
  unnoticed because a guessed name did not match.
- **It verifies what it downloaded** with `gzip -t`, and refuses to keep a
  truncated or empty file. A half-transferred dump that keeps the right name is
  worse than none: every later run skips it as already present.
- **It warns when the host's newest dump is stale** — more than `--stale` days
  old, 2 by default — on stderr, exiting 3. This is the failure most likely to
  happen and least likely to be noticed: the host's cron stops, and a mirror
  that only ever says "nothing new" is reporting success. Because the warnings
  go to stderr, `> /dev/null` on the cron line silences the daily heartbeat and
  keeps the alarms.

Until the netrc exists it pulls nothing, says so, and exits 0, so installing
the cron job before the credentials is harmless.

### Restoring

The dump is plain SQL and drops each table before recreating it, so it loads
through phpMyAdmin's *Import* tab (ungzip it first if the upload limit is
small) or from a command line:

```bash
gunzip -c esa-2026-12-08.sql.gz | mysql -u <user> -p <database>
```

It carries no `CREATE DATABASE` or `USE`, so it loads into whatever database
you point it at — which is what makes a restore into a scratch database
possible as a rehearsal. If your MySQL user has no rights to create one, the
other way to rehearse without touching live data is to rename the tables on
the way in, `sed 's/`esa_/`test_/g'`, which also renames the foreign-key
constraints so they do not clash.

## When something is wrong

| What you see | What it is |
|---|---|
| `Configuration file not readable: …` | `CONFIG_DIR` points somewhere wrong, or the file's permissions keep the web server out. The message names the exact path it tried. |
| A blank page, or 500 with nothing on it | PHP failed before the error handler was registered — almost always a syntax error in a config file. Check the web server's error log, and `php -l` the file. |
| `SQLSTATE[HY000] [1045] Access denied` | Database user, password or host. Note that the password lives in `esa_passwords.php`, not `esa.php`. |
| `Base table or view not found` | Step 4 was not run, or `table_prefix` does not match the tables that exist. |
| The login form rejects a password you are sure of | After `max_failed_logins` wrong attempts the account locks for `lockout_minutes`. An administrator pressing *Save login* on the member's record clears it at once; so does re-running `bin/make_admin.php` with that username. |
| Every login from one office is refused, including right ones | `max_failed_logins_address` wrong guesses have come from that address within `lockout_minutes`. It clears itself once that many minutes have passed since the last wrong guess — nothing needs resetting. If an honest shared address keeps tripping it, raise the number in the config; *Audit → Activity → Refused sign-ins* shows what was actually tried. |
| Logged in, but the menu has almost nothing on it | The account can log in but has none of the three powers. Put it in a group with *Look*, *Change* or *Administer* ticked. |
| Labels print at the wrong size | The browser's print dialogue: margins must be **None** and scale **100%**. The label sheet says so in a banner that does not itself print. |
| An amendment is stamped with tomorrow's date | `timezone` in the config. |

`'debug' => true` in the config replaces the civil error page with the
exception and a stack trace. It is the fastest way to diagnose anything on
this list, and it must go back to `false` before the site is used in anger:
a stack trace names file paths and sometimes values.

Every PHP warning and notice is promoted to an exception, deliberately, so a
page that renders at all is a page with nothing wrong in it. There is no
quiet degradation to look for.
