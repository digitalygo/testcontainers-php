<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Formal;

use RuntimeException;

final class DockerStartup
{
    private int $attempt = 0;
    private string $phase = 'create';
    private ?string $builder = null;
    private ?string $owned = null;
    private ?string $failure = null;
    private ?string $reported = null;
    private ?string $inspected = null;
    private ?string $result = null;
    /** @var list<string> */
    private array $deletes = [];

    /** @return iterable<string, self> */
    private function next(): iterable
    {
        if ($this->phase === 'create') {
            foreach (['reject', 'lost', 'malformed', 'missing', 'valid'] as $reply) {
                $next = clone $this;
                $next->attempt++;
                if ($reply === 'valid') {
                    $next->owned = $next->builder = "id$next->attempt";
                    $next->phase = 'copy';
                } elseif ($reply === 'missing' && $next->attempt === 1) {
                    $next->phase = 'pull';
                } else {
                    $next->failure = $next->reported = $reply;
                    $next->phase = 'done';
                }
                yield $reply => $next;
            }
        } elseif ($this->phase === 'inspect') {
            foreach (['match', 'absent', 'mismatch', 'no-id', 'null', 'raw', 'error'] as $result) {
                $next = clone $this;
                $next->inspected = $this->owned;
                $next->result = $result;
                if ($result === 'match') {
                    $next->phase = 'delete';
                } else {
                    $next->reported = $next->failure;
                    $next->phase = 'done';
                }
                yield "inspect:$result" => $next;
            }
        } elseif ($this->phase === 'delete') {
            foreach (['removed', 'absent', 'error'] as $result) {
                $next = clone $this;
                $next->deletes[] = 'force:' . $next->owned;
                $next->reported = $next->failure;
                $next->phase = 'done';
                yield $result => $next;
            }
        } elseif ($this->phase === 'done') {
            if ($this->attempt === 1) {
                $next = new self();
                $next->attempt = $this->attempt;
                $next->builder = $this->builder;
                yield 'reuse' => $next;
            }
        } else {
            $next = clone $this;
            $next->phase = match ($this->phase) {
                'pull' => 'create', 'copy' => 'start', 'start' => 'wait', 'wait' => 'done',
                default => throw new RuntimeException("Unknown phase: $this->phase"),
            };
            yield $this->phase . ':ok' => $next;

            foreach (['unchanged', 'overwritten'] as $mutation) {
                $next = clone $this;
                if ($mutation === 'overwritten') {
                    $next->builder = 'foreign';
                }
                $next->failure = $this->phase;
                if ($this->phase === 'pull') {
                    $next->reported = $next->failure;
                    $next->phase = 'done';
                } else {
                    $next->phase = 'inspect';
                }
                yield "$this->phase:fail:$mutation" => $next;
            }
        }
    }

    public function explore(int &$states, int &$edges, string $trace = ''): void
    {
        $states++;
        $created = in_array($this->phase, ['copy', 'start', 'wait', 'inspect', 'delete'], true)
            || ($this->phase === 'done' && in_array($this->failure, [null, 'copy', 'start', 'wait'], true));
        $expectedId = $created ? "id$this->attempt" : null;
        $finished = $this->phase === 'done';
        $checked = $created && $this->failure !== null && ($finished || $this->phase === 'delete');
        $authorized = $checked && $this->result === 'match';
        if ($this->owned !== $expectedId || $this->inspected !== ($checked ? $expectedId : null)
            || ($this->result !== null) !== $checked || (!$finished && ($this->phase === 'delete') !== $authorized)
            || $this->deletes !== ($finished && $authorized ? ["force:$expectedId"] : [])
            || $this->reported !== ($finished ? $this->failure : null) || $this->attempt > 2) {
            throw new RuntimeException("Unsafe Docker startup: $trace");
        }
        $terminal = true;
        foreach ($this->next() as $action => $next) {
            $terminal = false;
            $edges++;
            $next->explore($states, $edges, "$trace $action");
        }
        if ($terminal && (!$finished || $this->attempt !== 2)) {
            throw new RuntimeException("Unexpected terminal state: $trace");
        }
    }
}

$states = $edges = 0;
(new DockerStartup())->explore($states, $edges);
echo "Docker startup: $states states, $edges edges\n";
