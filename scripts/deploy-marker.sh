#!/usr/bin/env bash
# Talks to the server's deploy-queue/ folder over FTPS (explicit TLS).
#   deploy-marker.sh put <name> <content>
#   deploy-marker.sh upload <local file> <name>
#   deploy-marker.sh wait <prefix[,prefix...]> <token>
# `upload` sends the file as <name>.part and renames it to <name> once it is
# complete, so the server's cron job never sees a half-uploaded file. It allows
# UPLOAD_TIMEOUT (900 s) for the transfer.
# <token> is the deploy token, <commit sha>-<run id>-<run attempt>, so each run
# (and each re-run of the same commit) waits only for answers to its own requests.
# Needs FTP_SERVER, FTP_USERNAME, FTP_PASSWORD, FTP_SERVER_DIR in the environment.
# `wait` polls deploy-queue/state until its first line is "<prefix> <token>",
# possibly followed by a space and a reason. It prints the state and exits 1 if
# the matching prefix is "failed" (the state carries the log tail), or on timeout.
# POLL_INTERVAL (10 s) and POLL_TIMEOUT (180 s) can be overridden.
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

# CURL_MAX_TIME bounds one call; uploads raise it.
curl_ftp() { curl --silent --show-error --fail --ssl-reqd --max-time "${CURL_MAX_TIME:-30}" -K "$work/curl.conf" "$@"; }

cmd="${1:-}"
case "$cmd" in
  put)
    name="${2:?name}"; content="${3:?content}"
    printf '%s\n' "$content" >"$work/body"
    # No --ftp-create-dirs: setup creates deploy-queue/, and a wrong directory
    # must fail here rather than create a folder in the wrong place.
    curl_ftp -T "$work/body" "$url_base/$name"
    echo "uploaded deploy-queue/$name"
    ;;
  upload)
    file="${2:?local file}"; name="${3:?name}"
    if [ ! -f "$file" ]; then
      echo "no such file: $file" >&2
      exit 2
    fi
    # The name goes into FTP commands; keep it to plain file-name characters.
    if [[ ! "$name" =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]]; then
      echo "bad remote name: $name" >&2
      exit 2
    fi
    part="$name.part"
    # -Q "-CMD" sends CMD after the transfer, in deploy-queue/ (curl changes
    # into the URL's folder), so the rename happens only after a full upload.
    CURL_MAX_TIME="${UPLOAD_TIMEOUT:-900}" curl_ftp -T "$file" "$url_base/$part" \
      -Q "-RNFR $part" -Q "-RNTO $name"
    echo "uploaded deploy-queue/$name ($(wc -c <"$file" | tr -d ' ') bytes)"
    ;;
  wait)
    prefixes="${2:?prefix}"; token="${3:?token}"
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
        # "<prefix> <token>", alone or followed by a space and a reason. The
        # space matters: token ...-1 must not match an answer for ...-10.
        if [ "$first" = "$p $token" ] || [[ "$first" == "$p $token "* ]]; then
          echo "server answered: $first"
          # Later lines carry the log tail (failed) or warnings (done).
          rest=${state#"$first"}
          rest=${rest#$'\n'}
          if [ -n "$rest" ]; then echo "$rest"; fi
          if [ "$p" = "failed" ]; then
            exit 1
          fi
          exit 0
        fi
      done
      if [ "$waited" -ge "$timeout" ]; then
        echo "server cron did not answer: check the cron job in cPanel (waited ${timeout}s for '$prefixes $token', last state: '${first:-none}', last FTP error: '${last_err:-none}')" >&2
        exit 1
      fi
      sleep "$interval"
      waited=$((waited + interval))
    done
    ;;
  *)
    echo "usage: $0 put <name> <content> | upload <local file> <name> | wait <prefix[,prefix]> <token>" >&2
    exit 2
    ;;
esac
