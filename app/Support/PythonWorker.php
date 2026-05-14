<?php

namespace App\Support;

use RuntimeException;

final class PythonWorker
{
    /**
     * Run the Python DuckDB worker and return decoded JSON.
     *
     * @param array<int,string> $args
     * @return array<string,mixed>
     */
    public static function json(array $args, int $timeoutSeconds = 180): array
    {
        $pythonBin = env('PYTHON_BIN', 'python3');
        $script = base_path('scripts/reddit_nvda_worker.py');

        $command = array_merge([$pythonBin, $script], $args);
        $descriptorSpec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $env = array_merge($_ENV, [
            'REDDIT_QUERY' => env('REDDIT_QUERY', 'NVDA'),
            'REDDIT_DAYS' => (string) env('REDDIT_DAYS', '7'),
            'REDDIT_SEARCH_LIMIT' => (string) env('REDDIT_SEARCH_LIMIT', '100'),
            'REDDIT_COMMENT_LIMIT' => (string) env('REDDIT_COMMENT_LIMIT', '80'),
            'REDDIT_MAX_PAGES' => (string) env('REDDIT_MAX_PAGES', '3'),
            'REDDIT_USER_AGENT' => env('REDDIT_USER_AGENT', 'script:nvda-reddit-analytics:v1.0 by u/your_reddit_username'),
            'REDDIT_DUCKDB_PATH' => base_path(env('REDDIT_DUCKDB_PATH', 'storage/app/reddit_analytics.duckdb')),
        ]);

        $process = proc_open($command, $descriptorSpec, $pipes, base_path(), $env);
        if (! is_resource($process)) {
            throw new RuntimeException('Cannot start Python worker.');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $started = time();

        while (true) {
            $status = proc_get_status($process);
            $stdout .= stream_get_contents($pipes[1]) ?: '';
            $stderr .= stream_get_contents($pipes[2]) ?: '';

            if (! $status['running']) {
                break;
            }

            if ((time() - $started) > $timeoutSeconds) {
                proc_terminate($process, 9);
                throw new RuntimeException('Python worker timed out. Partial stderr: '.$stderr);
            }

            usleep(100000);
        }

        $stdout .= stream_get_contents($pipes[1]) ?: '';
        $stderr .= stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            throw new RuntimeException('Python worker failed: '.$stderr.' '.$stdout);
        }

        $decoded = json_decode($stdout, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('Python worker returned non-JSON output: '.$stdout.' stderr: '.$stderr);
        }

        return $decoded;
    }
}
