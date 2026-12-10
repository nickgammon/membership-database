#!/bin/sh
# Membership database.  Copyright (c) 2026 Nick Gammon.
# BSD 3-Clause licence: see LICENSE in the project root.
# SPDX-License-Identifier: BSD-3-Clause
#
# Pull the dumps that bin/backup.php writes on the live host down to this
# machine, over FTPS, and keep the last few.
#
#   bin/pull_backup.sh                                   # the everyday form
#   bin/pull_backup.sh --host=example.org --to=/srv/backups --keep=90
#
# The bare form works because this installation's host and paths live in
# **local.conf** in the project root, git-ignored, which bin/deploy.sh reads
# too -- see the comments in it.  Arguments override the file.
#
# A backup that exists only on the server it came from protects you against
# losing a table, not against losing the server.  This is the other half.
#
# It runs HERE, not on the host: shared cPanel hosting gives no shell, and
# FTPS is what is left when there is no SSH and so no SFTP (see INSTALL.md).
#
# There is no host name or account in this file.  Nothing in this project is
# specific to one society, and a credential belongs in the netrc, which is
# never in the repository.
#
# Three things it does that a one-line curl would not:
#
#   - It MIRRORS rather than guessing today's file name.  The server's clock,
#     the server's timezone and the hour this runs need not agree, and a
#     missed day must not go unnoticed because the name did not match.
#   - It CHECKS what it downloaded, with gzip -t, and refuses to keep a
#     truncated file.  A silently half-transferred dump is worse than none,
#     because it looks like a backup.
#   - It WARNS when the newest dump on the host is stale, which is the thing
#     most likely to go wrong and least likely to be noticed: the server's
#     cron stops, and a mirror that only ever says "nothing new" says nothing
#     is wrong.

set -eu

HOST=''
DIR=''
TO=''
NETRC="$HOME/.esa-netrc"
KEEP=30
STALE=2

# This installation's settings, if they have been written down.  Read before
# the arguments, so an argument still wins.  The names are prefixed because
# one file serves this script and bin/deploy.sh both.
if [ -f "$(dirname "$0")/../local.conf" ]; then
    . "$(dirname "$0")/../local.conf"
    HOST=${PULL_HOST:-$HOST}
    DIR=${PULL_DIR:-$DIR}
    TO=${PULL_TO:-$TO}
    NETRC=${PULL_NETRC:-$NETRC}
    KEEP=${PULL_KEEP:-$KEEP}
    STALE=${PULL_STALE:-$STALE}
fi

usage() {
    sed -n '6,20p' "$0" | sed 's/^# \{0,1\}//'
    echo
    echo "  Settings come from local.conf in the project root if it exists:"
    echo "      PULL_HOST=  PULL_DIR=  PULL_TO=  PULL_KEEP=  PULL_STALE="
    echo "      PULL_NETRC= (default ~/.esa-netrc)"
    echo "  Arguments override it:"
    echo
    echo "  --host=   the live host name, as it appears in the netrc"
    echo "  --to=     the local directory to keep the dumps in"
    echo "  --dir=    the directory on the host; omit if the FTP account is"
    echo "            rooted at the dumps already"
    echo "  --netrc=  credentials file (default ~/.esa-netrc)"
    echo "  --keep=   how many to keep here (default 30)"
    echo "  --stale=  warn if the newest dump is older than this many days"
    echo "            (default 2); exits 3 so cron notices"
    exit 1
}

for a in "$@"; do
    case "$a" in
        --host=*)  HOST=${a#*=} ;;
        --dir=*)   DIR=${a#*=} ;;
        --to=*)    TO=${a#*=} ;;
        --netrc=*) NETRC=${a#*=} ;;
        --keep=*)  KEEP=${a#*=} ;;
        --stale=*) STALE=${a#*=} ;;
        -h|--help) usage ;;
        *) echo "Unknown argument: $a" >&2; usage ;;
    esac
done

if [ -z "$HOST" ] || [ -z "$TO" ]; then
    echo "No host or destination: write local.conf, or pass --host= and --to=." >&2
    echo >&2
    usage
fi

# Not configured yet is not a failure: this says so once a run, which is its
# own reminder, rather than mailing an error every day or exiting 0 in silence
# and leaving you believing in a mirror that was never set up.
if [ ! -f "$NETRC" ]; then
    echo "Not configured yet: $NETRC does not exist, so nothing was pulled."
    echo "It needs one line:  machine $HOST login <ftp-user> password <password>"
    echo "Then: chmod 600 $NETRC"
    exit 0
fi

case "$(ls -ld "$NETRC" | cut -c1-10)" in
    -rw-------) ;;
    *) echo "WARNING: $NETRC is readable by others; chmod 600 it." >&2 ;;
esac

mkdir -p "$TO"

URL="ftp://$HOST/${DIR:+$DIR/}"

# -l lists names only.  --ssl-reqd refuses to continue in plain text: without
# it curl would happily send the password unencrypted if the server did not
# offer TLS, which is the one thing that must not happen quietly.
if ! REMOTE=$(curl -sS --ssl-reqd --netrc-file "$NETRC" -l "$URL" 2>&1); then
    echo "Cannot list $URL" >&2
    echo "$REMOTE" >&2
    exit 1
fi

NAMES=$(printf '%s\n' "$REMOTE" \
      | grep -E '^esa-[0-9]{4}-[0-9]{2}-[0-9]{2}\.sql(\.gz)?$' \
      | sort || true)

if [ -z "$NAMES" ]; then
    echo "WARNING: $URL holds no dumps at all. Has the host's cron ever run?" >&2
    exit 3
fi

FETCHED=0
for n in $NAMES; do
    [ -f "$TO/$n" ] && continue

    if ! curl -sS --ssl-reqd --netrc-file "$NETRC" -o "$TO/$n.part" "$URL$n"; then
        echo "Failed to fetch $n" >&2
        rm -f "$TO/$n.part"
        exit 1
    fi

    # Verify before believing it.  An empty or truncated file that keeps the
    # right name is the worst possible outcome, because every later run then
    # skips it as already present.
    if [ ! -s "$TO/$n.part" ]; then
        echo "$n came back empty; not kept." >&2
        rm -f "$TO/$n.part"
        exit 1
    fi
    case "$n" in
        *.gz) if ! gzip -t "$TO/$n.part" 2>/dev/null; then
                  echo "$n failed its gzip check; not kept." >&2
                  rm -f "$TO/$n.part"
                  exit 1
              fi ;;
    esac

    mv "$TO/$n.part" "$TO/$n"
    chmod 600 "$TO/$n"
    FETCHED=$((FETCHED + 1))
done

NEWEST=$(printf '%s\n' "$NAMES" | tail -1)

# Rotate: the names are dated, so sorting by name is sorting by age.
HELD=$(ls -1 "$TO" | grep -E '^esa-.*\.sql(\.gz)?$' | sort || true)
COUNT=$(printf '%s\n' "$HELD" | grep -c . || true)
if [ "$COUNT" -gt "$KEEP" ]; then
    printf '%s\n' "$HELD" | sed -n "1,$((COUNT - KEEP))p" | while read -r old; do
        rm -f "$TO/$old"
    done
fi

if [ "$FETCHED" -gt 0 ]; then
    printf '%s: fetched %d, newest %s, %d held in %s\n' \
        "$(basename "$0")" "$FETCHED" "$NEWEST" \
        "$(ls -1 "$TO" | grep -cE '^esa-.*\.sql(\.gz)?$' || true)" "$TO"
fi

# The staleness check, last, so it is the exit status that survives.  GNU date
# is assumed; this script runs on the maintainer's own machine, never on the
# locked-down host.
WHEN=$(printf '%s' "$NEWEST" | sed -nE 's/^esa-([0-9]{4}-[0-9]{2}-[0-9]{2}).*/\1/p')
AGE=$(( ( $(date +%s) - $(date -d "$WHEN" +%s) ) / 86400 ))
if [ "$AGE" -gt "$STALE" ]; then
    echo "WARNING: the newest dump on $HOST is $NEWEST, $AGE days old." >&2
    echo "The host's backup cron may have stopped." >&2
    exit 3
fi

if [ "$FETCHED" -eq 0 ]; then
    echo "nothing new; newest is $NEWEST ($AGE day(s) old), $(printf '%s\n' "$HELD" | grep -c .) held"
fi
