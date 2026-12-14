<?php

namespace App\Http\Middleware;

use App\Models\MailIntegrationProject;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolve the calling project from the browser's Origin header.
 *
 * The project is never taken from request input: only the Origin (or Referer)
 * host is matched against the allowlisted domains table.
 */
class ResolveMailIntegrationProject
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $origin = $request->headers->get('Origin');

        if ($origin === null) {
            $origin = $request->headers->get('Referer');
        } elseif (trim($origin) === '' || strtolower(trim($origin)) === 'null') {
            return $this->forbidden();
        }

        $host = $this->hostFrom($origin);

        if ($host === null) {
            return $this->forbidden();
        }

        $project = MailIntegrationProject::query()
            ->where('is_active', true)
            ->get()
            ->first(fn (MailIntegrationProject $project) => $project->matchesHost($host));

        if (! $project) {
            return $this->forbidden();
        }

        $request->attributes->set('mail_integration_project', $project);

        return $next($request);
    }

    private function hostFrom(?string $value): ?string
    {
        if (! $value) {
            return null;
        }

        $host = parse_url(trim($value), PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return null;
        }

        $host = strtolower(rtrim($host, '.'));

        return $host !== '' ? $host : null;
    }

    private function forbidden(): Response
    {
        return response()->json([
            'success' => false,
            'message' => 'Forbidden',
            'errors' => ['Origin not allowed.'],
        ], Response::HTTP_FORBIDDEN);
    }
}
