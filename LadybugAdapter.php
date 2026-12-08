<?php

/*
 * This file is part of dpi/graph-ladybug-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\Ladybug;

use Dpi\Graph\Adapter;
use Dpi\Graph\Adapter\Bridge\Ladybug;
use Dpi\Graph\Algorithm;
use Dpi\Graph\Filter;
use Dpi\Graph\Id;
use Dpi\Graph\Node;
use Dpi\Graph\Profile;
use Dpi\Graph\Props;
use Dpi\Graph\Support;
use Dpi\Graph\Traversal;
use Ladybug\Connection;
use Ladybug\QueryResult;

use function Safe\preg_replace;

use Symfony\Component\Stopwatch\Stopwatch;

/**
 * A GraphAdapterInterface backed by LadybugDB (the Kuzu fork), an embedded
 * graph database in a single file, through crazy-goat/ladybug-php.
 *
 * Properties are a JSON column, so native `SHORTEST` handles only unfiltered
 * fewest hops and reachable. Other searches read the reachable part of the
 * graph in one query (neighbourhood()) and search in PHP. Only one process at a
 * time can open a database for writing. The queries work around several
 * LadybugDB and client bugs.
 *
 * @phpstan-import-type EdgeRow from Adapter\Query\EdgeQuery
 */
final class LadybugAdapter implements Adapter\GraphAdapterInterface, Adapter\Profile\LoadReporterInterface, Adapter\Storage\NodeFactoryAwareInterface, Adapter\Storage\PropsFactoryAwareInterface, Algorithm\Search\Source\SearchSourceInterface
{
    use Adapter\Storage\IdPropertyTrait;
    use Adapter\Storage\NodeFactoryAwareTrait;
    use Adapter\Storage\PropsFactoryAwareTrait;
    use Algorithm\AlgorithmProviderTrait;

    /**
     * Rows per import transaction, so also rows per COPY (about 30 ms each,
     * however few rows) and per lookup of the existing rows.
     */
    private const IMPORT_CHUNK = 5000;

    /**
     * Below this many new rows, each row is created with a separate statement
     * (about 0.5 ms a row), because a COPY costs about 30 ms however few rows
     * the COPY loads.
     */
    private const COPY_MIN_ROWS = 100;

    /**
     * From this many ids up, reading the edges leaving those nodes UNWINDs the
     * ids.
     *
     * Below this many, `IN` is faster (measured on 10k nodes).
     */
    private const UNWIND_MIN_IDS = 200;

    /**
     * Joins the items of a list sent as one string parameter. json_encode()
     * escapes this character, so encoded props never contain the separator.
     */
    private const SEPARATOR = "\x1f";

    /**
     * The tables, in the order of creation.
     */
    private const TABLES = ['Node', 'EDGE', 'SavedPath', 'STEP'];

    /**
     * The pattern for a namespace: the characters a table name may contain
     * without quoting, because table names end with the namespace
     * (Node_<namespace>, …).
     *
     * A namespace is lower case, because LadybugDB table names are not
     * case-sensitive, so Node_Ab and Node_ab would be the same table.
     */
    private const NAMESPACE_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';
    private const NAMESPACE_RULE = 'a lower-case letter then up to 63 lower-case letters, digits or underscores';

    private ?Profile\GraphLoad $lastLoad = null;

    /**
     * @param string|null $namespace
     *   see withNamespace()
     */
    public function __construct(
        private readonly Connection $db,
        private readonly ?string $namespace = null,
    ) {
        Adapter\Storage\GraphNamespace::check($namespace, self::NAMESPACE_PATTERN, self::NAMESPACE_RULE);
        // SHORTEST refuses an upper bound above this setting, which defaults to
        // 30.
        $this->db->run('CALL var_length_extend_max_depth=' . Algorithm\FewestHops\FewestHopsQuery::MAX_HOPS);
    }

    /**
     * First drops tables from the layout before nodes had qualified ids (a node
     * table without qualifiedId).
     *
     * A graph in those tables cannot be read, and is loaded again from the
     * graph sources.
     */
    public function ensureSchema(): void
    {
        [$node, $edge, $path, $step] = array_map($this->table(...), self::TABLES);
        if (in_array(strtolower($node), $this->tables(), true)
            && !in_array('qualifiedid', array_map(static fn (array $row): string => strtolower(Support\Value::string($row['name'])), $this->db->query("CALL table_info('{$node}') RETURN name")->fetchAll()), true)) {
            $this->drop();
        }
        foreach ([
            "CREATE NODE TABLE IF NOT EXISTS {$node}(qualifiedId STRING, props STRING, PRIMARY KEY(qualifiedId))",
            "CREATE REL TABLE IF NOT EXISTS {$edge}(FROM {$node} TO {$node}, props STRING)",
            "CREATE NODE TABLE IF NOT EXISTS {$path}(id STRING, props STRING, PRIMARY KEY(id))",
            "CREATE REL TABLE IF NOT EXISTS {$step}(FROM {$path} TO {$node}, seq INT64)",
        ] as $ddl) {
            $this->db->run($ddl);
        }
    }

    public function reset(): void
    {
        // Delete by label, so that other namespaces' tables in the same
        // database are left alone.
        $this->run('MATCH (n:Node) DETACH DELETE n');
        $this->run('MATCH (s:SavedPath) DETACH DELETE s');
    }

    /**
     * The table names of a namespace end with the namespace: Node_<namespace>,
     * EDGE_<namespace>, SavedPath_<namespace> and STEP_<namespace>.
     */
    #[\NoDiscard]
    public function withNamespace(?string $namespace): static
    {
        return new self(
            db: $this->db,
            namespace: $namespace,
        )
            |> $this->keepPropsFactory(...)
            |> $this->keepNodeFactory(...)
            |> $this->keepIdProperty(...);
    }

    public function acceptsNamespace(string $namespace): bool
    {
        return 1 === preg_match(self::NAMESPACE_PATTERN, $namespace);
    }

    /**
     * Lists the namespaces that have a node table, Node_<namespace>.
     */
    public function namespaces(): array
    {
        return Adapter\Storage\GraphNamespace::extract(
            array_map(static fn (array $row): string => Support\Value::string($row['name']), $this->db->query('CALL show_tables() RETURN name')->fetchAll()),
            '/^Node_(.+)$/',
            self::NAMESPACE_PATTERN,
        );
    }

    /**
     * Zero when the namespace tables do not exist, because querying a missing
     * table is an error.
     */
    public function counts(): Adapter\GraphCounts
    {
        $count = fn (string $table, string $cypher): int => in_array(strtolower($this->table($table)), $this->tables(), true) ? max(0, Support\Value::int($this->query($cypher)->fetchAll()[0]['n'] ?? 0)) : 0;

        return Adapter\GraphCounts::lazy(
            static fn (): int => $count('Node', 'MATCH (n:Node) RETURN count(n) AS n'),
            static fn (): int => $count('EDGE', 'MATCH (:Node)-[r:EDGE]->(:Node) RETURN count(r) AS n'),
        );
    }

    public function drop(): void
    {
        // Drop the relationship tables first, because a node table cannot be
        // dropped while a relationship table refers to the node table.
        foreach (array_reverse(self::TABLES) as $table) {
            $this->db->run('DROP TABLE IF EXISTS ' . $this->table($table));
        }
    }

    public function upsertNode(Id\NodeId $nodeId, Props\NodePropsInterface $props): void
    {
        $id = $this->storageIds()->qualified($nodeId);
        $this->db->transaction(fn () => $this->writeNodes([$id => $props->toArray()]));
    }

    public function loadNode(Id\NodeId $nodeId): ?Node\NodeWithProps
    {
        $id = $this->storageIds()->qualified($nodeId);
        foreach ($this->query('MATCH (n:Node {qualifiedId: $id}) RETURN n.props AS props', ['id' => $id]) as $row) {
            return $this->nodeOf($id, self::decode($row['props']));
        }

        return null;
    }

    /**
     * The query applies the ids and the order, and also the offset and limit
     * when there are no tests.
     *
     * Properties are JSON, so property tests run in PHP as the rows are read
     * (NodeQuery::select()). Edge tests run through edges(), one chunk of nodes
     * at a time.
     */
    public function nodes(?Filter\Criteria\NodeCriteriaInterface $criteria = null): iterable
    {
        $query = Adapter\Query\NodeQuery::of($criteria, $this->storageIds());
        if ([] === $query->ids) {
            return;
        }

        $params = [];
        $paged = $query->pagedInStorage();
        [$unwind, $lookup] = null === $query->ids ? ['', null] : self::byId($query->ids, $params);
        $cypher = (null === $lookup ? 'MATCH (n:Node)' : "{$unwind}MATCH (n:Node {qualifiedId: {$lookup}})")
            . ' RETURN n.qualifiedId AS id, n.props AS props'
            . ($query->ordered() ? ' ORDER BY id' : '')
            . ($paged && $query->offset > 0 ? " SKIP {$query->offset}" : '')
            . ($paged && null !== $query->limit ? " LIMIT {$query->limit}" : '');
        $rows = (function () use ($cypher, $params): \Generator {
            foreach ($this->query($cypher, $params) as $row) {
                yield Support\Value::string($row['id']) => self::decode($row['props']);
            }
        })();

        foreach ($query->select($rows, $paged, $this->edges(...)) as $id => $props) {
            $node = $this->nodeOf($id, $props, $query->class);

            yield $node->node => $node->props;
        }
    }

    /**
     * Checks first, in the same transaction, whether the node exists, rather
     * than counting the rows of the DELETE as the Cypher adapters do.
     *
     * That keeps the DELETE in a plain form. disconnect() and deletePath() work
     * the same way.
     */
    public function deleteNode(Id\NodeId $nodeId): bool
    {
        $id = $this->storageIds()->qualified($nodeId);

        return true === $this->db->transaction(function () use ($id, $nodeId): bool {
            // DETACH DELETE would also remove the STEPs of a saved path through
            // the node, which would leave a shorter path.
            $onPath = $this->query('MATCH (s:SavedPath)-[:STEP]->(:Node {qualifiedId: $id}) RETURN s.id AS id LIMIT 1', ['id' => $id])->fetchAll();
            if ([] !== $onPath) {
                throw new \InvalidArgumentException("Node '{$nodeId}' is on saved path '" . Support\Value::string($onPath[0]['id']) . "'");
            }
            if ([] === $this->nodeProps([$id])) {
                return false;
            }
            $this->run('MATCH (n:Node {qualifiedId: $id}) DETACH DELETE n', ['id' => $id]);

            return true;
        });
    }

    public function connect(Id\NodeId $fromId, Id\NodeId $toId, Props\EdgePropsInterface $props): void
    {
        [$from, $to] = $this->storageIds()->qualifiedList($fromId, $toId);
        $this->db->transaction(function () use ($from, $to, $fromId, $toId, $props): void {
            if (!$this->allNodesExist([$from, $to])) {
                throw new \InvalidArgumentException("Unknown node: {$fromId} or {$toId}");
            }
            $this->writeEdges([[$from, $to, $props->toArray()]]);
        });
    }

    /**
     * The query applies the start or end nodes (the first of: the ids' start
     * nodes, the start nodes, or the end nodes), and the order, and also the
     * offset and limit when nothing else is tested.
     *
     * Properties are JSON, so property tests, and everything else, run in PHP
     * as the rows are read (EdgeQuery::select()).
     */
    public function edges(?Filter\Criteria\EdgeCriteriaInterface $criteria = null): iterable
    {
        $query = Adapter\Query\EdgeQuery::of($criteria, $this->storageIds(), $this->propsFactory());
        if ($query->none()) {
            return;
        }

        $params = [];
        $starts = null !== $query->ids ? array_column($query->ids, 0) |> array_unique(...) |> array_values(...) : $query->from;
        if (null !== $starts) {
            [$unwind, $lookup] = self::byId($starts, $params);
            $match = "{$unwind}MATCH (a:Node {qualifiedId: {$lookup}})-[e:EDGE]->(b:Node)";
        } elseif (null !== $query->to) {
            [$unwind, $lookup] = self::byId($query->to, $params);
            $match = "{$unwind}MATCH (a:Node)-[e:EDGE]->(b:Node {qualifiedId: {$lookup}})";
        } else {
            $match = 'MATCH (a:Node)-[e:EDGE]->(b:Node)';
        }
        $paged = $query->pagedInStorage();
        $cypher = $match
            . ' RETURN a.qualifiedId AS src, b.qualifiedId AS dst, e.props AS props'
            . ($query->ordered() ? ' ORDER BY src, dst' : '')
            . ($paged && $query->offset > 0 ? " SKIP {$query->offset}" : '')
            . ($paged && null !== $query->limit ? " LIMIT {$query->limit}" : '');
        $rows = (function () use ($cypher, $params): \Generator {
            foreach ($this->query($cypher, $params) as $row) {
                yield [Support\Value::string($row['src']), Support\Value::string($row['dst']), self::decode($row['props'])];
            }
        })();

        yield from $query->select($rows, $paged);
    }

    public function disconnect(Id\NodeId $fromId, Id\NodeId $toId): bool
    {
        [$from, $to] = $this->storageIds()->qualifiedList($fromId, $toId);

        return true === $this->db->transaction(function () use ($from, $to): bool {
            if ([] === $this->edgeProps([[$from, $to]])) {
                return false;
            }
            $this->run('MATCH (:Node {qualifiedId: $from})-[e:EDGE]->(:Node {qualifiedId: $to}) DELETE e', ['from' => $from, 'to' => $to]);

            return true;
        });
    }

    public function savePath(Id\PathId $pathId, array $nodeIds, Props\Props $pathProps): void
    {
        [$id, $nodeIds, $props] = [$pathId->value, $this->storageIds()->qualifiedList(...$nodeIds), $pathProps->toArray()];
        $this->db->transaction(function () use ($id, $nodeIds, $props): void {
            if (!$this->allNodesExist($nodeIds)) {
                throw new \InvalidArgumentException('Unknown node in path');
            }

            $existing = $this->query('MATCH (s:SavedPath {id: $id}) RETURN s.props AS props', ['id' => $id])->fetchAll();
            $this->run(
                [] === $existing ? 'CREATE (:SavedPath {id: $id, props: $props})' : 'MATCH (s:SavedPath {id: $id}) SET s.props = $props',
                ['id' => $id, 'props' => self::encode(array_replace(self::decode($existing[0]['props'] ?? null), $props))],
            );

            $this->run('MATCH (:SavedPath {id: $id})-[st:STEP]->() DELETE st', ['id' => $id]);
            // One row at a time: see the class docblock.
            foreach ($nodeIds as $seq => $nodeId) {
                $this->run(
                    'MATCH (s:SavedPath {id: $id}), (n:Node {qualifiedId: $node}) CREATE (s)-[:STEP {seq: $seq}]->(n)',
                    ['id' => $id, 'node' => $nodeId, 'seq' => $seq],
                );
            }
        });
    }

    public function loadPath(Id\PathId $pathId): ?Traversal\SavedPath
    {
        $id = $pathId->value;
        $path = $this->query('MATCH (s:SavedPath {id: $id}) RETURN s.props AS props', ['id' => $id])->fetchAll();
        if ([] === $path) {
            return null;
        }

        $ids = [];
        foreach ($this->query(
            'MATCH (:SavedPath {id: $id})-[st:STEP]->(n:Node) RETURN n.qualifiedId AS id, st.seq AS seq ORDER BY seq',
            ['id' => $id],
        ) as $row) {
            $ids[] = Support\Value::string($row['id']);
        }

        $nodes = $this->nodeProps($ids);
        $edges = $this->edgeProps(array_map(static fn (string $x, string $y): array => [$x, $y], array_slice($ids, 0, -1), array_slice($ids, 1)));

        return new Traversal\SavedPath(
            $pathId,
            Props\Props::of(self::decode($path[0]['props'])),
            array_map(fn (string $nodeId): Node\NodeWithProps => $this->nodeOf($nodeId, $nodes[$nodeId]), $ids),
            $this->pathEdges($ids, $edges),
        );
    }

    public function paths(): iterable
    {
        $steps = [];
        foreach ($this->query('MATCH (s:SavedPath)-[st:STEP]->(n:Node) RETURN s.id AS id, n.qualifiedId AS node, st.seq AS seq ORDER BY seq') as $step) {
            $steps[Support\Value::string($step['id'])][] = Support\Value::string($step['node']);
        }
        foreach ($this->query('MATCH (s:SavedPath) RETURN s.id AS id, s.props AS props') as $path) {
            $id = Support\Value::string($path['id']);

            yield $this->storageIds()->path($id, $steps[$id] ?? [], self::decode($path['props']));
        }
    }

    public function deletePath(Id\PathId $pathId): bool
    {
        $id = $pathId->value;

        return true === $this->db->transaction(function () use ($id): bool {
            if ([] === $this->query('MATCH (s:SavedPath {id: $id}) RETURN s.id', ['id' => $id])->fetchAll()) {
                return false;
            }
            $this->run('MATCH (s:SavedPath {id: $id}) DETACH DELETE s', ['id' => $id]);

            return true;
        });
    }

    /**
     * Uses one transaction per chunk, not one transaction for the whole import,
     * which GraphAdapterInterface allows.
     *
     * A COPY must never be rolled back (see the class docblock). An edge to an
     * unknown node is found only after the nodes are loaded, and in a single
     * transaction that edge would roll back the nodes' COPY. Duplicates are
     * merged, and the last copy wins.
     */
    public function import(iterable $nodes, iterable $edges): void
    {
        [$nodes, $edges] = [$this->storageIds()->nodes($nodes), $this->storageIds()->edges($edges)];
        $chunk = [];
        foreach ($nodes as $id => $props) {
            $chunk[$id] = array_replace($chunk[$id] ?? [], $props);
            if (count($chunk) >= self::IMPORT_CHUNK) {
                $this->db->transaction(fn () => $this->writeNodes($chunk));
                $chunk = [];
            }
        }
        $this->db->transaction(fn () => $this->writeNodes($chunk));

        $chunk = [];
        foreach ($edges as [$from, $to, $props]) {
            $chunk["{$from}\0{$to}"] = [$from, $to, array_replace($chunk["{$from}\0{$to}"][2] ?? [], $props)];
            if (count($chunk) >= self::IMPORT_CHUNK) {
                $this->db->transaction(fn () => $this->importEdges($chunk));
                $chunk = [];
            }
        }
        $this->db->transaction(fn () => $this->importEdges($chunk));
    }

    /**
     * Reads a radius per query (neighbourhood()), and keeps the JSON that the
     * read returns for the found routes' data.
     */
    public function explore(string $from, int $maxHops, Algorithm\Search\SearchScope $scope): Algorithm\Search\Exploration\ExplorationInterface
    {
        /** @var array<string, mixed> $nodes the JSON properties of the nodes read, by qualified id */
        $nodes = [];
        /** @var array<string, mixed> $edges the JSON properties of the edges read, by "from\0to" */
        $edges = [];

        return new Algorithm\Search\Exploration\RadiusExploration(
            $maxHops,
            function (int $radius) use ($from, $scope, &$nodes, &$edges): Algorithm\Search\Graph\CompactGraph {
                [$graph, $nodes, $edges] = $this->neighbourhood($from, $radius, $scope);

                return $graph;
            },
            function (array $ids, array $pairs) use (&$nodes, &$edges): Algorithm\Search\Route\RouteData {
                $found = [];
                foreach ($pairs as [$x, $y]) {
                    $found["{$x}\0{$y}"] = $this->edgeOf($x, $y, self::decode($edges["{$x}\0{$y}"]));
                }

                return new Algorithm\Search\Route\RouteData(array_combine($ids, array_map(fn (string $id): Node\NodeWithProps => $this->nodeOf($id, self::decode($nodes[$id])), $ids)), $found);
            },
        );
    }

    /**
     * Native `SHORTEST` for unfiltered fewest hops and reachable
     * (Algorithm\Ladybug*), and the default algorithms over explore()
     * otherwise.
     */
    protected function algorithms(): Algorithm\Algorithms
    {
        $defaults = new Algorithm\DefaultAlgorithms($this, $this, $this->storageIds());

        return $defaults->all()
            ->with(Algorithm\FewestHops\FewestHops::class, new Ladybug\Algorithm\LadybugFewestHops($this->shortestPath(...), $this->storageIds(), $defaults->fewestHops()))
            ->with(Algorithm\Reachable\Reachable::class, new Ladybug\Algorithm\LadybugReachable($this->shortestReach(...), $this->edgesInto(...), $this->storageIds(), $defaults->reachable()));
    }

    /**
     * For LadybugFewestHops: the fewest hops with `SHORTEST`, between two
     * different nodes.
     */
    private function shortestPath(string $from, string $to, int $maxHops): ?Traversal\Path
    {
        $this->lastLoad = null;
        $rows = $this->query(
            "MATCH p = (:Node {qualifiedId: \$from})-[:EDGE* SHORTEST 1..{$maxHops}]->(:Node {qualifiedId: \$to})
             RETURN properties(nodes(p), 'qualifiedId') AS ids, properties(nodes(p), 'props') AS nodes, properties(rels(p), 'props') AS edges
             LIMIT 1",
            ['from' => $from, 'to' => $to],
        )->fetchAll();

        return isset($rows[0]) ? $this->nativePath($rows[0]) : null;
    }

    /**
     * For LadybugReachable: each node within $maxHops of $from, with
     * `SHORTEST`, and the hops to the node.
     *
     * @return array<string, array{hops: int, node: Node\NodeWithProps}>
     *   qualified id => node
     */
    private function shortestReach(string $from, int $maxHops): array
    {
        $this->lastLoad = null;
        $found = [];
        foreach ($this->query(
            "MATCH p = (:Node {qualifiedId: \$from})-[:EDGE* SHORTEST 1..{$maxHops}]->(b:Node)
             WHERE b.qualifiedId <> \$from
             RETURN b.qualifiedId AS id, b.props AS props, length(p) AS hops",
            ['from' => $from],
        ) as $row) {
            $id = Support\Value::string($row['id']);
            $found[$id] = ['hops' => Support\Value::int($row['hops']), 'node' => $this->nodeOf($id, self::decode($row['props']))];
        }

        return $found;
    }

    /**
     * For LadybugReachable: the edges into the nodes, as [from, to].
     *
     * @param list<string> $ids
     *
     * @return \Generator<array{0: string, 1: string}>
     */
    private function edgesInto(array $ids): \Generator
    {
        $params = [];
        $list = self::listOf('ids', $ids, $params);
        foreach ($this->query("MATCH (a:Node)-[:EDGE]->(b:Node) WHERE b.qualifiedId IN {$list} RETURN a.qualifiedId AS src, b.qualifiedId AS dst", $params) as $row) {
            yield [Support\Value::string($row['src']), Support\Value::string($row['dst'])];
        }
    }

    public function lastLoad(): ?Profile\GraphLoad
    {
        return $this->lastLoad;
    }

    /**
     * Reads the part of the graph within $radius hops of $from in one query:
     * SHORTEST finds the nodes, and the same query returns the edges leaving
     * those nodes.
     *
     * One query per hop was about 10x slower.
     *
     * Filters, weights and costs are applied as rows are added, so the search
     * sees only the nodes and edges that the search may use. With
     * Direction::In, edges are keyed in the direction the search travelled.
     *
     * @return array{0: Algorithm\Search\Graph\CompactGraph, 1: array<string, mixed>, 2: array<string, mixed>}
     *   the graph, plus the JSON properties of the graph nodes (by id) and
     *   edges (by "from\0to"), for the route data
     */
    private function neighbourhood(string $from, int $radius, Algorithm\Search\SearchScope $scope): array
    {
        [$filter, $terminals, $direction] = [$scope->filter, $scope->terminals, $scope->direction];
        $load = (new Stopwatch(true))->start('load');
        $graph = new Algorithm\Search\Graph\CompactGraph();
        $nodes = [];
        $edges = [];

        foreach ($this->query('MATCH (n:Node {qualifiedId: $id}) RETURN n.props AS props', ['id' => $from]) as $row) {
            $matches = $filter->nodeMatches([...self::decode($row['props']), ...Adapter\Storage\StorageIds::idProps($from)]);
            if ($matches || $filter->exemptStart) {
                $nodes[$from] = $row['props'];
                $graph->addNode($from, startOnly: !$matches);
            }
        }

        $rows = [];
        if ([] !== $nodes && $radius > 0) {
            [$step, $steps] = Traversal\Direction::In === $direction
                ? ['<-[e:EDGE]-', '<-[:EDGE* SHORTEST 1..' . ($radius - 1) . ']-']
                : ['-[e:EDGE]->', '-[:EDGE* SHORTEST 1..' . ($radius - 1) . ']->'];
            $return = ' RETURN a.qualifiedId AS src, b.qualifiedId AS dst, e.props AS edge, b.props AS node';
            $rows = $this->query(
                "MATCH (a:Node {qualifiedId: \$from}){$step}(b:Node){$return}"
                . ($radius > 1 ? " UNION ALL MATCH (:Node {qualifiedId: \$from}){$steps}(a:Node) MATCH (a){$step}(b:Node){$return}" : ''),
                ['from' => $from],
            )->fetchAll();
        }
        // The database returns rows in no particular order, and the order
        // decides ties, so sort the rows.
        usort($rows, static fn (array $x, array $y): int => [Support\Value::string($x['src']), Support\Value::string($x['dst'])] <=> [Support\Value::string($y['src']), Support\Value::string($y['dst'])]);

        $nodeProps = $scope->needsNodeProps();
        foreach ($rows as $row) {
            $dst = Support\Value::string($row['dst']);
            if (isset($nodes[$dst])) {
                continue;
            }
            $props = $nodeProps ? [...self::decode($row['node']), ...Adapter\Storage\StorageIds::idProps($dst)] : [];
            if ($filter->nodeMatches($props)) {
                $nodes[$dst] = $row['node'];
                $graph->addNode($dst, terminal: $terminals->matches($props));
            }
        }

        $edgeProps = $scope->needsEdgeProps();
        foreach ($rows as $row) {
            [$src, $dst] = [Support\Value::string($row['src']), Support\Value::string($row['dst'])];
            if (!isset($nodes[$src], $nodes[$dst]) || isset($edges["{$src}\0{$dst}"])) {
                // A node at one end was filtered out, or the edge was already
                // added.
                continue;
            }
            if (!$edgeProps) {
                $graph->addEdge($src, $dst);
            } elseif (!$graph->addEdgeOf($src, $dst, self::decode($row['edge']), $scope->weightProp, $scope->costProp, $filter)) {
                // Filtered out, or lacking the weight (or cost), so a search
                // cannot use the edge.
                continue;
            }
            $edges["{$src}\0{$dst}"] = $row['edge'];
        }

        $this->lastLoad = new Profile\GraphLoad($load->stop()->getDuration(), $graph->nodeCount(), $graph->edgeCount());

        return [$graph, $nodes, $edges];
    }

    /**
     * @param array<string,mixed> $row
     *   {ids: list<string>, nodes: list<JSON>, edges: list<JSON>} from a
     *   SHORTEST query
     */
    private function nativePath(array $row): Traversal\Path
    {
        $ids = array_map(Support\Value::string(...), array_values((array) $row['ids']));
        $nodes = array_values((array) $row['nodes']);

        $steps = [];
        foreach (array_values((array) $row['edges']) as $i => $json) {
            $steps[] = $this->edgeOf($ids[$i], $ids[$i + 1], self::decode($json));
        }

        return new Traversal\Path(array_map(fn (string $id, mixed $json): Node\NodeWithProps => $this->nodeOf($id, self::decode($json)), $ids, $nodes), $steps);
    }

    /**
     * Creates the nodes, or merges the props into existing nodes.
     *
     * @param array<array-key, array<string,mixed>> $nodes
     *   id => props, with unique ids
     */
    private function writeNodes(array $nodes): void
    {
        $existing = $this->nodeProps(array_map('strval', array_keys($nodes)));

        $new = [];
        foreach ($nodes as $id => $props) {
            $id = (string) $id;
            if (isset($existing[$id])) {
                $this->run('MATCH (n:Node {qualifiedId: $id}) SET n.props = $props', ['id' => $id, 'props' => self::encode(array_replace($existing[$id], $props))]);
            } else {
                $new[] = ['id' => $id, 'props' => self::encode($props)];
            }
        }

        $this->create('Node', $new, 'CREATE (:Node {qualifiedId: $id, props: $props})');
    }

    /**
     * @param array<string, EdgeRow> $edges
     *   unique edges
     */
    private function importEdges(array $edges): void
    {
        $ids = [];
        foreach ($edges as [$from, $to]) {
            $ids[$from] = $ids[$to] = true;
        }
        if ([] !== $ids && !$this->allNodesExist(array_map('strval', array_keys($ids)))) {
            throw new \InvalidArgumentException('Unknown node in edges');
        }

        $this->writeEdges(array_values($edges));
    }

    /**
     * Creates the edges, or merges the props into existing edges.
     *
     * The nodes at both ends must exist.
     *
     * @param list<EdgeRow> $edges
     *   [from, to, props], unique
     */
    private function writeEdges(array $edges): void
    {
        $existing = $this->edgeProps(array_map(static fn (array $e): array => [$e[0], $e[1]], $edges));

        $new = [];
        foreach ($edges as [$from, $to, $props]) {
            $key = "{$from}\0{$to}";
            if (isset($existing[$key])) {
                $this->run(
                    'MATCH (:Node {qualifiedId: $from})-[e:EDGE]->(:Node {qualifiedId: $to}) SET e.props = $props',
                    ['from' => $from, 'to' => $to, 'props' => self::encode(array_replace($existing[$key], $props))],
                );
            } else {
                $new[] = ['from' => $from, 'to' => $to, 'props' => self::encode($props)];
            }
        }

        $this->create('EDGE', $new, 'MATCH (a:Node {qualifiedId: $from}), (b:Node {qualifiedId: $to}) CREATE (a)-[:EDGE {props: $props}]->(b)');
    }

    /**
     * Inserts rows that the caller has just checked are new (and, for edges,
     * have nodes at both ends).
     *
     * With enough new rows, create() uses COPY, as the last statement of the
     * transaction (see the class docblock). Otherwise create() runs $cypher
     * once per row. A row with an empty string also goes through $cypher,
     * because COPY reads an empty field as null.
     *
     * @param list<array<string,string>> $rows
     *   column => value, in the column order of the table
     */
    private function create(string $table, array $rows, string $cypher): void
    {
        $copy = [];
        foreach ($rows as $row) {
            if (count($rows) < self::COPY_MIN_ROWS || in_array('', $row, true)) {
                $this->run($cypher, $row);
            } else {
                $copy[] = array_values($row);
            }
        }

        $this->db->copyInto($this->table($table), $copy);
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, array<string,mixed>>
     *   id => properties (without `id`), for the ids that exist
     */
    private function nodeProps(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $params = [];
        $list = self::listOf('ids', $ids |> array_unique(...) |> array_values(...), $params);
        $nodes = [];
        foreach ($this->query("UNWIND {$list} AS id MATCH (n:Node {qualifiedId: id}) RETURN n.qualifiedId AS id, n.props AS props", $params) as $row) {
            $nodes[Support\Value::string($row['id'])] = self::decode($row['props']);
        }

        return $nodes;
    }

    /**
     * @param list<array{0: string, 1: string}> $pairs
     *   [from, to]
     *
     * @return array<string, array<string,mixed>>
     *   "from\0to" => properties, for the pairs that have an edge
     */
    private function edgeProps(array $pairs): array
    {
        if ([] === $pairs) {
            return [];
        }

        $wanted = [];
        foreach ($pairs as [$from, $to]) {
            $wanted["{$from}\0{$to}"] = true;
        }
        $params = [];
        $edges = [];
        // Read every edge leaving the start nodes, and keep only the exact
        // pairs asked for.
        foreach ($this->query(
            self::edgesFrom(array_column($pairs, 0) |> array_unique(...) |> array_values(...), $params) . ' RETURN a.qualifiedId AS src, b.qualifiedId AS dst, e.props AS props',
            $params,
        ) as $row) {
            $key = Support\Value::string($row['src']) . "\0" . Support\Value::string($row['dst']);
            if (isset($wanted[$key])) {
                $edges[$key] = self::decode($row['props']);
            }
        }

        return $edges;
    }

    /**
     * @param list<string> $ids
     */
    private function allNodesExist(array $ids): bool
    {
        $ids = $ids |> array_unique(...) |> array_values(...);
        $params = [];
        $list = self::listOf('ids', $ids, $params);
        $rows = $this->query("UNWIND {$list} AS id MATCH (n:Node {qualifiedId: id}) RETURN count(n) AS n", $params)->fetchAll();

        return Support\Value::int($rows[0]['n'] ?? 0) === count($ids);
    }

    /**
     * Returns `MATCH (a)-[e]->(b)` for the edges leaving the nodes in $ids, and
     * adds the ids to $params.
     *
     * A long list is UNWOUND, and a short list is tested with `IN`, whichever
     * measured faster for the size.
     *
     * @param list<string> $ids
     * @param array<string,mixed> $params
     */
    private static function edgesFrom(array $ids, array &$params): string
    {
        $list = self::listOf('ids', $ids, $params);

        return count($ids) >= self::UNWIND_MIN_IDS
            ? "UNWIND {$list} AS id MATCH (a:Node {qualifiedId: id})-[e:EDGE]->(b:Node)"
            : "MATCH (a:Node)-[e:EDGE]->(b:Node) WHERE a.qualifiedId IN {$list}";
    }

    /**
     * Returns a list of strings as a Cypher expression to UNWIND, and adds the
     * values to $params.
     *
     * The client cannot bind a list, so the list travels as one string that
     * Cypher splits. Planning `[$a, $b, ...]` with 1,000 parameters took about
     * 80 ms, and splitting one string about 3 ms. When a value contains the
     * separator, listOf() falls back to one parameter per item.
     *
     * @param list<string> $values
     * @param array<string,mixed> $params
     */
    private static function listOf(string $name, array $values, array &$params): string
    {
        $joined = implode(self::SEPARATOR, $values);
        if ([] !== $values && substr_count($joined, self::SEPARATOR) === count($values) - 1) {
            $params[$name] = $joined;
            $params['sep'] = self::SEPARATOR;

            return "string_split(\${$name}, \$sep)";
        }

        $items = [];
        foreach ($values as $i => $value) {
            $params["{$name}_{$i}"] = $value;
            $items[] = "\${$name}_{$i}";
        }

        return '[' . implode(', ', $items) . ']';
    }

    /**
     * How a query looks up nodes by $ids: one id through a parameter, several
     * ids through an UNWIND of listOf().
     *
     * An UNWIND of a single id makes LadybugDB plan a lookup several times
     * slower.
     *
     * @param list<string> $ids
     * @param array<string, mixed> $params
     *
     * @return array{0: string, 1: string}
     *   the UNWIND clause to put first (empty for one id), and the id to match
     */
    private static function byId(array $ids, array &$params): array
    {
        if (1 === count($ids)) {
            $params['node'] = $ids[0];

            return ['', '$node'];
        }

        return ['UNWIND ' . self::listOf('nodes', $ids, $params) . ' AS node ', 'node'];
    }

    /**
     * @param array<string,mixed> $props
     */
    private static function encode(array $props): string
    {
        // Cast to object, so an empty map is encoded as {}, not [].
        return json_encode((object) $props, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string,mixed>
     */
    private static function decode(mixed $json): array
    {
        $data = is_string($json) ? json_decode($json, true, 512, \JSON_THROW_ON_ERROR) : null;

        return is_array($data) ? $data : [];
    }

    /**
     * The names of the database tables, in lower case, because LadybugDB table
     * names are not case-sensitive.
     *
     * @return list<string>
     */
    private function tables(): array
    {
        return array_map(static fn (array $row): string => strtolower(Support\Value::string($row['name'])), $this->db->query('CALL show_tables() RETURN name')->fetchAll());
    }

    /**
     * The name of a table in this namespace.
     */
    private function table(string $table): string
    {
        return null === $this->namespace ? $table : $table . '_' . $this->namespace;
    }

    /**
     * The queries name the tables as labels (`:Node`, `-[:EDGE]->`) of the
     * default namespace. inNamespace() swaps in the table names of this
     * namespace.
     */
    private function inNamespace(string $cypher): string
    {
        return null === $this->namespace
            ? $cypher
            : preg_replace('/:(' . implode('|', self::TABLES) . ')\\b/', ':$1_' . $this->namespace, $cypher);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function run(string $cypher, array $params = []): int
    {
        return $this->db->run($this->inNamespace($cypher), $params);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function query(string $cypher, array $params = []): QueryResult
    {
        return $this->db->query($this->inNamespace($cypher), $params);
    }
}
