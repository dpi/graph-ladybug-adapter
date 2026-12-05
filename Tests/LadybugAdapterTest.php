<?php

/*
 * This file is part of dpi/graph-ladybug-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\Ladybug\Tests;

use Dpi\Graph\Adapter;
use Dpi\Graph\Adapter\Bridge\Ladybug;
use Dpi\Graph\AdapterGraphStore;
use Dpi\Graph\Id;
use Dpi\Graph\Node;
use Dpi\Graph\Props;
use Dpi\Graph\Source;
use Dpi\Graph\Support;
use Dpi\Graph\Tests;
use Ladybug\Connection;
use Ladybug\Database;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

use function Safe\json_decode;

/**
 * Runs the contract against an in-memory LadybugDB.
 *
 * Skipped without ext-ladybug.
 *
 * The tests share one database, which the contract setUp() empties before each
 * test. Each database reserves a large range of address space, and PHPUnit
 * keeps finished tests alive, so one database per test ran out after about 30.
 */
#[RequiresPhpExtension('ladybug')]
#[Group('ladybug')]
final class LadybugAdapterTest extends Tests\Contract\AbstractGraphAdapterContract
{
    private static ?Connection $connection = null;

    #[\Override]
    protected function createAdapter(): Adapter\GraphAdapterInterface
    {
        return new Ladybug\LadybugAdapter(self::$connection ??= self::inMemory());
    }

    /**
     * Tables from the layout before nodes had qualified ids are dropped and
     * made again.
     */
    public function testSchemaUpgrade(): void
    {
        $namespace = static::$namespace . '_old';
        $store = new AdapterGraphStore($this->adapter->withNamespace($namespace));
        $store->drop();
        self::$connection?->run("CREATE NODE TABLE Node_{$namespace}(id STRING, props STRING, PRIMARY KEY(id))");

        try {
            $store->ensureSchema();
            $store->upsertNode(Id\NodeId::of('LON'), Props\NodeProps::of(['name' => 'London']));
            self::assertSame('London', $store->loadNode(Id\NodeId::of('LON'))?->props['name']);
        } finally {
            $store->drop();
        }
    }

    /**
     * Every property of a generated graph reads back exactly, after an import
     * and after a second import that merges into existing rows.
     *
     * The six nodes of the contract cannot catch the batched-write bugs of
     * LadybugDB 0.19 on bigger tables.
     */
    public function testRoundTrip(): void
    {
        // A failed import first: the nodes' COPY ran, then the edge is refused.
        // If the failure rolled the COPY back, the imports below would store
        // corrupted rows.
        try {
            $this->store->import(Node\Nodes::fromArray(['X1' => [], 'X2' => []]), Tests\Fixture\Edges::of([['X1', 'nowhere', []]]));
            self::fail('An edge to an unknown node was accepted');
        } catch (\InvalidArgumentException) {
        }

        // more than one import chunk
        $graph = new Source\Bench\GraphGenerator(6000, degree: 4, seed: 3);
        $this->store->reset();
        $this->store->import($graph->nodes(), $graph->edges());
        // Updates every other node and edge, and adds a property to each.
        $this->store->import(
            (static function () use ($graph): \Generator {
                foreach ($graph->nodes() as $node => $props) {
                    if (0 === crc32($node->id()->value) % 2) {
                        yield $node => Props\NodeProps::of(['touched' => $node->id()->value]);
                    }
                }
            })(),
            (static function () use ($graph): \Generator {
                foreach ($graph->edges() as $edge => $props) {
                    [$from, $to] = [$edge->from->id(), $edge->to->id()];
                    if (0 === crc32("{$from}>{$to}") % 2) {
                        yield $edge => Props\EdgeProps::of(['touched' => "{$from}>{$to}"]);
                    }
                }
            })(),
        );

        $expected = [];
        foreach ($graph->nodes() as $node => $props) {
            $id = $node->id()->value;
            $expected[$id] = 0 === crc32($id) % 2 ? [...$props->toArray(), 'touched' => $id] : $props->toArray();
        }
        // the namespace tables (see LadybugAdapter::withNamespace())
        $node = 'Node_' . static::$namespace;
        $edge = 'EDGE_' . static::$namespace;
        $actual = [];
        foreach (self::$connection?->query("MATCH (n:{$node}) RETURN n.qualifiedId AS id, n.props AS props") ?? [] as $row) {
            $actual[Adapter\Storage\StorageIds::split(Support\Value::string($row['id']))[1]] = json_decode(Support\Value::string($row['props']), true);
        }
        self::assertEquals($expected, $actual);

        $expected = [];
        foreach ($graph->edges() as $generated => $props) {
            $key = "{$generated->from->id()}>{$generated->to->id()}";
            $expected[$key] = array_replace($expected[$key] ?? [], $props->toArray());
        }
        foreach ($expected as $key => $props) {
            if (0 === crc32($key) % 2) {
                $expected[$key]['touched'] = $key;
            }
        }
        $actual = [];
        $rows = 0;
        foreach (self::$connection?->query("MATCH (a:{$node})-[e:{$edge}]->(b:{$node}) RETURN a.qualifiedId AS src, b.qualifiedId AS dst, e.props AS props") ?? [] as $row) {
            $actual[Adapter\Storage\StorageIds::split(Support\Value::string($row['src']))[1] . '>' . Adapter\Storage\StorageIds::split(Support\Value::string($row['dst']))[1]] = json_decode(Support\Value::string($row['props']), true);
            $rows++;
        }
        // A duplicate edge would share a key with the original edge.
        self::assertCount($rows, $actual, 'duplicate edge');
        self::assertEquals($expected, $actual);
    }

    /**
     * A connection to a new in-memory database.
     */
    public static function inMemory(): Connection
    {
        return Database::inMemory()->connect();
    }
}
