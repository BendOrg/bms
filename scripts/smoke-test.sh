#!/usr/bin/env bash
# Checks a deployed site: the health route answers, secrets are not exposed,
# the security headers are sent, plain HTTP goes to HTTPS,
# and the built CSS is served. With a release token, it also checks that
# public/release.txt names that release, so the new release is the one served (#249).
# Usage: scripts/smoke-test.sh <base-url> [release-token]
set -euo pipefail

if [ $# -lt 1 ] || [ $# -gt 2 ]; then
  echo "usage: $0 <base-url> [release-token]" >&2
  exit 2
fi

base="${1%/}"
release="${2:-}"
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

if [ -n "$release" ]; then
  # PHP may serve the previous release for a short while after the switch (docs/operations.md),
  # but release.txt is a plain file behind the public link, so Apache reads the new one at once.
  # The query keeps any cache in front of the site from answering with an older copy.
  served=$(curl -s --max-time 15 -H 'Cache-Control: no-cache' "$base/release.txt?r=$release" | tr -d ' \r\n' || true)
  rc=0; [ "$served" = "$release" ] || rc=1; check "$base/release.txt names release $release (got '${served:0:80}')" $rc
fi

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

# Security headers on the log-in page (#234). Header names are matched without regard to case.
headers=$(curl -s -D - -o /dev/null --max-time 15 "$base/login" | tr -d '\r' || true)
has_header() { # name, value pattern (extended regex)
  grep -qiE "^$1: *$2\$" <<<"$headers"
}
rc=0; has_header 'x-frame-options' 'DENY' || rc=1; check "$base/login sends X-Frame-Options: DENY" $rc
rc=0; has_header 'content-security-policy' "frame-ancestors 'none'" || rc=1; check "$base/login sends CSP frame-ancestors 'none'" $rc
rc=0; has_header 'content-security-policy-report-only' ".*default-src 'self'.*" || rc=1; check "$base/login sends a report-only content security policy" $rc
rc=0; has_header 'x-content-type-options' 'nosniff' || rc=1; check "$base/login sends X-Content-Type-Options: nosniff" $rc
rc=0; has_header 'referrer-policy' 'same-origin' || rc=1; check "$base/login sends Referrer-Policy: same-origin" $rc
case "$base" in
  https://*)
    rc=0; has_header 'strict-transport-security' 'max-age=[1-9][0-9]*.*' || rc=1; check "$base/login sends Strict-Transport-Security" $rc

    # Plain HTTP must be sent to HTTPS, on the same host and path.
    plain="http://${base#https://}"
    redirect=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' --max-time 15 "$plain/login" || true)
    rc=0; [[ "$redirect" =~ ^30[178]\ https://${base#https://}/login$ ]] || rc=1
    check "$plain/login redirects to HTTPS (got $redirect)" $rc
    ;;
esac

if [ "$fail" -ne 0 ]; then
  echo "Smoke test FAILED for $base" >&2
  exit 1
fi
echo "Smoke test passed for $base"
