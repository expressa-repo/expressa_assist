<?php

namespace App\Services;

use App\Models\AgentApiToken;
use App\Models\AgentRun;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AgentRunnerService
{
    /**
     * Mulai satu run agen Hermes di project yang diizinkan (detached, output ke file).
     *
     * @param  array{project:string, prompt:string, session_id?:?string, profile?:?string, max_turns?:?int, run_budget?:?int}  $input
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
        ]);

        $outputFile = $runDir.'/run-'.$run->id.'-'.Str::random(6).'.ndjson';
        $run->forceFill(['output_file' => $outputFile])->save();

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
            '-q', escapeshellarg($prompt),
            '-Q',
        ];

        if ($sessionId !== null && $sessionId !== '') {
            $args[] = '--resume';
            $args[] = escapeshellarg($sessionId);
        }

        $inner = sprintf(
            'cd %s && HERMES_HOME=%s %s; code=$?; printf "\n__AGENT_EXIT__:%%s\n" "$code"; printf "__AGENT_DONE__\n"',
            escapeshellarg($real),
            escapeshellarg($home),
            implode(' ', $args),
        );

        $command = sprintf(
            'setsid nohup bash -c %s >> %s 2>&1 < /dev/null & echo $!',
            escapeshellarg($inner),
            escapeshellarg($outputFile),
        );

        $pid = (int) trim((string) shell_exec($command));
        $run->forceFill(['session_id' => $sessionId ?: null])->save();

        if ($pid <= 0) {
            $run->forceFill(['status' => 'failed', 'output_excerpt' => 'Gagal menjalankan proses agen.'])->save();
            throw new RuntimeException('Gagal menjalankan proses agen di server.', 500);
        }

        return $run->refresh();
    }

    /**
     * Stream output proses sebagai Server-Sent Events sampai selesai.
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

            echo "event: start\n";
            echo 'data: '.json_encode(['run_id' => $run->id, 'project' => $run->project, 'profile' => $run->profile])."\n\n";
            @ob_flush();
            flush();

            while (true) {
                if (is_file($file)) {
                    clearstatcache(true, $file);
                    $size = filesize($file) ?: 0;

                    if ($size > $offset) {
                        $chunk = (string) file_get_contents($file, false, null, $offset, $size - $offset);
                        $offset = $size;
                        $buffer .= $chunk;

                        while (($pos = strpos($buffer, "\n")) !== false) {
                            $line = substr($buffer, 0, $pos);
                            $buffer = substr($buffer, $pos + 1);
                            $trimmed = trim($line);

                            if ($trimmed === '') {
                                continue;
                            }

                            if (str_starts_with($trimmed, '__AGENT_EXIT__:')) {
                                $code = (int) substr($trimmed, strlen('__AGENT_EXIT__:'));
                                $this->finish($run, $code, $file);

                                echo "event: done\n";
                                echo 'data: '.json_encode(['run_id' => $run->id, 'exit_code' => $code])."\n\n";
                                @ob_flush();
                                flush();

                                return;
                            }

                            if ($trimmed === '__AGENT_DONE__') {
                                continue;
                            }

                            echo "data: {$trimmed}\n\n";
                            @ob_flush();
                            flush();
                        }
                    }
                }

                if ((microtime(true) - $started) > $maxSeconds) {
                    $this->finish($run, null, $file, 'timeout');
                    echo "event: done\n";
                    echo 'data: '.json_encode(['run_id' => $run->id, 'exit_code' => null, 'reason' => 'stream_timeout'])."\n\n";
                    @ob_flush();
                    flush();

                    return;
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
            $this->finish($run, (int) $m[1], $file);

            return $run->refresh();
        }

        return $run;
    }

    public function finish(AgentRun $run, ?int $exitCode, string $file, string $status = ''): void
    {
        $excerpt = '';
        if (is_file($file)) {
            $content = (string) file_get_contents($file);
            $excerpt = mb_substr($content, -4000);
        }

        $run->forceFill([
            'status' => $status !== '' ? $status : ($exitCode === 0 ? 'completed' : 'failed'),
            'exit_code' => $exitCode,
            'duration_ms' => $run->created_at ? (int) abs($run->created_at->diffInMilliseconds(now())) : null,
            'output_excerpt' => $excerpt,
            'finished_at' => now(),
        ])->save();
    }
}
