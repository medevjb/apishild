<?php

declare(strict_types=1);

namespace App\Http\Requests;

/**
 * Gateway nodes are always sorted by node_id (openapi listGatewayNodes).
 */
final class ListGatewayNodesRequest extends ListRequest
{
    protected function sortExpressions(): array
    {
        return ['node_id' => 'gateway_nodes.node_id'];
    }

    protected function defaultSort(): string
    {
        return 'node_id';
    }

    protected function idColumn(): string
    {
        return 'gateway_nodes.id';
    }
}
