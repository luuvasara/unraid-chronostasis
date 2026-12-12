#!/bin/bash
# fake-docker.sh - stands in for docker in the tests. State in $CS_FAKE_DOCKER: c/<name> holds one inspect line,
# manifest-error and create-error hold an error text, image-ok means the image is on the server. Every call is logged.
# stop/<name> holds "exit|FinishedAt|OOMKilled|Error" for the stop details, logs/<name>.out and .err the two log
# streams; inspect-error makes every inspect fail as if Docker did not answer.
S=${CS_FAKE_DOCKER:?}; echo "$*" >>"$S/calls.log"
case $1 in
  ps) ls "$S/c" 2>/dev/null ;;
  inspect)
    [ -f "$S/inspect-error" ] && { cat "$S/inspect-error" >&2; exit 1; }
    if [[ "$*" == *'.HostConfig.NetworkMode}}'* ]] && [[ "$*" != *'.State.Status'* ]]; then
      shift 5; for n in "$@"; do [ -f "$S/c/$n" ] && echo "/$n|$(cut -d'|' -f6 "$S/c/$n")"; done; exit 0
    fi
    # a container is asked for by name or by its id (the first field of its line)
    n=${*: -1}; [ -f "$S/c/$n" ] || n=$(grep -l "^$n|" "$S"/c/* 2>/dev/null | head -1 | xargs -r basename)
    [ -n "$n" ] && [ -f "$S/c/$n" ] || { echo "Error: No such container: ${*: -1}" >&2; exit 1; }
    if [[ "$*" == *'.State.FinishedAt'* ]]; then cat "$S/stop/$n" 2>/dev/null || echo '0|0001-01-01T00:00:00Z|false|'; else cat "$S/c/$n"; fi ;;
  logs)
    n=${*: -1}; [ -f "$S/c/$n" ] || { echo "Error: No such container: $n" >&2; exit 1; }
    [ -f "$S/logs/$n.out" ] && cat "$S/logs/$n.out"; [ -f "$S/logs/$n.err" ] && cat "$S/logs/$n.err" >&2; exit 0 ;;
  network) printf 'bridge\nhost\nnone\n' ;;
  image) [ -f "$S/image-ok" ] ;;
  manifest) [ -f "$S/manifest-error" ] || exit 0; cat "$S/manifest-error" >&2; exit 1 ;;
  create) [ -f "$S/create-error" ] || { echo tempcontainerid; exit 0; }; cat "$S/create-error" >&2; exit 125 ;;
  rm) ;;
  *) exit 1 ;;
esac
