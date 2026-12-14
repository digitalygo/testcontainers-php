# Docker startup rollback

## Run the checks

Use PHP 8.1 or later and the repository's Composer install. Leave `TESTCONTAINERS_PROVIDER` unset. The self-contained checker and controlled PHPUnit cases need no daemon. No repository directives or expectations apply.

```bash
echo 'e32b50224b1392af91a37e476bc537424cdd0a062e2100c1d928cfbef291ba1d  tests/Formal/docker.php' | sha256sum -c -
php tests/Formal/docker.php
vendor/bin/phpunit tests/Unit/Container/DockerStartupTest.php
vendor/bin/phpunit tests/Unit/Container/GenericContainerTest.php
```

## Bounds and mapping

`docker.php` explores a tree starting with an empty builder, no owned ID and no requests. Two create attempts cover either a pull retry or a second call on the same builder after any first result. This is a verification bound, not a limit on successful reuse. Attempt numbers stand for distinct full IDs. Reuse retains the builder ID but clears local ownership. The checker counts tree nodes, including repeated states, and reports a trace on failure.

Each create can be rejected, lose its reply, return malformed data, signal a missing image or succeed. Only the first missing image allows a pull. After a valid create, copy (including no copy), start and readiness can each succeed or throw. At failure the builder can still hold the ID or have been overwritten. Only a post-create failure requires inspection of that attempt's ID. Only an exact ID match in the normalized reply requires one forced delete. A missing container, different or missing ID, null or raw reply or inspection error ends rollback without deletion. A delete can complete, find the container absent or fail. Every terminal path must report the original failure or return success. Rollback never retries or requests stop, volume or network operations.

| Transition | Production path in `GenericContainer` | Controlled case in `DockerStartupTest` |
| --- | --- | --- |
| Create, reuse, invalid identity | `start()` validates the create reply before copy or start | `testReuseDoesNotAuthorizeCleanup` checks rejection, null, empty, name, short, malformed and oversized IDs after a successful start. |
| Missing image, pull, retry | `start()` catches create-not-found and retries after `pullImage()` | `testMissingImageDoesNotAuthorizeCleanup` checks a failed pull and a second create miss after a successful pull. Neither path starts, inspects or deletes a container. `testOnlySuccessfulPullRetryOwnsAnId` checks rollback when the retry succeeds but start fails. |
| Copy, start, wait, return | `copyToContainer()`, `containerStart`, `WaitStrategy::wait` | `testStartup` exercises the real archive path, upload errors, start failure, readiness failure and success. |
| Inspect and authorize | `start()` calls `containerInspect` on the creating client with the local ID and checks the response type and `getId()` | `testStartup` checks builder mutation, a matching ID, auto-removal before inspection (404), name fallback to a different ID, missing ID, null or raw reply and inspection error. |
| Delete and propagate | `start()` calls `containerDelete` only after a match and rethrows | `testStartup` checks exact arguments and counts, auto-removal after inspection (DELETE 404), delete error and original throwable identity. |

The checker assumes a trusted Docker client and daemon, fresh IDs and authentic replies. It models name fallback at inspection as a mismatch. Docker has no atomic compare-and-delete. External actors with daemon access could replace the target between inspection and deletion with a container named after the captured ID. The model excludes that race and does not prove safety against concurrent adversaries. It checks request safety, not server effects, transport timing, process death or eventual cleanup. Ambiguous create cannot authorize a delete. Ambiguous delete cannot prove absence and does not trigger a retry. The native helper has a [separate model](README.md).

## Live Docker handoff

Hermes must first verify a dedicated Docker daemon and a test process that can reach its IPv4 loopback. Check the returned bindings and actual listeners for a disposable fixture before running `composer integration`. Require only `127.0.0.1` for published ports. `StartedGenericContainerTest::testShouldRefreshMappedPortAfterRestart` checks the binding before and after restart. Confirm failed starts leave no test-owned containers or listeners, using the exact create IDs. Do not substitute a Podman compatibility socket.

The earlier MySQL and OpenSearch timeouts lack image digests, probe output and logs. Record the daemon version, platform, resolved image IDs and repository digests for both `latest` fixtures before the run. Capture sanitized startup logs, exit and OOM state, resource limits and probe timing during startup because rollback can remove the container. Check `mysqladmin ping -h 127.0.0.1` availability and exit status within 15 seconds. For OpenSearch, check the selected version's security configuration, memory and `vm.max_map_count` prerequisites and whether the startup log matches the module's `started` pattern within 30 seconds. Keep the existing waits and service assertions until a controlled reproduction identifies the cause.
