<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AgentRun;
use App\Services\HermesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AgentRunController extends Controller
{
    public function __construct(
        private readonly HermesService $hermes,
    ) {}

    /**
     * GET /v1/health
     */
    public function health(): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'status' => 'ok',
            'service' => 'expressa-assist',
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * POST /v1/runs
     * Compatible with Logbook HermesAgentService::startRun().
     */
    public function store(Request $request): JsonResponse
    {
        if (! $this->isAuthorized($request)) {
            return response()->json([
                'ok' => false,
                'message' => 'Unauthorized: Bearer token tidak valid.',
            ], 401);
        }

        $input = trim((string) ($request->input('input') ?? $request->input('prompt') ?? ''));
        if ($input === '') {
            return response()->json([
                'ok' => false,
                'message' => 'Field input/prompt wajib diisi.',
            ], 422);
        }

        $idempotencyKey = trim((string) $request->header('Idempotency-Key', ''));
        if ($idempotencyKey !== '') {
            $existing = AgentRun::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing instanceof AgentRun) {
                return response()->json([
                    'ok' => true,
                    'run_id' => $existing->run_id,
                    'session_id' => $existing->session_id,
                    'status' => $existing->status,
                ], 202);
            }
        }

        $metadata = $request->input('metadata');
        $metadataText = is_array($metadata) && $metadata !== []
            ? json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;

        $sessionId = trim((string) ($request->input('session_id') ?? ''));
        if ($sessionId === '') {
            $sessionId = 'sess_'.Str::lower(Str::random(16));
        }

        $runId = 'run_'.Str::lower(Str::random(20));
        $projectSlug = trim((string) ($request->input('project_slug') ?? data_get($metadata, 'project_slug', '')));
        $profile = trim((string) ($request->input('profile') ?? 'default')) ?: 'default';
        $callbackUrl = trim((string) ($request->input('callback_url') ?? ''));

        $run = AgentRun::query()->create([
            'run_id' => $runId,
            'session_id' => $sessionId,
            'project_slug' => $projectSlug !== '' ? $projectSlug : null,
            'profile' => $profile,
            'model' => is_string($request->input('model')) ? trim($request->input('model')) : null,
            'provider' => is_string($request->input('provider')) ? trim($request->input('provider')) : null,
            'status' => 'queued',
            'input_text' => $input,
            'metadata_text' => $metadataText,
            'callback_url' => $callbackUrl !== '' ? $callbackUrl : null,
            'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
            'started_at' => now(),
        ]);

        return response()->json([
            'ok' => true,
            'run_id' => $run->run_id,
            'session_id' => $run->session_id,
            'status' => 'running',
        ], 202);
    }

    /**
     * GET /v1/runs/{runId} & GET /api/v1/agent/runs/{runId}
     */
    public function show(Request $request, string $runId): JsonResponse
    {
        if (! $this->isAuthorized($request)) {
            return response()->json(['ok' => false, 'message' => 'Unauthorized'], 401);
        }

        $run = AgentRun::query()->where('run_id', trim($runId))->first();
        if (! $run instanceof AgentRun) {
            return response()->json(['ok' => false, 'message' => 'Run tidak ditemukan'], 404);
        }

        return response()->json([
            'ok' => true,
            'run_id' => $run->run_id,
            'session_id' => $run->session_id,
            'project' => $run->project_slug,
            'status' => $run->status,
            'turns_used' => $run->turns_used,
            'response' => $run->response_text,
            'error' => $run->error_message,
            'metadata' => $run->parsedMetadata(),
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
        ]);
    }

    /**
     * GET /v1/runs/{runId}/events — SSE stream that executes queued runs on-demand
     * and streams status/delta/done events compatible with Logbook TasklistQcController.
     */
    public function events(Request $request, string $runId): StreamedResponse|JsonResponse
    {
        if (! $this->isAuthorized($request)) {
            return response()->json(['ok' => false, 'message' => 'Unauthorized'], 401);
        }

        $run = AgentRun::query()->where('run_id', trim($runId))->first();
        if (! $run instanceof AgentRun) {
            return response()->json(['ok' => false, 'message' => 'Run tidak ditemukan'], 404);
        }

        $incomingBearer = $request->bearerToken();

        return response()->stream(function () use ($run, $incomingBearer): void {
            if (function_exists('set_time_limit')) {
                @set_time_limit(240);
            }

            if ($run->isTerminal()) {
                $this->emitSse('status', [
                    'run_id' => $run->run_id,
                    'status' => $run->status,
                    'cached' => true,
                ]);
                if (is_string($run->response_text) && $run->response_text !== '') {
                    $this->emitSse('delta', ['delta' => $run->response_text]);
                }
                if ($run->status === 'failed') {
                    $this->emitSse('error', [
                        'run_id' => $run->run_id,
                        'status' => 'failed',
                        'message' => $run->error_message ?: 'Agent run gagal.',
                    ]);
                } else {
                    $this->emitSse('done', [
                        'run_id' => $run->run_id,
                        'status' => $run->status,
                        'response' => $run->response_text,
                        'turns_used' => $run->turns_used,
                    ]);
                }

                return;
            }

            $run->forceFill([
                'status' => 'running',
                'started_at' => $run->started_at ?? now(),
            ])->save();

            $this->emitSse('status', [
                'run_id' => $run->run_id,
                'status' => 'running',
                'message' => 'Expressa Assist sedang memproses AI-QC...',
            ]);

            try {
                $result = $this->executeRun($run, $incomingBearer);

                if (! $result['ok']) {
                    $run->forceFill([
                        'status' => 'failed',
                        'error_message' => $result['error'],
                        'finished_at' => now(),
                    ])->save();

                    $this->emitSse('error', [
                        'run_id' => $run->run_id,
                        'status' => 'failed',
                        'message' => $result['error'],
                    ]);

                    $this->dispatchWebhookIfConfigured($run);

                    return;
                }

                $responseText = (string) $result['response'];
                $run->forceFill([
                    'status' => 'completed',
                    'response_text' => $responseText,
                    'model' => $result['model'] ?? $run->model,
                    'provider' => $result['provider'] ?? $run->provider,
                    'turns_used' => max(1, (int) ($result['turns_used'] ?? 1)),
                    'error_message' => null,
                    'finished_at' => now(),
                ])->save();

                // Stream response in readable chunks
                foreach (str_split($responseText, 400) as $chunk) {
                    $this->emitSse('delta', ['delta' => $chunk]);
                }

                $this->emitSse('done', [
                    'run_id' => $run->run_id,
                    'status' => 'completed',
                    'response' => $responseText,
                    'turns_used' => $run->turns_used,
                    'model' => $run->model,
                    'provider' => $run->provider,
                ]);

                $this->dispatchWebhookIfConfigured($run);
            } catch (Throwable $e) {
                Log::error('[AgentRunController] Run execution exception', [
                    'run_id' => $run->run_id,
                    'error' => $e->getMessage(),
                ]);

                $run->forceFill([
                    'status' => 'failed',
                    'error_message' => mb_substr($e->getMessage(), 0, 500),
                    'finished_at' => now(),
                ])->save();

                $this->emitSse('error', [
                    'run_id' => $run->run_id,
                    'status' => 'failed',
                    'message' => $run->error_message,
                ]);

                $this->dispatchWebhookIfConfigured($run);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache, no-transform',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Execute the run via local Hermes Gateway (/v1/chat/completions) first,
     * falling back automatically to HermesService::executeChatMessage().
     *
     * @return array{ok: bool, response: string, model?: string|null, provider?: string|null, turns_used?: int, error?: string}
     */
    private function executeRun(AgentRun $run, ?string $incomingBearer): array
    {
        $gatewayUrl = rtrim((string) env('HERMES_GATEWAY_URL', 'http://127.0.0.1:8642'), '/');
        $envVars = $this->hermes->getEnvironmentVariables();
        $apiKey = trim((string) (
            $incomingBearer
            ?: env('HERMES_API_TOKEN', '')
            ?: env('API_SERVER_KEY', '')
            ?: ($envVars['API_SERVER_KEY'] ?? '')
        ));

        // 1. Try local Hermes Gateway OpenAI-compatible server first (has real agent tools)
        if ($gatewayUrl !== '') {
            try {
                $headers = ['Accept' => 'application/json'];
                if ($apiKey !== '') {
                    $headers['Authorization'] = 'Bearer '.$apiKey;
                }

                $gwRes = Http::withHeaders($headers)
                    ->timeout(180)
                    ->post($gatewayUrl.'/v1/chat/completions', [
                        'model' => $run->model ?: 'hermes-agent',
                        'messages' => [
                            ['role' => 'user', 'content' => $run->input_text],
                        ],
                    ]);

                if ($gwRes->successful()) {
                    $content = trim((string) $gwRes->json('choices.0.message.content', ''));
                    if ($content !== '') {
                        return [
                            'ok' => true,
                            'response' => $content,
                            'model' => (string) $gwRes->json('model', $run->model ?: 'hermes-agent'),
                            'provider' => 'hermes-gateway',
                            'turns_used' => 1,
                        ];
                    }
                }
            } catch (Throwable $e) {
                Log::info('[AgentRunController] Local Hermes Gateway unavailable, falling back to HermesService', [
                    'gateway_url' => $gatewayUrl,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // 2. Fallback: Direct LLM execution via HermesService (Groq / Gemini / OpenRouter)
        $res = $this->hermes->executeChatMessage(
            $run->input_text,
            $run->session_id,
            $run->profile ?: 'default',
        );

        $reply = trim((string) ($res['reply'] ?? $res['message'] ?? $res['response'] ?? ''));
        if ($reply === '' || ! empty($res['error'])) {
            return [
                'ok' => false,
                'response' => '',
                'error' => (string) ($res['error'] ?? 'Tidak ada respons dari Hermes Gateway maupun provider LLM.'),
            ];
        }

        return [
            'ok' => true,
            'response' => $reply,
            'model' => $res['model'] ?? null,
            'provider' => $res['provider'] ?? 'expressa-assist',
            'turns_used' => 1,
        ];
    }

    private function dispatchWebhookIfConfigured(AgentRun $run): void
    {
        $callbackUrl = trim((string) ($run->callback_url ?? ''));
        if ($callbackUrl === '') {
            return;
        }

        $payload = [
            'event' => $run->status === 'failed' ? 'run.failed' : 'run.completed',
            'run_id' => $run->run_id,
            'session_id' => $run->session_id,
            'project' => $run->project_slug,
            'status' => $run->status,
            'turns_used' => $run->turns_used,
            'response' => $run->response_text,
            'error' => $run->error_message,
            'metadata' => $run->parsedMetadata(),
            'finished_at' => $run->finished_at?->toIso8601String(),
        ];

        $rawBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];

        $secret = trim((string) env('AGENT_API_WEBHOOK_SECRET', ''));
        if ($secret !== '') {
            $headers['X-Hermes-Signature'] = 'sha256='.hash_hmac('sha256', $rawBody, $secret);
        }

        try {
            Http::withHeaders($headers)
                ->timeout(15)
                ->withBody($rawBody, 'application/json')
                ->post($callbackUrl);
        } catch (Throwable $e) {
            Log::warning('[AgentRunController] Webhook callback failed', [
                'run_id' => $run->run_id,
                'callback_url' => $callbackUrl,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function isAuthorized(Request $request): bool
    {
        $envVars = $this->hermes->getEnvironmentVariables();
        $expectedTokens = array_values(array_filter(array_map('trim', [
            (string) env('HERMES_API_TOKEN', ''),
            (string) env('API_SERVER_KEY', ''),
            (string) ($envVars['API_SERVER_KEY'] ?? ''),
        ])));

        // If no server token is configured yet, allow requests (dev/internal mode)
        if ($expectedTokens === []) {
            return true;
        }

        $provided = trim((string) ($request->bearerToken() ?: $request->header('X-API-Key', '')));
        if ($provided === '') {
            return false;
        }

        foreach ($expectedTokens as $token) {
            if (hash_equals($token, $provided)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function emitSse(string $event, array $data): void
    {
        echo "event: {$event}\n";
        echo 'data: '.(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}')."\n\n";
        if (ob_get_level() > 0) {
            @ob_flush();
        }
        @flush();
    }
}
