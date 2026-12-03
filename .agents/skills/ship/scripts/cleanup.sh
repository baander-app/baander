#!/usr/bin/env bash
# Cleanup in two steps. `list` only reads and prints numbered candidates; nothing
# is removed until the user picks items and the agent calls `remove`.
# Usage:
#   cleanup.sh list
#   cleanup.sh remove branch <name>          local branch merged into master
#   cleanup.sh remove remote-branch <remote> <name>
#   cleanup.sh remove worktree <path>        worktree whose branch is merged
#   cleanup.sh remove container <id>
#   cleanup.sh remove volume <name>

source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
cd "$REPO"

list() {
    say "local branches merged into $MAIN_BRANCH:"
    git branch --merged "$MAIN_BRANCH" --format='%(refname:short)' | grep -v -x "$MAIN_BRANCH" | sed 's/^/    branch /' || echo "    (none)"

    for r in "${REMOTES[@]}"; do
        say "branches on $r merged into $MAIN_BRANCH:"
        git branch -r --merged "$MAIN_BRANCH" --format='%(refname:short)' \
            | grep "^$r/" | grep -v -E "^$r/($MAIN_BRANCH|HEAD)$" | sed "s~^$r/~    remote-branch $r ~" || echo "    (none)"
    done

    say "worktrees whose branch is merged into $MAIN_BRANCH:"
    local path="" br="" any=0
    while read -r key value; do
        case "$key" in
            worktree) path="$value"; br="" ;;
            branch) br="${value#refs/heads/}" ;;
            "")
                if [[ -n "$path" && "$path" != "$REPO" && -n "$br" ]] && git merge-base --is-ancestor "$br" "$MAIN_BRANCH"; then
                    local dirty; dirty="$(git -C "$path" status --porcelain=v1 2>/dev/null | wc -l)"
                    echo "    worktree $path  ($br, $dirty uncommitted paths)"; any=1
                fi
                path="" ;;
        esac
    done < <(git worktree list --porcelain; echo)
    [[ "$any" == 1 ]] || echo "    (none)"

    if command -v docker >/dev/null && docker info >/dev/null 2>&1; then
        say "stopped containers:"
        docker ps -a --filter status=exited --filter status=created --filter status=dead \
            --format '    container {{.ID}}  {{.Names}}  {{.Status}}  {{.Image}}' | grep . || echo "    (none)"
        say "volumes no container uses:"
        docker volume ls --filter dangling=true --format '    volume {{.Name}}' | grep . || echo "    (none)"
    else
        say "docker is not reachable; containers and volumes not listed"
    fi

    say "this worktree's preview (data is kept unless the user asks):"
    make -C "$REPO" --no-print-directory preview-status 2>&1 | sed 's/^/    /' || true
}

remove() {
    local kind="${1:?kind}"; shift
    case "$kind" in
        branch)
            git merge-base --is-ancestor "$1" "$MAIN_BRANCH" || die "$1 is not merged into $MAIN_BRANCH"
            act git branch -d "$1" ;;
        remote-branch)
            git merge-base --is-ancestor "$1/$2" "$MAIN_BRANCH" || die "$1/$2 is not merged into $MAIN_BRANCH"
            act git push "$1" --delete "$2" ;;
        worktree)
            [[ "$1" != "$REPO" ]] || die "refusing to remove the main checkout"
            act git worktree remove "$1" ;;
        container) act docker rm "$1" ;;
        volume) act docker volume rm "$1" ;;
        *) die "unknown kind $kind" ;;
    esac
}

case "${1:-}" in
    list) list ;;
    remove) shift; remove "$@" ;;
    *) die "usage: cleanup.sh list | remove <kind> <args>" ;;
esac
