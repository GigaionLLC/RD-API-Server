#!/usr/bin/env bash
#
# First and last RustDesk release that knows each client option key.
#
# Usage:
#   scripts/rustdesk-key-history.sh <rustdesk-checkout> <hbb-common-checkout> [keys-file]
#
# `config/client_options.php` records which RustDesk release introduced every key it lists
# (`min_client`), and `config/strategy_options.php` records the release that removed the keys in
# its `removed` map (`removed_in`). Both are claims about the client's history, and the only way
# to keep them honest is to ask the client's own git history. This script does that: for every
# tag from 1.2.0 to 1.5.5 it greps the tree for the key as an option name, and prints
#
#   key<TAB>first_tag<TAB>last_tag
#
# where `first_tag` is `<=1.2.0` when the oldest searched tag already has the key, `last_tag` is
# the newest tag that still has it, and both are `-` for a key no searched tag contains.
#
#   scripts/rustdesk-key-history.sh ../rustdesk ../hbb_common \
#     > tests/Fixtures/rustdesk/key-history-1.5.5.tsv
#
# The committed fixture is what `tests/Feature/ClientOptionCatalogTest.php` compares every
# `min_client` against (docs/modernization/18-client-option-apply-routes.md §6). Re-run it when a
# new RustDesk release lands, before bumping KEY_HISTORY_LAST_TAG.
#
# Why two checkouts: from RustDesk 1.3.7 on, `libs/hbb_common` is a git submodule, so the key
# constants it holds (`config.rs`, `password_security.rs`, `webrtc.rs`, ...) are not in the main
# tree. Blobless clones (`--filter=blob:none`) are fine: git fetches the blobs it needs on demand.
#
# The keys default to every key of `config/client_options.php` plus every key of the `removed` map
# in `config/strategy_options.php`; pass a one-key-per-line file as the third argument to override.
# Set KEY_HISTORY_FIRST_TAG / KEY_HISTORY_LAST_TAG to search another range.
#
# Node/Composer are not needed. Requirements: bash, git, php (>= 8.1) and coreutils.

set -euo pipefail

FIRST_TAG=${KEY_HISTORY_FIRST_TAG:-1.2.0}
LAST_TAG=${KEY_HISTORY_LAST_TAG:-1.5.5}

# Tree paths searched in the RustDesk checkout: the Rust core, the Flutter client/admin UI, and
# `libs` (which carries hbb_common itself on the releases before it became a submodule).
MAIN_PATHS=(src flutter/lib libs)

# Tree path searched inside the hbb_common submodule checkout.
HBB_PATHS=(src)

usage() {
    cat >&2 <<'EOF'
usage: scripts/rustdesk-key-history.sh <rustdesk-checkout> <hbb-common-checkout> [keys-file]

Prints key<TAB>first_tag<TAB>last_tag for every client option key, from the RustDesk git history.
The keys default to config/client_options.php plus the `removed` map of
config/strategy_options.php; pass a file of keys, one per line, to override.
Environment: KEY_HISTORY_FIRST_TAG (default 1.2.0), KEY_HISTORY_LAST_TAG (default 1.5.5).
EOF
}

die() {
    printf 'rustdesk-key-history: %s\n' "$1" >&2
    exit "${2:-1}"
}

git_rd() {
    git -c safe.directory="$RUSTDESK" -C "$RUSTDESK" "$@"
}

git_hbb() {
    git -c safe.directory="$HBB_COMMON" -C "$HBB_COMMON" "$@"
}

# One tag: grep the RustDesk tree for the paths it actually has (a missing pathspec fails the
# whole call), then, when `libs/hbb_common` is a submodule there, grep that submodule's own
# history at the recorded commit.
grep_tag() {
    local tag=$1
    local paths=()

    mapfile -t paths < <(git_rd ls-tree --name-only "$tag" -- "${MAIN_PATHS[@]}")
    if [ "${#paths[@]}" -gt 0 ]; then
        grep_at "$RUSTDESK" "$tag" "$tmp/matches" "$tag" "${paths[@]}"
    fi

    local submodule
    submodule=$(git_rd ls-tree "$tag" -- libs/hbb_common | awk '$1 == "160000" { print $3 }')
    if [ -n "$submodule" ]; then
        grep_at "$HBB_COMMON" "$submodule" "$tmp/matches_hbb" "$tag (hbb_common $submodule)" "${HBB_PATHS[@]}"
    fi
}

# `git grep` exits 1 when nothing matched; that is an answer, not a failure.
grep_at() {
    local checkout=$1
    local revision=$2
    local out=$3
    local reported=$4
    shift 4

    : > "$out"
    local status=0
    git -c safe.directory="$checkout" -C "$checkout" -c grep.lineNumber=false \
        grep -F -o "${patterns[@]}" "$revision" -- "$@" > "$out" 2>/dev/null || status=$?
    [ "$status" -eq 0 ] || [ "$status" -eq 1 ] || die "git grep failed at $reported (exit $status)"
}

if [ "$#" -lt 2 ] || [ "$#" -gt 3 ]; then
    usage
    exit 2
fi

RUSTDESK=$1
HBB_COMMON=$2
KEYS_FILE=${3:-}

[ -d "$RUSTDESK/.git" ] || [ -f "$RUSTDESK/.git" ] || die "not a git checkout: $RUSTDESK"
[ -d "$HBB_COMMON/.git" ] || [ -f "$HBB_COMMON/.git" ] || die "not a git checkout: $HBB_COMMON"

# ---------------------------------------------------------------------------------------------
# The key list: the catalog's keys, then the keys the strategy catalog records as removed.
# ---------------------------------------------------------------------------------------------
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

if [ -n "$KEYS_FILE" ]; then
    [ -f "$KEYS_FILE" ] || die "no such keys file: $KEYS_FILE"
    cp "$KEYS_FILE" "$tmp/keys"
else
    repo_root=$(cd "$(dirname "$0")/.." && pwd)
    php -r '
        $catalog = require $argv[1];
        $strategy = require $argv[2];
        foreach (array_keys($catalog["options"] ?? []) as $key) {
            echo $key, "\n";
        }
        foreach (array_keys($strategy["removed"] ?? []) as $key) {
            echo $key, "\n";
        }
    ' "$repo_root/config/client_options.php" "$repo_root/config/strategy_options.php" > "$tmp/keys" \
        || die "cannot read the key catalogs under $repo_root"
fi

grep -q '[^[:space:]]' "$tmp/keys" || die "the key list is empty"

# A key is an option name, so it is grepped as a quoted string. Rust keys are double quoted; Dart
# string literals may be single quoted, so both spellings are searched.
patterns=()
while IFS= read -r key; do
    [ -n "$key" ] || continue
    patterns+=(-e "\"$key\"" -e "'$key'")
done < "$tmp/keys"

# ---------------------------------------------------------------------------------------------
# The tags, in version order, sliced to [FIRST_TAG, LAST_TAG]. Only plain X.Y.Z releases are
# searched: `1.2.3-1` is a hotfix tag, not a client version anyone reads in the editor.
# ---------------------------------------------------------------------------------------------
git_rd tag --list '1.[2-5]*' | grep -E '^1\.[2-5]\.[0-9]+$' | sort -V > "$tmp/tags.all" || true
[ -s "$tmp/tags.all" ] || die "no 1.2.0..1.5.5 release tags in $RUSTDESK"

awk -v first="$FIRST_TAG" -v last="$LAST_TAG" '
    { tags[NR] = $0 }
    END {
        started = 0
        for (i = 1; i <= NR; i++) {
            if (tags[i] == first) { started = 1 }
            if (!started) { continue }
            print tags[i]
            if (tags[i] == last) { exit }
        }
        if (!started) { exit 1 }
    }
' "$tmp/tags.all" > "$tmp/tags" || die "tags $FIRST_TAG and $LAST_TAG are not both present in $RUSTDESK"

mapfile -t tags < "$tmp/tags"
[ "${#tags[@]}" -gt 0 ] || die "the tag range $FIRST_TAG..$LAST_TAG is empty"

: > "$tmp/hits"

tag_index=0
for tag in "${tags[@]}"; do
    tag_index=$((tag_index + 1))

    : > "$tmp/matches"
    : > "$tmp/matches_hbb"
    grep_tag "$tag"

    cut -d: -f3- "$tmp/matches" | tr -d "\"'" | awk -v i="$tag_index" 'length($0) { print i "\t" $0 }' >> "$tmp/hits"
    cut -d: -f3- "$tmp/matches_hbb" | tr -d "\"'" | awk -v i="$tag_index" 'length($0) { print i "\t" $0 }' >> "$tmp/hits"
done

# ---------------------------------------------------------------------------------------------
# Attribute every key to its earliest and latest tag (`$tmp/span`: key, first index, last index),
# then print the key list in input order.
# ---------------------------------------------------------------------------------------------
span="$tmp/span"
awk -F'\t' '
    {
        if (!($2 in low) || $1 + 0 < low[$2] + 0) { low[$2] = $1 }
        if (!($2 in high) || $1 + 0 > high[$2] + 0) { high[$2] = $1 }
    }
    END { for (key in low) { print key "\t" low[key] "\t" high[key] } }
' "$tmp/hits" > "$span"

printf '# rustdesk-key-history key<TAB>first_tag<TAB>last_tag; searched %s..%s (%d tags); <=%s means the key is already there\n' \
    "$FIRST_TAG" "$LAST_TAG" "${#tags[@]}" "$FIRST_TAG"

awk -F'\t' -v first="$FIRST_TAG" -v tags_file="$tmp/tags" -v keys_file="$tmp/keys" '
    BEGIN {
        while ((getline line < tags_file) > 0) { tag[++n] = line }
        while ((getline line < keys_file) > 0) { keys[++k] = line }
    }
    { low[$1] = $2; high[$1] = $3 }
    END {
        for (i = 1; i <= k; i++) {
            key = keys[i]
            if (key == "") { continue }
            if (!(key in low)) { print key "\t-\t-"; continue }
            first_label = (low[key] + 0 == 1) ? "<=" first : tag[low[key] + 0]
            last_label = (high[key] + 0 == 0) ? "-" : tag[high[key] + 0]
            print key "\t" first_label "\t" last_label
        }
    }
' "$span"
