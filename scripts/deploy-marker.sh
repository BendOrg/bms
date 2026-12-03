#!/usr/bin/env bash
# Talks to the server's deploy-queue/ folder over FTPS (explicit TLS).
#   deploy-marker.sh put <name> <content>
#   deploy-marker.sh wait <prefix[,prefix...]> <sha>
# Needs FTP_SERVER, FTP_USERNAME, FTP_PASSWORD, FTP_SERVER_DIR in the environment.
# `wait` polls deploy-queue/state until it starts with "<prefix> <sha>". It exits 1 if
# the matching prefix is "failed" (printing the state, which carries the log tail)
# or on timeout. POLL_INTERVAL (10 s) and POLL_TIMEOUT (180 s) can be overridden.
set -euo pipefail

: "${FTP_SERVER:?}" "${FTP_USERNAME:?}" "${FTP_PASSWORD:?}" "${FTP_SERVER_DIR:?}"

dir="${FTP_SERVER_DIR#/}"
dir="${dir%/}"
url_base="ftp://${FTP_SERVER}${dir:+/$dir}/deploy-queue"

umask 077
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
# Credentials go in a private config file so they never appear on a command line.
printf 'user = "%s:%s"\n' "$FTP_USERNAME" "$FTP_PASSWORD" >"$work/curl.conf"

curl_ftp() { curl --silent --show-error --fail --ssl-reqd --max-time 30 -K "$work/curl.conf" "$@"; }

cmd="${1:-}"
case "$cmd" in
  put)
    name="${2:?name}"; content="${3:?content}"
    printf '%s\n' "$content" >"$work/body"
    curl_ftp --ftp-create-dirs -T "$work/body" "$url_base/$name"
    echo "uploaded deploy-queue/$name"
    ;;
  wait)
    prefixes="${2:?prefix}"; sha="${3:?sha}"
    interval="${POLL_INTERVAL:-10}"
    timeout="${POLL_TIMEOUT:-180}"
    waited=0
    last_err=""
    while :; do
      if state=$(curl_ftp "$url_base/state" 2>"$work/err"); then
        last_err=""
      else
        state=""
        last_err=$(tr '\n' ' ' <"$work/err")
      fi
      first=${state%%$'\n'*}
      IFS=, read -ra want <<<"$prefixes"
      for p in "${want[@]}"; do
        if [ "$first" = "$p $sha" ]; then
          echo "server answered: $first"
          if [ "$p" = "failed" ]; then
            echo "$state"
            exit 1
          fi
          exit 0
        fi
      done
      if [ "$waited" -ge "$timeout" ]; then
        echo "server cron did not answer: check the cron job in cPanel (waited ${timeout}s for '$prefixes $sha', last state: '${first:-none}', last FTP error: '${last_err:-none}')" >&2
        exit 1
      fi
      sleep "$interval"
      waited=$((waited + interval))
    done
    ;;
  *)
    echo "usage: $0 put <name> <content> | wait <prefix[,prefix]> <sha>" >&2
    exit 2
    ;;
esac
