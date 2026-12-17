#!/usr/bin/env bash
# Tests scripts/smoke-test.sh against PHP's own server, which plays a host that
# answers 403 to requests through PHP for the first few requests after a deploy
# (#334). Needs php and curl. CI runs it in the test job.
# Usage: bash scripts/test-smoke-test.sh
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
tmp=$(mktemp -d)
pid=""
cleanup() {
  if [ -n "$pid" ]; then kill "$pid" 2>/dev/null || true; fi
  rm -rf "$tmp"
}
trap cleanup EXIT

mkdir -p "$tmp/docroot/build/assets"
echo 'body{}' >"$tmp/docroot/build/assets/app.css"
echo 'tok-1' >"$tmp/docroot/release.txt"

# The router answers 403 to the first FORBID_FIRST requests that go through "PHP"
# (everything but release.txt and the CSS), then serves the site with its headers.
cat >"$tmp/router.php" <<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/release.txt' || str_starts_with($path, '/build/')) {
    return false;
}
$state = __DIR__.'/count';
$count = (int) @file_get_contents($state) + 1;
file_put_contents($state, (string) $count);
$forbid = (int) file_get_contents(__DIR__.'/forbid-first');
if ($forbid < 0 || $count <= $forbid) {
    http_response_code(403);
    echo 'Forbidden';
    return true;
}
if ($path === '/.env' || $path === '/composer.json') {
    http_response_code(404);
    return true;
}
header('X-Frame-Options: DENY');
header("Content-Security-Policy: frame-ancestors 'none'");
header("Content-Security-Policy-Report-Only: default-src 'self'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
echo '<html><head><link rel="stylesheet" href="/build/assets/app.css"></head><body>ok</body></html>';
return true;
PHP

port=$((20000 + RANDOM % 20000))
php -S "127.0.0.1:$port" -t "$tmp/docroot" "$tmp/router.php" >"$tmp/server.log" 2>&1 &
pid=$!
for _ in $(seq 1 50); do
  curl -s -o /dev/null "http://127.0.0.1:$port/release.txt" && break
  sleep 0.1
done

failures=0
expect() { # description, condition result (0 = true)
  if [ "$2" -eq 0 ]; then
    echo "ok: $1"
  else
    echo "NOT OK: $1"
    failures=$((failures + 1))
  fi
}

run_smoke() { # forbid-first, wait seconds -> sets out and rc
  echo "$1" >"$tmp/forbid-first"
  rm -f "$tmp/count"
  rc=0
  out=$(SMOKE_WAIT="$2" SMOKE_FIRST_DELAY=1 bash "$here/smoke-test.sh" "http://127.0.0.1:$port" tok-1 2>&1) || rc=$?
}

# A site that answers at once passes on the first attempt.
run_smoke 0 5
expect "a healthy site passes" "$([ "$rc" -eq 0 ] && echo 0 || echo 1)"
expect "a healthy site needs no retry" "$(grep -q 'retrying' <<<"$out" && echo 1 || echo 0)"

# A host that answers 403 for a moment after the switch passes after a retry.
run_smoke 2 20
expect "a short 403 is retried and then passes (rc=$rc)" "$([ "$rc" -eq 0 ] && echo 0 || echo 1)"
expect "the retry is reported" "$(grep -q 'retrying' <<<"$out" && echo 0 || echo 1)"
expect "the 403 is named while retrying" "$(grep -q '403' <<<"$out" && echo 0 || echo 1)"

# A host that keeps answering 403 fails, and says so clearly.
run_smoke -1 3
expect "a lasting 403 fails" "$([ "$rc" -ne 0 ] && echo 0 || echo 1)"
expect "a lasting 403 is explained" "$(grep -q 'answered 403' <<<"$out" && echo 0 || echo 1)"
expect "a lasting 403 points to the runbook" "$(grep -q 'docs/operations.md' <<<"$out" && echo 0 || echo 1)"
expect "the check gave up within its wait (took ${SECONDS}s so far)" "$([ "$SECONDS" -lt 60 ] && echo 0 || echo 1)"

if [ "$failures" -ne 0 ]; then
  echo "$out"
  echo "$failures smoke-test check(s) failed" >&2
  exit 1
fi
echo "All smoke-test checks passed"
