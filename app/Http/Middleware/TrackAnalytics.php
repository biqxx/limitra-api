<?php

namespace App\Http\Middleware;

use App\Jobs\RecordAnalyticsEvent;
use App\Services\Analytics\AnalyticsTrackingService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TrackAnalytics
{
    /**
     * High-frequency bootstrap / metadata JSON endpoints that are not user
     * page navigations; skipping per-request pageView jobs prevents a single
     * storefront load from flooding the analytics queue.
     *
     * @var list<string>
     */
    private const SKIP_PATTERNS = [
        'api/v1/home',
        'api/v1/categories',
        'api/v1/content/*',
        'api/v1/settings/public',
        'api/v1/me',
        'api/v1/profile',
        'api/v1/cart/active',
        'api/v1/favorites',
        'api/v1/addresses',
        'api/v1/wallet',
        'api/v1/referrals/me',
        'api/v1/saved-cards',
        'api/v1/my-microstore',
        'api/v1/my-celebrity-store',
        'api/v1/notifications/unread-count',
        'api/v1/analytics/*',
        'api/v1/admin/*',
        'api/v1/webhooks/*',
        'api/v1/auth/*',
        'api/v1/health',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $sessionId = AnalyticsTrackingService::resolveSessionId($request);
        $userId = $request->user()?->id;

        $request->attributes->set('analytics_session_id', $sessionId);

        $response = $next($request);
        $response->headers->set('X-Session-ID', $sessionId);

        if ($request->isMethod('GET') && ! $request->is(self::SKIP_PATTERNS)) {
            dispatch(RecordAnalyticsEvent::pageView($request, $sessionId, $userId));
        }

        return $response;
    }
}
