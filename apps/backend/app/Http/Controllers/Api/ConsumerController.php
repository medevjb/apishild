<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Consumers\ConsumerWriter;
use App\Domain\Consumers\DeleteConsumer;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateConsumerRequest;
use App\Http\Requests\ListConsumersRequest;
use App\Http\Requests\ListRequest;
use App\Http\Requests\UpdateConsumerRequest;
use App\Http\Resources\ConsumerResource;
use App\Http\Resources\PageResponse;
use App\Models\Consumer;
use App\Models\Environment;
use App\Models\User;
use App\Support\Pagination\KeysetPaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class ConsumerController extends Controller
{
    public function index(ListConsumersRequest $request, Environment $environment, KeysetPaginator $paginator): JsonResponse
    {
        Gate::authorize('view', $environment);

        $query = Consumer::query()
            ->where('consumers.environment_id', $environment->id)
            ->withCount('activeKeys');

        if (($q = $request->search()) !== null) {
            $query->where('consumers.name', 'ilike', ListRequest::likePattern($q));
        }

        $page = $paginator->paginate($query, $request->sort(), $request->limit(), $request->cursor(), $request->filters());

        return PageResponse::make($page, ConsumerResource::class, $request);
    }

    public function store(CreateConsumerRequest $request, ConsumerWriter $writer): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $consumer = $writer->create($user, $request->environment(), $request->payload());

        return (new ConsumerResource($consumer->loadCount('activeKeys')))
            ->response()
            ->setStatusCode(201)
            ->header('Location', '/api/v1/consumers/'.$consumer->id);
    }

    public function show(Consumer $consumer): JsonResponse
    {
        Gate::authorize('view', $consumer);

        return (new ConsumerResource($consumer->loadCount('activeKeys')))->response();
    }

    public function update(UpdateConsumerRequest $request, ConsumerWriter $writer): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $consumer = $writer->update($user, $request->consumer(), $request->changes(), $request->expectedVersion());

        return (new ConsumerResource($consumer->loadCount('activeKeys')))->response();
    }

    public function destroy(Request $request, Consumer $consumer, DeleteConsumer $action): Response
    {
        Gate::authorize('delete', $consumer);

        /** @var User $user */
        $user = $request->user();

        $action->handle($user, $consumer);

        return response()->noContent();
    }
}
