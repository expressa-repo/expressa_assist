<?php

namespace App\Http\Middleware;

use App\Models\AgentApiToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAgentToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) $request->header('Authorization', '');
        $plain = str_starts_with($header, 'Bearer ') ? trim(substr($header, 7)) : '';

        if ($plain === '') {
            return response()->json(['error' => 'missing_token', 'message' => 'Header Authorization: Bearer <token> wajib.'], 401);
        }

        $hash = hash('sha256', $plain);
        $token = AgentApiToken::query()->where('token_hash', $hash)->where('is_active', true)->first();

        if ($token === null) {
            return response()->json(['error' => 'invalid_token', 'message' => 'Token tidak valid atau sudah dicabut.'], 401);
        }

        // Rate limit sederhana per token (sliding window 60 detik).
        $limit = (int) config('agent_api.rate_limit_per_minute', 20);
        $key = 'agent-api:rate:'.$token->id.':'.now()->format('YmdHi');
        $used = (int) cache()->get($key, 0);
        if ($used >= $limit) {
            return response()->json(['error' => 'rate_limited', 'message' => "Batas {$limit} request/menit terlampaui."], 429);
        }
        cache()->put($key, $used + 1, 120);

        $token->forceFill(['last_used_at' => now()])->saveQuietly();
        $request->attributes->set('agent_token', $token);

        return $next($request);
    }
}
