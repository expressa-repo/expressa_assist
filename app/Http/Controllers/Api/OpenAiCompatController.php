<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\HermesService;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Endpoint kompatibel OpenAI untuk klien eksternal (Logbook Navbar AI / RBAC assistant).
 *
 * Kontrak:
 *   POST /v1/chat/completions   model: "hermes-agent" (atau alias vision)
 *   GET  /v1/models
 *
 * System prompt dari klien TIDAK diubah — seluruh instruksi RBAC/MCP ada di sana.
 * Bila payload memuat image_url (vision), model otomatis dialihkan ke model vision.
 */
class OpenAiCompatController extends Controller
{
    public function models(): JsonResponse
    {
        $alias = (string) config('assist.openai_compat.alias', 'hermes-agent');

        return response()->json([
            'object' => 'list',
            'data' => [
                ['id' => $alias, 'object' => 'model', 'owned_by' => 'expressa', 'capabilities' => ['text']],
                ['id' => $alias.'-vision', 'object' => 'model', 'owned_by' => 'expressa', 'capabilities' => ['text', 'vision']],
            ],
        ]);
    }

    public function chatCompletions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'model' => 'nullable|string|max:120',
            'messages' => 'required|array|min:1',
            'messages.*.role' => 'required|string|in:system,user,assistant,tool,developer',
            'messages.*.content' => 'required',
            'temperature' => 'nullable|numeric|min:0|max:2',
            'max_tokens' => 'nullable|integer|min:1|max:8192',
            'stream' => 'nullable|boolean',
        ]);

        if ($request->boolean('stream')) {
            return response()->json([
                'error' => [
                    'message' => 'Streaming belum didukung pada endpoint ini. Gunakan stream=false.',
                    'type' => 'invalid_request_error',
                ],
            ], 400);
        }

        $messages = $this->normalizeMessages($validated['messages']);
        $hasImage = $this->containsImage($messages);

        $cfg = (array) config('assist.openai_compat', []);
        $model = $hasImage
            ? (string) ($cfg['vision_model'] ?? '')
            : (string) ($cfg['text_model'] ?? '');

        $apiKey = $this->resolveApiKey((string) ($cfg['api_key_env'] ?? ''));
        if ($apiKey === '') {
            Log::error('OpenAI-compat: API key tidak ditemukan', ['env' => $cfg['api_key_env'] ?? null]);

            return $this->errorResponse('API key provider belum dikonfigurasi di server.', 500, 'server_error');
        }

        $baseUrl = rtrim((string) ($cfg['base_url'] ?? ''), '/');
        $timeout = (int) ($cfg['timeout'] ?? 45);

        $payload = [
            'model' => $model,
            'messages' => $messages,
        ];
        if (isset($validated['temperature'])) {
            $payload['temperature'] = (float) $validated['temperature'];
        }
        if (isset($validated['max_tokens'])) {
            $payload['max_tokens'] = (int) $validated['max_tokens'];
        }

        $startedAt = microtime(true);

        try {
            $response = Http::timeout($timeout)
                ->withToken($apiKey)
                ->acceptJson()
                ->post($baseUrl.'/chat/completions', $payload);
        } catch (\Throwable $e) {
            Log::error('OpenAI-compat: request gagal', ['error' => $e->getMessage(), 'model' => $model]);

            return $this->errorResponse('Gagal menghubungi provider AI: '.$e->getMessage(), 502, 'upstream_error');
        }

        $elapsedMs = (int) ((microtime(true) - $startedAt) * 1000);

        if (! $response->successful()) {
            Log::warning('OpenAI-compat: upstream non-2xx', [
                'status' => $response->status(),
                'model' => $model,
                'body' => mb_substr($response->body(), 0, 500),
            ]);

            return $this->errorResponse(
                'Provider AI mengembalikan HTTP '.$response->status().': '.mb_substr($response->body(), 0, 300),
                $response->status() === 429 ? 429 : 502,
                'upstream_error'
            );
        }

        $data = $response->json();
        if (! is_array($data) || empty($data['choices'][0]['message'])) {
            Log::warning('OpenAI-compat: respons tidak sesuai format', ['body' => mb_substr($response->body(), 0, 400)]);

            return $this->errorResponse('Respons provider tidak sesuai format OpenAI.', 502, 'upstream_error');
        }

        $choice = $data['choices'][0];

        Log::info('OpenAI-compat: ok', [
            'model' => $model,
            'vision' => $hasImage,
            'elapsed_ms' => $elapsedMs,
            'tokens' => $data['usage']['total_tokens'] ?? null,
            'token_id' => optional($request->attributes->get('agent_token'))->id,
        ]);

        return response()->json([
            'id' => $data['id'] ?? 'chatcmpl-'.uniqid(),
            'object' => 'chat.completion',
            'created' => $data['created'] ?? time(),
            'model' => $data['model'] ?? $model,
            'choices' => [[
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => $this->extractText($choice['message']['content'] ?? ''),
                ],
                'finish_reason' => $choice['finish_reason'] ?? 'stop',
            ]],
            'usage' => $data['usage'] ?? [
                'prompt_tokens' => 0,
                'completion_tokens' => 0,
                'total_tokens' => 0,
            ],
        ]);
    }

    /**
     * Teruskan messages apa adanya, hanya menormalkan field yang tidak dikenal provider.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>
     */
    protected function normalizeMessages(array $messages): array
    {
        $out = [];

        foreach ($messages as $message) {
            $entry = ['role' => (string) $message['role']];
            $content = $message['content'];

            if (is_array($content)) {
                $parts = [];
                foreach ($content as $part) {
                    if (! is_array($part)) {
                        continue;
                    }
                    $type = $part['type'] ?? 'text';
                    if ($type === 'text') {
                        $parts[] = ['type' => 'text', 'text' => (string) ($part['text'] ?? '')];
                    } elseif ($type === 'image_url') {
                        $url = $part['image_url']['url'] ?? ($part['image_url'] ?? '');
                        if (is_string($url) && $url !== '') {
                            $parts[] = ['type' => 'image_url', 'image_url' => ['url' => $url]];
                        }
                    }
                }
                $entry['content'] = $parts;
            } else {
                $entry['content'] = (string) $content;
            }

            if (isset($message['name'])) {
                $entry['name'] = (string) $message['name'];
            }

            $out[] = $entry;
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $messages
     */
    protected function containsImage(array $messages): bool
    {
        foreach ($messages as $message) {
            if (! is_array($message['content'] ?? null)) {
                continue;
            }
            foreach ($message['content'] as $part) {
                if (($part['type'] ?? '') === 'image_url') {
                    return true;
                }
            }
        }

        return false;
    }

    protected function extractText(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }

        if (is_array($content)) {
            $text = '';
            foreach ($content as $part) {
                if (is_array($part) && ($part['type'] ?? '') === 'text') {
                    $text .= (string) ($part['text'] ?? '');
                }
            }

            return $text;
        }

        return (string) $content;
    }

    protected function resolveApiKey(string $envName): string
    {
        if ($envName === '') {
            return '';
        }

        $value = (string) env($envName, '');
        if ($value !== '') {
            return $value;
        }

        // Key biasanya hidup di ~/.hermes/.env (dipakai Hermes CLI).
        try {
            $env = app(HermesService::class)->getEnv();
            if (isset($env[$envName]) && is_string($env[$envName])) {
                return trim($env[$envName]);
            }
        } catch (\Throwable $e) {
            Log::warning('OpenAI-compat: gagal membaca Hermes env', ['error' => $e->getMessage()]);
        }

        return '';
    }

    protected function errorResponse(string $message, int $status, string $type): JsonResponse
    {
        return response()->json([
            'error' => ['message' => $message, 'type' => $type],
        ], $status);
    }
}
