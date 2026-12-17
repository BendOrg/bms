#!/usr/bin/env bash
# Checks a deployed site: the health route answers, secrets are not exposed,
# the security headers are sent, plain HTTP goes to HTTPS,
# and the built CSS is served. With a release token, it also checks that
# public/release.txt names that release, so the new release is the one served (#249).
# Usage: scripts/smoke-test.sh <base-url> [release-token]
#
# Right after a deploy the host may still answer for a moment with the previous
# release, or with 403 for every request that goes through PHP (#334). So a run
# with a failed check waits and tries all the checks again, with a growing pause
# (SMOKE_FIRST_DELAY seconds at first, default 2, doubling up to 15), until
# SMOKE_WAIT seconds (default 60) have passed. Only the last attempt is printed
# in full. A 403 that lasts is named, with a pointer to the runbook.
set -euo pipefail

if [ $# -lt 1 ] || [ $# -gt 2 ]; then
  echo "usage: $0 <base-url> [release-token]" >&2
  exit 2
fi

base="${1%/}"
release="${2:-}"
wait_for="${SMOKE_WAIT:-60}"
delay="${SMOKE_FIRST_DELAY:-2}"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
fail=0
forbidden=0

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

saw_403() { # status code of a request that goes through PHP
  if [ "$1" = "403" ]; then forbidden=1; fi
}

run_checks() { # sets fail and forbidden
  fail=0
  forbidden=0
  code=$(status "$base/up")
  saw_403 "$code"
  rc=0; [ "$code" = "200" ] || rc=1; check "$base/up answers 200 (got $code)" $rc

  if [ -n "$release" ]; then
    # PHP may serve the previous release for a short while after the switch (docs/operations.md),
    # but release.txt is a plain file behind the public link, so Apache reads the new one at once.
    # The query keeps any cache in front of the site from answering with an older copy.
    served=$(curl -s --max-time 15 -H 'Cache-Control: no-cache' "$base/release.txt?r=$release" | tr -d ' \r\n' || true)
    rc=0; [ "$served" = "$release" ] || rc=1; check "$base/release.txt names release $release (got '${served:0:80}')" $rc
  fi

  code=$(curl -s -o "$tmp/env" -w '%{http_code}' --max-time 15 "$base/.env" || true)
  if [ "$code" = "200" ] && grep -q 'APP_KEY' "$tmp/env" 2>/dev/null; then
    check "$base/.env must not expose APP_KEY (got $code with APP_KEY in body)" 1
  else
    check "$base/.env does not expose APP_KEY (got $code)" 0
  fi
  rm -f "$tmp/env"

  code=$(status "$base/composer.json")
  rc=0; [ "$code" != "200" ] || rc=1; check "$base/composer.json is not served (got $code)" $rc

  # Visitors who are not logged in are sent to the log-in page, so follow redirects.
  code=$(curl -sL -o /dev/null -w '%{http_code}' --max-time 15 "$base/" || true)
  saw_403 "$code"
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
  saw_403 "$(sed -nE '1s/^HTTP\/[0-9.]+ ([0-9]+).*/\1/p' <<<"$headers")"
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
}

attempt=1
deadline=$((SECONDS + wait_for))
while :; do
  run_checks >"$tmp/out"
  if [ "$fail" -eq 0 ]; then
    break
  fi
  if [ $((SECONDS + delay)) -gt "$deadline" ]; then
    break
  fi
  failed=$(grep -c '^FAIL' "$tmp/out" || true)
  note=""
  if [ "$forbidden" -eq 1 ]; then note=", the host answered 403 through PHP"; fi
  echo "Attempt $attempt: $failed check(s) failed$note; retrying in ${delay}s"
  sleep "$delay"
  attempt=$((attempt + 1))
  delay=$((delay * 2))
  if [ "$delay" -gt 15 ]; then delay=15; fi
done
cat "$tmp/out"

if [ "$fail" -ne 0 ]; then
  if [ "$forbidden" -eq 1 ]; then
    echo "The host answered 403 to requests that go through PHP (/up, / or /login) for ${wait_for}s after the deploy," >&2
    echo "while static files may be served. See \"A smoke test that gets 403\" in docs/operations.md." >&2
  fi
  echo "Smoke test FAILED for $base after $attempt attempt(s)" >&2
  exit 1
fi
echo "Smoke test passed for $base"
