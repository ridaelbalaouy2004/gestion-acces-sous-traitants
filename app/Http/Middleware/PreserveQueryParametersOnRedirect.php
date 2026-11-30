<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PreserveQueryParametersOnRedirect
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (
            ! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            || ! $response instanceof RedirectResponse
        ) {
            return $response;
        }

        $referer = $request->headers->get('referer');

        if (! is_string($referer) || trim($referer) === '') {
            return $response;
        }

        $source = parse_url($referer);
        $target = parse_url($response->getTargetUrl());
        $requestOrigin = parse_url($request->getSchemeAndHttpHost());

        if (
            ! is_array($source)
            || ! is_array($target)
            || ! is_array($requestOrigin)
            || ! $this->hasSameOrigin($source, $requestOrigin)
            || (isset($target['host']) && ! $this->hasSameOrigin($target, $requestOrigin))
        ) {
            return $response;
        }

        if ($this->normalizePath($source['path'] ?? '/') !== $this->normalizePath($target['path'] ?? '/')) {
            return $response;
        }

        parse_str($source['query'] ?? '', $sourceQuery);
        parse_str($target['query'] ?? '', $targetQuery);

        if ($sourceQuery === []) {
            return $response;
        }

        $target['query'] = http_build_query(array_replace($sourceQuery, $targetQuery));
        $response->setTargetUrl($this->buildUrl($target));

        return $response;
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $origin
     */
    private function hasSameOrigin(array $candidate, array $origin): bool
    {
        if (
            ! isset($candidate['scheme'], $candidate['host'])
            || isset($candidate['user'])
            || isset($candidate['pass'])
            || ! isset($origin['scheme'], $origin['host'])
        ) {
            return false;
        }

        return strtolower($candidate['scheme']) === strtolower($origin['scheme'])
            && strtolower($candidate['host']) === strtolower($origin['host'])
            && $this->port($candidate) === $this->port($origin);
    }

    /**
     * @param  array<string, mixed>  $parts
     */
    private function port(array $parts): int
    {
        if (isset($parts['port'])) {
            return (int) $parts['port'];
        }

        return strtolower($parts['scheme']) === 'https' ? 443 : 80;
    }

    private function normalizePath(string $path): string
    {
        $normalized = '/'.trim($path, '/');

        return $normalized === '/' ? '/' : $normalized;
    }

    /**
     * @param  array<string, mixed>  $parts
     */
    private function buildUrl(array $parts): string
    {
        $url = '';

        if (isset($parts['scheme'])) {
            $url .= $parts['scheme'].':';
        }

        if (isset($parts['host'])) {
            $url .= '//'.$parts['host'];

            if (isset($parts['port'])) {
                $url .= ':'.$parts['port'];
            }
        }

        $url .= $parts['path'] ?? '/';

        if (isset($parts['query']) && $parts['query'] !== '') {
            $url .= '?'.$parts['query'];
        }

        if (isset($parts['fragment'])) {
            $url .= '#'.$parts['fragment'];
        }

        return $url;
    }
}
