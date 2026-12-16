#!/bin/bash
# Virtual test setup driver (FSD §17.1). Same commands locally and in CI.
#
#   testing/run.sh up [--parallel N]          build and start the stack (N stacks)
#   testing/run.sh test <project> [--parallel N] [args…]
#                                             run a Playwright project against it
#                                             (integration | e2e | characterisation),
#                                             extra args go to `playwright test`;
#                                             --parallel N: N stacks, one worker each
#   testing/run.sh collect                    copy stack evidence to test-results/stack[-k]
#   testing/run.sh down                       stop every stack and delete its volumes
#
# Environment: SETUP_DIR (photobooth-setup checkout, default ../photobooth-setup
# next to this fork), SIM_TIME_SCALE (default 0.1), BOOTH_VIDEO (on|off; default
# off, also in CI (owner 2026-12-15: never used; recording every browser starves
# the booth's timers on a small machine); traces and screenshots are always kept), TEST_PARALLEL (default
# for --parallel, 1), TEST_PROJECT (compose project and image prefix, default
# booth-test; stack k > 1 is <TEST_PROJECT>-k), TEST_PORT_BASE (host ports of
# stack k start at base + 10·(k-1), default 18080), TEST_PREBUILT (services whose
# images CI already built with its layer cache, e.g. "cups-base photobooth").
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
root=$(dirname "$here")
export SETUP_DIR=${SETUP_DIR:-$(cd "$root/.." && pwd)/photobooth-setup}
[ -d "$SETUP_DIR/cups" ] || { echo "photobooth-setup not found at $SETUP_DIR (set SETUP_DIR)" >&2; exit 2; }
export TESTING_DIR=$here
export BOOTH_VIDEO=${BOOTH_VIDEO:-off}
# BOOTH_REF: build Photobooth from this commit/ref instead of the working tree
# (e.g. upstream refs for §17.5). Cloned into test-results/src (ignored).
if [ -n "${BOOTH_REF:-}" ]; then
    src=$root/test-results/src-$(echo "$BOOTH_REF" | tr -c 'A-Za-z0-9._\n-' '_')
    if [ ! -d "$src/.git" ]; then
        git clone -q --no-checkout "$root" "$src"
    fi
    git -C "$src" checkout -q --detach "$BOOTH_REF"
    export BOOTH_SRC=$src
else
    export BOOTH_SRC=$root
fi
RUN_UID=$(id -u)
RUN_GID=$(id -g)
export RUN_UID RUN_GID
export DOCKER_BUILDKIT=1
project=${TEST_PROJECT:-booth-test}
export TEST_IMAGE_PREFIX=$project
port_base=${TEST_PORT_BASE:-${TEST_PHOTOBOOTH_PORT:-18080}}
export TEST_PORT_BASE=$port_base
stacks=${TEST_PARALLEL:-1}

# Stack k (1-based): its compose project and host ports.
stack_project() { if [ "$1" = 1 ]; then echo "$project"; else echo "$project-$1"; fi; }
compose_k() {
    local k=$1 p
    shift
    p=$((port_base + 10 * (k - 1)))
    local files=(-f "$here/compose.yaml")
    [ "$stacks" -gt 1 ] && files+=(-f "$here/compose.parallel.yaml")
    TEST_PHOTOBOOTH_PORT=$p TEST_GALLERY_PORT=$((p + 1)) TEST_CAMERA_PORT=$((p + 2)) \
        TEST_SIM_PORT=$((p + 3)) TEST_MAIL_PORT=$((p + 4)) TEST_WEBDAV_PORT=$((p + 5)) TEST_WEBDAV_SLOW_PORT=$((p + 6)) \
        docker compose -p "$(stack_project "$k")" "${files[@]}" "$@"
}
compose() { compose_k 1 "$@"; }
prebuilt() { [[ " ${TEST_PREBUILT:-} " == *" $1 "* ]]; }

build() {
    prebuilt cups-base || compose --profile base build cups-base
    local services=() s
    for s in cups dummy-dslr web-ftp mail-sink webdav photobooth; do
        prebuilt "$s" || services+=("$s")
    done
    [ ${#services[@]} -eq 0 ] || compose build "${services[@]}"
}

up() {
    build
    # Every stack uses the images just built (compose.yaml names them), none
    # builds its own. Started side by side; each waits for its health checks.
    local k pids=() rc=0
    for k in $(seq 1 "$stacks"); do
        compose_k "$k" up -d --wait --no-build cups dummy-dslr web-ftp mail-sink webdav photobooth &
        pids+=($!)
    done
    for k in "${pids[@]}"; do wait "$k" || rc=1; done
    [ $rc = 0 ] || { echo "a stack did not come up" >&2; return 1; }
    for k in $(seq 1 "$stacks"); do
        echo "stack $k up: booth http://localhost:$((port_base + 10 * (k - 1)))"
    done
}

collect_k() {
    local k=$1 out=$root/test-results/stack
    [ "$k" = 1 ] || out=$out-$k
    rm -rf "$out" && mkdir -p "$out"
    c() { compose_k "$k" "$@"; }
    c logs --no-color > "$out/compose.log" 2>&1 || true
    c cp cups:/var/log/cups/error_log "$out/cups-error_log.txt" 2>/dev/null || true
    # The booth's print files (printed.csv, print.count, print.lock) and log.
    for f in printed.csv print.count print.lock; do
        c cp "photobooth:/app/data/$f" "$out/$f" 2>/dev/null || echo "(absent)" > "$out/$f.absent"
    done
    c cp photobooth:/app/var/log "$out/photobooth-log" 2>/dev/null || true
    # booth-printd: tracker / decision log (FR-14.1) and its last state.
    c cp photobooth:/app/data/booth-print/print.log "$out/booth-print.log" 2>/dev/null || true
    c cp photobooth:/app/data/booth-print/state.json "$out/booth-print-state.json" 2>/dev/null || true
    c cp photobooth:/app/data/booth-print/mail-outbox.json "$out/booth-print-mail-outbox.json" 2>/dev/null || true
    c exec -T photobooth cat /app/config/my.config.inc.php > "$out/my.config.inc.php" 2>/dev/null || true
    # What the booth uploaded to the test WebDAV server (FSD §8f).
    c exec -T webdav find /var/www/dav -printf '%TY-%Tm-%Td %TT %s %p\n' > "$out/webdav-files.txt" 2>/dev/null || true
    # Test data only: no secrets beyond the fixed test passwords in compose.yaml.
    echo "evidence in $out"
}

# Projects of this run's stacks that exist (running or not).
existing_stacks() {
    docker compose ls -a -q | grep -E "^${project}(-[0-9]+)?$" || true
}

collect() {
    local k
    for k in $(seq 1 "$stacks"); do collect_k "$k"; done
}

# --parallel N right after the command (or TEST_PARALLEL).
parallel_arg() {
    if [ "${1:-}" = --parallel ]; then
        stacks=${2:?--parallel needs a number}
        [[ $stacks =~ ^[1-9][0-9]*$ ]] || { echo "--parallel: not a number: $stacks" >&2; exit 2; }
        return 0
    fi
    return 1
}

case ${1:-} in
    up)
        shift
        parallel_arg "$@" || true
        up
        ;;
    test)
        suite=${2:?usage: run.sh test <integration|e2e|characterisation> [--parallel N] [playwright args]}
        shift 2
        if parallel_arg "$@"; then shift 2; fi
        up
        compose --profile test build runner
        mkdir -p "$root/test-results"
        status=0
        BOOTH_STACKS=$stacks compose --profile test run --rm runner --project="$suite" "$@" || status=$?
        # results.json is the last run's; keep one per suite for test_plan.py record.
        if [ -f "$root/test-results/results.json" ]; then
            cp "$root/test-results/results.json" "$root/test-results/results-$suite.json"
        fi
        collect
        exit $status
        ;;
    collect)
        shift
        parallel_arg "$@" || stacks=$(existing_stacks | wc -l)
        collect
        ;;
    down)
        for p in $(existing_stacks); do
            docker compose -p "$p" -f "$here/compose.yaml" -f "$here/compose.parallel.yaml" \
                --profile base --profile test down -v
        done
        ;;
    *) sed -n '2,20p' "$0"; exit 2 ;;
esac
