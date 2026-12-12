<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Operational alert thresholds
    |--------------------------------------------------------------------------
    |
    | The scheduled financial:inspect command reports a failed run and emits
    | a reportable exception when any metric exceeds its configured limit.
    |
    */
    'alert_thresholds' => [
        'due_outbox' => (int) env('OPS_MAX_DUE_OUTBOX', 100),
        'stale_outbox_claims' => (int) env('OPS_MAX_STALE_OUTBOX_CLAIMS', 0),
        'failed_or_unmatched_webhooks' => (int) env('OPS_MAX_FAILED_WEBHOOKS', 0),
        'stale_webhooks' => (int) env('OPS_MAX_STALE_WEBHOOKS', 0),
        'queued_jobs' => (int) env('OPS_MAX_QUEUED_JOBS', 1000),
        'failed_jobs' => (int) env('OPS_MAX_FAILED_JOBS', 0),
    ],
];
