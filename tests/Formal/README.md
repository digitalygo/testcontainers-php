# Native cleanup lifecycle

The model checks composition of allocation, parent loss, registration, reconciliation and teardown. No repository directives or expectations apply. It covers the native helper only, not the existing Docker lifecycle.

## Run the checks

Use the repository's Composer install and Linux PHP CLI (PHP 8.1 language level or later). The exhaustive checker and its bounds are self-contained in `check.php`, pinned below by SHA-256. It has no third-party solver or runtime dependencies. The controlled conformance peer uses Python 3.9 or later with Linux pidfds. It does not need a daemon.

```bash
echo '269b2a3b10c4dd61df68a7234a018a1acb253dac28201e3089efb5ff2e291844  tests/Formal/check.php' | sha256sum -c -
php tests/Formal/check.php
python3 -B tests/Formal/conformance.py
```

Run `python3 -B tests/Native/run.py` separately against the real rootless service with the fixtures described in that script. It also checks sibling and external ownership, real routes and final absence.

## Bounds and mapping

The initial state has one unready helper, one live caller, no objects and no requests. The checker visits every reachable state and edge until exhaustion. It tracks one slot per kind (container, network, volume), one allocation per slot in arbitrary order, one pending request at a time, two transient failures across the trace and one close or loss of the caller. Closing can interleave with any create stage. Existing foreign objects, disappearance and same-label replacement with another identity are explicit alternatives. The checker fails on a safety violation, reachable cycle or non-closed terminal state. It prints an action trace on failure.

| Model state or action | Production implementation | Executable case |
| --- | --- | --- |
| `ready`, admission | `PodmanSession::__construct`, `Cleanup::alive`, two `Libpod` probes and ready reply before allocation | `version`, `rootful`, `helper`, `normal` |
| `pending`, `journal`, `engine` | `Cleanup::serve` records `Allocation` before POST. `Allocation::create` captures the identity. A failed reply triggers compensation by exact name and labels. | `normal`, `lost`, `late`, `interrupted` |
| `closing` during POST | The helper finishes its own operation, then observes parent death by lock or Linux reparenting. No new allocation after admission closes. | `interrupted` kills only the identified test caller before the peer commits. An unrelated child waits for an explicit release after cleanup. A pidfd confirms that it outlives the drain and exits after release. |
| `removed`, replacement, retry | `Allocation::owned` checks both labels, name and ID or creation timestamp. `remove` rechecks after stop and DELETE. `Cleanup::drain` retries without forcing dependencies. | `conflict`, `replacement`, `retry`, `normal`, live external mounts. `remounted` also checks that `GenericContainer::startPodman` detects a volume timestamp change across the container POST before starting. |
| `closed` | `PodmanSession::close` and helper drain. Explicit stop is early reconciliation of the container slot. | `normal` closes twice, live explicit stop and SIGKILL |

The peer allows 60 seconds for process startup, including the helper handshake, before releasing the caller to allocate. The 10-second completion check still covers allocation, compensation and shutdown. The interrupted case retains its separate two-second drain check.

## Assumptions

The model treats a completed inspect and its guarded mutation as one action. It assumes a trusted local service, unique labels, stable names during that action and no spoofed labels before identity capture. It collapses a lost reply and eventual visibility into a single outcome. Transport failures are finite, the helper keeps running, scheduling makes progress and the service settles within the retry window. Counterexamples outside these assumptions include replacing a name between inspect and DELETE, permanent outages, a process-group kill that also kills the helper and commits after the reconciliation deadline. The model does not prove wall-clock bounds, kernel behavior, service correctness or unbounded liveness. The controlled peer uses the real production session, subprocess, Unix transport and cleanup paths; it is not evidence that the actual server implements those responses.
