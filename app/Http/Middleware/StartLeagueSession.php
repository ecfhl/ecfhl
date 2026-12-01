<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;

/** Keep public reads from allocating a database row for every anonymous visit or poll. */
final class StartLeagueSession extends StartSession
{
    private const PUBLIC_READS = [
        '/', 'recap', 'recap/scores', 'standings', 'seasons', 'seasons/{season}',
        'teams', 'teams/league', 'teams/current', 'teams/current/{slug}', 'teams/{slug}',
        'players', 'players/{playerId}', 'players/history', 'trades', 'draft', 'prizes', 'rules',
        'api/live-scoring', 'api/scoring-updates', 'api/player-projections',
    ];

    protected function handleStatefulRequest(Request $request, $session, Closure $next)
    {
        if ($this->manager->getDefaultDriver() !== 'database'
            || !in_array($request->method(), ['GET', 'HEAD'], true)
            || !in_array($request->route()?->uri(), self::PUBLIC_READS, true)) {
            return parent::handleStatefulRequest($request, $session, $next);
        }

        // Still hydrate existing sessions for owners, remember-me auth and in-flight flows.
        $request->setLaravelSession($this->startSession($request, $session));
        $response = $next($request);
        $data = $session->all();
        $flash = $data['_flash'] ?? [];
        $hasState = !empty($flash['new']) || !empty($flash['old'])
            || array_diff_key($data, array_flip(['_token', '_previous', '_flash'])) !== [];

        if (!$hasState && !$request->user()) {
            // A generated CSRF cookie without a persisted session would not be usable.
            $config = $this->manager->getSessionConfig();
            $response->headers->removeCookie('XSRF-TOKEN', $config['path'], $config['domain']);
            return $response;
        }

        $this->collectGarbage($session);
        $this->storeCurrentUrl($request, $session);
        $this->addCookieToResponse($response, $session);
        $this->saveSession($request);
        return $response;
    }
}
