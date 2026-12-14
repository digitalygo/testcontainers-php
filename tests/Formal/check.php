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
    private int $failures = 0;
    private ?string $pending = null;

    /** @var array<string,string> allocation intent and captured identity */
    private array $journal = [];
    /** @var array<string,string> actual object at each name */
    private array $engine = [];
    /** @var array<string,true> successful DELETE effects */
    private array $removed = [];

    /** @return iterable<string,self> */
    public function next(): iterable
    {
        if ($this->closed) {
            return;
        }
        if (!$this->closing) {
            $next = clone $this;
            $next->closing = true;
            yield 'parent dies or closes' => $next;
        }
        if (!$this->ready && !$this->closing) {
            $next = clone $this;
            $next->ready = true;
            yield 'helper ready' => $next;
        }
        foreach ($this->journal as $kind => $identity) {
            if ($identity === 'original' && ($this->engine[$kind] ?? null) === 'ours') {
                foreach (['foreign', 'same labels new id', 'absent'] as $replacement) {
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
                foreach (['reply', 'lost reply'] as $outcome) {
                    $next = clone $this;
                    $next->pending = null;
                    if ($outcome === 'reply' && $this->engine[$kind] === 'ours') {
                        $next->journal[$kind] = 'original';
                    } else {
                        // Fail the call. Reconcile this intent before another allocation or final drain.
                        $next->journal[$kind] = 'unknown';
                    }
                    yield "$kind $outcome" => $next;
                }
            }
            return;
        }
        $unknown = array_search('unknown', $this->journal, true);
        if ($this->ready && !$this->closing && $unknown === false) {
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
            if (!$this->closing && $kind !== $unknown && $kind !== 'container') {
                continue;
            }
            if ($this->failures < self::RETRIES) {
                $next = clone $this;
                ++$next->failures;
                yield "transient failure $kind" => $next;
            }
            $next = clone $this;
            $labelsMatch = in_array($this->engine[$kind], ['ours', 'same labels new id'], true);
            $idMatches = $this->journal[$kind] === 'unknown' || $this->engine[$kind] !== 'same labels new id';
            if ($labelsMatch && $idMatches) {
                $next->removed[$kind] = true;
                $next->engine[$kind] = 'absent';
            }
            unset($next->journal[$kind]);
            yield "reconcile $kind" => $next;
            break;
        }
    }

    public function check(self $previous): void
    {
        if (!$this->ready && ($this->engine || $this->journal)) {
            throw new LogicException('Allocation before readiness');
        }
        if ($previous->closing && array_diff_key($this->journal, $previous->journal)) {
            throw new LogicException('New intent during teardown');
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
        if ($terminal !== $this->closed) {
            throw new LogicException('Deadlock: ' . implode(' -> ', $trace));
        }
        $visited[$key] = true;
    }
}

$visited = [];
$edges = 0;
(new Lifecycle())->explore($visited, $edges);
printf("PASS %d states, %d transitions, no deadlocks, cycles or invariant violations\n", count($visited), $edges);
