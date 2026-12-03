# Membership database

A small PHP/MySQL membership register for a society, built for the
**Example Historical Society** but with nothing society-specific in the
code — the name, the database and the behaviour all come from a configuration
file outside the web root.

No framework, no Composer, no npm. Plain PHP 8 with PDO/MySQL, one stylesheet,
no JavaScript beyond two `confirm()` prompts.

## What it does today

- Committee members log in with a username and password.
- Three levels of access — look, change, administer — set per group, so the
  person doing a newsletter mailout can read the whole register without being
  able to alter any of it.
- A change history: every addition, amendment and deletion, with what the
  value was before, who changed it and when.
- The member register: add, edit, search and delete members.
- Contact details of any number and kind per member, in a separate table.
- Groups (Administrator, Secretary, Treasurer, Newsletter contributor,
  Volunteer), used both for mailing lists and for deciding who may log in and
  what they may do.
- Staying logged in on several machines at once, each revocable separately.
- Email lists, de-duplicated and split into batches your mail provider will accept.
- Address labels onto any label stationery, printed by the browser.
- Member categories, interests and skills, each searchable. The member list's
  Notes column shows a member's groups, skills, interests and own notes,
  one line each, only where there is something to show.
- Payments: one row per payment received, with the history kept.
- Groups, categories, interests, skills, contact types and label stationery
  all maintainable in the browser.
- Contact values checked as they are entered, according to their kind.
- A light or dark appearance, chosen per member or left to follow the device.
- An append-only audit log of logins, failures and record changes.

Not built yet, deliberately: family memberships, subscription payments, member
self-service, mailing-list and label output. Those wait until the society says
how they want them to work.

## Shape of the data

| Table | Holds |
|---|---|
| `esa_member` | One row per person or institution. Names, joined/left dates, notes, and the login columns (all nullable — most members have no login). |
| `esa_contact_type` | The kinds of contact detail: email, mobile, home phone, postal and street address, web URL, Facebook handle. `Kind` groups them so every email type feeds a mailing list and every address type feeds labels. |
| `esa_contact` | One row per contact detail. A member may have three email addresses and two phones; each is its own row, tagged with its type. Follows the `person_contact` pattern in the home management system. |
| `esa_group` | The groups. Four `Grants_` flags mark the ones that confer access and how much of it, so giving the Secretary a login — or a newsletter helper read-only access — is a data change, not a code change. |
| `esa_member_group` | Which members are in which groups. |
| `esa_db_audit` | The change history: one row per insert, amendment or deletion, with a JSON snapshot either side. No foreign keys, so a deleted member's history survives them. |
| `esa_session` | One row per logged-in browser. The cookie holds `selector:verifier`; only the SHA-256 of the verifier is stored, so a copy of this table cannot be replayed as a login. |
| `esa_member_category` | What kind of membership someone holds. A member is in one, or none. |
| `esa_interest` / `esa_member_interest` | What members collect or care about; many-to-many. |
| `esa_skill` / `esa_member_skill` | What members can help with; same shape as interests. |
| `esa_payment` | One row per payment received, so the history survives. |

| `esa_label` | One row per kind of label sheet, holding the exact geometry in millimetres. The idea is borrowed from the Heidelberg Historical Society's label table; nothing is shared with it. |
| `esa_audit` | Append-only log. No foreign key on `Member_ID` on purpose: the log outlives the row, so deleting a member does not erase the evidence. |

## Who may log in

All three must hold, and they are re-checked on **every** request, not just at
login:

1. a `Username` and a `Password_Hash` are set;
2. `Blocked` is 0 and `Date_Left` is NULL;
3. the member belongs to at least one group with `Grants_Login = 1`.

So taking somebody out of the Administrator group signs them out of every
browser immediately. The page refuses to let you remove your own
administrator group, remove your own administration, set your own leaving
date, or delete your own record, because any of those would lock you out
mid-click.

## Who may do what

Logging in and being allowed to do things are separate. Three more tick boxes
on each group say what its members may do, and somebody gets whatever the
groups they are in add up to:

| Tick box | What it allows |
|---|---|
| **Look at the register** | Search and list members, read whole records, print labels, build email lists, read the summary. Changes nothing. This is the level for somebody doing a newsletter mailout. |
| **Change member records** | Add, amend and delete members, their contact details and their payments, put them into the mailing groups, correct the label measurements, read the change history. |
| **Administer the system** | The Setup pages, these tick boxes, and handing out access — anybody's username and password, and the groups that grant any of this. |

The higher ones include the lower, so ticking *administer* on its own is
enough; you do not have to tick all three.

Three things follow, all deliberate:

- **Only an administrator can set a password**, including on a member who
  already has one. Setting a password is the ability to log in as that person,
  so an editor who could do it to an administrator would be an administrator.
- **Only an administrator can put somebody into a group that grants access.**
  An editor sees those groups on the member's record, greyed out and labelled,
  and cannot tick them. Nobody can promote themselves.
- **Somebody who may only look gets the member record exactly as it is**, every
  field, note, contact and payment, with nothing editable. They are not shown
  a cut-down version, because the gaps in a record are often the point.

Somebody with a login and none of the three tick boxes can reach only *My
account*, where they can change their own password and appearance. That is not
a mistake: it is the shape member self-service would take if the society ever
asks for it.

A new group starts with nothing ticked. The groups that existed before this
feature arrived — in practice Administrator — were given all three, because
that is what their members could already do.

## Setup: the reference data

`setup.php` is a hub for the three lists member records draw on.

Each Setup page lists its entries in the **sort order you give them**, since
that is where the order is set. Everywhere a person *picks* from one of these
lists — the tick boxes and dropdowns on a member's record, the search filters,
the summary — the entries are listed **alphabetically** instead, because there
you are looking for a name by eye. The sort order still does one job beyond
Setup: for contact types it decides which of several details gets used on a
label or in an email list.

- **`groups.php`** — add, rename and delete groups. A group in use cannot be
  deleted; the page says how many members are in it and who they are. The page
  also refuses to take the login flag off the only group granting *you* access,
  since that would lock you out on the next click. Withdrawing the flag from a
  group ends the sessions of everybody else in it.
- **`contact_types.php`** — add, rename and delete contact types. One in use
  cannot be deleted, because the details recorded against it would go too.
  Changing a type's *kind* warns how many existing values would no longer
  satisfy the new rules.
- **`member_categories.php`** — add, rename and delete categories. One in use cannot be
  deleted; the foreign key would quietly blank those members' category instead.
  A complimentary category cannot also carry a fee.
- **`tags.php?kind=interest`** and **`?kind=skill`** — one page for both, since they are
  the same shape. An entry any member holds cannot be deleted.
- **`label_setup.php`** — the label geometry (see below).

### Kinds, and what they do

A contact type's **Kind** is what the code acts on; the Description is free
text and safe to rename at any time. The kinds live in `MemberQuery::KINDS`:

| Kind | What it makes happen |
|---|---|
| `salutation` | Goes in front of the name on a label, and on an email list with names — "Dr John Smith" |
| `email` | Feeds email lists; shown in the Email column |
| `phone` | Shown in the Phone column |
| `address` | What the label printer looks for; the type's order decides which one |
| `date` | Checked and stored as `YYYY-MM-DD`; the form offers a date picker |
| `url`, `handle`, `other` | Recorded, nothing special |

Adding a contact type therefore gets the right checking and the right
behaviour for free, with no code change — "Date joined committee" with kind
`date` works the moment it is saved.

### Validation

`include/Contacts.php` checks a value against its type's kind on the way in.
It is forgiving about format and strict about sense, because a membership
register records what the member told you:

- **email** — must be a real address; stray spaces from copy-and-paste are
  removed rather than rejected.
- **phone** — digits, spaces, `+ ( ) - .` only, at least six digits. Letters
  are refused, because "ring after 6pm" belongs in the member's notes.
- **date** — accepts `3/4/1950`, `3 Apr 1950`, `1950-04-03` and similar,
  day-first so `3/4/1950` is April. Stored as `1950-04-03`, displayed as
  `3 Apr 1950`. Impossible dates such as `31/02/1950` and obvious typing slips
  such as the year 2850 are refused.
- **url** — `example.com` is accepted and stored as `https://example.com`.
- **address**, **handle**, **other** — kept as typed.

Everything in one form is checked before anything is written, so one mistyped
address does not discard the good phone number entered beside it. The form
comes back showing exactly what was typed, with the offending row marked.

## Choosing who

Both output pages — the email list and the label printer — work on **whatever
selection is on the member list**. Search or filter there, then press *Email
list for this selection* or *Print labels for this selection*.
`include/MemberQuery.php` owns what the filters mean, so the list and the two
outputs cannot disagree about who is included.

**Groups, interests and skills are each a block of tick boxes** with a chooser
beside them saying whether to take members in **any** of those ticked or in
**all** of them. A mailout to everybody interested in paintings *or* drawings
is the first; "volunteers who are also on the committee" is the second. All
three blocks are rendered by one function, so they behave identically and the
next such list costs one call.

Any-of is one `EXISTS` with an `IN` list rather than a join, so a member
holding three of the chosen interests still appears once; all-of is one
`EXISTS` each, ANDed.

Category is a single dropdown, since a member is in exactly one. It also
offers **No category**, which is a real question of imported data.

**Recording a payment** pre-fills *covers membership to* with the next end of
the membership year — the one after whatever they have already paid to, so a
renewal runs unbroken, and an odd imported date is brought onto the
society's own cycle rather than granting fifteen months. The year end comes
from `membership_year_end` in the config. Saving says what happened to the
paid-until date, including when it was *not* moved, because a treasurer who
believes somebody is financial when the register disagrees is the expensive
kind of mistake. Clear the date for a donation; removing a payment
deliberately leaves paid-until alone.

**Payment** is All, Paid up or Not paid, worked out from `Paid_Until`
against today. A member with no paid-until date at all counts as **not
paid**: most of an imported register will arrive that way, and "not paid"
is read as "not known to be paid", which is who you want in front of you
when chasing renewals. Today itself counts as paid up. Note that
complimentary members have no paid-until date either, so they appear under
Not paid — combine with the category filter to leave them out of a chase.

The blocks combine: interested in paintings or drawings, *and* skilled in
cataloguing and research, *and* in a given group, *and* in a category. The
whole combination carries through to the labels and the email list.

A bare `group=5`, `interest=2` or `skill=4` in a URL is still understood, so
older links and bookmarks keep working — the interests page links that way.
Ids that no longer exist are dropped, which keeps the tick boxes, the heading
and the query agreeing after something has been deleted.

`emails.php` shows the addresses ready to paste into the **BCC** field.

Addresses are **de-duplicated case-insensitively**, because two members in one
household often share one — and the page says which members shared it, so the
count being lower than the number of members is explained rather than
mysterious. Members with no address at all are named, with a link to print
labels for them instead.

Lists are shown in **batches**, because mail providers cap how many recipients
you may send to in an hour. All the batches are shown at once: send one, wait
for the limit to clear, come back for the next. The size comes from
`email_batch_size` in the configuration file (90 by default) — lower it if mail
starts being deferred.

Each batch has a Copy button, and an *Open in your mail program* link when the
`mailto:` URL is short enough to be safe — long ones are omitted rather than
offered, because browsers truncate them silently and would drop recipients.

Options: the preferred address each or every address they have; comma or
semicolon separators (Outlook wants semicolons); and names included as
`"Dr Keith Mortlake" <k@example.com>` or bare addresses. Names carry the
member's salutation when they have one.

## Keyboard

On a member's record, **Ctrl+Enter** (**Cmd+Enter** on a Mac) is the same as
pressing **Save changes** — useful while typing in the notes or an address,
where Enter has to go on starting a new line. In the ordinary one-line fields
Enter already saves by itself.

## The change history

*Audit* on the menu answers "when did this change, and who changed it".

Every addition, amendment and deletion is recorded: the member rows, their
contact details, their payments, which groups and interests and skills they are
in, and the Setup lists too. Each entry keeps a snapshot of the row before and
after, so an amendment reads as `Paid_Until: empty → 2027-06-30` and you can
see what an address used to be.

Filter by date range, by who made the change, by what kind of thing it was, or
by whether it was an addition, an amendment or a removal. Clicking a name
narrows the list to that person's changes; clicking *only* beside a member
narrows it to everything that happened to them.

Three things worth knowing:

- **A deleted member's history survives**, including the contact details that
  went with them. That is deliberate — the question "what was their address
  before we removed them" is one of the main reasons to keep a log — and it is
  why the log has no foreign keys pointing at the member table.
- **Passwords are never recorded.** Not in plain text — the database never
  holds one, only a one-way hash — and not as the hash either. Setting or
  resetting a password shows as having happened, and says nothing about what
  it was changed to or from.
- **Logging in is not an amendment.** Logins and failed attempts are not in
  this list; they would swamp it. They are recorded separately.

A change made directly in the database, in phpMyAdmin or at a SQL prompt,
leaves no entry here. That is a reason not to do it to a live register.

Anybody who may **change** member records may read it, since that is whose
question it answers. One thing is held back from anybody who is not an
administrator: a username. Setting a login is an administrator's job, so the
history shows an editor that somebody's username was changed, but not to what.

## Summary

*Summary* in the menu shows how many members fall into each of the member
list's filters: Showing, Payment, Contactable, Category, Groups, Interests and
Skills. Every number is a link to the member list showing exactly those
members, so any figure can be checked by clicking it.

A *Counting* dropdown at the top chooses the population every breakdown is
counted over — current members by default, the same as the member list, so a
number here and the same number there mean the same thing. The Showing box is
the exception: it always counts the whole register, because that is what it is
a breakdown of.

Groups, interests and skills are many per member, so those lines do not add up
to the total, and each box says so and names how many members have none of
them — a question worth asking of an imported register. The Contactable box
names how many can be reached by neither email nor post, which is the number
somebody has to do something about.

Every count goes through `MemberQuery::where()`, the same definition the list,
the label printer and the email list use. That is one small `COUNT(*)` per
line rather than a single `GROUP BY`, which is slower and deliberate: a
summary free to disagree with the list it summarises is worse than no summary.

## Two people editing the same member

The committee can all have the same record open without treading on each
other. A save writes only the fields that editor actually changed, so the
secretary saving a phone number no longer puts back the paid-until date as it
stood when her page loaded. Groups, interests and skills work the same way:
what you ticked and un-ticked is applied, so a group somebody else added while
your page was open stays added.

Where two people really have changed the *same* field, the save stops and says
so, naming the field, the value now stored and who put it there:

> The paid-until date was changed to 30 Jun 2030 by Keith Mortlake while you
> had this record open, so your 30 Jun 2031 has not been saved. Press Save
> again to overwrite theirs, or reload the page to keep it.

Nothing is lost either way: your typing is still in the form, and pressing
Save a second time goes through now that you know what you are overwriting.
The same applies to a single contact detail that two people have edited.

A side effect worth knowing: saving a form you did not change now says
"Nothing had changed, so nothing was saved" and leaves the amendment stamp
alone, rather than recording an amendment that never happened. The audit log
also names the fields that changed instead of only the member number.

What this does **not** catch is two sensible changes that contradict each
other — somebody recording that a member has left while somebody else renews
their subscription. Each is written, because they are different fields, and the
result is a member who has both left and paid. No automatic rule can tell that
from a legitimate pair of edits.

## Appearance

Each member chooses light, dark, or follow-the-device on their account page.
The choice lives in `esa_member.Theme` rather than in the browser, so it
follows somebody from the museum computer to their own, and `Page::top()`
writes it as `data-theme` on `<html>` — the page therefore renders in the
right colours from the first paint, where a preference read by JavaScript
afterwards would show a flash of the wrong one.

The stylesheet names the dark palette once and has two short rules that
re-point the tokens: one inside `@media (prefers-color-scheme: dark)` guarded
by `:not([data-theme="light"])`, one on `[data-theme="dark"]`. Writing the
colours out twice is how light and dark drift apart. `color-scheme` is set in
each case too, or date pickers and scrollbars keep the other theme's look.

The login page and the error page have no member to ask, so they follow the
device.

## Labels

The geometry of each kind of label sheet is a row in `esa_label`, every
measurement in millimetres, seeded with the common Avery A4 stationery.
`label_setup.php` edits it, because label printing never works first time and
the fix is almost always a millimetre or two on the top or left margin.

**Salutations.** A member with a `salutation` contact detail gets it in front of their name:
"Dr Keith Mortlake" — on a mailing label, and in an email list when *Include names* is on. It is a contact type rather than a member column because most members
have none, and because a society wanting two (a salutation and a post-nominal) should not need
a schema change. Nothing is validated — "The Hon", "Rev Dr" and "Sister" are all legitimate
and there is no useful rule to impose. It is only prepended to a *personal* name, so an
institutional member is unaffected.

**Which address gets printed.** A member may have both a postal and a street
address. The **contact type's Sort_Order decides**, which is why Postal address
is seeded ahead of Street address — a postal address is the one to post to. The
*Preferred* tick decides only between two entries of the *same* type, such as
two postal addresses. Reorder the types on the contact types page to change the
precedence.

Options when printing: order by family name or by postcode (postcode order is
what Australia Post wants for a bulk lodgement); skip the first N positions to
use a part-used sheet; and draw the label edges for a test print on plain
paper, which you hold against a real sheet to check the alignment.

**Only members with no email address** is a tick box on both the member list
and the label page. It is how you post to the people a mailing could not reach
without also posting to everybody who received it, and the link from the email
list uses it, so *Print labels for those 12* means those twelve and not the
whole selection. An email row holding only spaces — the shape a sloppy import
leaves — counts as no address.

Members with no postal address are listed by name rather than silently dropped,
and addresses with more lines than the stationery can fit are flagged before
you waste a sheet.

**Rendering is HTML and CSS, printed by the browser** — not SVG through
Inkscape and qpdf as the Heidelberg system does. That is deliberate: neither
binary exists on shared cPanel hosting and `exec()` is usually disabled there,
so a server-side toolchain would have to be rebuilt for the real host. The cost
is that the browser's print settings matter: **margins None and scale 100%**,
or every measurement is multiplied by whatever the browser decided. The sheet
page says so in a banner that does not print. "Save as PDF" in the print
dialogue still produces a PDF for anyone who wants one.

## Layout

```
esa.css           the whole stylesheet
index.php         front door: member list, or login
login.php         log in            logout.php    log out (POST only)
members.php       list, search and filter
member.php        view / add / edit one member, their contacts and groups
emails.php        email addresses for the current selection, in batches
labels.php        print address labels for the current selection
setup.php         hub for the three reference-data pages below
groups.php        add / rename / delete groups
contact_types.php add / rename / delete contact types
label_setup.php   the geometry of each kind of label sheet
account.php       own password, and the browsers you are signed in on
include/          bootstrap, Database, Auth, ErrorHandler, Page, utils,
                  MemberQuery (what the list filters mean), Labels (sheet
                  geometry), Contacts (checking values by kind),
                  EmailList (de-duplicating and batching addresses)
schema/           the SQL, with {PREFIX} placeholders
bin/              command-line tools (see below)
config-sample/    templates to copy outside the web root
```

Every page starts with `require_once __DIR__ . '/include/bootstrap.php';`,
which loads the config, connects the database, defines the table-name
constants, and restores the login from the cookie.

`he()` in `include/utils.php` is the HTML-escape shorthand. Everything from a
member or the database goes through it on the way out.

## Installing

1. **Database.** Create a database and a user with full rights on it. On cPanel
   that is *MySQL Databases*; both names get the account prefix.

2. **Files.** Upload everything to the document root of the subdomain —
   for example `admin.examplesociety.org.au`. Only the top-level `.php` files
   and `esa.css` need to be reachable; `.htaccess` blocks the rest.

3. **Config.** Copy `config-sample/esa.php` and
   `config-sample/esa_passwords.php` to a directory **above** the document
   root, such as `/home/<account>/config/`, and edit them. Then create
   `include/local-paths.php`:

   ```php
   <?php define('CONFIG_DIR', '/home/<account>/config');
   ```

   Set `'debug' => false` on a live site.

4. **Tables.**

   ```bash
   php bin/install_schema.php
   ```

   Safe to re-run, and re-running it is how you apply a later schema file:
   anything already in place is reported as such and skipped.

5. **First administrator.** Nobody can log in until there is one, and the web
   pages cannot create one — only this script can, and only from a shell. It
   puts them in a group that grants both login and administration, so they can
   then set everybody else up through the pages:

   ```bash
   php bin/make_admin.php Marjorie Haldane marjorie marjorie@example.com
   php bin/make_admin.php --member=12 keith      # login for an existing member
   ```

   If the hosting plan has no shell access, run it once locally against the
   live database, or add the rows by hand in phpMyAdmin.

6. **Check.** Visit the subdomain over HTTPS, log in, and confirm that
   `https://.../include/bootstrap.php` returns 404 rather than source code.

### Demonstration data

```bash
php bin/demo_data.php
```

Seven invented members with contacts and groups, so the pages can be shown to
a committee before any real data exists. It refuses to run if more than five
members are already present.

## Testing

There is no test suite — PHP is interpreted, so changes take effect on save.
Check syntax before uploading:

```bash
php -l member.php
```

`include/ErrorHandler.php` promotes every PHP warning and notice to an
exception, so a page that renders at all is a page with no warnings in it.
`'debug' => true` shows the stack trace; `false` shows a civil error page and
logs the detail.

## Notes for the live host

- **Email.** Running on the same server as the society's existing website
  means outbound mail comes from the IP its SPF record already authorises, so
  password resets and notices should deliver without extra work. Verify it
  once by sending to an external mailbox and reading the received headers.
- **Backups.** The host's own backups are a copy on the host's own
  infrastructure. Take an independent `mysqldump` offsite as well — member
  details on shared hosting with no separate backup is the likeliest way this
  ends badly.
- **Shared fate.** If this runs in the same cPanel account as a WordPress
  site, a WordPress compromise reaches the same filesystem. The separate
  database user, the config above the document root and the unshared database
  all limit the damage, but they do not remove it.
