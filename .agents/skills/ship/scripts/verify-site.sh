#!/usr/bin/env bash
# Checks the live site: key pages answer 200, a manual page's source links name the
# expected commit, and the link-preview card points at the social card, which
# answers 200 as a PNG. Retries the revision check for up to two minutes, because
# the production alias moves a few seconds after the deploy command returns.
# Usage: verify-site.sh <commit-sha>

source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

sha="${1:?usage: verify-site.sh <commit-sha>}"
pages=(/ /features/ /docs/ /docs/developer-guide/ /bac/ /concepts/ /typography/ /design-system/ /sitemap.xml /robots.txt)
status=0

for p in "${pages[@]}"; do
    code="$(curl -sS -o /dev/null -w '%{http_code}' "$SITE_URL$p" || echo 000)"
    printf '    %-28s %s\n' "$p" "$code"
    [[ "$code" == 200 ]] || status=1
done

code="$(curl -sS -o /dev/null -w '%{http_code}' "$SITE_URL/ship-check-missing-page/" || echo 000)"
printf '    %-28s %s (expected 404)\n' /ship-check-missing-page/ "$code"
[[ "$code" == 404 ]] || status=1

served=""
for _ in $(seq 1 "${VERIFY_ATTEMPTS:-12}"); do
    served="$(curl -sS "$SITE_URL/docs/developer-guide/" | grep -o -E 'baander-app/baander/(tree|blob)/[0-9a-f]{40}' | head -1 | sed -E 's~.*/~~' || true)"
    [[ "$served" == "$sha" ]] && break
    [[ "${VERIFY_ATTEMPTS:-12}" == 1 ]] || sleep 10
done
if [[ "$served" == "$sha" ]]; then
    say "live revision: $sha"
else
    say "REVISION MISMATCH: live pages name ${served:-no revision}, expected $sha"
    status=1
fi

card="$(curl -sS "$SITE_URL/" | grep -o -E 'og:image" content="[^"]+"' | sed -E 's/.*content="([^"]+)"/\1/' || true)"
if [[ "$card" == "$SOCIAL_CARD" ]]; then
    say "og:image: $card"
else
    say "OG:IMAGE MISMATCH: ${card:-missing}, expected $SOCIAL_CARD"
    status=1
fi
type="$(curl -sS -o /dev/null -w '%{http_code} %{content_type}' "$SOCIAL_CARD" || echo 000)"
say "social card: $type"
[[ "$type" == "200 image/png"* ]] || status=1

exit "$status"
