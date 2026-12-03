#!/usr/bin/env bash
# Lands the named branches on master: fast-forward when possible, otherwise a merge
# commit. Stops at the first conflict after `git merge --abort`.
# Usage: merge.sh <branch-or-remote-ref>...

source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
cd "$REPO"

(( $# > 0 )) || die "name at least one branch"
[[ "$(git symbolic-ref --short -q HEAD)" == "$MAIN_BRANCH" ]] || die "the checkout is not on $MAIN_BRANCH"
[[ -z "$(git status --porcelain=v1)" ]] || die "the working tree is not clean"

before="$(git rev-parse HEAD)"
say "$MAIN_BRANCH before landing: $(git rev-parse --short "$before")"

for ref in "$@"; do
    git rev-parse -q --verify "$ref^{commit}" >/dev/null || die "unknown ref $ref"
    if git merge-base --is-ancestor "$ref" HEAD; then
        say "$ref is already in $MAIN_BRANCH"
    elif git merge-base --is-ancestor HEAD "$ref"; then
        say "fast-forward to $ref"
        act git merge --ff-only --quiet "$ref"
    else
        say "merge $ref"
        if [[ "$DRY_RUN" == 1 ]]; then
            if git merge-tree --write-tree HEAD "$ref" >/dev/null 2>&1; then
                say "  dry run: merges without conflicts"
            else
                say "  dry run: CONFLICTS"
            fi
            act git merge --no-ff --no-edit "$ref"
        elif ! git merge --no-ff --no-edit "$ref"; then
            git merge --abort
            die "conflict merging $ref; aborted it. $MAIN_BRANCH was $(git rev-parse --short "$before") before landing"
        fi
    fi
done

say "landed range: $(git rev-parse --short "$before")..$(git rev-parse --short HEAD)"
echo "SHIP_BEFORE=$before"
