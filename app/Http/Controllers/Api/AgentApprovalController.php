<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AgentApiToken;
use App\Models\AgentApproval;
use App\Models\AgentRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AgentApprovalController extends Controller
{
    /** Dipanggil oleh pre-tool hook Hermes (auth: X-Gate-Token). */
    public function request(Request $request): JsonResponse
    {
        if (! $this->gateTokenValid($request)) {
            return response()->json(['error' => 'invalid_gate_token'], 401);
        }

        $data = $request->validate([
            'run_id' => ['required', 'integer'],
            'tool' => ['required', 'string', 'max:60'],
            'action' => ['required', 'string', 'max:2000'],
            'reason' => ['nullable', 'string', 'max:255'],
            'payload' => ['nullable', 'array'],
        ]);

        $run = AgentRun::query()->find($data['run_id']);
        if ($run === null) {
            return response()->json(['error' => 'run_not_found'], 404);
        }

        // Dedup: satu approval pending per run + aksi yang sama.
        $existing = AgentApproval::query()
            ->where('run_id', $run->id)
            ->where('action', $data['action'])
            ->where('status', 'pending')
            ->latest('id')
            ->first();

        if ($existing !== null) {
            return response()->json([
                'approval_id' => $existing->id,
                'status' => $existing->status,
            ]);
        }

        $approval = AgentApproval::query()->create([
            'run_id' => $run->id,
            'tool' => $data['tool'],
            'action' => $data['action'],
            'reason' => $data['reason'] ?? null,
            'payload' => $data['payload'] ?? null,
            'status' => 'pending',
            'requested_at' => now(),
        ]);

        return response()->json(['approval_id' => $approval->id, 'status' => 'pending'], 202);
    }

    /** Polling status oleh hook (auth: X-Gate-Token). */
    public function status(Request $request, int $approval): JsonResponse
    {
        if (! $this->gateTokenValid($request)) {
            return response()->json(['error' => 'invalid_gate_token'], 401);
        }

        $row = AgentApproval::query()->find($approval);
        if ($row === null) {
            return response()->json(['error' => 'approval_not_found'], 404);
        }

        return response()->json([
            'approval_id' => $row->id,
            'status' => $row->status,
            'decision_reason' => $row->decision_reason,
            'decided_by' => $row->decided_by,
        ]);
    }

    /** Daftar approval untuk sebuah run (auth: agent token). */
    public function index(Request $request, int $run): JsonResponse
    {
        /** @var AgentApiToken $token */
        $token = $request->attributes->get('agent_token');
        $agentRun = AgentRun::query()->where('id', $run)->where('token_id', $token->id)->first();

        if ($agentRun === null) {
            return response()->json(['error' => 'run_not_found'], 404);
        }

        $rows = AgentApproval::query()->where('run_id', $agentRun->id)->orderBy('id')->get()
            ->map(fn (AgentApproval $a) => [
                'approval_id' => $a->id,
                'tool' => $a->tool,
                'action' => $a->action,
                'reason' => $a->reason,
                'status' => $a->status,
                'requested_at' => $a->requested_at?->toIso8601String(),
                'decided_at' => $a->decided_at?->toIso8601String(),
                'decision_reason' => $a->decision_reason,
            ]);

        return response()->json(['run_id' => $agentRun->id, 'approvals' => $rows]);
    }

    private function gateTokenValid(Request $request): bool
    {
        $expected = (string) config('agent_api.gate_token', '');
        $given = (string) $request->header('X-Gate-Token', '');

        return $expected !== '' && hash_equals($expected, $given);
    }
}
