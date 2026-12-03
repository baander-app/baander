#!/usr/bin/env bash
# Preflight: checkout state, fetched remotes, branches not yet in master, worktrees.
# Exits 1 when the working tree is not clean or the checkout is not on master.
# Read-only apart from `git fetch`.

source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
cd "$REPO"

status=0

say "repository: $REPO"
branch="$(git symbolic-ref --short -q HEAD || echo DETACHED)"
if [[ "$branch" != "$MAIN_BRANCH" ]]; then
    say "FAIL: the checkout is on '$branch', not $MAIN_BRANCH; do not switch it, another session may own it"
    status=1
fi

dirty="$(git status --porcelain=v1)"
if [[ -n "$dirty" ]]; then
    say "FAIL: the working tree is not clean ($(wc -l <<<"$dirty") paths):"
    sed 's/^/    /' <<<"$dirty"
    status=1
else
    say "working tree: clean"
fi

for r in "${REMOTES[@]}"; do
    git fetch --prune --quiet "$r" || { say "FAIL: cannot fetch $r"; status=1; }
done

echo
say "$MAIN_BRANCH against the remotes:"
for r in "${REMOTES[@]}"; do
    if git rev-parse -q --verify "$r/$MAIN_BRANCH" >/dev/null; then
        read -r behind ahead < <(git rev-list --left-right --count "$r/$MAIN_BRANCH...$MAIN_BRANCH")
        printf '    %-16s %s  local ahead %s, behind %s\n' "$r" "$(git rev-parse --short "$r/$MAIN_BRANCH")" "$ahead" "$behind"
        [[ "$behind" == 0 ]] || { say "FAIL: local $MAIN_BRANCH is behind $r/$MAIN_BRANCH"; status=1; }
    fi
done

echo
say "branches with commits not in $MAIN_BRANCH (candidates to land):"
found=0
while read -r ref; do
    name="${ref#refs/heads/}"; name="${name#refs/remotes/}"
    [[ "$name" == "$MAIN_BRANCH" || "$name" == */"$MAIN_BRANCH" || "$name" == */HEAD ]] && continue
    ahead="$(git rev-list --count "$MAIN_BRANCH..$ref")"
    [[ "$ahead" == 0 ]] && continue
    behind="$(git rev-list --count "$ref..$MAIN_BRANCH")"
    if git merge-base --is-ancestor "$MAIN_BRANCH" "$ref"; then mode=fast-forward; else mode=merge; fi
    printf '    %-48s +%-4s -%-5s %-12s %s\n' "$name" "$ahead" "$behind" "$mode" \
        "$(git log -1 --format='%cd %s' --date=format-local:'%Y-%m-%d' "$ref" | cut -c1-70)"
    found=1
done < <(git for-each-ref --format='%(refname)' refs/heads refs/remotes/origin)
[[ "$found" == 1 ]] || echo "    (none)"

echo
say "worktrees:"
git worktree list | sed 's/^/    /'

exit "$status"
