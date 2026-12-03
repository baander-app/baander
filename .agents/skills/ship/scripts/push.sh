#!/usr/bin/env bash
# Pushes master to both remotes, then reads each remote's ref back and checks
# that it names the local commit. Never forces.

source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
cd "$REPO"

local_sha="$(git rev-parse "$MAIN_BRANCH")"
for r in "${REMOTES[@]}"; do
    say "push $MAIN_BRANCH to $r"
    act git push "$r" "$MAIN_BRANCH"
done

[[ "$DRY_RUN" == 1 ]] && { say "dry run: remote refs not checked"; exit 0; }

status=0
for r in "${REMOTES[@]}"; do
    remote_sha="$(git ls-remote "$r" "refs/heads/$MAIN_BRANCH" | cut -f1)"
    if [[ "$remote_sha" == "$local_sha" ]]; then
        say "$r/$MAIN_BRANCH = $local_sha"
    else
        say "MISMATCH: $r/$MAIN_BRANCH = ${remote_sha:-missing}, local = $local_sha"
        status=1
    fi
done
exit "$status"
