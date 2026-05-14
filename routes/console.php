<?php

use Illuminate\Support\Facades\Artisan;

Artisan::command('reddit:refresh {--days=7}', function () {
    $days = (int) $this->option('days');
    $python = base_path('scripts/reddit_nvda_worker.py');
    $cmd = sprintf('%s %s refresh --days %d', escapeshellcmd(env('PYTHON_BIN', 'python3')), escapeshellarg($python), $days);
    passthru($cmd, $status);
    return $status;
})->purpose('Fetch NVDA Reddit search results and comments into DuckDB.');
