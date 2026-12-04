<?php

declare(strict_types=1);

namespace Pablocarvalho\SqsTelemetry\Services;

use Aws\Sqs\SqsClient;
use Illuminate\Support\Facades\Log;
use Pablocarvalho\SqsTelemetry\Contracts\Transport;
use Throwable;

class SqsClientService implements Transport
{
    /**
     * Top-level fields dropped, in this order, from a message that does not
     * fit. The timeline goes first: it is both the largest field and the most
     * expendable one.
     *
     * @var array<int, string>
     */
    protected $sheddable = ['timeline', 'payload', 'headers', 'ai_resolution_report', 'context', 'stack_trace'];

    /**
     * Longest a string field may stay once shedding alone was not enough.
     */
    const TRUNCATED_STRING_BYTES = 2000;

    /**
     * Timeline events that are never cut: they say how the run began and
     * ended, and what broke.
     *
     * @var array<int, string>
     */
    protected $landmarks = [
        'request_start', 'response_sent', 'job_start', 'job_finished',
        'command_start', 'command_finished', 'exception', 'timeline_truncated',
    ];

    /**
     * @var SqsClient|null
     */
    protected $client;

    /**
     * @var string
     */
    protected $queueUrl;

    /**
     * @var bool
     */
    protected $clientResolved = false;

    public function __construct()
    {
        $this->queueUrl = (string) config('sqs-telemetry.queue.url', '');
    }

    /**
     * Whether sending can do anything at all.
     *
     * Without a queue URL, or with telemetry disabled, a send is a silent
     * no-op. Callers that would act on "nothing was rejected" — the spool
     * drainer, which would empty the spool into the void — must ask first.
     *
     * @return bool
     */
    public function isConfigured(): bool
    {
        return ! empty($this->queueUrl) && (bool) config('sqs-telemetry.enabled', true);
    }

    /**
     * Build the SQS client on first use instead of on construction.
     *
     * The AWS SDK is a heavy autoload: instantiating a client pulls in a large
     * object graph. Doing that while merely *registering* telemetry means every
     * request pays for it, including the ones that never emit a single message.
     *
     * That cost is negligible on a long-lived worker, but not on hosts that boot
     * the whole framework per request. Resolving lazily keeps requests that have
     * nothing to report free of the SDK entirely.
     *
     * @return SqsClient|null
     */
    protected function client()
    {
        if ($this->clientResolved) {
            return $this->client;
        }

        $this->clientResolved = true;

        if (! $this->isConfigured()) {
            $this->client = null;

            TelemetryLog::step('sqs.client.skip', [
                'reason' => empty($this->queueUrl) ? 'queue.url vazia' : 'enabled=false',
                'queue_url_set' => ! empty($this->queueUrl),
                'enabled' => (bool) config('sqs-telemetry.enabled', true),
            ], 'warning');

            return null;
        }

        try {
            $config = $this->clientConfig();

            $this->client = new SqsClient($config);

            TelemetryLog::step('sqs.client.ready', [
                'region' => $config['region'],
                'endpoint' => $config['endpoint'] ?? '(aws default)',
                'has_credentials' => isset($config['credentials']),
                'queue_url' => $this->queueUrl,
                'http' => $config['http'],
                'retries' => $config['retries'],
            ]);
        } catch (Throwable $e) {
            Log::error('SqsTelemetry: Failed to initialize SQS Client', [
                'exception' => $e->getMessage(),
                '__sqs_telemetry' => true,
            ]);
            $this->client = null;
        }

        return $this->client;
    }

    /**
     * Options the SQS client is built with.
     *
     * @return array<string, mixed>
     */
    protected function clientConfig(): array
    {
        $config = [
            'version' => 'latest',
            'region'  => config('sqs-telemetry.aws.region', 'us-east-1'),
            // The SDK's defaults are no timeout at all and three retries.
            // This call runs while a PHP worker is still held by the
            // request, so an unreachable AWS endpoint would park every
            // worker indefinitely — telemetry taking the site down. A
            // lost batch is the cheaper failure by far.
            'http' => [
                'connect_timeout' => max(0.1, (float) config('sqs-telemetry.aws.connect_timeout', 1.0)),
                'timeout' => max(0.1, (float) config('sqs-telemetry.aws.timeout', 3.0)),
            ],
            'retries' => max(0, (int) config('sqs-telemetry.aws.retries', 1)),
        ];

        // The SDK resolves the endpoint from the region, not from the queue
        // URL, so an SQS-compatible server (ElasticMQ, LocalStack) is only
        // reachable by overriding it explicitly.
        $endpoint = config('sqs-telemetry.aws.endpoint');

        if (! empty($endpoint)) {
            $config['endpoint'] = $endpoint;
            $config['use_path_style_endpoint'] = true;
        }

        $key = config('sqs-telemetry.aws.key');
        $secret = config('sqs-telemetry.aws.secret');

        if (!empty($key) && !empty($secret)) {
            $config['credentials'] = [
                'key'    => $key,
                'secret' => $secret,
            ];
        }

        return $config;
    }

    /**
     * Sends a batch of messages to SQS.
     * Max 10 messages per batch (AWS limit).
     *
     * @param array $messages Array of payloads.
     */
    public function sendBatch(array $messages): void
    {
        $failed = $this->send($messages);

        if ($failed !== []) {
            Log::error('SqsTelemetry: SQS rejected part of the batch', [
                'rejected' => count($failed),
                'of' => count($messages),
                '__sqs_telemetry' => true,
            ]);
        }
    }

    /**
     * Send messages, reporting the ones SQS would not take.
     *
     * `SendMessageBatch` answers 200 with a `Failed` list when individual
     * entries are rejected — throttling, or an entry the service dislikes. The
     * call does not throw, so ignoring the response loses those messages
     * without a trace. Callers that cannot retry at least get a log line;
     * callers that can (the spool drainer) should use {@see sendReport()},
     * which also says which of them are worth retrying.
     *
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array<string, mixed>> Messages that were not accepted.
     */
    public function send(array $messages): array
    {
        $report = $this->sendReport($messages);

        return array_merge($report['retryable'], $report['permanent']);
    }

    /**
     * Send messages and classify the ones that did not arrive.
     *
     * - `retryable`: the call failed, or SQS refused the entry for a reason
     *   on its side (throttling, an internal error). Sending again may work.
     * - `permanent`: the entry itself is the problem — it cannot be encoded,
     *   does not fit even after shedding, or SQS flagged it `SenderFault`.
     *   Sending it again fails the same way forever, so a caller that requeues
     *   it turns one bad message into a blocked queue.
     *
     * @param array<int, array<string, mixed>> $messages
     * @return array{retryable: array<int, array<string, mixed>>, permanent: array<int, array<string, mixed>>}
     */
    public function sendReport(array $messages): array
    {
        $report = ['retryable' => [], 'permanent' => []];

        // Check the payload first: an empty batch must not be a reason to build
        // the AWS client (see client()).
        if (empty($messages)) {
            return $report;
        }

        TelemetryLog::step('sqs.send.begin', [
            'count' => count($messages),
            'queue_url' => $this->queueUrl,
        ]);

        $client = $this->client();

        if (! $client) {
            if ($this->isConfigured()) {
                // Configured but the client could not be built (already
                // logged). Nothing was sent, and that may well be transient.
                $report['retryable'] = array_values($messages);

                return $report;
            }

            TelemetryLog::step('sqs.send.no_client', [
                'discarded' => count($messages),
                'hint' => 'sem cliente SQS: mensagens NAO enviadas (queue.url vazia ou enabled=false)',
            ], 'warning');

            return $report;
        }

        // Messages not yet known to have arrived or to be hopeless. Whatever
        // is still here if the call throws is what has to be retried.
        $unsettled = $messages;

        try {
            // SQS caps a SendMessageBatch call by total bytes across every
            // entry, so a batch is bounded by size as well as by count. A
            // single oversized timeline would otherwise fail the whole call
            // and take nine healthy messages down with it.
            $maxBytes = (int) config('sqs-telemetry.limits.max_message_bytes', 240000);

            $entries = [];
            $bytes = 0;
            $byEntryId = [];

            foreach ($messages as $index => $message) {
                $body = $this->encodeWithinLimit($message, $maxBytes);

                if ($body === null) {
                    $report['permanent'][] = $message;
                    unset($unsettled[$index]);

                    continue;
                }

                $size = strlen($body);

                if ($entries !== [] && ($bytes + $size) > $maxBytes) {
                    $report = $this->dispatch($client, $entries, $byEntryId, $report);

                    foreach ($byEntryId as $sent) {
                        unset($unsettled[$sent['index']]);
                    }

                    $entries = [];
                    $byEntryId = [];
                    $bytes = 0;
                }

                // SQS requires a unique ID for each message in a batch
                $entryId = 'msg_' . $index . '_' . uniqid();
                $entries[] = [
                    'Id' => $entryId,
                    'MessageBody' => $body,
                ];
                $byEntryId[$entryId] = ['index' => $index, 'message' => $message];
                $bytes += $size;
            }

            if ($entries !== []) {
                $report = $this->dispatch($client, $entries, $byEntryId, $report);

                foreach ($byEntryId as $sent) {
                    unset($unsettled[$sent['index']]);
                }
            }
        } catch (Throwable $e) {
            // Fails gracefully so it doesn't crash the host application during terminating()
            Log::error('SqsTelemetry: Failed to send batch to SQS', [
                'exception' => $e->getMessage(),
                'batch_size' => count($messages),
                '__sqs_telemetry' => true,
            ]);

            // Only what the failed call was carrying: earlier sub-batches
            // that did go through must not be sent twice.
            $report['retryable'] = array_merge($report['retryable'], array_values($unsettled));

            return $report;
        }

        TelemetryLog::step('sqs.send.done', [
            'sent' => count($messages) - count($report['retryable']) - count($report['permanent']),
            'retryable' => count($report['retryable']),
            'permanent' => count($report['permanent']),
        ]);

        return $report;
    }

    /**
     * Send one batch of already-encoded entries and fold the refusals into
     * the running report.
     *
     * @param SqsClient|mixed $client
     * @param array<int, array<string, string>> $entries
     * @param array<string, array{index: int|string, message: array}> $byEntryId
     * @param array{retryable: array, permanent: array} $report
     * @return array{retryable: array, permanent: array}
     */
    protected function dispatch($client, array $entries, array $byEntryId, array $report): array
    {
        $result = $client->sendMessageBatch([
            'QueueUrl' => $this->queueUrl,
            'Entries'  => $entries,
        ]);

        $failed = $result['Failed'] ?? [];

        if (! is_array($failed) || $failed === []) {
            return $report;
        }

        foreach ($failed as $failure) {
            // O motivo real de o SQS recusar uma entrada (throttling, payload,
            // permissao). Sem isto, uma rejeicao parcial some sem rastro.
            TelemetryLog::step('sqs.batch.rejected', [
                'code' => $failure['Code'] ?? null,
                'message' => $failure['Message'] ?? null,
                'sender_fault' => $failure['SenderFault'] ?? null,
            ], 'warning');

            $id = $failure['Id'] ?? null;

            if ($id === null || ! isset($byEntryId[$id])) {
                continue;
            }

            $bucket = ! empty($failure['SenderFault']) ? 'permanent' : 'retryable';
            $report[$bucket][] = $byEntryId[$id]['message'];
        }

        return $report;
    }

    /**
     * Encode a message, shedding its bulkiest fields until it fits.
     *
     * The timeline is slimmed before anything is dropped whole: the request
     * too heavy to ship is the one somebody will want to read, and a timeline
     * cut short still explains more than none (see `fitTimeline()`).
     *
     * Shedding alone is not enough for a message whose weight sits in a field
     * that cannot be dropped — a log line with a 300 KB `message`. Those have
     * their long strings cut, so that what cannot ship whole still ships.
     *
     * @param array $message
     * @param int $maxBytes
     * @return string|null Null when the message cannot be encoded at all.
     */
    protected function encodeWithinLimit(array $message, int $maxBytes): ?string
    {
        $body = $this->encode($message);

        if ($body === null) {
            return null;
        }

        if ($maxBytes <= 0 || strlen($body) <= $maxBytes) {
            return $body;
        }

        $slim = $this->fitTimeline($message, $maxBytes);

        if ($slim !== null) {
            return $slim;
        }

        foreach ($this->sheddable as $field) {
            if (! array_key_exists($field, $message) || $message[$field] === null) {
                continue;
            }

            $message[$field] = null;
            $message = $this->markTruncated($message, $field);

            $body = $this->encode($message);

            if ($body === null) {
                return null;
            }

            if (strlen($body) <= $maxBytes) {
                return $body;
            }
        }

        foreach ($message as $field => $value) {
            if ($field === 'truncated_fields') {
                continue;
            }

            if (is_string($value) && strlen($value) > self::TRUNCATED_STRING_BYTES) {
                $message[$field] = $this->cut($value, self::TRUNCATED_STRING_BYTES) . '…[truncated]';
                $message = $this->markTruncated($message, (string) $field);
            } elseif (is_array($value) || is_object($value)) {
                $message[$field] = null;
                $message = $this->markTruncated($message, (string) $field);
            }
        }

        $body = $this->encode($message);

        return $body !== null && strlen($body) <= $maxBytes ? $body : null;
    }

    /**
     * Make an oversized message fit by slimming its timeline, in two steps.
     *
     * First the origin of a query (`source_*`) is kept only where that query
     * shows up for the first time from that call site: in an N+1, the same
     * stack repeated two hundred times is most of the weight and says nothing
     * new. If that is not enough, events are cut from the point where the room
     * runs out, and a `timeline_truncated` event counts what was left behind.
     * The landmarks (start, end, exceptions) always stay.
     *
     * @param array $message
     * @param int $maxBytes
     * @return string|null The encoded message, or null when the timeline is not what weighs.
     */
    protected function fitTimeline(array $message, int $maxBytes): ?string
    {
        $timeline = $message['timeline'] ?? null;

        if (! is_array($timeline) || count($timeline) < 2) {
            return null;
        }

        $timeline = array_values($timeline);
        $seen = [];
        $slimmed = false;

        foreach ($timeline as $index => $event) {
            if (! is_array($event) || ! is_array($event['context'] ?? null) || ! isset($event['context']['source_frames'])) {
                continue;
            }

            $key = md5(($event['description'] ?? '') . '|' . json_encode($event['context']['source_frames']));

            if (! isset($seen[$key])) {
                $seen[$key] = true;

                continue;
            }

            foreach (array_keys($event['context']) as $name) {
                if (strpos((string) $name, 'source_') === 0) {
                    unset($timeline[$index]['context'][$name]);
                }
            }

            $slimmed = true;
        }

        if ($slimmed) {
            $message['timeline'] = $timeline;
            $message = $this->markTruncated($message, 'timeline.origins');

            $body = $this->encode($message);

            if ($body === null) {
                return null;
            }

            if (strlen($body) <= $maxBytes) {
                return $body;
            }
        }

        // What the message weighs with no event at all, plus room for the
        // marker and for the event that counts the cut.
        $empty = $this->encode(array_merge($this->markTruncated($message, 'timeline.events'), ['timeline' => []]));

        if ($empty === null) {
            return null;
        }

        $room = $maxBytes - strlen($empty) - 400;
        $sizes = [];

        foreach ($timeline as $index => $event) {
            $encoded = $this->encode(['e' => $event]);

            if ($encoded === null) {
                return null;
            }

            $sizes[$index] = strlen($encoded);

            if (is_array($event) && in_array($event['type'] ?? null, $this->landmarks, true)) {
                $room -= $sizes[$index];
            }
        }

        if ($room < 0) {
            return null;
        }

        $kept = [];
        $dropped = 0;
        $full = false;
        $marker = null;

        foreach ($timeline as $index => $event) {
            $type = is_array($event) ? ($event['type'] ?? null) : null;

            if ($type === 'timeline_truncated') {
                // The cap on the number of events already left some behind.
                $marker = $event;
                $dropped += (int) ($event['context']['dropped'] ?? 0);

                continue;
            }

            if (in_array($type, $this->landmarks, true)) {
                $kept[] = $event;

                continue;
            }

            if (! $full && $sizes[$index] <= $room) {
                $room -= $sizes[$index];
                $kept[] = $event;

                continue;
            }

            // Once one event is left out, so is everything after it: what is
            // kept reads as the run up to that point, with no holes.
            $full = true;
            $dropped++;
        }

        if ($dropped === 0) {
            return null;
        }

        $kept[] = [
            'type' => 'timeline_truncated',
            'description' => "Timeline truncated: {$dropped} event(s) dropped",
            'duration_ms' => 0.0,
            'context' => ['dropped' => $dropped, 'reason' => 'message_size'],
            'timestamp' => is_array($marker) && isset($marker['timestamp']) ? $marker['timestamp'] : TimelineContext::timestamp(),
        ];

        $message['timeline'] = $kept;
        $message = $this->markTruncated($message, 'timeline.events');

        $body = $this->encode($message);

        return $body !== null && strlen($body) <= $maxBytes ? $body : null;
    }

    /**
     * @param array $message
     * @return string|null
     */
    protected function encode(array $message): ?string
    {
        // A stray Latin-1 byte in a log line or a URL is no reason to lose the
        // message: it is replaced with U+FFFD rather than failing the encode.
        $flags = defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0;

        $body = json_encode($message, $flags);

        return $body === false ? null : $body;
    }

    /**
     * @param array $message
     * @param string $field
     * @return array
     */
    protected function markTruncated(array $message, string $field): array
    {
        $message['truncated_fields'] = isset($message['truncated_fields']) && is_string($message['truncated_fields'])
            ? $message['truncated_fields'] . ',' . $field
            : $field;

        return $message;
    }

    /**
     * @param string $value
     * @param int $bytes
     * @return string
     */
    protected function cut(string $value, int $bytes): string
    {
        // mb_strcut never splits a multibyte character; a plain substr can,
        // and half a character would be replaced at encode time anyway.
        return function_exists('mb_strcut') ? mb_strcut($value, 0, $bytes, 'UTF-8') : substr($value, 0, $bytes);
    }
}
