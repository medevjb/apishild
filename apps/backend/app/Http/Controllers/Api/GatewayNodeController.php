<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Gateway\Health\NodeStatusProjector;
use App\Http\Controllers\Controller;
use App\Http\Requests\ListGatewayNodesRequest;
use App\Http\Resources\PageResponse;
use App\Models\Environment;
use App\Models\GatewayNode;
use App\Support\Pagination\KeysetPaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

final class GatewayNodeController extends Controller
{
    public function index(ListGatewayNodesRequest $request, Environment $environment, KeysetPaginator $paginator, NodeStatusProjector $projector): JsonResponse
    {
        Gate::authorize('view', $environment);

        $page = $paginator->paginate(GatewayNode::query(), $request->sort(), $request->limit(), $request->cursor(), $request->filters());

        return PageResponse::map($page, static fn (GatewayNode $node): array => $projector->project($node, $environment));
    }
}
