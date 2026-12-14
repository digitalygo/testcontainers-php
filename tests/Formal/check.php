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

/** Refine a network/volume slot up to its handoff to Lifecycle reconciliation. */
final class Factory
{
    private const LIMIT = 3;
    private int $attempt = 0;
    private bool $alive = true;
    private string $phase = 'admit';
    private ?int $intent = null;
    /** @var list<int> symbolic names with independent allocation labels */
    private array $rejected = [];

    public function __construct(private bool $automatic)
    {
    }

    /** @return iterable<string,self> */
    private function next(): iterable
    {
        if ($this->phase === 'admit') {
            if (!$this->alive) {
                return;
            }
            $dead = clone $this;
            $dead->alive = false;
            yield 'detect loss' => $dead;
            $next = clone $this;
            $next->intent = ++$next->attempt;
            $next->phase = 'posted';
            yield 'record fresh intent and POST' => $next;
        } elseif ($this->phase === 'posted') {
            if ($this->alive) {
                $dead = clone $this;
                $dead->alive = false;
                yield 'death during POST' => $dead;
            }
            foreach (['conflict', 'unknown', 'unverified', 'original'] as $result) {
                $next = clone $this;
                $next->phase = $result;
                if ($result === 'conflict') {
                    $next->rejected[] = $this->attempt;
                    $next->intent = null;
                    if ($this->automatic && $this->attempt < self::LIMIT) {
                        $next->phase = 'admit';
                    }
                }
                yield $result => $next;
            }
        }
    }

    public function explore(int &$states, int &$edges): void
    {
        ++$states;
        $terminal = true;
        foreach ($this->next() as $input => $next) {
            $terminal = false;
            ++$edges;
            if ($next->attempt > ($this->automatic ? self::LIMIT : 1)
                || ($next->attempt !== $this->attempt && (!$this->alive || $this->intent !== null
                    || count($this->rejected) !== $this->attempt || $next->intent !== $this->attempt + 1))) {
                throw new LogicException("Invalid retry on $input after $this->attempt attempts");
            }
            if (($input === 'conflict') !== (count($next->rejected) > count($this->rejected))
                || ($next->intent !== null && in_array($next->intent, $next->rejected, true))
                || ($this->intent !== null && $input !== 'conflict' && $next->intent !== $this->intent)) {
                throw new LogicException("Lost intent or adopted collision on $input");
            }
            $next->explore($states, $edges);
        }
        if ($terminal && ($this->phase === 'posted' || ($this->phase === 'admit' && $this->alive)
            || ($this->phase === 'conflict' && $this->automatic && $this->attempt < self::LIMIT))) {
            throw new LogicException("Premature termination at $this->phase");
        }
    }
}

/** Refine the Lifecycle volume slot after identity capture, including compensation. */
final class VolumeRemoval
{
    private int $passes = 0;
    private int $sent = 0;
    private int $rejected = 0;
    private bool $present = true;
    private bool $passive = false;
    private string $phase = 'inspect';

    /** @return iterable<string,self> */
    private function next(): iterable
    {
        if ($this->phase === 'inspect') {
            $deadline = clone $this;
            $deadline->phase = 'incomplete';
            yield 'deadline' => $deadline;
            if ($this->passes === 4) {
                return;
            }
            $next = clone $this;
            ++$next->passes;
            yield 'inconclusive lookup or confirmation' => $next;
            if (!$this->present) {
                $closed = clone $next;
                $closed->phase = 'closed';
                yield 'inspect and exists both absent' => $closed;
            } else {
                $owned = clone $next;
                if (!$this->passive) {
                    $owned->phase = 'verified';
                }
                yield 'exact owned object seen' => $owned;
                if ($this->sent > $this->rejected) {
                    $late = clone $this;
                    $late->present = false;
                    yield 'late DELETE effect' => $late;
                }
            }
        } elseif ($this->phase === 'verified') {
            $next = clone $this;
            ++$next->sent;
            $next->passive = true;
            $next->phase = 'sent';
            yield 'send DELETE' => $next;
        } elseif ($this->phase === 'sent') {
            foreach (['in use', 'ambiguous', 'committed'] as $reply) {
                $next = clone $this;
                $next->phase = 'inspect';
                if ($reply === 'in use') {
                    ++$next->rejected;
                    $next->passive = false;
                } elseif ($reply === 'committed') {
                    $next->present = false;
                }
                yield $reply => $next;
            }
        }
    }

    public function explore(int &$states, int &$edges, string $trace = ''): void
    {
        ++$states;
        $terminal = true;
        foreach ($this->next() as $input => $next) {
            ++$edges;
            $terminal = false;
            $path = "$trace -> $input";
            // A second outstanding name lookup could resolve to the independent prefix control.
            if ($next->sent !== $this->sent && ($this->phase !== 'verified' || !$this->present || $this->sent !== $this->rejected)) {
                throw new LogicException("Unsafe name DELETE: $path");
            }
            if (($next->rejected !== $this->rejected) !== ($input === 'in use')
                || ($next->phase === 'closed' && ($this->present || $input !== 'inspect and exists both absent'))) {
                throw new LogicException("Unjustified retry or retirement: $path");
            }
            $next->explore($states, $edges, $path);
        }
        if ($terminal !== in_array($this->phase, ['closed', 'incomplete'], true)) {
            throw new LogicException("Invalid removal termination: $trace");
        }
    }
}

$volumeStates = $volumeEdges = 0;
(new VolumeRemoval())->explore($volumeStates, $volumeEdges);
printf("PASS volume removal %d states, %d transitions\n", $volumeStates, $volumeEdges);

$factoryStates = $factoryEdges = 0;
foreach ([true, false] as $automatic) {
    (new Factory($automatic))->explore($factoryStates, $factoryEdges);
}
printf("PASS factory %d states, %d transitions\n", $factoryStates, $factoryEdges);

$visited = [];
$edges = 0;
(new Lifecycle())->explore($visited, $edges);
printf("PASS %d states, %d transitions, no deadlocks, cycles or invariant violations\n", count($visited), $edges);
