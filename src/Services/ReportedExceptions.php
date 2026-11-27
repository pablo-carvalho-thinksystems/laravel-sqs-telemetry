<?php

declare(strict_types=1);

namespace Pablocarvalho\SqsTelemetry\Services;

use Throwable;

/**
 * Remembers which exceptions this request already shipped.
 *
 * An uncaught exception reaches the buffer twice: once through the host's
 * reporting hook, and again through the `MessageLogged` listener when the
 * default handler writes it to the log. Both paths are worth keeping — the
 * first carries code context, the second catches exceptions that were handled
 * and only logged — so they share one registry instead of one dropping out.
 */
class ReportedExceptions
{
    /**
     * Upper bound on remembered exceptions, for processes that never flush.
     */
    const MAX_TRACKED = 200;

    /**
     * The claimed exceptions themselves, keyed by object hash.
     *
     * Holding the object is the point: PHP hands a freed object's hash to the
     * next object allocated, so a registry of bare hashes mistakes every new
     * exception thrown in a loop for the one it just forgot.
     *
     * @var array<string, Throwable>
     */
    protected $seen = [];

    /**
     * Claim an exception, returning false if it was already claimed.
     *
     * @param Throwable $e
     * @return bool
     */
    public function claim(Throwable $e): bool
    {
        $key = spl_object_hash($e);

        if (isset($this->seen[$key])) {
            return false;
        }

        if (count($this->seen) >= self::MAX_TRACKED) {
            // Forgetting the oldest risks, at worst, one duplicate message —
            // which the consumer already deduplicates.
            array_shift($this->seen);
        }

        $this->seen[$key] = $e;

        return true;
    }

    /**
     * Forget every claim, so the next request starts clean.
     *
     * @return void
     */
    public function flush(): void
    {
        $this->seen = [];
    }
}
