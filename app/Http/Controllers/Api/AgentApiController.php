<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AgentApiToken;
use App\Models\AgentRun;
use App\Services\AgentRunnerService;
use App\Services\HermesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AgentApiController extends Controller
{
    public function __construct(
        private readonly AgentRunnerService $runner,
        private readonly HermesService $hermes,
    ) {}

    /** POST /api/v1/agent/chat — mulai satu run agen. */
    public function chat(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'project' => ['required', 'string', 'max:64'],
            'prompt' => ['required', 'string', 'max:8000'],
            'session_id' => ['nullable', 'string', 'max:120'],
            'profile' => ['nullable', 'string', 'max:40'],
            'max_turns' => ['nullable', 'integer', 'min:1', 'max:60'],
            'run_budget' => ['nullable', 'integer', 'min:30', 'max:3600'],
            'callback_url' => ['nullable', 'url', 'max:500'],
            'metadata' => ['nullable', 'array'],
            'attachments' => ['nullable', 'array', 'max:5'],
            'attachments.*.name' => ['required_with:attachments', 'string', 'max:120'],
            'attachments.*.mime_type' => ['nullable', 'string', 'max:80'],
            'attachments.*.url' => ['nullable', 'url', 'max:500'],
            'attachments.*.base64' => ['nullable', 'string'],
        ]);

        /** @var AgentApiToken $token */
        $token = $request->attributes->get('agent_token');

        try {
            $run = $this->runner->start($token, $payload);
        } catch (Throwable $e) {
            return response()->json([
                'error' => 'agent_start_failed',
                'message' => $e->getMessage(),
            ], $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500);
        }

        return response()->json([
            'run_id' => $run->id,
            'session_id' => $run->session_id,
            'status' => 'running',
            'project' => $run->project,
            'profile' => $run->profile,
            'stream_url' => url("/api/v1/agent/stream/{$run->id}"),
            'status_url' => url("/api/v1/agent/runs/{$run->id}"),
        ], 202);
    }

    /** GET /api/v1/agent/stream/{run} — SSE output agen. */
    public function stream(Request $request, int $run): StreamedResponse|JsonResponse
    {
        /** @var AgentApiToken $token */
        $token = $request->attributes->get('agent_token');
        $agentRun = AgentRun::query()->where('id', $run)->where('token_id', $token->id)->first();

        if ($agentRun === null) {
            return response()->json(['error' => 'run_not_found'], 404);
        }

        return $this->runner->stream($agentRun);
    }

    /** GET /api/v1/agent/runs/{run} — status ringkas. */
    public function runStatus(Request $request, int $run): JsonResponse
    {
        /** @var AgentApiToken $token */
        $token = $request->attributes->get('agent_token');
        $agentRun = AgentRun::query()->where('id', $run)->where('token_id', $token->id)->first();

        if ($agentRun === null) {
            return response()->json(['error' => 'run_not_found'], 404);
        }

        $agentRun = $this->runner->syncStatus($agentRun);

        return response()->json([
            'run_id' => $agentRun->id,
            'session_id' => $agentRun->session_id,
            'project' => $agentRun->project,
            'profile' => $agentRun->profile,
            'status' => $agentRun->status,
            'exit_code' => $agentRun->exit_code,
            'turns_used' => $agentRun->turns_used,
            'files_changed' => $agentRun->files_changed ?? [],
            'diff_stat' => $agentRun->diff_stat,
            'branch' => $agentRun->branch,
            'attachments' => $agentRun->attachments ?? [],
            'metadata' => $agentRun->metadata ?? (object) [],
            'duration_ms' => $agentRun->duration_ms,
            'finished_at' => $agentRun->finished_at?->toIso8601String(),
        ]);
    }

    /** GET /api/v1/agent/health */
    public function health(): JsonResponse
    {
        $gateway = $this->hermes->getGatewayStatus();
        $projects = collect(config('agent_api.projects', []))
            ->map(fn (array $p, string $key) => [
                'key' => $key,
                'label' => $p['label'] ?? $key,
                'available' => is_dir((string) ($p['path'] ?? '')),
            ])->values();

        return response()->json([
            'ok' => true,
            'service' => 'expressa-assist agent api',
            'hermes_gateway' => [
                'running' => (bool) ($gateway['running'] ?? false),
                'pid' => $gateway['pid'] ?? null,
            ],
            'default_profile' => config('agent_api.default_profile'),
            'limits' => [
                'max_turns' => config('agent_api.max_turns'),
                'run_budget_seconds' => config('agent_api.run_budget'),
                'rate_limit_per_minute' => config('agent_api.rate_limit_per_minute'),
            ],
            'projects' => $projects,
        ]);
    }

    /**
     * POST /api/v1/agent/runs/{run}/approve
     * Menyetujui / menolak aksi berisiko yang ditahan hard gate.
     */
    public function approve(Request $request, int $run): JsonResponse
    {
        /** @var AgentApiToken $token */
        $token = $request->attributes->get('agent_token');
        $agentRun = AgentRun::query()->where('id', $run)->where('token_id', $token->id)->first();

        if ($agentRun === null) {
            return response()->json(['error' => 'run_not_found'], 404);
        }

        $payload = $request->validate([
            'approval_id' => ['required', 'integer'],
            'decision' => ['required', 'in:approve,reject'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $approval = \App\Models\AgentApproval::query()
            ->where('id', $payload['approval_id'])
            ->where('run_id', $agentRun->id)
            ->first();

        if ($approval === null) {
            return response()->json(['error' => 'approval_not_found'], 404);
        }

        if ($approval->status !== 'pending') {
            return response()->json([
                'run_id' => $agentRun->id,
                'approval_id' => $approval->id,
                'status' => $approval->status,
                'applied' => false,
                'message' => 'Approval sudah diputuskan sebelumnya.',
            ], 409);
        }

        $approval->forceFill([
            'status' => $payload['decision'] === 'approve' ? 'approved' : 'rejected',
            'decided_at' => now(),
            'decided_by' => (string) ($token->name ?? 'api-token'),
            'decision_reason' => $payload['reason'] ?? null,
        ])->save();

        return response()->json([
            'run_id' => $agentRun->id,
            'approval_id' => $approval->id,
            'status' => $approval->status,
            'applied' => true,
        ]);
    }
}
