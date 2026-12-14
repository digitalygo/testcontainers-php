# Native cleanup lifecycle

The model checks composition of allocation, parent loss, registration, reconciliation and teardown. No repository directives or expectations apply. It covers the native helper only, not the existing Docker lifecycle.

## Run the checks

Use the repository's Composer install and Linux PHP CLI (PHP 8.1 language level or later). The exhaustive checker and its bounds are self-contained in `check.php`, pinned below by SHA-256. It has no third-party solver or runtime dependencies. The controlled conformance peer uses Python 3.9 or later with Linux pidfds. It does not need a daemon.

```bash
echo 'dcaeee209f9ec61573891b728583198da19b7a99c16a429a70194d70365aa483  tests/Formal/check.php' | sha256sum -c -
php tests/Formal/check.php
python3 -B tests/Formal/conformance.py
```

Run `python3 -B tests/Native/run.py` separately against the real rootless service with the fixtures described in that script. It also checks sibling and external ownership, real routes and final absence.

## Bounds and mapping

The initial state has one unready helper, one live caller, no objects and no requests. The checker visits every reachable state and edge until exhaustion. It tracks one slot per kind (container, network, volume), one allocation per slot in arbitrary order, one pending request at a time, two transient failures across the trace and one close or loss of the caller. Closing can interleave with any create stage. Existing foreign objects, rename, disappearance and same-label replacement with another identity are explicit alternatives. An initially invisible POST may become visible once. One refused admission represents repeated attempts while the same intent remains unresolved. The checker fails on a safety violation, reachable cycle or terminal state other than `closed` or `incomplete`. It prints an action trace on failure.

| Model state or action | Production implementation | Executable case |
| --- | --- | --- |
| `ready`, admission | `PodmanSession::__construct`, `Cleanup::alive`, two `Libpod` probes and ready reply before allocation | `version`, `rootful`, `helper`, `normal` |
| `pending`, `journal`, `engine` | `Cleanup::serve` records `Allocation` before POST. `Allocation::create` captures the identity. A 409 rejects the intent without adopting the conflicting object. | `normal`, `conflict`, `interrupted` |
| `unknown`, `unverified`, `refused` | An uncertain POST has no identity yet. A failed verification can leave a captured identity. `Cleanup::serve` tries compensation and rejects another allocation while either failed create remains in the journal. | `lost`, `late`, `pending` (second command refused before late visibility), `unknown` (persistent 404) |
| `closing` during POST | The helper finishes its own operation, then observes parent death by lock or Linux reparenting. No new allocation after admission closes. | `interrupted` kills only the identified test caller before the peer commits. An unrelated child waits for an explicit release after cleanup. A pidfd confirms that it outlives the drain and exits after release. |
| `removed`, replacement, retry | `Allocation::owned` checks both labels, name and ID or creation timestamp. `remove` rechecks after stop and DELETE. `Cleanup::drain` retries without forcing dependencies. | `absent` (404 by captured ID), `renamed`, `replacement`, `retry`, `readback` (503 after committed DELETE), `normal`, live external mounts. `remounted` also checks that `GenericContainer::startPodman` detects a volume timestamp change across the container POST before starting. |
| Name miss, confirmation, retry | `Allocation::confirmAbsence` requires a captured identity and corroborates network and volume inspect misses before retiring an intent, including after DELETE. | `negative` returns a name miss while each dependency still exists, then fails the first confirmation after each DELETE. Both confirmations must be retried without another DELETE. |
| `closed` | `PodmanSession::close` and helper drain. Explicit stop is early reconciliation of the container slot. | `normal` closes twice, live explicit stop and SIGKILL |
| `incomplete` | `Cleanup::drain` retains unresolved entries and sends an error instead of `closed` on deadline exhaustion. | `lookup` (persistent 503), `unknown`, `renamed`, `replacement`, `remounted` |

The peer allows 60 seconds for startup and handshake. Ordinary completion has a 10-second limit. The interrupted case retains its separate two-second drain check. The five persistent failures run serially on separate peers to avoid competing helper startups and must report incomplete cleanup after at least 35 seconds and within 45 seconds. The helper checks its 35-second deadline between attempts, not during a request. The model collapses repeated unsuccessful passes into a single deadline transition, separate from the two transient failures. It does not impose a two-retry production limit.

## Assumptions

The model treats a completed inspect and its guarded mutation as one action. It assumes a trusted local service, unique labels, stable names during that action and no spoofed labels before identity capture. It assumes a 409 means no create effect. For a captured container ID, absence requires a 404 on full-ID inspect. After a network name miss, a full-ID inspect must also return 404. After a volume inspect miss, `GET volumes/{name}/exists` must also return 404. In Podman 5.4.2 inspect uses `GetVolume` and the existence check uses `HasVolume`. Both use the exact name, but `HasVolume` distinguishes a missing entry from a database error. This confirms only that the name is absent, not that a particular volume instance was deleted. The model assumes stable volume names and accurate negative responses from these checks. It collapses a positive or inconclusive confirmation into a failed pass with the intent retained. A 404 without identity cannot settle an uncertain POST. A mismatch or failed lookup never proves absence. Recovery assumes the helper keeps running, scheduling makes progress and the service settles before the deadline. Otherwise cleanup can fail with work outstanding. The journal does not survive helper exit.

Podman 5.4.2 does not guarantee atomic ownership checks for name-based network or volume deletion or attachment. The model excludes replacement between inspect and mutation, attachment, helper death and commits after the deadline. Passing these checks does not resolve that release blocker. The model does not prove wall-clock bounds, kernel behavior, service correctness or unbounded liveness. The controlled peer uses the real production session, subprocess, Unix transport and cleanup paths; it is not evidence that the actual server implements those responses.
