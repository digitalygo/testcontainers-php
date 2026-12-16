---
status: completed
created_at: 2026-12-15
files_edited:
  - tests/Integration/StartedGenericContainerTest.php
  - tests/Unit/Container/StartedGenericContainerTest.php
rationale: Synchronize the single-log test on its expected output and isolate the remaining Docker readiness failures without speculative runtime changes.
supporting_docs:
  - /home/luca/artifacts/testcontainers-ulid-20261214T102442Z/php-docker-retest-97c98dc-result.json
  - /home/luca/artifacts/testcontainers-ulid-20261214T102442Z/php-docker-retest-followup-dec15-delivery.md
  - /home/luca/artifacts/testcontainers-ulid-20261214T102442Z/php-docker-retest-followup-dec15-evidence/probe.md
---

# PHP Docker retest follow-up

## Summary of changes

On local `main` at `97c98dc0e07abf102ff8f7f202eb9188a3ed3dcc`, the single-log integration fixture now waits for its expected marker, then asserts the same marker in a fresh SDK log snapshot. A unit regression exercises empty, stderr-only and ready snapshots with the installed Docker stream decoder. The test changes remain unstaged; no commit or remote write was made.

## Technical reasoning

Docker reporting `running` does not mean the entrypoint has written its first line. An in-memory response sequence reproduced the original assertion failure and passed with the existing condition-based waiter. The live MySQL and OpenSearch failures still lack per-fixture evidence before rollback. No timeout, frame decoder, volume cleanup, Docker rollback, loopback or native Podman logic changed.

## Impact assessment

The correction only affects the timing of the single-log test assertion. The prior live Docker suite remains failed and three anonymous volumes remain in the dedicated test store. The off-repo handoff gives Hermes isolated, no-publish diagnostics for an authorized clean store. The probes do not remove volumes or validate the full integration suite.

## Validation steps

PHPUnit passed 189 unit tests and 788 assertions. The exact modified fixture passed the controlled before/after check after the baseline failed as expected, and PCOV executed the added integration statement. Composer static checks, dependency checks, PHP lint and PHP 8.1 grammar checks passed. The existing Docker rollback model and tests and the native model and 35 controlled conformance cases passed. Independent quality and focused static security reviews passed for the local scope. Live Docker validation remains with Hermes; Pi did not access the VPS.
