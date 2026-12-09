#!/usr/bin/env bash
set -euo pipefail

source_dir="$(pwd -P)"
lab="$source_dir/.local-snapshot/phase-01/worktree"
test -f "$lab/.phase01-isolated"
test -f "$lab/.phase07-isolated"
test ! -e "$lab/.env"
test "$DB_HOST" = 127.0.0.1
test "$DB_DATABASE" = phase01_c0dec0dec0de
[[ "$DB_PORT" =~ ^[0-9]{1,5}$ ]]
command -v socat >/dev/null
test "$(id -u)" -ne 0

socket_dir="$(mktemp -d /tmp/upi-ci.XXXXXXXX)"
namespace="upi-ci-$(basename "$socket_dir")"
relay_pid=
namespace_pid=
cleanup() {
    if [[ -n "$namespace_pid" ]]; then kill "$namespace_pid" 2>/dev/null || true; fi
    if [[ -n "$relay_pid" ]]; then kill "$relay_pid" 2>/dev/null || true; fi
    sudo --non-interactive ip netns delete "$namespace" 2>/dev/null || true
    rm -f -- "$socket_dir/mysql.sock"
    rmdir -- "$socket_dir"
}
trap cleanup EXIT

# The namespace has loopback only. This socket can reach only this job's database service.
socat "UNIX-LISTEN:$socket_dir/mysql.sock,fork,mode=0600" "TCP4:127.0.0.1:$DB_PORT" &
relay_pid=$!
sudo --non-interactive ip netns add "$namespace"
sudo --non-interactive ip -n "$namespace" link set lo up
uid="$(id -u)"
gid="$(id -g)"
isolated() {
    sudo --non-interactive ip netns exec "$namespace" setpriv \
        --reuid "$uid" --regid "$gid" --clear-groups --no-new-privs \
        env "PATH=$PATH" "HOME=$HOME" "$@"
}
test "$(sudo --non-interactive ip -n "$namespace" -o link show | wc -l)" -eq 1
test -z "$(sudo --non-interactive ip -n "$namespace" route show)"
test -z "$(sudo --non-interactive ip -n "$namespace" -6 route show default)"
if isolated ip route get 192.0.2.1 >/dev/null 2>&1; then
    echo 'Refusing to run application tests with a routable external IPv4 address.' >&2
    exit 1
fi
if isolated ip -6 route get 2001:db8::1 >/dev/null 2>&1; then
    echo 'Refusing to run application tests with a routable external IPv6 address.' >&2
    exit 1
fi
for ((attempt=0; attempt<50; attempt++)); do
    if [[ -S "$socket_dir/mysql.sock" ]]; then break; fi
    sleep 0.1
done
test -S "$socket_dir/mysql.sock"
isolated socat "TCP4-LISTEN:$DB_PORT,bind=127.0.0.1,reuseaddr,fork" "UNIX-CONNECT:$socket_dir/mysql.sock" &
namespace_pid=$!

# Keep all application and fixture processes under the same no-egress namespace.
isolated env \
    "APP_ENV=$APP_ENV" "APP_DEBUG=$APP_DEBUG" "APP_URL=$APP_URL" "APP_KEY=$APP_KEY" \
    "DB_CONNECTION=$DB_CONNECTION" "DB_HOST=$DB_HOST" "DB_PORT=$DB_PORT" \
    "DB_DATABASE=$DB_DATABASE" "DB_USERNAME=$DB_USERNAME" "DB_PASSWORD=$DB_PASSWORD" \
    "QUEUE_CONNECTION=$QUEUE_CONNECTION" "CACHE_STORE=$CACHE_STORE" "SESSION_DRIVER=$SESSION_DRIVER" \
    "FILESYSTEM_DISK=$FILESYSTEM_DISK" "MAIL_MAILER=$MAIL_MAILER" \
    "PHASE3_DISPOSABLE_DB_CONFIRM=$PHASE3_DISPOSABLE_DB_CONFIRM" \
    bash -se -- "$source_dir" "$lab" <<'OFFLINE_TESTS'
set -euo pipefail
source_dir="$1"
lab="$2"
cd "$lab"
test "$(id -u)" -ne 0
grep -Eq '^NoNewPrivs:[[:space:]]+1$' /proc/self/status
grep -Eq '^CapEff:[[:space:]]+0+$' /proc/self/status
offline() {
    php -d allow_url_fopen=0 -d disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_create,socket_connect,gethostbyname,gethostbynamel,dns_get_record,exec,shell_exec,system,passthru,popen,mail "$@"
}
uname -sr
php --version | head -1
node --version
for ((attempt=0; attempt < 40; attempt++)); do
    if offline -r 'new PDO("mysql:host=127.0.0.1;port=".getenv("DB_PORT").";dbname=".getenv("DB_DATABASE"),getenv("DB_USERNAME"),getenv("DB_PASSWORD"));' >/dev/null 2>&1; then break; fi
    sleep 0.25
done
offline -r '$db = new PDO("mysql:host=127.0.0.1;port=".getenv("DB_PORT").";dbname=".getenv("DB_DATABASE"),getenv("DB_USERNAME"),getenv("DB_PASSWORD")); echo "Isolated database ", $db->query("SELECT VERSION()")->fetchColumn(), PHP_EOL;'
offline artisan view:cache
find storage/framework/views -type f -name '*.php' -print0 | xargs -0 -r -n1 php -l
offline artisan migrate --force --no-interaction
offline artisan migrate:rollback --step=3 --force --no-interaction
offline artisan migrate --force --no-interaction
offline "$source_dir/engineering/phase-01/tests/smoke.php" "$lab"
offline "$source_dir/engineering/phase-07/tests/run.php" "$lab" --phase7-only
offline "$source_dir/engineering/phase-01/tests/run.php" "$lab" --phase11 --mysql
offline "$source_dir/engineering/phase-01/tests/installer-hardening.php" "$lab"
for scenario in idempotency webhook rotation write-limit; do
    offline "$source_dir/engineering/phase-01.1/concurrency/$scenario.php" "$lab"
done
offline "$source_dir/engineering/phase-07/concurrency/payment-verification-race.php" "$lab"
offline "$source_dir/engineering/phase-01.1/tests/dependency-bounded.php" "$lab"
offline "$source_dir/engineering/phase-07/tests/benchmark-and-recovery.php" "$lab"
UPI_CANDIDATE_ROOT="$lab" node --test \
    "$source_dir/engineering/phase-01/tests/fixtures.test.mjs" \
    "$source_dir/engineering/phase-01.1/tests/dependency.test.mjs" \
    "$source_dir/engineering/phase-07/tests/dependency-lock.test.mjs"
OFFLINE_TESTS
