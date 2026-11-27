<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applique les proxies et les hôtes autorisés au moment de la requête.
 * La configuration est donc disponible même lorsque le cache de configuration est actif.
 */
final class TrustConfiguredProxies
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var array<int, string> $proxies */
        $proxies = config('resto.security.trusted_proxies', []);
        $proxies = is_array($proxies) ? $proxies : [];
        $headers = Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO
            | Request::HEADER_X_FORWARDED_AWS_ELB;

        TrustProxies::at($proxies);
        TrustProxies::withHeaders($headers);
        $request->setTrustedProxies($proxies, $headers);

        $host = strtolower((string) $request->getHost());
        $applicationHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        $allowed = array_values(array_unique(array_filter([
            is_string($applicationHost) ? strtolower($applicationHost) : null,
            'localhost',
            '127.0.0.1',
        ])));

        if (! in_array($host, $allowed, true)) {
            abort(400, 'Hôte non autorisé.');
        }

        return $next($request);
    }
}
