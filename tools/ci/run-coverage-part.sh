#!/usr/bin/env bash
# Runs one part of the test suite with line coverage, on a machine of the CI.
#
# A part writes to a file, not to the step: a program that a test left behind
# would hold the output open, and the step would last as long as the program.
#
# The part and what it starts share a bound on memory, processors, processes and
# the size of a file. Without it one test that takes everything stops the machine,
# and the log is lost with it. A processor and some memory stay free for the
# agent of the CI and for the databases, which run beside it.
#
# What is shown of a part is cut, its lines too: the agent reads the log line by
# line, and does not come back from one of some megabytes.
#
# pcov.directory scopes instrumentation to first-party source. Left at the
# default it walks vendor/ and the test files as well, which costs time and buys
# nothing: neither appears in the report's source scope.
#
# Usage: run-coverage-part.sh <part> <parts>
#   Reads build/coverage/part<part>.txt; writes clover-, events- and output- files
#   of the same number beside it.
#
# Exit codes: that of PHPUnit; 124 when the part takes longer than 15 minutes.
set -uo pipefail

part=$1
parts=$2
group=/sys/fs/cgroup/coverage
files=build/coverage

if [ ! -d "$group" ]; then
  sudo mkdir "$group"
  echo 10G | sudo tee "$group/memory.max" > /dev/null
  echo 0 | sudo tee "$group/memory.swap.max" > /dev/null
  echo 1000 | sudo tee "$group/pids.max" > /dev/null
  echo "300000 100000" | sudo tee "$group/cpu.max" > /dev/null
fi

echo $$ | sudo tee "$group/cgroup.procs" > /dev/null
ulimit -f $((4 * 1024 * 1024))

status=0
timeout --kill-after=30 900 php -d memory_limit=6G \
  -d pcov.enabled=1 \
  -d pcov.directory=. \
  -d pcov.exclude='~/(vendor|tests|tools|benchmarks)/~' \
  vendor/bin/phpunit \
    -c tools/php/phpunit.xml \
    --test-id-filter-file "$files/part$part.txt" \
    --coverage-clover "$files/clover-$part.xml" \
    --log-events-text "$files/events-$part.txt" \
    > "$files/output-$part.txt" 2>&1 < /dev/null || status=$?

echo "::group::Coverage part $part of $parts"
tail -c 1000000 "$files/output-$part.txt" | cut -b -2000
echo "::endgroup::"
echo "Peak memory of the group: $(cat "$group/memory.peak" 2>/dev/null || echo unknown); processes refused: $(cat "$group/pids.events" 2>/dev/null || echo unknown)"

if [ "$status" -ne 0 ]; then
  echo "::error::Part $part ended with $status. Its last events, the test that was running included:"
  tail -n 5 "$files/events-$part.txt" | cut -b -2000
fi

exit "$status"
