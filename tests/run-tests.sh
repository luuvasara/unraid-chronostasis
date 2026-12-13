#!/bin/bash
# run-tests.sh - every offline suite that needs no fixtures from outside this repository: unit.sh, the template check
# page (render-test.sh), the Plugins tab (plugins-test.sh), list defaults (list-test.sh) and the image and template
# address cards (address-test.sh). Run in a container on a test machine, never on a server.
# The detector suite (conflicts-test.sh) needs the hardware
# fixtures and strace and runs through tests/conflicts/run-t540p.sh.
set -uo pipefail
HERE=$(cd "$(dirname "$0")/.." && pwd)
rc=0
for t in unit.sh render/render-test.sh render/plugins-test.sh render/list-test.sh render/address-test.sh render/param-test.sh; do
  echo "=== $t"; bash "$HERE/tests/$t" || rc=1
done
echo "=== run-tests rc=$rc"; exit $rc
