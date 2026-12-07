#!/usr/bin/env bash
# scripts/deploy/grant-web-server-read.sh against a fake setfacl: a renamed-in release gets the
# web server's traversal of the stable directory and read access to every directory and file
# under public/, and nothing outside it; a public/ symlink leading elsewhere is refused before
# any grant, and unsafe arguments are refused before anything runs.
set -euo pipefail

repository=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
script="$repository/scripts/deploy/grant-web-server-read.sh"
temporary=$(cd "$(mktemp -d)" && pwd -P)
trap 'rm -rf "$temporary"' EXIT

fail() {
    echo "FAIL: $*" >&2
    exit 1
}

bin="$temporary/bin"
mkdir -p "$bin"
cat >"$bin/setfacl" <<'SETFACL'
#!/usr/bin/env bash
for path in "${@:3}"; do printf '%s %s %s\n' "$1" "$2" "$path" >>"$FAKE_SETFACL_LOG"; done
SETFACL
chmod +x "$bin/setfacl"
export FAKE_SETFACL_LOG="$temporary/setfacl.log"

home="$temporary/home"
deploy_dir=example-laravel
root="$home/$deploy_dir"
mkdir -p "$root/public/build/assets" "$root/storage/app/private" "$root/.deployments"
touch "$root/public/index.php" "$root/public/build/assets/app.js" "$root/storage/app/private/secret" "$root/.env"
ln -s build/assets "$root/public/assets-link"

grant() {
    : >"$FAKE_SETFACL_LOG"
    HOME="$home" PATH="$bin:$PATH" bash "$script" "$@"
}

grant "$deploy_dir" /usr/bin/php .deployments/$deploy_dir/releases/r1 >/dev/null || fail 'a release was not granted'
grep -qxF -- "-m u:nginx:--x $root" "$FAKE_SETFACL_LOG" || fail 'the stable directory was not made traversable'
for directory in public public/build public/build/assets; do
    grep -qxF -- "-m u:nginx:r-x,d:u:nginx:r-x,d:m::r-x $root/$directory" "$FAKE_SETFACL_LOG" \
        || fail "$directory was not made readable with a default ACL"
done
for file in public/index.php public/build/assets/app.js; do
    grep -qxF -- "-m u:nginx:r-- $root/$file" "$FAKE_SETFACL_LOG" || fail "$file was not made readable"
done
if grep -E " $root/(storage|\.env|\.deployments)" "$FAKE_SETFACL_LOG"; then fail 'something outside public/ was opened'; fi
if grep -F -- "--x $root/public" "$FAKE_SETFACL_LOG"; then fail 'public/ got traversal only'; fi
[ "$(grep -c -- '--x' "$FAKE_SETFACL_LOG")" -eq 1 ] || fail 'only the stable directory gets traversal'
echo "a renamed-in release gets traversal of the stable directory and read access to public/ only"

DEPLOY_WEB_SERVER_USER=www-data grant "$deploy_dir" /usr/bin/php x >/dev/null || fail 'another web server user was refused'
grep -qxF -- "-m u:www-data:--x $root" "$FAKE_SETFACL_LOG" || fail 'the web server user override was ignored'
echo "the web server user can be overridden"

ln -s ../storage/app/private "$root/public/leak"
if grant "$deploy_dir" /usr/bin/php x 2>/dev/null; then fail 'a symlink to private storage was followed'; fi
[ ! -s "$FAKE_SETFACL_LOG" ] || fail 'ACLs were granted before the escaping symlink was refused'
rm "$root/public/leak"
ln -s /etc "$root/public/leak"
if grant "$deploy_dir" /usr/bin/php x 2>/dev/null; then fail 'a symlink outside the account was followed'; fi
[ ! -s "$FAKE_SETFACL_LOG" ] || fail 'ACLs were granted before the absolute escaping symlink was refused'
rm "$root/public/leak"
echo "a public/ symlink leading outside public/ is refused before any grant"

for unsafe in '' . .. ../x a/b '-x' 'a b'; do
    if grant "$unsafe" /usr/bin/php x 2>/dev/null; then fail "unsafe stable path '$unsafe' was accepted"; fi
done
if DEPLOY_WEB_SERVER_USER='-x' grant "$deploy_dir" /usr/bin/php x 2>/dev/null; then fail 'an unsafe web server user was accepted'; fi
if grant "$deploy_dir" /usr/bin/php 2>/dev/null; then fail 'a missing argument was accepted'; fi
[ ! -s "$FAKE_SETFACL_LOG" ] || fail 'ACLs were granted for refused arguments'
mv "$root/public/index.php" "$root/public/index.php.off"
if grant "$deploy_dir" /usr/bin/php x 2>/dev/null; then fail 'a release without public/index.php was accepted'; fi
mv "$root/public/index.php.off" "$root/public/index.php"
echo "unsafe arguments and incomplete releases are refused before anything runs"

echo "grant-web-server-read.sh checks passed"
