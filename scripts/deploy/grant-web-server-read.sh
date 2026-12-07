#!/usr/bin/env bash
# The shared deploy action's post-activate-script (.github/workflows/deploy.yml).
#
# On the Linux host the web server runs as its own user and reaches this account's files only
# through POSIX ACLs: traversal of the application directory and read access to public/. An
# atomic activation renames a freshly uploaded release into the stable path, and that release
# carries none of those ACLs, so until they are granted the web server cannot stat
# public/index.php or any built asset and every request fails.
#
# Runs after selection, while the release is still in maintenance. Grants the web server
# traversal (not listing) of the stable directory and read access to public/, and nothing else.
# Refuses a public/ symlink that leads outside public/, so private storage is never exposed.
#
#   grant-web-server-read.sh <stable-path> <php> <candidate-path>
#
# The stable path is the deploy directory, relative to the account home.
set -euo pipefail

if [ "$#" -ne 3 ]; then
    echo "usage: grant-web-server-read.sh <stable-path> <php> <candidate-path>" >&2
    exit 2
fi

stable_path=$1
web_user=${DEPLOY_WEB_SERVER_USER:-nginx}

case $stable_path in '' | .* | */* | *[!A-Za-z0-9._-]*) echo "::error::Unsafe stable path '$stable_path'." >&2; exit 2 ;; esac
case $web_user in '' | -* | *[!A-Za-z0-9._-]*) echo "::error::Unsafe web server user." >&2; exit 2 ;; esac

root="$HOME/$stable_path"
public="$root/public"
[ -d "$root" ] && [ ! -L "$root" ] || { echo "::error::The stable path is not a real directory." >&2; exit 1; }
[ -d "$public" ] && [ ! -L "$public" ] || { echo "::error::public/ is not a real directory." >&2; exit 1; }
[ -f "$public/index.php" ] || { echo "::error::public/index.php is missing." >&2; exit 1; }
public_real=$(readlink -f -- "$public")

# Check every symlink before granting anything, so a refused tree is never half opened.
while IFS= read -r -d '' link; do
    target=$(readlink -f -- "$link" || true)
    case $target in
        "$public_real"/*) ;;
        *) echo "::error::A public/ symlink leads outside public/; refusing to expose it." >&2; exit 1 ;;
    esac
done < <(find "$public" -type l -print0)

setfacl -m "u:$web_user:--x" "$root"
find "$public" -type d -exec setfacl -m "u:$web_user:r-x,d:u:$web_user:r-x,d:m::r-x" {} +
find "$public" -type f -exec setfacl -m "u:$web_user:r--" {} +
echo "Granted the web server traversal of the stable directory and read access to public/."
