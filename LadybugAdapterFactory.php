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
use Ladybug\Exception\DatabaseException;

/**
 * Builds a LadybugAdapter from a DSN such as ladybug:///path/to/graph.lbdb, or
 * ladybug://:memory:.
 */
#[Adapter\Factory\AsGraphAdapter('LadybugDB', ['ladybug'], 'ladybug:///path/to/graph.lbdb', packages: ['crazy-goat/ladybug-php' => \Ladybug\Database::class])]
final class LadybugAdapterFactory implements Adapter\Factory\GraphAdapterFactoryInterface
{
    public function create(Adapter\Factory\Dsn $dsn): LadybugAdapter
    {
        try {
            $connection = (new \Ladybug\Database($dsn->getHost() . $dsn->getPath()))->connect();
        } catch (DatabaseException $e) {
            // The client message only guesses the cause (not writable, or
            // locked by another process). When the extension gives the actual
            // liblbug reason, such as a WAL that cannot be replayed, the reason
            // is in the previous exception.
            if (null === $previous = $e->getPrevious()) {
                throw $e;
            }
            throw new DatabaseException($e->getMessage() . ' ' . $previous->getMessage(), 0, $e);
        }

        return new LadybugAdapter($connection);
    }

    public function supports(Adapter\Factory\Dsn $dsn): bool
    {
        return 'ladybug' === $dsn->getScheme();
    }
}
