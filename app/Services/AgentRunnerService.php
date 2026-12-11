<?php

namespace App\Services;

use App\Models\AgentApiToken;
use App\Models\AgentRun;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AgentRunnerService
{
    /**
     * Mulai satu run agen Hermes di project yang diizinkan (detached, output ke file).
     *
     * @param  array{project:string, prompt:string, session_id?:?string, profile?:?string, max_turns?:?int, run_budget?:?int, callback_url?:?string, metadata?:?array, attachments?:?array}  $input
     */
    public function start(AgentApiToken $token, array $input): AgentRun
    {
        $projectKey = (string) ($input['project'] ?? '');
        $projects = (array) config('agent_api.projects', []);

        if (! isset($projects[$projectKey])) {
            throw new RuntimeException('Project tidak dikenal. Pilihan: '.implode(', ', array_keys($projects)), 422);
        }

        $projectPath = (string) ($projects[$projectKey]['path'] ?? '');
        if ($projectPath === '' || ! is_dir($projectPath)) {
            throw new RuntimeException("Direktori project tidak ditemukan: {$projectPath}", 422);
        }
        $real = realpath($projectPath) ?: $projectPath;

        $prompt = trim((string) ($input['prompt'] ?? ''));
        if ($prompt === '' || mb_strlen($prompt) > 8000) {
            throw new RuntimeException('Prompt wajib diisi (maks 8000 karakter).', 422);
        }

        $callbackUrl = $input['callback_url'] ?? null;
        if (is_string($callbackUrl) && $callbackUrl !== '') {
            if (filter_var($callbackUrl, FILTER_VALIDATE_URL) === false || ! str_starts_with($callbackUrl, 'https://')) {
                throw new RuntimeException('callback_url harus URL https yang valid.', 422);
            }
        } else {
            $callbackUrl = null;
        }

        $metadata = $input['metadata'] ?? null;
        if (is_array($metadata) && count($metadata) > 50) {
            throw new RuntimeException('metadata terlalu besar (maks 50 key).', 422);
        }

        $attachments = $input['attachments'] ?? [];
        if (! is_array($attachments)) {
            throw new RuntimeException('attachments harus array.', 422);
        }
        $maxFiles = (int) config('agent_api.attachments.max_files', 5);
        if (count($attachments) > $maxFiles) {
            throw new RuntimeException("Maksimal {$maxFiles} lampiran per run.", 422);
        }

        $profile = (string) ($input['profile'] ?? config('agent_api.default_profile', 'default'));
        $sessionId = ! empty($input['session_id']) ? (string) $input['session_id'] : null;
        $maxTurns = (int) ($input['max_turns'] ?? config('agent_api.max_turns', 12));
        $budget = (int) ($input['run_budget'] ?? config('agent_api.run_budget', 300));

        $runDir = (string) config('agent_api.run_dir');
        if (! is_dir($runDir) && ! @mkdir($runDir, 0775, true) && ! is_dir($runDir)) {
            throw new RuntimeException('Direktori run tidak dapat dibuat: '.$runDir, 500);
        }

        $run = AgentRun::query()->create([
            'token_id' => $token->id,
            'project' => $projectKey,
            'profile' => $profile,
            'session_id' => $sessionId,
            'prompt' => $prompt,
            'status' => 'running',
            'callback_url' => $callbackUrl,
            'metadata' => is_array($metadata) ? $metadata : null,
        ]);

        $outputFile = $runDir.'/run-'.$run->id.'-'.Str::random(6).'.ndjson';
        $run->forceFill(['output_file' => $outputFile])->save();

        $savedAttachments = $this->prepareAttachments($run, $attachments, $runDir);
        $branch = $this->prepareBranch($run, $real);

        $attachmentPrompt = '';
        if ($savedAttachments !== []) {
            $attachmentPrompt = "\n\nLampiran tasklist (file lokal di server, bisa dibaca dengan tool):\n";
            foreach ($savedAttachments as $file) {
                $attachmentPrompt .= '- '.$file['path'].' ('.$file['mime_type'].', '.$file['name'].")\n";
            }
            $attachmentPrompt .= "Gunakan lampiran ini bila relevan (mis. screenshot bug UI).\n";
        }

        $bin = (string) config('agent_api.hermes_bin');
        $home = (string) config('agent_api.home');

        $args = [
            escapeshellarg($bin),
            '-p', escapeshellarg($profile),
            'chat',
            '--in', escapeshellarg($real),
            '--format', 'stream-json',
            '--max-turns', (string) max(1, min(60, $maxTurns)),
            '--run-budget', (string) max(30, min(3600, $budget)),
            '-q', escapeshellarg($prompt.$attachmentPrompt),
            '-Q',
        ];

        if ($sessionId !== null && $sessionId !== '') {
            $args[] = '--resume';
            $args[] = escapeshellarg($sessionId);
        }

        $gateEnv = sprintf(
            'AGENT_RUN_ID=%d AGENT_GATE_URL=%s AGENT_GATE_TOKEN=%s AGENT_GATE_WAIT=%d HERMES_ACCEPT_HOOKS=1',
            $run->id,
            escapeshellarg((string) config('agent_api.gate_url')),
            escapeshellarg((string) config('agent_api.gate_token')),
            (int) config('agent_api.gate_wait_seconds', 600),
        );

        $inner = sprintf(
            'cd %s && HERMES_HOME=%s %s %s; code=$?; printf "\n__AGENT_EXIT__:%%s\n" "$code"; printf "__AGENT_DONE__\n"',
            escapeshellarg($real),
            escapeshellarg($home),
            $gateEnv,
            implode(' ', $args),
        );

        $command = sprintf(
            'setsid nohup bash -c %s >> %s 2>&1 < /dev/null & echo $!',
            escapeshellarg($inner),
            escapeshellarg($outputFile),
        );

        $pid = (int) trim((string) shell_exec($command));

        $run->forceFill([
            'attachments' => $savedAttachments !== [] ? $savedAttachments : null,
            'branch' => $branch,
        ])->save();

        if ($pid <= 0) {
            $run->forceFill(['status' => 'failed', 'output_excerpt' => 'Gagal menjalankan proses agen.'])->save();
            throw new RuntimeException('Gagal menjalankan proses agen di server.', 500);
        }

        return $run->refresh();
    }

    /**
     * Stream output proses sebagai SSE terstruktur (status/tool_call/tool_result/delta/done/error).
     */
    public function stream(AgentRun $run): StreamedResponse
    {
        $file = (string) $run->output_file;
        $pollMs = (int) config('agent_api.stream_poll_ms', 400);
        $maxSeconds = (int) config('agent_api.stream_max_seconds', 900);

        return response()->stream(function () use ($run, $file, $pollMs, $maxSeconds): void {
            @set_time_limit(0);
            $started = microtime(true);
            $offset = 0;
            $buffer = '';
            $state = ['session_id' => $run->session_id, 'files' => [], 'turns' => 0, 'response' => '', 'approvals' => []];

            $this->sse('start', ['run_id' => $run->id, 'project' => $run->project, 'profile' => $run->profile]);

            while (true) {
                if (is_file($file)) {
                    clearstatcache(true, $file);
                    $size = filesize($file) ?: 0;

                    if ($size > $offset) {
                        $chunk = (string) file_get_contents($file, false, null, $offset, $size - $offset);
                        $offset = $size;
                        $buffer .= $chunk;

                        while (($pos = strpos($buffer, "\n")) !== false) {
                            $line = trim(substr($buffer, 0, $pos));
                            $buffer = substr($buffer, $pos + 1);

                            if ($line === '' || $line === '__AGENT_DONE__') {
                                continue;
                            }

                            if (str_starts_with($line, '__AGENT_EXIT__:')) {
                                $code = (int) substr($line, strlen('__AGENT_EXIT__:'));
                                $this->finish($run, $code, $file, $state);

                                $this->sse('done', [
                                    'run_id' => $run->id,
                                    'session_id' => $state['session_id'],
                                    'status' => $code === 0 ? 'completed' : 'failed',
                                    'exit_code' => $code,
                                    'response' => $state['response'],
                                    'turns_used' => $state['turns'],
                                    'files_changed' => array_values(array_unique($state['files'])),
                                ]);

                                return;
                            }

                            foreach ($this->mapEvent($line, $state) as [$event, $payload]) {
                                $this->sse($event, $payload);
                            }
                        }
                    }
                }

                if ((microtime(true) - $started) > $maxSeconds) {
                    $this->finish($run, null, $file, $state, 'timeout');
                    $this->sse('error', ['run_id' => $run->id, 'status' => 'failed', 'error' => 'stream_timeout']);

                    return;
                }

                // Approval gate: kirim event begitu ada aksi berisiko menunggu keputusan.
                $pending = \App\Models\AgentApproval::query()
                    ->where('run_id', $run->id)
                    ->where('status', 'pending')
                    ->orderBy('id')
                    ->get();

                foreach ($pending as $approval) {
                    if (isset($state['approvals'][$approval->id])) {
                        continue;
                    }
                    $state['approvals'][$approval->id] = true;

                    $this->sse('approval_required', [
                        'type' => 'approval_required',
                        'approval_id' => $approval->id,
                        'run_id' => $run->id,
                        'action' => $approval->action,
                        'tool' => $approval->tool,
                        'reason' => $approval->reason,
                        'payload' => $approval->payload ?? (object) [],
                    ]);
                }

                usleep($pollMs * 1000);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }

    /**
     * Terjemahkan satu baris stream-json Hermes menjadi event SSE terstandar.
     *
     * @param  array<string, mixed>  $state
     * @return array<int, array{0:string, 1:array<string, mixed>}>
     */
    protected function mapEvent(string $line, array &$state): array
    {
        $data = json_decode($line, true);
        if (! is_array($data)) {
            return [['delta', ['delta' => $line]]];
        }

        $type = (string) ($data['type'] ?? '');

        if ($type === 'system') {
            if (! empty($data['session_id'])) {
                $state['session_id'] = (string) $data['session_id'];
            }

            return [['status', [
                'status' => 'running',
                'session_id' => $state['session_id'],
                'model' => $data['model'] ?? null,
                'turn' => 1,
            ]]];
        }

        if ($type === 'tool_use') {
            $state['turns']++;
            $input = is_array($data['input'] ?? null) ? $data['input'] : [];
            $path = (string) ($input['path'] ?? $input['file_path'] ?? '');
            $command = (string) ($input['command'] ?? '');

            if ($path !== '' && preg_match('/edit|write|patch|create/i', (string) ($data['name'] ?? '')) === 1) {
                $state['files'][] = $path;
            }

            return [['tool_call', [
                'tool' => $data['name'] ?? 'tool',
                'path' => $path !== '' ? $path : null,
                'command' => $command !== '' ? $command : null,
            ]]];
        }

        if ($type === 'tool_result') {
            $output = $data['output'] ?? '';
            $ok = ! (bool) ($data['is_error'] ?? false);

            return [['tool_result', [
                'tool' => $data['name'] ?? 'tool',
                'ok' => $ok,
                'output' => is_string($output) ? mb_substr($output, 0, 2000) : $output,
                'duration_ms' => $data['duration_ms'] ?? null,
            ]]];
        }

        if ($type === 'text') {
            $text = (string) ($data['text'] ?? '');
            $state['response'] .= $text;

            return $text === '' ? [] : [['delta', ['delta' => $text]]];
        }

        if ($type === 'result') {
            $state['response'] = (string) ($data['text'] ?? $state['response']);
            if (! empty($data['session_id'])) {
                $state['session_id'] = (string) $data['session_id'];
            }

            return [['status', ['status' => 'finishing', 'turns_used' => $state['turns']]]];
        }

        if ($type === 'error') {
            return [['error', ['status' => 'failed', 'error' => (string) ($data['message'] ?? 'agent_error')]]];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function sse(string $event, array $payload): void
    {
        echo "event: {$event}\n";
        echo 'data: '.json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n\n";
        @ob_flush();
        flush();
    }

    /**
     * Sinkronkan status run dari file output (dipanggil saat polling status).
     */
    public function syncStatus(AgentRun $run): AgentRun
    {
        if ($run->status !== 'running') {
            return $run;
        }

        $file = (string) $run->output_file;
        if ($file === '' || ! is_file($file)) {
            return $run;
        }

        $content = (string) file_get_contents($file);
        if (preg_match('/__AGENT_EXIT__:(-?\d+)/', $content, $m) === 1) {
            $state = $this->deriveState($content);
            $this->finish($run, (int) $m[1], $file, $state);

            return $run->refresh();
        }

        return $run;
    }

    /**
     * @return array{session_id:?string, files:array<int,string>, turns:int, response:string}
     */
    protected function deriveState(string $content): array
    {
        $state = ['session_id' => null, 'files' => [], 'turns' => 0, 'response' => ''];

        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            if ($line === '' || str_starts_with($line, '__AGENT')) {
                continue;
            }
            $this->mapEvent($line, $state);
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function finish(AgentRun $run, ?int $exitCode, string $file, array $state = [], string $status = ''): void
    {
        $excerpt = '';
        if (is_file($file)) {
            $excerpt = mb_substr((string) file_get_contents($file), -4000);
        }

        $diffStat = $this->gitDiffStat($run);

        $run->forceFill([
            'status' => $status !== '' ? $status : ($exitCode === 0 ? 'completed' : 'failed'),
            'exit_code' => $exitCode,
            'session_id' => $state['session_id'] ?? $run->session_id,
            'files_changed' => array_values(array_unique($state['files'] ?? [])),
            'diff_stat' => $diffStat,
            'turns_used' => $state['turns'] ?? null,
            'duration_ms' => $run->created_at ? (int) abs($run->created_at->diffInMilliseconds(now())) : null,
            'output_excerpt' => $excerpt,
            'finished_at' => now(),
        ])->save();

        \App\Models\AgentApproval::query()
            ->where('run_id', $run->id)
            ->where('status', 'pending')
            ->update(['status' => 'expired', 'decided_at' => now(), 'decision_reason' => 'run selesai']);

        $this->sendWebhook($run->refresh(), $run->status === 'completed' ? 'run.completed' : 'run.failed');
    }


    /**
     * Unduh / decode lampiran tasklist ke direktori run.
     *
     * @param  array<int, array<string, mixed>>  $attachments
     * @return array<int, array<string, mixed>>
     */
    protected function prepareAttachments(AgentRun $run, array $attachments, string $runDir): array
    {
        if ($attachments === []) {
            return [];
        }

        $dir = $runDir.'/run-'.$run->id.'-files';
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException('Tidak dapat membuat direktori lampiran.', 500);
        }

        $maxBytes = (int) config('agent_api.attachments.max_bytes', 10 * 1024 * 1024);
        $base64Max = (int) config('agent_api.attachments.base64_max_bytes', 256 * 1024);
        $timeout = (int) config('agent_api.attachments.download_timeout', 20);

        $saved = [];

        foreach ($attachments as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) ($item['name'] ?? 'lampiran-'.$index)) ?: 'lampiran-'.$index;
            $mime = (string) ($item['mime_type'] ?? 'application/octet-stream');
            $bytes = null;

            if (! empty($item['base64'])) {
                $raw = (string) $item['base64'];
                if (str_contains($raw, ',')) {
                    $raw = substr($raw, strpos($raw, ',') + 1);
                }
                $decoded = base64_decode($raw, true);
                if ($decoded === false || strlen($decoded) > $base64Max) {
                    throw new RuntimeException('Lampiran base64 tidak valid atau melebihi batas.', 422);
                }
                $bytes = $decoded;
            } elseif (! empty($item['url'])) {
                $url = (string) $item['url'];
                if (! $this->isSafeAttachmentUrl($url)) {
                    throw new RuntimeException('URL lampiran harus https publik.', 422);
                }
                $response = Http::timeout($timeout)->get($url);
                if (! $response->successful()) {
                    throw new RuntimeException('Gagal mengunduh lampiran: HTTP '.$response->status(), 422);
                }
                $body = $response->body();
                if (strlen($body) > $maxBytes) {
                    throw new RuntimeException('Lampiran melebihi batas ukuran.', 422);
                }
                $bytes = $body;
            }

            if ($bytes === null) {
                continue;
            }

            $path = $dir.'/'.$name;
            file_put_contents($path, $bytes);

            $saved[] = [
                'name' => $name,
                'mime_type' => $mime,
                'path' => $path,
                'size' => strlen($bytes),
            ];
        }

        return $saved;
    }

    protected function isSafeAttachmentUrl(string $url): bool
    {
        if (! str_starts_with($url, 'https://')) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return false;
        }

        $ip = gethostbyname($host);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    /**
     * Buat branch isolasi per task (opsional, dikonfigurasi lewat agent_api.git.isolation).
     */
    protected function prepareBranch(AgentRun $run, string $projectPath): ?string
    {
        if ((string) config('agent_api.git.isolation', 'none') !== 'branch') {
            return null;
        }

        if (! is_dir($projectPath.'/.git')) {
            return null;
        }

        $dirty = trim((string) shell_exec('git -C '.escapeshellarg($projectPath).' status --porcelain 2>/dev/null'));
        if ($dirty !== '') {
            throw new RuntimeException('Working tree project tidak bersih — isolasi branch dibatalkan agar tidak menimpa perubahan manual.', 409);
        }

        $prefix = (string) config('agent_api.git.branch_prefix', 'ai/task-');
        $branch = $prefix.'run-'.$run->id;

        shell_exec('git -C '.escapeshellarg($projectPath).' checkout -b '.escapeshellarg($branch).' 2>&1');

        return $branch;
    }

    protected function gitDiffStat(AgentRun $run): ?string
    {
        $projectPath = (string) (config('agent_api.projects.'.$run->project.'.path') ?? '');
        if ($projectPath === '' || ! is_dir($projectPath.'/.git')) {
            return null;
        }

        $stat = trim((string) shell_exec('git -C '.escapeshellarg($projectPath).' diff --stat 2>/dev/null'));
        $status = trim((string) shell_exec('git -C '.escapeshellarg($projectPath).' status --porcelain 2>/dev/null'));

        $out = trim($stat."\n".$status);

        return $out === '' ? null : mb_substr($out, 0, 4000);
    }

    public function sendWebhook(AgentRun $run, string $event): void
    {
        if (empty($run->callback_url) || $run->webhook_sent_at !== null) {
            return;
        }

        $payload = [
            'event' => $event,
            'run_id' => $run->id,
            'session_id' => $run->session_id,
            'project' => $run->project,
            'status' => $run->status,
            'turns_used' => $run->turns_used,
            'response' => mb_substr((string) ($run->output_excerpt ?? ''), -4000),
            'files_changed' => $run->files_changed ?? [],
            'diff_stat' => $run->diff_stat,
            'branch' => $run->branch,
            'attachments' => $run->attachments ?? [],
            'error' => $run->status === 'failed' ? 'agent_run_failed' : null,
            'metadata' => $run->metadata ?? (object) [],
            'finished_at' => $run->finished_at?->toIso8601String(),
        ];

        $body = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $secret = (string) config('agent_api.webhook_secret', '');
        $signature = $secret !== '' ? hash_hmac('sha256', $body, $secret) : '';

        $headers = ['X-Hermes-Event' => $event];
        if ($signature !== '') {
            $headers['X-Hermes-Signature'] = 'sha256='.$signature;
        }

        try {
            Http::timeout((int) config('agent_api.webhook_timeout', 15))
                ->withHeaders($headers)
                ->withBody($body, 'application/json')
                ->post((string) $run->callback_url);

            $run->forceFill(['webhook_sent_at' => now()])->save();
        } catch (\Throwable $e) {
            Log::warning('Agent webhook gagal: '.$e->getMessage(), ['run_id' => $run->id]);
        }
    }
}
