#!/usr/bin/env bash
# Runs `apt-get update` with a time limit, retrying a failed or timed-out attempt.
#
# Acquire::Retries only retries a download that fails. A stalled connection never fails, and
# has hung `apt-get update` until the job timeout cancelled the whole job, so each attempt is
# killed after APT_UPDATE_TIMEOUT seconds instead. Extra arguments go to apt-get update.
set -uo pipefail

attempts="${APT_UPDATE_ATTEMPTS:-3}"
limit="${APT_UPDATE_TIMEOUT:-300}"
sudo=()
if [ "$(id -u)" -ne 0 ]; then
  sudo=(sudo)
fi

for ((attempt = 1; attempt <= attempts; attempt++)); do
  "${sudo[@]}" timeout --kill-after=30 "$limit" apt-get update "$@" && exit 0
  status=$?
  if [ "$status" -eq 124 ] || [ "$status" -eq 137 ]; then
    echo "::warning::apt-get update timed out after ${limit}s (attempt $attempt of $attempts)"
  else
    echo "::warning::apt-get update failed with exit code $status (attempt $attempt of $attempts)"
  fi
  if [ "$attempt" -lt "$attempts" ]; then
    sleep 10
  fi
done

echo "::error::apt-get update did not succeed in $attempts attempts"
exit 1
