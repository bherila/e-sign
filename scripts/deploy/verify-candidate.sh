#!/usr/bin/env bash
#
# Candidate validation run by the shared deployment action on the host, after the
# candidate's migrations have run and before it is selected (`post-deploy-script`). A failure
# here leaves the previous release selected. It also provisions the agent OAuth signing keys
# on the first deploy that finds none (below).
#
#   verify-candidate.sh <candidate-path> <php> <stable-path>
#
# Provider identity cutover (docs/operations/provider-identity.md). Once the cutover is
# recorded, enforcement stays on whatever BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED says. A
# candidate whose configuration disagrees (the setting off, or the identity provider client
# incomplete) would answer every protected request and every sign-in with a 503, so it is
# stopped before selection instead. Passes while no cutover is recorded, which is every
# installation until an operator runs `record`.
set -euo pipefail

if [ "$#" -ne 3 ]; then
    echo "usage: verify-candidate.sh <candidate-path> <php> <stable-path>" >&2
    exit 2
fi

candidate_path=$1
php=$2
stable_path=$3

# The arguments are part of the shared action's host-hook contract (see quiesce.sh).
case $candidate_path in
    .deployments/e-sign-laravel/releases/*) ;;
    *) echo "::error::Unexpected eSign candidate path: $candidate_path" >&2; exit 2 ;;
esac
test -x "$php"
test "$stable_path" = e-sign-laravel

candidate_root=$(readlink -f "$HOME/$candidate_path")
test -n "$candidate_root" -a -f "$candidate_root/artisan"

cd "$candidate_root"
"$php" -d memory_limit=1G artisan bherila-auth:provider-identity-cutover check --no-ansi || {
    echo "::error::The candidate's configuration disagrees with the recorded provider identity cutover (docs/operations/provider-identity.md)." >&2
    exit 1
}
echo "Provider identity cutover check passed."

# Agent OAuth runs wherever its token signing keys exist (docs/operations/agent-oauth.md), and
# this installation keeps them as files in the shared storage/, which every release uses. The
# first deploy that finds neither the files nor the key variables in .env generates the pair
# once; no deploy ever replaces one. The config was cached before this hook, while the keys were
# missing, so it is cached again for the server to see them. An operator who took the keys away
# to keep agent OAuth off leaves storage/oauth-keys.off, and then nothing is generated.
if [ -e storage/oauth-keys.off ]; then
    echo "Agent OAuth kept off (storage/oauth-keys.off)."
    exit 0
elif [ -e storage/oauth-private.key ] || [ -e storage/oauth-public.key ]; then
    if [ ! -s storage/oauth-private.key ] || [ ! -s storage/oauth-public.key ]; then
        echo "::error::storage/ holds half an OAuth signing key pair; restore the other half or remove both (docs/operations/agent-oauth.md)." >&2
        exit 1
    fi
elif grep -qE '^PASSPORT_PRIVATE_KEY="?-----BEGIN' .env && grep -qE '^PASSPORT_PUBLIC_KEY="?-----BEGIN' .env; then
    :
else
    "$php" -d memory_limit=1G artisan passport:keys --no-interaction --no-ansi >/dev/null
    test -s storage/oauth-private.key -a -s storage/oauth-public.key
    "$php" -d memory_limit=1G artisan config:cache --no-ansi >/dev/null
    echo "Generated the OAuth signing key pair in the shared storage/."
fi
echo "OAuth signing keys present."
