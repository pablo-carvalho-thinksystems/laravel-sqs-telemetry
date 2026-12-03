<?php

return [
    /*
    |--------------------------------------------------------------------------
    | SQS Telemetry Enable/Disable
    |--------------------------------------------------------------------------
    |
    | This value determines if the telemetry should actually be sent to SQS.
    | Useful for local development where you might want to disable it.
    |
    */
    'enabled' => env('SQS_TELEMETRY_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Debug Logging (rastro por etapa)
    |--------------------------------------------------------------------------
    |
    | Liga um log de diagnostico em cada transicao do pipeline
    | (coleta -> buffer -> flush -> spool -> drain -> SQS). Use quando as
    | mensagens param de chegar na fila e voce precisa saber ATE ONDE elas
    | chegaram. Verboso (emite por request e por flush) — mantenha desligado em
    | producao. Ligue com SQS_TELEMETRY_DEBUG=true no ambiente investigado.
    |
    */
    'debug' => env('SQS_TELEMETRY_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Project Identifier
    |--------------------------------------------------------------------------
    |
    | Identifier for the project sending telemetry data.
    | Useful for filtering or identifying data in SQS.
    |
    */
    'project' => env('SQS_TELEMETRY_PROJECT', env('APP_NAME', 'laravel-app')),

    /*
    |--------------------------------------------------------------------------
    | Release
    |--------------------------------------------------------------------------
    |
    | Version of the code that is running (git sha, tag, image tag). Travels
    | with every message as `release`, so the consumer can tell which deploy
    | introduced an error or a slowdown. Omitted when empty.
    |
    */
    'release' => env('SQS_TELEMETRY_RELEASE', env('APP_RELEASE')),

    /*
    |--------------------------------------------------------------------------
    | AWS Credentials & Region
    |--------------------------------------------------------------------------
    |
    | Here you may configure your AWS credentials. By default, it uses the
    | standard AWS environment variables, but you can override them here.
    |
    | Set `endpoint` to point at an SQS-compatible server (ElasticMQ,
    | LocalStack). The SDK resolves the endpoint from the region and ignores the
    | queue URL's host, so local development needs this override.
    |
    | The timeouts matter more than they look. The send happens while a PHP
    | worker is still held by the request, and the AWS SDK's own defaults are
    | no timeout and three retries: with the network to AWS hanging, every
    | worker would park in the flush and telemetry would take the site down.
    | Keep them short — a lost batch is the cheap failure.
    |
    */
    'aws' => [
        'key'      => env('AWS_ACCESS_KEY_ID'),
        'secret'   => env('AWS_SECRET_ACCESS_KEY'),
        'region'   => env('AWS_DEFAULT_REGION', 'us-east-1'),
        'endpoint' => env('SQS_TELEMETRY_ENDPOINT'),
        'connect_timeout' => env('SQS_TELEMETRY_CONNECT_TIMEOUT', 1.0), // seconds
        'timeout'         => env('SQS_TELEMETRY_TIMEOUT', 3.0),         // seconds, whole call
        'retries'         => env('SQS_TELEMETRY_RETRIES', 1),
    ],

    /*
    |--------------------------------------------------------------------------
    | SQS Queue Configuration
    |--------------------------------------------------------------------------
    |
    | Define your queue URL and the maximum batch size.
    | Note: AWS SQS allows a maximum of 10 messages per batch.
    |
    */
    'queue' => [
        'url' => env('SQS_TELEMETRY_QUEUE_URL', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | Batch Size
    |--------------------------------------------------------------------------
    |
    | Max 10. The SDK will bundle requests/exceptions into batches of this size.
    |
    */
    'batch_size' => env('SQS_TELEMETRY_BATCH_SIZE', 10),

    /*
    |--------------------------------------------------------------------------
    | Transport
    |--------------------------------------------------------------------------
    |
    | `sqs` ships from inside the request. The response is already flushed by
    | then, so the user waits on nothing — but the PHP worker does, for the
    | whole round trip to AWS. On a host with a fixed thread pool that is a hard
    | throughput ceiling: ~550ms per flush against a remote region across eight
    | threads caps the application at roughly fifteen requests per second.
    |
    | `redis` writes the batch to a local list instead, which costs well under a
    | millisecond, and `sqs-telemetry:drain` moves it to SQS out of band. Use it
    | anywhere throughput matters.
    |
    */
    'transport' => env('SQS_TELEMETRY_TRANSPORT', 'sqs'),

    'spool' => [
        'connection' => env('SQS_TELEMETRY_SPOOL_CONNECTION', 'default'),
        'key' => env('SQS_TELEMETRY_SPOOL_KEY', 'sqs-telemetry:spool'),
        // Bounds the list so a dead drainer cannot exhaust Redis. Oldest go
        // first, on the grounds that a backlog nobody shipped is stale anyway.
        'max_length' => env('SQS_TELEMETRY_SPOOL_MAX_LENGTH', 100000),
        // Messages SQS will never accept (too large, malformed) are moved to
        // `<key>:dead` instead of back onto the spool, where one of them would
        // block everything behind it. 0 discards them outright.
        'dead_max_length' => env('SQS_TELEMETRY_SPOOL_DEAD_MAX_LENGTH', 1000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Flush On Shutdown
    |--------------------------------------------------------------------------
    |
    | `terminating()` is fired by Laravel's own HTTP/Console kernels. Hosts that
    | embed the container without owning the request lifecycle — Acorn inside
    | WordPress being the canonical case — never fire it, and the buffer would be
    | discarded. Keeping this on registers a PHP shutdown function as a fallback.
    |
    */
    'flush_on_shutdown' => env('SQS_TELEMETRY_FLUSH_ON_SHUTDOWN', true),

    /*
    |--------------------------------------------------------------------------
    | Flush After Each Queued Job
    |--------------------------------------------------------------------------
    |
    | A queue worker is one long process: `terminating()` fires when it exits,
    | not when a job ends. With this on, the buffer ships at every job
    | boundary, so exceptions and logs from a worker arrive as they happen
    | instead of sitting in memory until the worker restarts.
    |
    */
    'flush_after_job' => env('SQS_TELEMETRY_FLUSH_AFTER_JOB', true),

    /*
    |--------------------------------------------------------------------------
    | Sampling
    |--------------------------------------------------------------------------
    |
    | Fraction of requests (0.0 to 1.0) that record telemetry. The decision is
    | taken once per request, before any listener does work, so an unsampled
    | request pays almost nothing — no timeline, no buffer, no SQS call.
    |
    | Exceptions ignore this setting when `always_record_exceptions` is on: an
    | error is never worth dropping, however aggressive the sampling.
    |
    */
    'sampling' => [
        'rate'                     => env('SQS_TELEMETRY_SAMPLING_RATE', 1.0),
        'always_record_exceptions' => env('SQS_TELEMETRY_ALWAYS_RECORD_EXCEPTIONS', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Payload Limits
    |--------------------------------------------------------------------------
    |
    | SQS caps a SendMessageBatch call at 256 KB across every entry, so an
    | oversized timeline does not merely bloat the payload — it fails the whole
    | batch. These limits keep a single pathological request from costing every
    | other message batched alongside it.
    |
    | `max_timeline_events` matters most on query-heavy stacks (a WordPress page
    | load can issue hundreds of queries in one request).
    |
    */
    'limits' => [
        'max_timeline_events'   => env('SQS_TELEMETRY_MAX_TIMELINE_EVENTS', 200),
        'max_logs_per_request'  => env('SQS_TELEMETRY_MAX_LOGS_PER_REQUEST', 50),
        'max_message_bytes'     => env('SQS_TELEMETRY_MAX_MESSAGE_BYTES', 240000),
        // Every recorded log line is its own SQS message. Raise this to
        // `warning` or `error` on applications that log a lot.
        'min_log_level'         => env('SQS_TELEMETRY_MIN_LOG_LEVEL', 'debug'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Capture Behaviour
    |--------------------------------------------------------------------------
    |
    | Turn this on where the response is produced *after* Laravel's middleware
    | stack has unwound. Acorn serving a WordPress page is the case it exists
    | for: the kernel runs on `after_setup_theme` and WordPress renders after
    | it, so a middleware measuring on the way out times the kernel pass and
    | reports an empty timeline with the wrong status code.
    |
    | With it on, duration, status and timeline are read when the buffer drains
    | during `terminating()` — after the real response exists.
    |
    | `fallback_to_shutdown` covers the other half of the same problem: hosts
    | that bootstrap the framework and then hand the request back without
    | routing it. Acorn does that for paths matching `admin_url()`,
    | `rest_url()`, the login URLs or ending in `.php`, so listeners collect but
    | no middleware ever runs and the request goes unrecorded. With this on, the
    | request is reconstructed from PHP's superglobals at shutdown and marked
    | `capture_source: shutdown`.
    |
    | Which paths actually fall under that rule depends on how the server builds
    | `SCRIPT_NAME`/`PATH_INFO` — read `capture_source` on real traffic rather
    | than assuming.
    |
    | `finish_request_before_flush` releases the response to the client before
    | the SQS call, and applies only to that fallback path — when the kernel
    | handles the request the host has already released it. Output written
    | after this point is discarded, which is why it is opt-in.
    |
    */
    'capture' => [
        'defer_request_to_flush' => env('SQS_TELEMETRY_DEFER_REQUEST', false),
        'fallback_to_shutdown' => env('SQS_TELEMETRY_FALLBACK_TO_SHUTDOWN', false),
        'finish_request_before_flush' => env('SQS_TELEMETRY_FINISH_REQUEST', false),
        // Client IP and user agent are personal data. Turn them off where
        // there is no use (or no legal basis) for keeping them.
        'ip' => env('SQS_TELEMETRY_CAPTURE_IP', true),
        'user_agent' => env('SQS_TELEMETRY_CAPTURE_USER_AGENT', true),
        // Id of the authenticated user (default guard), sent as `user_id` so
        // the consumer can count how many users an error reached. Only the id
        // ever leaves the application — never the name or the e-mail.
        'user' => env('SQS_TELEMETRY_CAPTURE_USER', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Context Resolver
    |--------------------------------------------------------------------------
    |
    | Class name of a resolver that adds host-specific fields to every message
    | (tenant, site, release, pod...). It must implement the package's
    | `Contracts\ContextResolver` interface and is resolved from the container.
    |
    | A class name rather than a closure so the config stays cacheable.
    |
    */
    'context' => [
        'resolver' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | AI Exception Analyzer
    |--------------------------------------------------------------------------
    |
    | When enabled, the package will send the exception trace and code context
    | to an AI provider (default OpenAI) to generate a resolution report.
    |
    | Be aware of what leaves the building: the exception message, file paths
    | and ~30 lines of your source code around the failing line go to a third
    | party.
    |
    | The call is made when the buffer drains, after the response is out, so
    | the user does not wait on it — the PHP worker does, for up to `timeout`
    | seconds. `throttle_seconds` allows one analysis per distinct exception
    | (class, file, line) per window, so an outage that throws the same error
    | on every request costs one API call, not thousands. It relies on the
    | application's cache store.
    |
    */
    'ai' => [
        'enabled'  => env('SQS_TELEMETRY_AI_ENABLED', false),
        'provider' => env('SQS_TELEMETRY_AI_PROVIDER', 'openai'),
        'model'    => env('SQS_TELEMETRY_AI_MODEL', 'gpt-4o-mini'),
        'api_key'  => env('SQS_TELEMETRY_AI_API_KEY', ''),
        'api_url'  => env('SQS_TELEMETRY_AI_API_URL', 'https://api.openai.com/v1/chat/completions'),
        'timeout'  => env('SQS_TELEMETRY_AI_TIMEOUT', 10),
        'throttle_seconds' => env('SQS_TELEMETRY_AI_THROTTLE_SECONDS', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Timeline Telemetry
    |--------------------------------------------------------------------------
    |
    | Configuration for capturing the request timeline (execution times).
    | You can enable or disable specific types of timeline events.
    |
    | `db_source_location` says where in the application a query came from:
    | the first application frames of the call stack (`source_frames`, each
    | with file, line and Class::method) and, for Eloquent, the model, the
    | relation and whether it was a lazy load. Reading the stack on every
    | query is ruinous on a request that issues hundreds, so it is read only
    | for queries worth explaining:
    |
    |   - `db_source_threshold_ms`: the query took at least this long.
    |     0 reads the stack for every query (debugging only).
    |   - `db_source_repeat`: the same SQL just ran for the N-th time in this
    |     request, command or job (and at every multiple of N) — the N+1
    |     shape, which no time threshold catches. 0 turns this rule off.
    |   - `db_source_sample_rate`: a random share (0 to 1) of every other
    |     query. A 12 ms query that runs on every request is neither slow
    |     nor repeated, and can still be most of the database time; over a
    |     few requests the sample names where it comes from. 0 turns it off.
    |
    | When the stack has no application code (a query issued by a package),
    | the package frames are sent instead, with `source_vendor` set.
    |
    | `db_source_frames` is how many application frames are sent.
    | `db_source_eloquent` off skips the model/relation lookup (a cheaper
    | stack walk, without objects or arguments). No argument value is ever
    | shipped: the stack's arguments are read only to name a relation.
    |
    | `db_bindings` ships the values bound to every query, so the consumer can
    | re-run it. Credentials are masked (see `redact` below); everything else
    | — names, e-mails, whatever the application stores — goes as is. Turn it
    | off where that is not acceptable.
    |
    */
    'timeline' => [
        'db'          => env('SQS_TELEMETRY_TIMELINE_DB', true),
        'db_bindings' => env('SQS_TELEMETRY_TIMELINE_DB_BINDINGS', true),
        'db_source_location' => env('SQS_TELEMETRY_TIMELINE_DB_SOURCE', true),
        'db_source_threshold_ms' => env('SQS_TELEMETRY_TIMELINE_DB_SOURCE_THRESHOLD_MS', 50),
        'db_source_repeat' => env('SQS_TELEMETRY_TIMELINE_DB_SOURCE_REPEAT', 5),
        'db_source_sample_rate' => env('SQS_TELEMETRY_TIMELINE_DB_SOURCE_SAMPLE_RATE', 0.05),
        'db_source_frames' => env('SQS_TELEMETRY_TIMELINE_DB_SOURCE_FRAMES', 5),
        'db_source_eloquent' => env('SQS_TELEMETRY_TIMELINE_DB_SOURCE_ELOQUENT', true),
        'http'        => env('SQS_TELEMETRY_TIMELINE_HTTP', true),
        'cache'       => env('SQS_TELEMETRY_TIMELINE_CACHE', true),
        'commands'    => env('SQS_TELEMETRY_TIMELINE_COMMANDS', true),
        'exceptions'  => env('SQS_TELEMETRY_TIMELINE_EXCEPTIONS', true),
        'logs'        => env('SQS_TELEMETRY_TIMELINE_LOGS', true),
        // Queued jobs: a `job_queued` timeline event where a job is dispatched,
        // and one `job` message per job a worker runs.
        'jobs'        => env('SQS_TELEMETRY_TIMELINE_JOBS', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Query Binding Redaction
    |--------------------------------------------------------------------------
    |
    | Bindings are shipped so the consumer can re-run a query. Only values
    | that are credentials are replaced by "[REDACTED]"; every other binding
    | goes as-is, including those on tables like `users` or `sessions`.
    |
    | `columns`: a binding is masked when its column name CONTAINS any of these
    | fragments (case-insensitive) — "token" covers remember_token, etc.
    |
    | `table_columns`: masked only on that table. The session row is the
    | credential itself: its id authenticates a browser and its payload
    | carries the CSRF token and the login hash. The table configured in
    | `session.table` is added automatically.
    |
    */
    'redact' => [
        // Everything that is not a query binding — request payload, headers,
        // URL query strings, log context, cache keys — shares this list.
        // Matching is by substring on the lower-cased name with `-` read as
        // `_`, at any depth: `token` covers `_token`, `access_token`,
        // `X-CSRF-Token` and `user[remember_token]`.
        'keys' => [
            'password', 'passwd', 'secret', 'token', 'api_key', 'apikey',
            'authorization', 'cookie', 'session', 'signature', 'credential',
            'private_key', 'php_auth_pw', 'card_number', 'cardnumber', 'cvv', 'cvc',
            'cpf', 'cnpj',
        ],
        // Adds to `keys` without republishing this file (comma separated).
        'extra_keys' => env('SQS_TELEMETRY_REDACT_KEYS', ''),

        'columns' => [
            'password', 'passwd', 'secret', 'token', 'api_key', 'apikey',
            'recovery_code', 'cpf', 'cnpj', 'card_number', 'credit_card', 'cvv',
        ],
        'table_columns' => [
            'sessions' => ['id', 'payload'],
        ],
    ],
];
