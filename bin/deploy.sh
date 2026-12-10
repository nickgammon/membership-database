#!/bin/sh
# Membership database.  Copyright (c) 2026 Nick Gammon.
# BSD 3-Clause licence: see LICENSE in the project root.
# SPDX-License-Identifier: BSD-3-Clause
#
# Send the committed tree to a host over SSH.
#
#   bin/deploy.sh          # show what would go
#   bin/deploy.sh --go     # send it
#
# Those work because this installation's host, path and verification URL live
# in **local.conf** in the project root, which is git-ignored -- the same
# arrangement as include/local-paths.php, and for the same reason: they belong
# to one installation, not to the application.  Without that file, pass
# --host= and --to= instead.  A command nobody can remember in six months is
# a command that gets done by hand instead, badly.
#
# It is tar over SSH, not rsync, because **rsync is not installed on the
# target** -- shared cPanel hosting gives you what it gives you, and rsync
# needs the binary at BOTH ends.  tar 1.30, scp and sftp are there; tar wins
# because one stream carries the whole tree and the extraction is a single
# remote command, so a dropped connection leaves either the old files or the
# new ones rather than a half-copied directory.
#
# What it sends is **what git has committed**, plus include/version.php.
# Deploying the working tree would upload a file you were halfway through
# editing; deploying `git archive` alone would miss the version stamp, which
# is git-ignored on purpose (see "Which code is running" in CLAUDE.md) and is
# the only thing that tells the footer when the code was last changed.
#
# Four safety properties, each from a way this could go wrong:
#
#   - It shows and sends nothing without --go.  The default is a report.
#   - It refuses a target that is not already an installation of THIS
#     application, unless --init says it is new.  A mistyped --to of
#     public_html, with --prune, would otherwise delete somebody's WordPress.
#   - --prune is separate from --go, and lists what it would delete first.
#     Stale files matter -- an orphaned .php from an older version is still
#     executable -- but deleting remote files is not something to do as a
#     side effect of an upload.
#   - It verifies afterwards, by reading the deployed footer over HTTP and
#     comparing the commit id with the one it just sent.  An upload that
#     did not land is otherwise invisible.

set -eu

HOST=''; TO=''; URL=''; GO=0; PRUNE=0; INIT=0

# This installation's settings, if they have been written down.  Read before
# the arguments, so an argument still wins.  The names are prefixed because
# one file serves both scripts.
if [ -f "$(dirname "$0")/../local.conf" ]; then
    . "$(dirname "$0")/../local.conf"
    HOST=${DEPLOY_HOST:-}
    TO=${DEPLOY_TO:-}
    URL=${DEPLOY_URL:-}
fi

usage() {
    echo "usage: bin/deploy.sh [--go] [--prune] [--init]"
    echo "       bin/deploy.sh --host=<ssh host> --to=<remote path> [...]"
    echo
    echo "  Settings come from local.conf in the project root if it exists,"
    echo "  so the everyday form is 'bin/deploy.sh' to look and '--go' to send."
    echo "  Arguments override it.  local.conf is git-ignored and holds:"
    echo "      DEPLOY_HOST=<ssh host>  DEPLOY_TO=<path>  DEPLOY_URL=<page>"
    echo
    echo "  --host=   ssh destination; an alias from ~/.ssh/config is ideal"
    echo "  --to=     path on the host, relative to the login directory"
    echo "  --go      actually send; without it you get a report"
    echo "  --prune   also delete remote files this tree no longer has"
    echo "  --url=    a page of the deployed site, to check the footer after"
    echo "  --init    allow a target that is not yet an installation"
    exit 1
}

for a in "$@"; do
    case "$a" in
        --host=*) HOST=${a#*=} ;;
        --to=*)   TO=${a#*=} ;;
        --url=*)  URL=${a#*=} ;;
        --go)     GO=1 ;;
        --prune)  PRUNE=1 ;;
        --init)   INIT=1 ;;
        -h|--help) usage ;;
        *) echo "Unknown argument: $a" >&2; usage ;;
    esac
done

if [ -z "$HOST" ] || [ -z "$TO" ]; then
    echo "No host or path: write local.conf, or pass --host= and --to=." >&2
    echo >&2
    usage
fi

cd "$(dirname "$0")/.."
[ -f include/bootstrap.php ] && [ -d .git ] || {
    echo "Run this from a git checkout of the application." >&2; exit 1; }

# The footer must name the commit that is being sent, so re-stamp first.
php bin/stamp_version.php > /dev/null

if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
    echo "NOTE: uncommitted changes here are NOT deployed:"
    git status --short --untracked-files=no | sed 's/^/      /'
fi

COMMIT=$(git rev-parse --short HEAD)

# Committed files, less the ones that are for whoever edits the code rather
# than for the server, plus the version stamp.
FILES=$(git ls-files | grep -vE '^(CLAUDE\.md|\.gitignore)$')
[ -f include/version.php ] && FILES="$FILES
include/version.php"
COUNT=$(printf '%s\n' "$FILES" | grep -c .)

echo "Deploying commit $COMMIT: $COUNT files to $HOST:$TO"

if [ "$INIT" -eq 0 ]; then
    ssh -o BatchMode=yes "$HOST" "test -f '$TO/include/bootstrap.php'" 2>/dev/null || {
        echo >&2
        echo "REFUSED: $HOST:$TO does not hold include/bootstrap.php, so it is not" >&2
        echo "an installation of this application.  Check --to, or pass --init if" >&2
        echo "this really is a new one." >&2
        exit 1; }
fi

# Stale files: what is deployed that this tree no longer has.  Compared on the
# sent list, so a file excluded above is not reported as stale either, and
# local-paths.php is spared explicitly -- it is this installation's own and
# deliberately not in git, so every deployment would otherwise call it stale
# and --prune would delete the one file that tells the application where its
# configuration lives.
SENT=$(mktemp)
trap 'rm -f "$SENT"' EXIT
{ printf '%s\n' "$FILES"; echo 'include/local-paths.php'; } | sort -u > "$SENT"

if STALE_RAW=$(ssh -o BatchMode=yes "$HOST" \
      "cd '$TO' 2>/dev/null && find . -type f | sed 's|^\./||' | sort" 2>/dev/null); then
    STALE=$(printf '%s\n' "$STALE_RAW" | grep -vxF -f "$SENT" || true)
else
    STALE=''
fi

if [ -n "$STALE" ]; then
    echo "Remote files this tree does not have:"
    printf '%s\n' "$STALE" | sed 's/^/      /'
    [ "$PRUNE" -eq 1 ] || echo "      (left alone; --prune deletes them)"
fi

if [ "$GO" -eq 0 ]; then
    echo
    echo "Nothing sent.  Add --go to deploy."
    exit 0
fi

# One stream, one remote command.  --no-same-owner because the account owns
# everything anyway, and modes are set explicitly: File Manager and tar can
# both leave surprises, and 0644/0755 is what a web tree wants.
printf '%s\n' "$FILES" \
  | tar czf - --no-recursion -T - \
  | ssh -o BatchMode=yes "$HOST" \
        "mkdir -p '$TO' && tar xzf - -C '$TO' --no-same-owner --no-same-permissions \
         && find '$TO' -type d -exec chmod 755 {} + \
         && find '$TO' -type f -exec chmod 644 {} +"

echo "Sent."

if [ -n "$STALE" ] && [ "$PRUNE" -eq 1 ]; then
    printf '%s\n' "$STALE" | while read -r f; do
        [ -n "$f" ] && ssh -o BatchMode=yes "$HOST" "rm -f '$TO/$f'"
    done
    echo "Pruned $(printf '%s\n' "$STALE" | grep -c .) file(s)."
fi

# The footer exists so that an upload which did not land is visible.  Use it.
if [ -n "$URL" ]; then
    LIVE=$(curl -sS --max-time 20 "$URL" \
         | sed -nE 's/.*with commit ([0-9a-f]{7,40}).*/\1/p' | head -1)
    if [ -z "$LIVE" ]; then
        echo "WARNING: no version line found at $URL -- did the page render?" >&2
        exit 3
    elif [ "$LIVE" = "$COMMIT" ]; then
        echo "Verified: the site's footer reports commit $LIVE."
    else
        echo "WARNING: the site reports commit $LIVE, not $COMMIT." >&2
        exit 3
    fi
fi
