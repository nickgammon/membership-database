# Membership database

A small PHP/MySQL membership register for a society, built for the
**Example Historical Society** but with nothing society-specific in the
code — the name, the database and the behaviour all come from a configuration
file outside the web root.

No framework, no Composer, no npm. Plain PHP 8 with PDO/MySQL, one stylesheet,
and almost no JavaScript — two `confirm()` prompts, a Copy button on the email
list, and Ctrl+Enter to save. Nothing on any page needs script in order to
work.

**Installing it** is [INSTALL.md](INSTALL.md), written for somebody who has
just been handed a copy. This file says what it does and how to run it.
Licensed under the [BSD 3-Clause licence](LICENSE).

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
- Member categories, interests and skills, each searchable. An interest may
  carry a note in the member's own words — *Postcards: Gippsland* — and that
  note is searchable too. The box for it appears when you tick the interest,
  so an untouched form is not a wall of empty fields. The member list's Notes
  column shows a member's groups, skills, interests and own notes, one line
  each, only where there is something to show.
- Payments: one row per payment received, with the history kept.
- Groups, categories, interests, skills, contact types and label stationery
  all maintainable in the browser.
- Contact values checked as they are entered, according to their kind.
- A light or dark appearance, chosen per member or left to follow the device.
- An append-only audit log of logins, failures and record changes.
- A summary page counting the register against every one of the member list's
  filters, each number a link to the members it counted.
- Two people may edit the same member at once: a save writes only the fields
  that editor actually changed, and says so rather than overwriting silently
  when both have changed the same one.
- Every list a person picks a name out of is alphabetical, whatever order the
  rows were created in.
- Ctrl+Enter saves the member form, which earns its keep in the notes and the
  addresses where Enter has to start a new line.

Not built yet, deliberately: family memberships, online subscription payments
and member self-service. Those wait until the society says how they want them
to work.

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
| `esa_interest` / `esa_member_interest` | What members collect or care about; many-to-many. The link row carries `Detail`, a free-text note in the member's own words about that one interest. |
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

## Setting people up

Everything below needs *administer*. There is one rule behind all of it:
**being able to log in and being allowed to do things are two separate
switches**, and both are data. A login is a username and password on a
member's own record; what it may do comes from the groups that member is in.
Neither is a code change, and both are re-read on every request — so anything
you do here takes effect on the person's very next click, in every browser
they are signed in on.

### Giving somebody a login

1. **Find or add the member.** A login belongs to a person on the register,
   not to an abstract account. *Add member* if they are not there yet.
2. On their record, scroll to the **Login** panel — visible only to an
   administrator. Give them a **username** (3 to 60 characters: letters,
   digits, dot, dash or underscore) and a **password** twice. Ten characters
   minimum, and no composition rules: length is what helps, and a committee
   should not be made to invent punctuation. Press **Save login**.
3. **Put them in a group that grants access.** This is the step people forget,
   and the panel says so: a username and password alone do not let anybody in.
   Tick the group in the **Groups** panel on the same record — *Secretary*,
   *Treasurer*, *Administrator*, or whatever you have made — and save.

The panel then says who they sign in as, and when they last did. If they are
not in any group that grants access it says that too, rather than leaving you
to find out from them.

Tell them the password by some means other than email if you can, and let them
change it on *My account* — a password you chose for somebody is a password two
people know.

### Taking access away

Four ways, for four different situations:

| | |
|---|---|
| **Suspended**, in the Login panel | Blocks signing in and keeps everything else. The right one for "we are not sure yet" or a lost laptop. |
| Untick the groups that grant access | They keep the login and become an ordinary member again. Their sessions end on their next click. |
| **Remove this login** | Takes the username and password off the record. The member stays on the register with all their history. |
| A **leaving date** | They are no longer a current member and can no longer log in, whatever groups they are in. |

Deleting the member record is the fifth and worst way; prefer a leaving date,
which keeps the history.

### What people can do for themselves

*My account* needs no powers at all, so anybody with a login has it. It shows
who they are, lets them change their **own** password (which asks for the
current one first), choose **light, dark or follow-the-device**, and see
**every browser they are signed in on** with the option to sign any one of
them out. That last is what to use after losing a phone.

An account with a login and none of the three powers lands there and can reach
nothing else. That is not a misconfiguration: it is the shape member
self-service would take if the society ever asks for it.

### Making a group

*Setup → Groups → Add a group.* A group does two unrelated jobs, and a given
group usually does only one of them:

- **Picking people out** for a mailing or a roster — *Newsletter contributor*,
  *Volunteer*. Leave every tick box clear. These show up as filters on the
  member list, the email list and the labels.
- **Granting access** — *Administrator*, *Secretary*, *Treasurer*. Tick
  **Members of this group may log in**, then one of *Look at the register*,
  *Change member records* or *Administer the system*.

A new group starts with nothing ticked, which is the safe default: it is a
mailing group until somebody deliberately makes it more.

The higher powers include the lower, so **tick only the highest one you
mean**. *Administer* on its own is a complete administrator. Ticking
*Change* alone is a working editor, not an account that can alter records it
cannot see.

Name and description are free text and safe to rename at any time; nothing in
the code depends on the wording. **Order** decides where the group appears in
lists on the maintenance pages — leave gaps of ten so a new one can slot in.

A group with members in it cannot be deleted, and the page says how many and
who. Empty it first, or leave it alone.

### The guards, and why they are there

The pages refuse a handful of things that would otherwise take effect on your
own next click and lock you out of your own register:

- You cannot remove **your own** login-granting group, your own
  administration, your own leaving date or your own record.
- You cannot take the login or administration flag off the **only** group
  granting it to you.
- The system refuses to reach **nought administrators**: the last
  administrator cannot drop their own administration. With no administrator,
  Setup is unreachable and the only way back is a command line the society's
  hosting may not give you.
- An **editor cannot hand out access**. Groups that grant anything appear on
  the member form greyed out and labelled, and setting a password is
  administration rather than editing — otherwise an editor could set an
  administrator's password and be an administrator two clicks later.

Each of those exists because of a specific way it can go wrong, not out of
caution. If you are genuinely the only administrator and need to stop being
one, make somebody else an administrator first.

### Locked out

After `max_failed_logins` wrong passwords (5 by default) an account locks for
`lockout_minutes` (15). The member's Login panel shows the lock and the time
it expires, and pressing **Save login** clears it immediately — with or
without a new password. If the lock is on the only administrator, the way back
is the command line: `php bin/make_admin.php <given> <family> <username>` with
the username that already exists resets its password and clears the lock. See
[INSTALL.md](INSTALL.md).

Because a refused attempt does not count against you again, the account does
not simply unlock after the quarter hour: the sixth wrong guess re-locks it at
once. In practice that means **one guess every fifteen minutes** until a right
one arrives, which is what makes guessing hopeless without making the wait
unreasonable for somebody who has merely forgotten.

There is a second, looser limit on the **connection** rather than the account:
`max_failed_logins_address` wrong guesses from one address (20 by default)
within the same `lockout_minutes`, whatever usernames they were aimed at, and
that address is refused for a while — including for a password that is right.
It is there for the attack the per-account limit cannot see, one likely
password tried against every username in turn. It is set well above the
per-account number on purpose, since a whole committee can share one office or
mobile address; `0` turns it off. Both kinds of refusal are recorded under
*Audit → Activity → Refused sign-ins*, with the username that was tried and
the address it came from.

### The rest of the reference data

Contact types, member categories, interests, skills and label stationery are
all maintained the same way, from *Setup*. What each one does, and what it is
safe to change, is below.

## Setup: the reference data

`setup.php` is the hub for the lists that member records draw on — groups,
contact types, member categories, interests, skills and label stationery — and
for downloading a backup. It needs *administer*; everything behind it changes
what the member form offers everybody.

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
  **Keep the interest list short and broad.** What a member actually collects
  goes in the note beside their tick on the member form, not in this list:
  *Postcards* belongs here, *Gippsland postcards* does not. The society's old
  Access register had 360 interests for 284 members, 311 of them held by one
  person each, which is a list nobody can use. Thirty or forty buckets, with
  the particulars in the notes, is the shape this is built for.
- **`label_setup.php`** — the label geometry (see below).
- **`backups.php`** — not a list to maintain: it hands you a copy of the
  nightly database dump. See *Taking a copy of the register* below.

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

The Interests block has one extra box, **Details mentioning**, which searches
the note a member wrote beside an interest of theirs. Much of what the register
knows about collecting is in there rather than in the interest itself — Cadbury,
Wangaratta, beer bottle labels — so this is the box that answers "who collects
X". Typed on its own it searches every interest. Combined with ticked
interests it narrows to those: Postcards ticked and *Gippsland* typed finds the
member whose **postcard** note says Gippsland, not one who collects postcards
and wrote Gippsland against something else. It matches the phrase as a whole,
so *beer bottle* does not find a note mentioning beer in one place and bottle
in another.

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

*Audit* on the menu holds **two views**, because there are two logs answering
two different questions, and merging them would make both worse:

| | |
|---|---|
| **Record changes** | when did this change, and who changed it — field by field |
| **Activity** | what people *did*: signed in, printed labels, took an email list, downloaded a backup |

*Record changes* needs **change** access; *Activity* needs **administer**, and
an editor is shown no tab to it rather than one that refuses them.

Every addition, amendment and deletion is recorded: the member rows, their
contact details, their payments, which groups and interests and skills they are
in, and the Setup lists too. Each entry keeps a snapshot of the row before and
after, so an amendment reads as `Paid_Until: empty → 2027-06-30` and you can
see what an address used to be.

An address keeps the lines it was typed on and is shown as a bordered block, so
the two versions of it can be read side by side and compared line for line.

Filter by date range, by what kind of thing it was, by whether it was an
addition, an amendment or a removal, and by either of the two people an entry
involves: **Changed by**, who made the change, and **Member**, who it was
about. Those two answer quite different questions — "what has Margaret been
editing" against "what has been done to this member's record" — and both are
dropdowns listing everybody who actually appears, so a name with nothing
behind it is never offered.

Four things worth knowing:

- **A deleted member's history survives**, including the contact details that
  went with them. That is deliberate — the question "what was their address
  before we removed them" is one of the main reasons to keep a log — and it is
  why the log has no foreign keys pointing at the member table.
- **Passwords are never recorded.** Not in plain text — the database never
  holds one, only a one-way hash — and not as the hash either. Setting or
  resetting a password shows as having happened, and says nothing about what
  it was changed to or from.
- **Logging in is not an amendment.** Logins and failed attempts are not in
  this list; they would swamp it. They are in *Activity*.
- **Loading the register from the Access files leaves one entry, not fifty
  thousand.** `bin/import_access.php` empties the register and loads it again,
  which recorded row by row came to 50,875 entries in a single run and buried
  every real amendment after it. So the importer turns the row-by-row history
  off for its run and writes one entry saying what it loaded; the `.accdb`
  files are the record of where that came from. Only a command-line script can
  do that, and the suspension is itself recorded, so the gap is explained
  rather than puzzling.

A change made directly in the database, in phpMyAdmin or at a SQL prompt,
leaves no entry here. That is a reason not to do it to a live register.

Anybody who may **change** member records may read it, since that is whose
question it answers. One thing is held back from anybody who is not an
administrator: a username. Setting a login is an administrator's job, so the
history shows an editor that somebody's username was changed, but not to what.

### Activity: what people did

The second view reads the other log, which `Auth::audit()` has been filling
since the first day. Filter it by date, by a single event, by **kind** — a
handful of families that answer questions somebody actually gets asked, the
first of them being *Member details taken out*: every email list, label sheet
and backup that left the system — and by either person an entry involves:
**Who** did it, and **Member**, who it was about.

That second one is worth knowing about, because it is the quickest way to
answer "has anything been done to this person's record, and by whom". It finds
the entries that name a member — amendments, payments, a password set, a
record deleted — and leaves out the ones that name nobody in particular, such
as a sign-in or an email list of two hundred.

Two kinds of entry carry a mark in the margin. **Refused** sign-ins — a wrong
password, a lock-out, an account that has left — are the only sign you get that
somebody is trying passwords against the site. **Taken** means member details
went somewhere: not a suggestion that anything is wrong, since an administrator
downloading a backup is the system working as intended, but these are the lines
to read first on a page of five hundred.

Three things worth knowing:

- **An event the code has never heard of still appears**, tidied into words
  rather than dropped. Event names are literals scattered across the pages with
  no table defining them, so the list in `include/Activity.php` will fall
  behind — the live log already holds a `change_history_cleared` that no current
  code writes. The *Event* filter is built from what is in the log, not from
  that list.
- **A filter nothing matches shows nothing, never everything.** Asking for an
  event with no entries yet gives "0 entries", because dropping the filter and
  showing the lot is how a stale link turns "show me the refused sign-ins" into
  a number somebody reads as that many refusals.
- **It is append-only through these pages.** Nothing in the application amends
  or deletes an entry, which is the whole of what makes a log worth keeping.
  The one gap it cannot cover is the same as the change history's: a write made
  directly in the database.

**An entry's detail stores a member number, and the page turns it into a name.**
"Member 21: family name" is what gets written, and that is right in the record:
a name moves — the entry above is somebody correcting one — while a number does
not. So the name is looked up when the page is drawn, which means entries
written before this existed get it too, and the number is still there in the
link's tooltip. Clicking it opens that member.

Where an entry names a member who is no longer in the register, it says so and
gives the id: the log outlives the record on purpose, since what a member did
before they were deleted is exactly what somebody later wants to look up. A
number in a detail with nobody behind it stays as the words that were stored,
for the same reason.

**An import is the one thing that can make that id mislead, and
`bin/trim_activity.php` is the answer to it.** `import_access.php --wipe`
keeps the member numbers Access gave, so entries about the register it replaced
do not merely lose their names — some are handed new ones, and the page then
shows a lock-out or a password change against a real member who had nothing to
do with it. The script removes entries from before the register was loaded,
reports what it is about to do, and records one entry of its own so the log
explains its own earliest date. It runs from the command line only; see **The
change history** in CLAUDE.md for why nothing on the web may do this.

This is also where the change history's own gaps are explained. Suspending the
row-by-row history writes a `change history suspended` entry here — that is the
safeguard that makes suspending it acceptable, and it only works because
somebody can now read this page.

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
your page was open stays added. The notes beside the interests are covered too
— only the ones you actually typed in are written, so somebody else's note
survives your save even though your page was showing the older version of it.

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
esa.css              the whole stylesheet
index.php            front door: member list, or login
login.php            log in              logout.php  log out (POST only)
members.php          list, search and filter
member.php           view / add / edit one member: contacts, groups, interests,
                     skills, payments, and (for an administrator) their login
emails.php           email addresses for the current selection, in batches
labels.php           print address labels for the current selection
summary.php          counts against every filter, each one a link
audit.php            the change history: what the data was, and who changed it
account.php          own password, appearance, and the browsers you are on
setup.php            hub for the reference-data pages below
groups.php           groups, and what their members may do
contact_types.php    the kinds of contact detail, and their precedence
member_categories.php  kinds of membership
tags.php?kind=…      interests and skills — one page for both
label_setup.php      the geometry of each kind of label sheet
include/             bootstrap, Database, Auth, ErrorHandler, Page, utils,
                     MemberQuery (what the list filters mean), Contacts
                     (checking values by kind), MemberTags (interests and
                     skills as data), Membership (what a payment covers),
                     Baseline (what the form loaded, so a save writes only
                     what changed), ChangeLog (the history), Activity (what the
                     event log's entries mean), Labels (sheet geometry),
                     EmailList (de-duplicating and batching)
schema/              the SQL, with {PREFIX} placeholders
bin/                 command-line tools: install_schema, make_admin, demo_data,
                     backup (a dated dump above the web root, for cron),
                     pull_backup.sh (mirrors those dumps to another machine),
                     deploy.sh (sends the committed tree to the host over SSH),
                     stamp_version (what the footer's version line reads),
                     trim_activity (drops event-log entries from before an
                     import replaced the register),
                     map_interests (migration: proposes how the old Access
                     interests map onto a short list plus a note),
                     import_access (migration: loads the Access register,
                     replacing what is there, and reports what needs a person)
config-sample/       templates to copy outside the web root
INSTALL.md           how to install it     LICENSE  BSD 3-Clause
```

Every page starts with `require_once __DIR__ . '/include/bootstrap.php';`,
which loads the config, connects the database, defines the table-name
constants, and restores the login from the cookie.

`he()` in `include/utils.php` is the HTML-escape shorthand. Everything from a
member or the database goes through it on the way out.

## Which version is running

The footer of every page ends with the date the code was last updated and the
commit it came from:

> Designed by Nick Gammon and coded by Claude, 2026 · Code last updated
> 5 Dec 2026 with commit 9824258

That is there so a bug report can say which code it was about, and so you can
tell at a glance whether an upload actually landed. It reads `.git` where the
tree has one, and otherwise `include/version.php`, which
`bin/stamp_version.php` writes; if neither can say, the line is simply absent
rather than guessed at. "Plus uncommitted changes" means the files were not
exactly that commit when they were stamped.

## Taking a copy of the register

*Setup → Backups* (`backups.php`) lists the nightly dumps and downloads one.
It needs **administer**, because a dump is every member's name, address and
telephone number plus the password hashes — handing one over is the same kind of
act as setting somebody's password, and it is logged in the event log as
`backup_downloaded`.

It exists so that holding a copy of the register does not depend on one
volunteer or on one hosting company. A committee member clicks a link in a
browser they are already logged into: no FTP client to install, no second
password to issue, and nothing to get wrong. (The obvious alternative,
`ftp://` in a browser, is not available — Chrome and Firefox both removed FTP
in 2021.)

The page can only **list and download**. Making and deleting dumps belongs to
cron and `bin/backup.php`; a page that could delete them would be a way to
destroy the backups with a stolen login.

Three things it is careful about:

- **The set of files it will serve is built from the directory, not from the
  request** — so no pattern loosened later can reach the configuration files
  next door, which hold the database password. The half-written `.part` file
  `bin/backup.php` renames from is excluded too: a truncated dump that looks
  like a good one is worse than none.
- **It says how old the newest dump is, and complains above two days.** The
  cron job's one line of output is the real heartbeat, but it goes to one
  person's mailbox; this puts the same fact where any administrator will see
  it.
- **It distinguishes "no backups" from "cannot read the backups".** Where the
  web server runs as a different user from the one that writes the dumps — a
  Debian box with Apache as `www-data`, rather than cPanel where PHP *is* the
  account — the directory is unreadable and the page says so, naming the user
  that needs access. Reporting sixty perfectly good dumps as "none yet" would
  be a lie about the one thing this page exists to be truthful about.

The page tells whoever downloads one what the file is and where to keep it:
**a USB stick put somewhere safe rather than a Downloads folder**, since the
folder is where it sits forgotten for years and where it goes with the computer
if the computer is ever sold or handed on. A dump is not encrypted, and
encrypting it would move the problem rather than solve it — the passphrase has
to outlive the people who chose it, which is the opposite of how a login
password is managed.

## Installing

The whole of it is in **[INSTALL.md](INSTALL.md)** — requirements, the database,
the configuration outside the web root, the two command-line scripts, what to
do with no shell access, and what the error messages mean. In outline:

```bash
# 1. files at the document root of a subdomain
# 2. an empty database and a user with full rights on it
cp config-sample/esa*.php /home/<account>/config/   # 3. above the web root; edit
echo "<?php define('CONFIG_DIR', '/home/<account>/config');" > include/local-paths.php
php bin/install_schema.php                          # 4. the tables
php bin/make_admin.php Marjorie Haldane marjorie    # 5. the first administrator
```

Two things are worth repeating here because they surprise people:

- **Re-running `install_schema.php` is how a later version's schema gets
  applied.** It is safe at any time; anything already in place is reported and
  skipped.
- **The first administrator can only be made from a command line**, by design.
  No web page can create a login from nothing, so an installation with no
  accounts in it is not a way in. Afterwards that administrator sets everybody
  else up through the pages — see **Setting people up** above.

Upgrading is: dump the database, replace the files except
`include/local-paths.php`, run `install_schema.php` again.

### Demonstration data

```bash
php bin/demo_data.php
```

Seven invented members with contact details and groups, so the pages can be
shown to a committee before any real data exists. It refuses to run if more
than five members are already present, and `--force` overrides that. None of
them has a login.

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

## Deploying a change

Two commands, and `local.conf` in the project root holds which host and path
this copy belongs to, so neither needs arguments:

```bash
bin/deploy.sh          # what would be sent, and anything stale on the host
bin/deploy.sh --go     # send it, then read the footer back to prove it landed
```

It sends what git has committed, never the working tree, and leaves
`include/local-paths.php` and `local.conf` alone — both describe the
installation rather than the application. If a schema file was added, follow
with `ssh <host> 'cd <path> && php bin/install_schema.php'`. `bin/deploy.sh
--help` explains the rest; INSTALL.md has the setup, including the
`~/.ssh/config` entry that keeps the port and key in one place.

Without SSH on the host, upload the files however the host allows and read
*Upgrading an installation that already exists* in INSTALL.md — in particular
run `php bin/stamp_version.php` first, or the footer cannot tell you which
version is live.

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

## Licence

BSD 3-Clause — see [LICENSE](LICENSE). Use it, change it, run it for another
society; keep the copyright notice and do not imply the author endorses what
you did with it.

Nothing in the code is specific to the Example Historical Society: the
name, the email addresses, the membership year and the database all come from
the configuration file, so another society's installation differs from this
one by one file.
