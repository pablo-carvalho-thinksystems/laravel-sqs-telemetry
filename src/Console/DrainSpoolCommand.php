<?php

declare(strict_types=1);

namespace Pablocarvalho\SqsTelemetry\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;
use Pablocarvalho\SqsTelemetry\Services\RedisSpoolTransport;
use Pablocarvalho\SqsTelemetry\Services\SqsClientService;
use Pablocarvalho\SqsTelemetry\Services\TelemetryLog;
use Throwable;

/**
 * Moves the Redis spool to SQS, out of the request path.
 *
 * Run it from cron every minute, or as a long-lived process with `--daemon`.
 * Nothing in a web request waits on this.
 */
class DrainSpoolCommand extends Command
{
    // Literal exit codes: `Command::SUCCESS`/`FAILURE` only exist from
    // symfony/console 5.1, and this package still installs on Laravel 6.
    const EXIT_OK = 0;
    const EXIT_FAILED = 1;

    /**
     * @var string
     */
    protected $signature = 'sqs-telemetry:drain
        {--limit=1000 : Maximum messages to ship in one pass (0 = until empty)}
        {--daemon : Keep draining until interrupted}
        {--sleep=1 : Seconds to wait when the spool is empty, in daemon mode}';

    /**
     * @var string
     */
    protected $description = 'Ship spooled telemetry from Redis to SQS';

    /**
     * Entries popped but unreadable.
     *
     * @var int
     */
    protected $discarded = 0;

    /**
     * Entries SQS will never accept, moved to the dead list.
     *
     * @var int
     */
    protected $dead = 0;

    /**
     * Set by SIGTERM/SIGINT so the loop stops between batches.
     *
     * @var bool
     */
    protected $shouldStop = false;

    public function handle(RedisSpoolTransport $spool, SqsClientService $sqs): int
    {
        // Without a queue URL (or with telemetry disabled on this host) a send
        // is a no-op that reports nothing rejected. Draining then would pop
        // every message and deliver none of them.
        if (! $sqs->isConfigured()) {
            $this->error(
                'SQS não configurado neste host (SQS_TELEMETRY_QUEUE_URL vazia ou SQS_TELEMETRY_ENABLED=false). '
                . 'O spool foi mantido intacto.'
            );

            TelemetryLog::step('drain.not_configured', [
                'hint' => 'drain abortado antes de retirar qualquer mensagem do spool',
            ], 'error');

            return self::EXIT_FAILED;
        }

        $key = $spool->key();
        $connection = Redis::connection($spool->connectionName());
        $batchSize = min(10, max(1, (int) config('sqs-telemetry.batch_size', 10)));
        $limit = (int) $this->option('limit');
        $daemon = (bool) $this->option('daemon');
        $sleep = max(1, (int) $this->option('sleep'));

        $this->listenForSignals();

        $shipped = 0;

        TelemetryLog::step('drain.begin', [
            'spool_length' => $connection->llen($key),
            'key' => $key,
            'limit' => $limit,
            'daemon' => $daemon,
        ]);

        while (! $this->shouldStop) {
            $batch = $this->pop($connection, $key, $batchSize);

            if ($batch === []) {
                if (! $daemon) {
                    break;
                }

                sleep($sleep);

                continue;
            }

            try {
                $report = $sqs->sendReport($batch);
            } catch (Throwable $e) {
                // Put the batch back so a transient AWS failure does not lose
                // telemetry, then stop: retrying immediately would just spin.
                $this->requeue($connection, $key, $batch);
                $this->error('Falha ao enviar para o SQS: ' . $e->getMessage());

                TelemetryLog::step('drain.error', [
                    'exception' => $e->getMessage(),
                    'batch_size' => count($batch),
                    'requeued' => true,
                    'hint' => 'falha de rede/credencial/permissao no envio ao SQS',
                ], 'error');

                return self::EXIT_FAILED;
            }

            $retryable = $report['retryable'];
            $permanent = $report['permanent'];
            $shipped += count($batch) - count($retryable) - count($permanent);

            TelemetryLog::step('drain.batch', [
                'popped' => count($batch),
                'sent' => count($batch) - count($retryable) - count($permanent),
                'retryable' => count($retryable),
                'permanent' => count($permanent),
            ]);

            // A message SQS will never take must not go back on the spool: it
            // would be popped first on the next run, fail the same way, and
            // block everything queued behind it. It is parked instead.
            if ($permanent !== []) {
                $this->bury($connection, $spool, $permanent);
            }

            if ($retryable !== []) {
                // Only what was refused goes back. The rest is already in the
                // queue and must not be sent twice.
                $this->requeue($connection, $key, $retryable);
                $this->error(sprintf(
                    'O SQS recusou %d de %d mensagens; devolvidas ao spool.',
                    count($retryable),
                    count($batch)
                ));

                TelemetryLog::step('drain.rejected', [
                    'rejected' => count($retryable),
                    'of' => count($batch),
                    'requeued' => true,
                    'hint' => 'falha transitoria (rede, throttling) — ver sqs.batch.rejected acima',
                ], 'warning');

                return self::EXIT_FAILED;
            }

            if (! $daemon && $limit > 0 && $shipped >= $limit) {
                break;
            }
        }

        $this->info("Telemetria enviada: {$shipped} mensagem(ns).");

        if ($this->discarded > 0) {
            $this->warn("Descartadas por conteúdo ilegível: {$this->discarded}.");
        }

        if ($this->dead > 0) {
            $this->warn(sprintf(
                'Recusadas em definitivo pelo SQS: %d (guardadas em %s para inspeção).',
                $this->dead,
                $spool->deadKey()
            ));
        }

        TelemetryLog::step('drain.done', [
            'shipped' => $shipped,
            'discarded_unreadable' => $this->discarded,
            'dead' => $this->dead,
            'spool_remaining' => $connection->llen($key),
        ]);

        return self::EXIT_OK;
    }

    /**
     * Stop between batches on SIGTERM/SIGINT.
     *
     * A batch lives only in this process between the pop and the send, so a
     * process killed there loses it. Finishing the batch in hand before
     * exiting closes that window for every orderly stop (deploy, supervisor
     * restart, Ctrl+C).
     *
     * @return void
     */
    protected function listenForSignals(): void
    {
        if (! function_exists('pcntl_async_signals') || ! function_exists('pcntl_signal')) {
            return;
        }

        try {
            pcntl_async_signals(true);

            $stop = function (): void {
                $this->shouldStop = true;
            };

            pcntl_signal(SIGTERM, $stop);
            pcntl_signal(SIGINT, $stop);
        } catch (Throwable $e) {
            // Signals are a refinement; draining works without them.
        }
    }

    /**
     * @param mixed $connection
     * @param string $key
     * @param int $count
     * @return array<int, array<string, mixed>>
     */
    protected function pop($connection, string $key, int $count): array
    {
        $messages = [];

        for ($i = 0; $i < $count; $i++) {
            $raw = $connection->lpop($key);

            if ($raw === null || $raw === false) {
                break;
            }

            $decoded = json_decode((string) $raw, true);

            if (is_array($decoded)) {
                $messages[] = $decoded;

                continue;
            }

            // An entry that will not decode is already lost — it was popped.
            // Say so, rather than reporting a clean run that shipped nothing.
            $this->discarded++;
        }

        return $messages;
    }

    /**
     * @param mixed $connection
     * @param string $key
     * @param array<int, array<string, mixed>> $batch
     * @return void
     */
    protected function requeue($connection, string $key, array $batch): void
    {
        try {
            $payloads = [];

            foreach (array_reverse($batch) as $message) {
                $encoded = RedisSpoolTransport::encode($message);

                if ($encoded !== null) {
                    $payloads[] = $encoded;
                }
            }

            if ($payloads !== []) {
                $connection->lpush($key, ...$payloads);
            }
        } catch (Throwable $e) {
            // The batch is lost. Nothing further to try.
        }
    }

    /**
     * Park messages that can never be delivered, bounded so the dead list
     * cannot become the memory problem the spool cap exists to prevent.
     *
     * @param mixed $connection
     * @param RedisSpoolTransport $spool
     * @param array<int, array<string, mixed>> $messages
     * @return void
     */
    protected function bury($connection, RedisSpoolTransport $spool, array $messages): void
    {
        $this->dead += count($messages);

        $this->warn(sprintf(
            '%d mensagem(ns) recusada(s) em definitivo (grande demais ou inválida); retirada(s) do spool.',
            count($messages)
        ));

        TelemetryLog::step('drain.dead', [
            'count' => count($messages),
            'dead_key' => $spool->deadKey(),
            'hint' => 'SenderFault ou mensagem que nao cabe/nao codifica — reenviar nao resolveria',
        ], 'warning');

        try {
            $max = (int) config('sqs-telemetry.spool.dead_max_length', 1000);

            if ($max <= 0) {
                return;
            }

            $payloads = [];

            foreach ($messages as $message) {
                $encoded = RedisSpoolTransport::encode($message);

                if ($encoded !== null) {
                    $payloads[] = $encoded;
                }
            }

            if ($payloads !== []) {
                $connection->rpush($spool->deadKey(), ...$payloads);
                $connection->ltrim($spool->deadKey(), -$max, -1);
            }
        } catch (Throwable $e) {
            // Parking is a courtesy; the messages were undeliverable anyway.
        }
    }
}
