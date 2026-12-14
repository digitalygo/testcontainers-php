<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Formal;

use LogicException;

/** Finite transition model, not loaded by the SDK. See README.md for assumptions and mapping. */
final class Lifecycle
{
    private const ORDER = ['container', 'network', 'volume'];
    private const RETRIES = 2;

    private bool $ready = false;
    private bool $closing = false;
    private bool $closed = false;
    private bool $incomplete = false;
    private bool $refused = false;
    private int $failures = 0;
    private ?string $pending = null;

    /** @var array<string,string> allocation intent and captured identity */
    private array $journal = [];
    /** @var array<string,string> actual object at each name */
    private array $engine = [];
    /** @var array<string,true> successful DELETE effects */
    private array $removed = [];

    private function unresolved(): ?string
    {
        foreach ($this->journal as $kind => $status) {
            if ($status === 'unknown' || $status === 'unverified') {
                return $kind;
            }
        }
        return null;
    }

    /** @return iterable<string,self> */
    public function next(): iterable
    {
        if ($this->closed || $this->incomplete) {
            return;
        }
        if (!$this->closing) {
            $next = clone $this;
            $next->closing = true;
            $next->refused = false;
            yield 'parent dies or closes' => $next;
        }
        if (!$this->ready && !$this->closing) {
            $next = clone $this;
            $next->ready = true;
            yield 'helper ready' => $next;
        }
        foreach ($this->journal as $kind => $identity) {
            if ($identity === 'unknown' && $this->engine[$kind] === 'absent') {
                $next = clone $this;
                $next->engine[$kind] = 'ours';
                yield "late POST $kind becomes visible" => $next;
            }
            if (in_array($identity, ['original', 'unverified'], true) && $this->engine[$kind] === 'ours') {
                foreach (['foreign', 'same labels new id', 'renamed', 'absent'] as $replacement) {
                    $next = clone $this;
                    $next->engine[$kind] = $replacement;
                    yield "$kind replaced: $replacement" => $next;
                }
            }
        }
        if ($this->pending !== null) {
            $kind = $this->pending;
            if (!isset($this->engine[$kind])) {
                foreach (['ours', 'foreign', 'absent'] as $outcome) {
                    $next = clone $this;
                    $next->engine[$kind] = $outcome;
                    yield "POST $kind: $outcome" => $next;
                }
            } else {
                $results = match ($this->engine[$kind]) {
                    'ours' => ['original', 'unverified', 'unknown'],
                    'foreign' => ['conflict', 'unknown'],
                    default => ['unknown'],
                };
                foreach ($results as $outcome) {
                    $next = clone $this;
                    $next->pending = null;
                    if ($outcome === 'conflict') {
                        unset($next->journal[$kind]);
                    } else {
                        $next->journal[$kind] = $outcome;
                    }
                    yield "$kind $outcome" => $next;
                }
            }
            return;
        }
        $unknown = $this->unresolved();
        if ($unknown !== null && !$this->closing && !$this->refused) {
            $next = clone $this;
            $next->refused = true;
            yield 'compensation inconclusive, refuse another allocation' => $next;
        }
        if ($this->ready && !$this->closing && $unknown === null) {
            foreach (self::ORDER as $kind) {
                if (isset($this->engine[$kind])) {
                    continue;
                }
                $next = clone $this;
                $next->pending = $kind;
                $next->journal[$kind] = 'intent';
                yield "record intent $kind" => $next;
            }
        }
        if ($this->closing && !$this->journal) {
            $next = clone $this;
            $next->closed = true;
            yield 'finish' => $next;
        }
        foreach (self::ORDER as $kind) {
            if (!isset($this->journal[$kind])) {
                continue;
            }
            if (!$this->closing && $kind !== ($this->refused ? 'container' : ($unknown ?? 'container'))) {
                continue;
            }
            if ($this->failures < self::RETRIES) {
                $next = clone $this;
                ++$next->failures;
                yield "transient failure $kind" => $next;
                if ($kind !== 'container' && $this->journal[$kind] !== 'unknown') {
                    yield "name miss $kind, confirmation positive or inconclusive" => $next;
                }
            }
            $object = $this->engine[$kind];
            // Absent means a full-ID miss or corroborated dependency absence, not a name miss alone.
            $absent = $object === 'absent' && $this->journal[$kind] !== 'unknown';
            if ($this->closing) {
                // Persistent lookup failure, ownership uncertainty or an unobservable POST exhausts the drain.
                $next = clone $this;
                $next->incomplete = true;
                yield "deadline with unresolved $kind" => $next;
            }
            if ($object === 'ours' || $absent) {
                $next = clone $this;
                if (!$absent) {
                    $next->removed[$kind] = true;
                    $next->engine[$kind] = 'absent';
                }
                if (!$absent && $this->failures < self::RETRIES) {
                    $retry = clone $next;
                    ++$retry->failures;
                    if ($retry->journal[$kind] === 'unknown') {
                        $retry->journal[$kind] = 'unverified';
                    }
                    yield "DELETE $kind committed, readback failed" => $retry;
                }
                unset($next->journal[$kind]);
                if ($kind === $unknown) {
                    $next->refused = false;
                }
                yield "reconcile $kind" => $next;
            }
            if ($kind === 'container') {
                break;
            }
        }
    }

    public function check(self $previous): void
    {
        if (!$this->ready && ($this->engine || $this->journal)) {
            throw new LogicException('Allocation before readiness');
        }
        if (($previous->closing || $previous->unresolved() !== null || $previous->pending !== null)
            && array_diff_key($this->journal, $previous->journal)) {
            throw new LogicException('New intent during teardown or unresolved creation');
        }
        foreach (array_diff_key($previous->journal, $this->journal) as $kind => $status) {
            $rejected = $status === 'intent' && $this->engine[$kind] === 'foreign';
            $knownAbsent = $status !== 'unknown' && $status !== 'intent' && $previous->engine[$kind] === 'absent';
            $deleted = isset($this->removed[$kind]) && !isset($previous->removed[$kind]);
            if (!$rejected && !$knownAbsent && !$deleted) {
                throw new LogicException('Retired intent without evidence');
            }
        }
        if ($this->incomplete && (!$this->closing || !$this->journal || $this->closed || $this->journal !== $previous->journal)) {
            throw new LogicException('Invalid deadline acknowledgement');
        }
        foreach ($this->engine as $kind => $object) {
            if ($object === 'ours' && !isset($this->journal[$kind])) {
                throw new LogicException('Untracked effect');
            }
            if (($previous->engine[$kind] ?? null) !== $object && $object === 'absent' && isset($this->removed[$kind])) {
                if (($previous->engine[$kind] ?? null) !== 'ours' || isset($previous->removed[$kind])) {
                    throw new LogicException('Foreign, replaced or repeated DELETE');
                }
                if ($this->closing && $kind !== 'container' && isset($previous->journal['container'])) {
                    throw new LogicException('Dependency removed before its container');
                }
            }
        }
        if ($this->closed && ($this->journal || $this->pending !== null || in_array('ours', $this->engine, true))) {
            throw new LogicException('Closed with outstanding work');
        }
    }

    /** @param array<string,bool> $visited
     * @param list<string> $trace
     */
    public function explore(array &$visited, int &$edges, array $trace = []): void
    {
        $key = serialize($this);
        if (isset($visited[$key])) {
            if (!$visited[$key]) {
                throw new LogicException('Cycle: ' . implode(' -> ', $trace));
            }
            return;
        }
        $visited[$key] = false;
        $terminal = true;
        foreach ($this->next() as $action => $state) {
            $terminal = false;
            ++$edges;
            try {
                $state->check($this);
            } catch (LogicException $counterexample) {
                throw new LogicException($counterexample->getMessage() . ': ' . implode(' -> ', [...$trace, $action]));
            }
            $state->explore($visited, $edges, [...$trace, $action]);
        }
        if ($terminal !== ($this->closed || $this->incomplete)) {
            throw new LogicException('Deadlock: ' . implode(' -> ', $trace));
        }
        $visited[$key] = true;
    }
}

$visited = [];
$edges = 0;
(new Lifecycle())->explore($visited, $edges);
printf("PASS %d states, %d transitions, no deadlocks, cycles or invariant violations\n", count($visited), $edges);
