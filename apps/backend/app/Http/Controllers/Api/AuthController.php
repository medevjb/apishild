<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Auth\LoginUser;
use App\Domain\Auth\LogoutUser;
use App\Http\Controllers\Controller;
use App\Http\Errors\ApiException;
use App\Http\Requests\LoginRequest;
use App\Http\Resources\MeResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class AuthController extends Controller
{
    public function login(LoginRequest $request, LoginUser $login): JsonResponse
    {
        if (! $request->hasSession()) {
            // Not a first-party (stateful) origin: no session or CSRF context exists.
            throw new ApiException(
                419,
                'csrf_token_mismatch',
                'Session login requires a first-party origin. Fetch /sanctum/csrf-cookie from the dashboard origin first.',
            );
        }

        $user = $login->handle(
            $request,
            (string) $request->validated('email'),
            (string) $request->validated('password'),
            $request->boolean('remember'),
        );

        return (new MeResource($user))->response();
    }

    public function logout(Request $request, LogoutUser $logout): Response
    {
        /** @var User $user */
        $user = $request->user();

        $logout->handle($request, $user);

        return response()->noContent();
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return (new MeResource($user))->response();
    }
}
