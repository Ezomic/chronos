<?php

namespace App\Http\Middleware;

use App\Services\Portal\IdPortalClient;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        // Both portal props read one lookup, so a slow ID costs its timeouts once per request.
        $portal = null;
        /** @return array{apps: array<mixed>, categories: array<mixed>} */
        $portalFor = function () use ($user, &$portal): array {
            return $portal ??= $user === null
                ? ['apps' => [], 'categories' => []]
                : app(IdPortalClient::class)->appsFor($user);
        };

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            // Labels for the "open the thing this event came from" link, so
            // onboarding a consumer app stays a config change.
            'eventSourceLabels' => config('chronos.consumers'),
            'portalApps' => fn () => $portalFor()['apps'],
            'portalCategories' => fn () => $portalFor()['categories'],
        ];
    }
}
