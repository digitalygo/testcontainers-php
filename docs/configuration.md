# Configuration

## Container runtime access

Docker is the default. Unless you [select native Podman](#native-rootless-podman), your test process must reach a Docker-compatible daemon.

- Local socket: `unix:///var/run/docker.sock`
- Remote daemon: configure `DOCKER_HOST`

## Native rootless Podman

Set `TESTCONTAINERS_PROVIDER=podman` before constructing a container. This provider uses only `/v5.4.2/libpod/` on a local Unix socket. It does not use `DOCKER_HOST`, a Docker transport, a CLI shim or Ryuk. Leave the provider unset to use the existing Docker path.

Use Linux PHP CLI 8.1 or later with Unix socket support in ext-curl, `proc_open`, accessible `/proc` and a temporary directory that supports `flock`. The same PHP binary must be able to launch CLI scripts. File copy also needs the existing `tar` and `exec` support. The SDK does not start a service. It requires an already reachable **rootless Linux Podman 5.4.2** service. Other server versions, rootful engines, non-Unix transports and failed cleanup handshakes fail without a Docker fallback. Live coverage used Linux with SELinux disabled. It does not establish support for macOS, Podman Machine or SELinux-enforcing hosts.

Socket selection, in order:

1. `CONTAINER_HOST=unix:///absolute/path/to/podman.sock`, if set. Empty or malformed values are errors.
2. `$XDG_RUNTIME_DIR/podman/podman.sock` when the runtime directory is set.
3. `/run/user/<effective-uid>/podman/podman.sock` otherwise.

Choose a trusted service running as your effective user. Use an absolute path of at most 107 bytes without symlinks, repeated separators or `.` and `..` components. The socket must have a single hard link. Directories must belong to root or that user and must not allow group or other writes. A root-owned sticky directory such as `/tmp` is allowed only with a private user-owned directory immediately below it. The socket must belong to your effective user and reject writes by others. Group writes are allowed only beneath a private user-owned directory, as with a `0660` socket under a `0700` runtime directory.

Each client checks path ownership, permissions and filesystem identity before connecting and after each response. Reopen the session if the socket changes. These checks trust root and processes with your UID. They do not authenticate the peer: the pathname check and connection are not atomic, and PHP ext-curl does not expose the connected descriptor for a kernel peer check. Do not share the account with untrusted processes or mount the socket into application containers.

```bash
export TESTCONTAINERS_PROVIDER=podman
```

```php
use Testcontainers\Container\GenericContainer;
use Testcontainers\ContainerClient\PodmanSession;
use Testcontainers\Wait\WaitForHttp;

$session = PodmanSession::getInstance();
try {
    $network = $session->createNetwork();
    $volume = $session->createVolume();
    $server = (new GenericContainer('docker.io/library/nginx:alpine'))
        ->withNetwork($network)->withAliases(['web'])
        ->withVolume($volume, '/data')
        ->withExposedPorts(80)->withWait(new WaitForHttp(80))->start();
    $url = 'http://' . $server->getHost() . ':' . $server->getMappedPort(80);
    $output = $server->exec(['nginx', '-v']);
    $status = $server->getLastExecExitCode();
} finally {
    $session->close();
}
```

### Registry authentication

Native mode leaves registry authentication to the rootless Podman service. The PHP client does not read the caller's `REGISTRY_AUTH_FILE`, send authentication headers to Libpod or follow redirects. Docker mode is unchanged.

If you previously set `REGISTRY_AUTH_FILE` only for PHP, configure a pull-only credential scoped to the required repositories in the service account's Podman authentication configuration instead. Make sure the running service can resolve it. Test with an uncached reference, since a cache hit does not check registry access. Jobs with access to the same socket can use the service's registry permissions and cached images. Use separate OS identities, rootless services and credential stores for jobs that do not trust each other.

### Ownership and cleanup

`start()` opens a session automatically. `stop()` stops and removes one container. `close()` removes the session's resources, ends its helper and reports incomplete cleanup. It is safe to call twice. Normal shutdown also calls `close()`. The next session gets fresh ownership labels.

Only `createNetwork()` and `createVolume()` allocate managed networks and volumes. Without a name, the helper generates `tc-php-` plus a fresh uppercase ULID (48-bit Unix milliseconds and 80 secure random bits). It records a new intent before each POST and tries at most three names, only after a confirmed name collision. An optional explicit name requests a **new session-owned resource** under that exact name. The helper never retries an explicit name or adopts the existing object. Pass existing names to `withNetwork()` and `withVolume()` to share external resources without transferring ownership. Keep shared resources available while containers attach.

Independent jobs under the same trusted UID can run concurrently. This assumes other processes do not deliberately replace managed resources or spoof ownership labels. Generated names are not an authorization boundary. Podman may implicitly recreate a named volume if another process deletes it between validation and mounting. The SDK rechecks the creation timestamp after container creation and before file copy or start. If it detects a replacement, it rejects startup and removes only the new container. It cannot safely remove a recreated volume because Podman does not mark it as session-owned. Do not reuse, rename or replace managed names during the session. Podman 5.4.2 has no atomic compare-and-delete for network and volume names. Its network-in-use guard checks names, so the helper verifies the network ID and deletes by name. Volumes use the exact name and creation timestamp.

A separate PHP process validates the service and its parent before acknowledging readiness. It owns each create request, including the time between sending the request and receiving its ID. It tracks exact names, a random session label and an independent allocation label, and verifies both labels and the resource identity before deletion. A private close-on-exec lock and Linux parent relationship detect caller exit, even with inherited pipes. If available, `posix_setsid` also isolates the helper from terminal interrupts. Neither POSIX nor PCNTL extensions are required for ordinary use.

After an interrupted create, the helper attempts to reconcile the recorded name and labels. If that does not resolve the allocation, the session rejects further creates. At close or caller exit, the helper retries cleanup in dependency order for up to 35 seconds plus an in-flight operation. It does not treat an unconfirmed create or failed ownership check as success, and it never forces network or volume deletion. Shared resources still in use, a prolonged service outage, a commit beyond that window, helper death or host failure can leave resources behind. The helper has no persistent journal. Check the `org.testcontainers.php.session` and `org.testcontainers.php.allocation` labels and exact identities before any manual recovery.

### Supported operations and limits

- Unqualified images use Docker Hub naming, including `library/` for single-component names. A cached image needs no pull. Missing references use Libpod's quiet pull with the full tag or digest. Images stay cached.
- Ports publish on `127.0.0.1`; Podman chooses the port unless you specify a port generator. DNS aliases need a user-defined network with DNS enabled. Bind mounts follow the invoking user's permissions. Explicit volumes, tmpfs, pre-start archive copy, command, entrypoint, environment, user, working directory, hostname, health checks and auto-removal use native settings. Image-declared anonymous volumes are ignored to avoid unmanaged allocations. Privileged mode is rejected.
- Built-in waits, logs, restart and exec use native routes. `getExitCode()` returns `null` while running. `getLastExecExitCode()` returns `null` before a completed exec. Exec and logs combine stdout and stderr in frame order and trim trailing line breaks. Auto-removed containers no longer have inspectable state. Docker-only `getClient()` throws in native mode. Custom waits can use `RuntimeState` instead.
- Connections time out after 3 seconds. Ordinary requests allow 20 seconds, exec start 60 and pulls 180. A timeout does not guarantee cancellation inside the engine. Response and archive sizes are limited to 32 MiB, helper requests to 8 MiB. The SDK does not expose a build, Compose or copy-from-container API. Module-specific behavior is not guaranteed by the generic container tests.

## Docker environment variables

### `DOCKER_HOST`

Defines where the Docker API is available.  
Examples:

```bash
export DOCKER_HOST=tcp://127.0.0.1:2375
export DOCKER_HOST=unix:///var/run/docker.sock
```

### `TESTCONTAINERS_HOST_OVERRIDE`

Overrides the host address returned by Testcontainers when your tests need a custom endpoint:

```bash
export TESTCONTAINERS_HOST_OVERRIDE=127.0.0.1
```

## Running inside containers with Docker

If your tests run inside another container:

- Mount the Docker socket.
- Ensure network routing from test container to started containers is valid.
- Set host overrides when needed for your CI/network topology.

For startup and connectivity failures, see [troubleshooting](troubleshooting.md).
