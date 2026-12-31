<?php

$requestTimeoutSeconds = max(1, (int) env('BENCHMARK_REQUEST_TIMEOUT', 90));
$connectTimeoutSeconds = 10;
$maxModelCallsPerCase = 4;
$minimumJobTimeoutSeconds = $maxModelCallsPerCase * ($requestTimeoutSeconds + $connectTimeoutSeconds) + 60;
$jobTimeoutSeconds = max($minimumJobTimeoutSeconds, (int) env('BENCHMARK_JOB_TIMEOUT', 0));

return [
    'queue_connection' => env('BENCHMARK_QUEUE_CONNECTION', 'benchmarks'),
    'queue' => env('BENCHMARK_QUEUE', 'benchmarks'),
    'judge_provider' => env('BENCHMARK_JUDGE_PROVIDER', 'openai'),
    'judge_model' => env('BENCHMARK_JUDGE_MODEL', 'gpt-6.1-sol'),
    'request_timeout_seconds' => $requestTimeoutSeconds,
    'connect_timeout_seconds' => $connectTimeoutSeconds,
    'max_model_calls_per_case' => $maxModelCallsPerCase,
    'job_timeout_seconds' => $jobTimeoutSeconds,
    'retry_after_seconds' => $jobTimeoutSeconds + 90,
    'max_cases_per_run' => 500,
    'default_cases_per_run' => 20,
    'import_max_bytes' => 2 * 1024 * 1024,
    'import_max_cases' => 2000,
    'supported_directions' => ['en-de', 'de-en'],
];
