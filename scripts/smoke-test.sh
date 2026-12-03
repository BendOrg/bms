#!/usr/bin/env bash
# Checks a deployed site: the health route answers, secrets are not exposed,
# and the built CSS is served. Usage: scripts/smoke-test.sh <base-url>
set -euo pipefail

if [ $# -ne 1 ]; then
  echo "usage: $0 <base-url>" >&2
  exit 2
fi

base="${1%/}"
fail=0

status() { # url -> http status code, 000 if the request failed
  curl -s -o /dev/null -w '%{http_code}' --max-time 15 "$1" || true
}

check() { # description, ok(0/1)
  if [ "$2" -eq 0 ]; then
    echo "PASS: $1"
  else
    echo "FAIL: $1"
    fail=1
  fi
}

code=$(status "$base/up")
rc=0; [ "$code" = "200" ] || rc=1; check "$base/up answers 200 (got $code)" $rc

code=$(curl -s -o /tmp/smoke-env.$$ -w '%{http_code}' --max-time 15 "$base/.env" || true)
if [ "$code" = "200" ] && grep -q 'APP_KEY' /tmp/smoke-env.$$ 2>/dev/null; then
  check "$base/.env must not expose APP_KEY (got $code with APP_KEY in body)" 1
else
  check "$base/.env does not expose APP_KEY (got $code)" 0
fi
rm -f /tmp/smoke-env.$$

code=$(status "$base/composer.json")
rc=0; [ "$code" != "200" ] || rc=1; check "$base/composer.json is not served (got $code)" $rc

# Visitors who are not logged in are sent to the log-in page, so follow redirects.
code=$(curl -sL -o /dev/null -w '%{http_code}' --max-time 15 "$base/" || true)
rc=0; [ "$code" = "200" ] || rc=1; check "$base/ answers 200 after redirects (got $code)" $rc

home=$(curl -sL --max-time 15 "$base/" || true)
css=$(grep -oE '(https?:)?//[^"'"'"' ]*/build/assets/[^"'"'"' ]+\.css|/build/assets/[^"'"'"' ]+\.css' <<<"$home" | head -n 1 || true)
if [ -z "$css" ]; then
  check "a /build/assets/*.css link was found in $base/" 1
else
  case "$css" in
    http*) cssurl="$css" ;;
    //*) cssurl="https:$css" ;;
    *) cssurl="$base$css" ;;
  esac
  code=$(status "$cssurl")
  rc=0; [ "$code" = "200" ] || rc=1; check "$cssurl answers 200 (got $code)" $rc
fi

if [ "$fail" -ne 0 ]; then
  echo "Smoke test FAILED for $base" >&2
  exit 1
fi
echo "Smoke test passed for $base"
