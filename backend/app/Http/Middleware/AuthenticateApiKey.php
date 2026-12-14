<?php

namespace App\Http\Middleware;

use App\Models\Integration;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * n8n / Zapier / Make gibi dış sistemler için API anahtarı doğrulaması.
 * Başlık: X-Api-Key: bc_xxx  (alternatif: Authorization: Bearer bc_xxx)
 * Kullanım: ->middleware('api.key:leads:write')
 */
class AuthenticateApiKey
{
    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        $key = $request->header('X-Api-Key') ?: $request->bearerToken();
        if (!$key || !str_starts_with($key, 'bc_')) {
            return response()->json(['message' => 'API anahtarı gerekli.'], 401);
        }

        $integration = Integration::findByKey($key);
        if (!$integration) {
            return response()->json(['message' => 'Geçersiz veya pasif API anahtarı.'], 401);
        }

        if ($scope && !$integration->can($scope)) {
            return response()->json(['message' => 'Bu anahtarın yetkisi yok: ' . $scope], 403);
        }

        $integration->forceFill(['last_used_at' => now()])->saveQuietly();

        $request->attributes->set('integration', $integration);
        $request->merge(['active_project_id' => $integration->project_id]);
        $request->headers->set('X-Project-Id', (string) $integration->project_id);

        return $next($request);
    }
}
