<?php

use App\Support\PythonWorker;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('dashboard');
});

Route::get('/api/analytics', function (): JsonResponse {
    try {
        $days = (int) request('days', env('REDDIT_DAYS', 7));
        $data = PythonWorker::json(['analytics', '--days', (string) $days], 120);
        return response()->json($data);
    } catch (Throwable $e) {
        return response()->json([
            'ok' => false,
            'error' => $e->getMessage(),
            'hint' => 'Click Refresh Data. If this is first Railway boot, DuckDB may not exist until refresh finishes.',
        ], 500);
    }
});

Route::get('/api/refresh', function (): JsonResponse {
    try {
        $days = (int) request('days', env('REDDIT_DAYS', 7));
        $refresh = PythonWorker::json(['refresh', '--days', (string) $days], 240);
        $analytics = PythonWorker::json(['analytics', '--days', (string) $days], 120);
        $analytics['refresh'] = $refresh;
        return response()->json($analytics);
    } catch (Throwable $e) {
        return response()->json([
            'ok' => false,
            'error' => $e->getMessage(),
        ], 500);
    }
});
