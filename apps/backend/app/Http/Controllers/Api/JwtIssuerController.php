<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\JwtIssuers\JwksFetchFailed;
use App\Domain\JwtIssuers\JwtIssuerWriter;
use App\Http\Controllers\Controller;
use App\Http\Errors\ApiException;
use App\Http\Requests\CreateJwtIssuerRequest;
use App\Http\Requests\ListJwtIssuersRequest;
use App\Http\Requests\ListRequest;
use App\Http\Requests\UpdateJwtIssuerRequest;
use App\Http\Resources\JwtIssuerResource;
use App\Http\Resources\PageResponse;
use App\Models\Environment;
use App\Models\JwtIssuer;
use App\Models\User;
use App\Support\Pagination\KeysetPaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class JwtIssuerController extends Controller
{
    public function index(ListJwtIssuersRequest $request, Environment $environment, KeysetPaginator $paginator): JsonResponse
    {
        Gate::authorize('view', $environment);

        $query = JwtIssuer::query()
            ->where('jwt_issuers.environment_id', $environment->id)
            ->withCount('routes');

        if (($q = $request->search()) !== null) {
            $query->where('jwt_issuers.name', 'ilike', ListRequest::likePattern($q));
        }

        $page = $paginator->paginate($query, $request->sort(), $request->limit(), $request->cursor(), $request->filters());

        return PageResponse::make($page, JwtIssuerResource::class, $request);
    }

    public function store(CreateJwtIssuerRequest $request, JwtIssuerWriter $writer): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $issuer = $writer->create($user, $request->environment(), $request->payload());

        return (new JwtIssuerResource($issuer->loadCount('routes')))
            ->response()
            ->setStatusCode(201)
            ->header('Location', '/api/v1/jwt-issuers/'.$issuer->id);
    }

    public function show(JwtIssuer $issuer): JsonResponse
    {
        Gate::authorize('view', $issuer);

        return (new JwtIssuerResource($issuer->loadCount('routes')))->response();
    }

    public function update(UpdateJwtIssuerRequest $request, JwtIssuerWriter $writer): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $issuer = $writer->update($user, $request->issuer(), $request->changes(), $request->expectedVersion());

        return (new JwtIssuerResource($issuer->loadCount('routes')))->response();
    }

    public function destroy(Request $request, JwtIssuer $issuer, JwtIssuerWriter $writer): Response
    {
        Gate::authorize('delete', $issuer);

        /** @var User $user */
        $user = $request->user();

        $writer->delete($user, $issuer);

        return response()->noContent();
    }

    public function refreshKeys(Request $request, JwtIssuer $issuer, JwtIssuerWriter $writer): JsonResponse
    {
        Gate::authorize('refreshKeys', $issuer);

        /** @var User $user */
        $user = $request->user();

        try {
            $refreshed = $writer->refresh($user, $issuer);
        } catch (JwksFetchFailed $e) {
            throw ApiException::rule(422, 'jwks_fetch_failed', 'jwks_url', ['reason' => $e->reason]);
        }

        return (new JwtIssuerResource($refreshed->loadCount('routes')))->response();
    }
}
