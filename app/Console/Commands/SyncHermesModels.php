<?php

namespace App\Console\Commands;

use App\Models\AiModel;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;

class SyncHermesModels extends Command
{
    protected $signature = 'hermes:sync-models {--dry-run : Tampilkan saja tanpa menyimpan}';

    protected $description = 'Sinkronkan daftar model dari ~/.hermes/config.yaml ke tabel global.ai_models';

    public function handle(): int
    {
        $home = env('HERMES_HOME', '/home/expressa/.hermes');
        $path = $home.'/config.yaml';

        if (! is_file($path)) {
            $this->error("config.yaml tidak ditemukan di {$path}");

            return self::FAILURE;
        }

        $config = Yaml::parseFile($path);
        $rows = [];

        $default = $config['model']['default'] ?? null;
        if (is_string($default) && $default !== '') {
            $rows[] = [
                'name' => $default,
                'model_key' => $default,
                'provider' => 'hermes-default',
                'base_url' => $config['model']['base_url'] ?? null,
                'api_key_env' => $config['model']['api_key_env']
                    ?? (isset($config['model']['base_url']) && str_contains((string) $config['model']['base_url'], 'river.ai')
                        ? 'HERMES_CUSTOM_API_RIVER_AI_API_KEY'
                        : null),
                'description' => 'Model default Hermes (config.yaml model.default)',
            ];
        }

        foreach (($config['custom_providers'] ?? []) as $provider) {
            $name = (string) ($provider['name'] ?? 'custom');
            $slug = Str::slug($name) ?: 'custom';
            $baseUrl = $provider['base_url'] ?? null;
            $keyEnv = $provider['key_env'] ?? null;

            $models = array_keys((array) ($provider['models'] ?? []));
            if (! empty($provider['model'])) {
                $models[] = (string) $provider['model'];
            }

            foreach (array_unique($models) as $modelKey) {
                if ($modelKey === '') {
                    continue;
                }
                $rows[] = [
                    'name' => $modelKey,
                    'model_key' => $modelKey,
                    'provider' => $slug,
                    'base_url' => $baseUrl,
                    'api_key_env' => $keyEnv,
                    'description' => "Custom provider: {$name}",
                ];
            }
        }

        $inserted = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $exists = AiModel::query()->where('model_key', $row['model_key'])->exists();
            if ($exists) {
                $skipped++;

                continue;
            }

            if (! $this->option('dry-run')) {
                AiModel::query()->create($row + ['is_active' => true]);
            }
            $inserted++;
        }

        $this->info(sprintf(
            'Model ditemukan: %d | baru: %d | sudah ada: %d%s',
            count($rows),
            $inserted,
            $skipped,
            $this->option('dry-run') ? ' (dry-run)' : '',
        ));

        return self::SUCCESS;
    }
}
