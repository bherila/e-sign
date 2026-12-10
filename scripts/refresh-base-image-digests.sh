#!/usr/bin/env bash
#
# Print what a deliberate refresh of the image's pinned inputs would change (issue #37). Changes
# nothing.
#
#   1. The current multi-arch index digest of every base image tag in .docker/Dockerfile, and of
#      every third-party image the Compose files name, beside the pinned `tag@sha256:…`, and when
#      each current image was built. A Compose image is refreshed on its own schedule; only the
#      Dockerfile's `php` base moves together with the snapshot.
#   2. The Debian snapshot the apt layer installs from (`ARG DEBIAN_SNAPSHOT`), beside a
#      suggested new one.
#
# Move the two together, in one reviewed commit. The snapshot must not predate the base image it
# installs onto: apt would then have to downgrade libraries the base already carries, and the
# build fails. Today's date is always safe, because snapshot.debian.org serves the newest snapshot
# taken at or before any timestamp it is given.
#
# Usage: scripts/refresh-base-image-digests.sh
set -euo pipefail

cd "$(dirname "$0")/.."

dockerfile=.docker/Dockerfile
compose_files=(docker-compose.yml docker-compose.prod.example.yml tests/EndToEnd/compose/docker-compose.yml)

{
    grep -oE '^FROM( --platform=[^ ]+)? [^ ]+' "$dockerfile" | awk '{print $NF}' | grep -v '^base$'
    # A `${…}` image is the operator's own (or the one CI just built), not a third-party pin.
    sed -nE 's/^[[:space:]]*image:[[:space:]]*["'"'"']?([^"'"'"'[:space:]#]+).*/\1/p' "${compose_files[@]}" | grep -vF '${' || true
} | sort -u |
while read -r ref; do
    image="${ref%@*}"
    name="${image%:*}"
    tag="${image##*:}"
    case "$name" in */*) repo="$name" ;; *) repo="library/$name" ;; esac

    token=$(curl -fsS "https://auth.docker.io/token?service=registry.docker.io&scope=repository:${repo}:pull" |
        sed -E 's/.*"token":"([^"]+)".*/\1/')
    accept='application/vnd.oci.image.index.v1+json,application/vnd.docker.distribution.manifest.list.v2+json'
    digest=$(curl -fsSI -H "Authorization: Bearer ${token}" -H "Accept: ${accept}" \
        "https://registry-1.docker.io/v2/${repo}/manifests/${tag}" |
        tr -d '\r' | awk -F': ' 'tolower($1) == "docker-content-digest" {print $2}')
    # Official images annotate each platform manifest with its build time; others may not.
    created=$(curl -fsS -H "Authorization: Bearer ${token}" -H "Accept: ${accept}" \
        "https://registry-1.docker.io/v2/${repo}/manifests/${tag}" |
        grep -oE '"org\.opencontainers\.image\.created": *"[^"]+"' | head -1 | sed -E 's/.*"([^"]+)"$/\1/' || true)

    current="${ref#*@}"
    [ "$current" = "$ref" ] && current="(unpinned)"
    printf '%-28s pinned %s\n%-28s latest %s (built %s)\n' "$image" "$current" "" "$digest" "${created:-unknown}"
done

pinned=$(sed -nE 's/^ARG DEBIAN_SNAPSHOT=([0-9]{8}T[0-9]{6}Z)$/\1/p' "$dockerfile")
printf '\n%-28s pinned %s\n%-28s latest %s (any time after the php base was built)\n' \
    "Debian snapshot" "${pinned:-(unpinned)}" "" "$(date -u +%Y%m%dT000000Z)"
