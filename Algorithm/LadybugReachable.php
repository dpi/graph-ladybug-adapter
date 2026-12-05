<?php

/*
 * This file is part of dpi/graph-ladybug-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\Ladybug\Algorithm;

use Dpi\Graph\Adapter;
use Dpi\Graph\Algorithm;
use Dpi\Graph\Node;
use Dpi\Graph\Traversal;

/**
 * The native LadybugDB `SHORTEST` for a search without a filter or terminals
 * that follows edges forwards. $fallback searches in PHP for any other search.
 *
 * `SHORTEST` gives one route to each node, which may not have the lowest `via`.
 * So find() reads the edges into each reached node, and keeps the lowest `via`.
 */
final readonly class LadybugReachable implements Algorithm\Reachable\Reachable
{
    /**
     * @param \Closure(string, int): array<string, array{hops: int, node: Node\NodeWithProps}> $shortest
     *   the nodes within the hops, by qualified id
     * @param \Closure(list<string>): iterable<array{0: string, 1: string}> $into
     *   the edges into the nodes, as [from, to]
     */
    public function __construct(
        private \Closure $shortest,
        private \Closure $into,
        private Adapter\Storage\StorageIds $ids,
        private Algorithm\Reachable\Reachable $fallback,
    ) {
    }

    public function find(Algorithm\Reachable\ReachableQuery $query): Traversal\ReachableResult
    {
        if (null !== $query->filter || Traversal\Direction::Out !== $query->direction || !$query->terminals->isEmpty()) {
            return $this->fallback->find($query);
        }

        $from = $this->ids->qualified($query->from);
        $found = ($this->shortest)($from, $query->maxHops);
        unset($found[$from]);

        $hops = array_map(static fn (array $f): int => $f['hops'], $found) + [$from => 0];
        $via = [];
        foreach (array_chunk(array_map(strval(...), array_keys($found)), 1000) as $chunk) {
            foreach (($this->into)($chunk) as [$src, $dst]) {
                if (($hops[$src] ?? -1) === $found[$dst]['hops'] - 1 && (!isset($via[$dst]) || strcmp($src, $via[$dst]) < 0)) {
                    $via[$dst] = $src;
                }
            }
        }

        // Sort in PHP rather than in Cypher, so ids compare exactly as in
        // CompactGraph::reachable().
        $ids = array_map(strval(...), array_keys($found));
        usort($ids, static fn (string $a, string $b): int => 0 !== ($byHops = $found[$a]['hops'] <=> $found[$b]['hops']) ? $byHops : strcmp($a, $b));

        return Traversal\ReachableResult::of(array_map(
            fn (string $id): array => ['node' => $found[$id]['node'], 'hops' => $found[$id]['hops'], 'via' => $this->ids->id($via[$id])],
            $ids,
        ));
    }
}
