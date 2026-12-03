#!/usr/bin/env bash
# Builds the public website from HEAD and publishes it to Vercel production as a
# prebuilt deployment. The build replaces var/website, so the Vercel link is
# recreated before each deploy. Runs verify-site.sh afterwards.
# Usage: deploy-site.sh [--skip-build]

source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
cd "$REPO"

dirty_site="$(git status --porcelain=v1 | cut -c4- | grep -E "$SITE_PATHS_RE" || true)"
[[ -z "$dirty_site" ]] || die "uncommitted website sources; the build must come from a commit:
$dirty_site"

sha="$(git rev-parse HEAD)"
site="$REPO/ui/site"
out="$REPO/var/website"

if [[ "${1:-}" != --skip-build ]]; then
    gate website-build make -C "$REPO" website-build || die "website build failed"
fi

vercel() { (cd "$site" && corepack yarn vercel "$@"); }

say "link $out to $VERCEL_SCOPE/$VERCEL_PROJECT"
act vercel link --cwd "$out" --scope "$VERCEL_SCOPE" --project "$VERCEL_PROJECT" --yes

say "deploy $(git rev-parse --short "$sha") to production"
if [[ "$DRY_RUN" == 1 ]]; then
    act vercel deploy --cwd "$out" --prebuilt --prod --yes
    VERIFY_ATTEMPTS=1 "$(dirname "${BASH_SOURCE[0]}")/verify-site.sh" "$sha" || say "dry run: the live site does not serve $sha yet, as expected before a deploy"
    exit 0
fi
mkdir -p "$SHIP_LOG_DIR"
vercel deploy --cwd "$out" --prebuilt --prod --yes 2>&1 | tee "$SHIP_LOG_DIR/vercel-deploy.log"
deployment="$(grep -o -E 'https://[a-z0-9-]+\.vercel\.app' "$SHIP_LOG_DIR/vercel-deploy.log" | tail -1 || true)"
say "deployment: ${deployment:-unknown (see $SHIP_LOG_DIR/vercel-deploy.log)}"
echo "SHIP_DEPLOYMENT=$deployment"

"$(dirname "${BASH_SOURCE[0]}")/verify-site.sh" "$sha"
