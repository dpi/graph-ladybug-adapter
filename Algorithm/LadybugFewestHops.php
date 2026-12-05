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
use Dpi\Graph\Traversal;

/**
 * The native LadybugDB `SHORTEST` for a search without a filter between two
 * different nodes.
 *
 * Properties are a JSON column, so `SHORTEST` cannot test the properties, and
 * $fallback searches in PHP for a filtered search.
 */
final readonly class LadybugFewestHops implements Algorithm\FewestHops\FewestHops
{
    /**
     * @param \Closure(string, string, int): ?Traversal\Path $shortest
     *   runs `SHORTEST` from one qualified id to another
     */
    public function __construct(
        private \Closure $shortest,
        private Adapter\Storage\StorageIds $ids,
        private Algorithm\FewestHops\FewestHops $fallback,
    ) {
    }

    public function find(Algorithm\FewestHops\FewestHopsQuery $query): ?Traversal\Path
    {
        [$from, $to] = $this->ids->qualifiedList($query->from, $query->to);
        // SHORTEST needs two different ends.
        if (null !== $query->filter || $from === $to) {
            return $this->fallback->find($query);
        }

        return ($this->shortest)($from, $to, $query->maxHops);
    }
}
