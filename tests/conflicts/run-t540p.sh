#!/bin/bash
# run-t540p.sh [FIXTURES] [FEED] - run tests/conflicts-test.sh in a container on the T540p (docker context t540p),
# never on this workstation's own PHP or on a server. Sends the sources, the fixtures and the feed copy through stdin.
# MUTANTS=1 also runs tests/mutants.sh conflicts after the suite.
set -euo pipefail
HERE=$(cd "$(dirname "$0")/../.." && pwd)
FX=${1:-$HOME/Public/unraid-hardware-fixtures}
FEED=${2:?a copy of the Community Applications feed (applicationFeed.json)}
CTX=${CC_CONTEXT:-t540p}; IMG=chronostasis-conflicts-test:1
docker --context "$CTX" image inspect "$IMG" >/dev/null 2>&1 || \
  printf 'FROM lookout-test:php84\nRUN apt-get update && apt-get install -y --no-install-recommends strace && rm -rf /var/lib/apt/lists/*\n' | docker --context "$CTX" build -t "$IMG" -
T=$(mktemp -d "$HERE/tests/.work/ship.XXXXXX"); trap 'rm -rf "$T"' EXIT
TT=${TIMETABLE_SRC:-$HOME/Public/unraid-timetable/src/usr/local/emhttp/plugins/unraid-timetable}
mkdir -p "$T/fx" "$T/tt"; cp -a "$FX/lib" "$FX/hosts" "$T/fx/"; cp "$FEED" "$T/feed.json"; cp -a "$TT/include" "$T/tt/"
(cd "$HERE" && tar cf - src README.md tests/conflicts tests/conflicts-test.sh tests/mutants.sh) >"$T/repo.tar"
tar cf - -C "$T" repo.tar fx feed.json tt | docker --context "$CTX" run --rm -i -e MUTANTS="${MUTANTS:-0}" --cap-add SYS_PTRACE --security-opt seccomp=unconfined \
  --network none "$IMG" bash -c 'mkdir -p /w/repo && cd /w && tar xf - && tar xf repo.tar -C repo && CC_WORK=/w/work TIMETABLE=/w/tt bash repo/tests/conflicts-test.sh /w/fx /w/feed.json; rc=$?; if [ "${MUTANTS:-0}" = 1 ]; then echo "--- mutants"; TIMETABLE=/w/tt MUTANT_WORK=/w/mut bash repo/tests/mutants.sh conflicts /w/fx /w/feed.json || rc=1; fi; echo "--- busy set, text report"; cat /w/work/busy.txt; echo "--- livecases set, text report"; cat /w/work/livecases.txt; for x in clash removed fcphas; do echo "--- $x set, text report"; cat /w/work/$x.txt; done; echo "--- busy.json"; cat /w/work/busy.json >&2; exit $rc' 2>"$HERE/tests/.work/conflicts-busy.json"
