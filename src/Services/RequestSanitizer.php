<?php

declare(strict_types=1);

namespace Pablocarvalho\SqsTelemetry\Services;

use Throwable;

/**
 * Strips credentials out of anything headed for the queue.
 *
 * Shared by every capture path outside the query itself — request payload and
 * headers, URLs, log context, cache keys — so the redaction rules cannot drift
 * apart: a field that is secret in a middleware-captured request is just as
 * secret in a log line. Query bindings have their own, column-aware rules in
 * {@see QueryBindingSanitizer}, because there the values are meant to travel.
 *
 * Matching is by substring on a normalised key (lower case, `-` → `_`), and
 * recursive. `current_password`, `user[password]`, `X-Api-Key` and `Password`
 * are all caught by the same rule.
 */
class RequestSanitizer
{
    /**
     * Mask for request payload fields. The key stays, so its presence is
     * still visible.
     */
    const MASK = '********';

    /**
     * Mask for everything else (log context, URLs, cache keys).
     */
    const REDACTED = '[REDACTED]';

    /**
     * How deep nested arrays are followed before being cut off.
     */
    const MAX_DEPTH = 8;

    /**
     * Used when the host config carries no list of its own.
     *
     * @var array<int, string>
     */
    protected $defaultKeys = [
        'password', 'passwd', 'secret', 'token', 'api_key', 'apikey',
        'authorization', 'cookie', 'session', 'signature', 'credential',
        'private_key', 'php_auth_pw', 'card_number', 'cardnumber', 'cvv', 'cvc',
        'cpf', 'cnpj',
    ];

    /**
     * Compiled key pattern, built once per instance.
     *
     * @var string|null
     */
    protected $pattern;

    /**
     * Whether a field, header, column or query-string name holds a secret.
     *
     * @param mixed $key
     * @return bool
     */
    public function isSensitiveKey($key): bool
    {
        if (! is_string($key) && ! is_int($key)) {
            return false;
        }

        return (bool) preg_match($this->pattern(), $this->normalize((string) $key));
    }

    /**
     * Drop credential-bearing headers and flatten the rest.
     *
     * @param array $headers
     * @return array
     */
    public function headers(array $headers): array
    {
        $clean = [];

        foreach ($headers as $name => $value) {
            if ($this->isSensitiveKey($name)) {
                continue;
            }

            $clean[$name] = is_array($value) ? implode(', ', array_map(function ($item) {
                return is_scalar($item) ? (string) $item : '';
            }, $value)) : $value;
        }

        return $clean;
    }

    /**
     * Mask credential-bearing fields at any depth, keeping the key so its
     * presence is still visible in the payload.
     *
     * @param array $payload
     * @return array
     */
    public function payload(array $payload): array
    {
        return $this->redactArray($payload, self::MASK, false, 0);
    }

    /**
     * Log context: same rules, plus objects reduced to their class name so a
     * model or a request object cannot drag its attributes into the queue.
     *
     * @param array $context
     * @return array
     */
    public function context(array $context): array
    {
        unset($context['__sqs_telemetry'], $context['exception']);

        return $this->redactArray($context, self::REDACTED, true, 0);
    }

    /**
     * Redact credentials carried in a URL: userinfo and sensitive query
     * parameters (`?token=`, `?signature=` of a signed URL, `?api_key=`).
     *
     * Secrets embedded in the *path* (`/reset-password/{token}`) cannot be
     * recognised generically and are left alone.
     *
     * @param string $url
     * @return string
     */
    public function url(string $url): string
    {
        $url = (string) preg_replace('#^([a-z][a-z0-9+.\-]*://)[^/@?\#]*@#i', '$1' . self::REDACTED . '@', $url);

        $queryAt = strpos($url, '?');

        if ($queryAt === false) {
            return $url;
        }

        $base = substr($url, 0, $queryAt);
        $query = (string) substr($url, $queryAt + 1);
        $fragment = '';

        $fragmentAt = strpos($query, '#');

        if ($fragmentAt !== false) {
            $fragment = substr($query, $fragmentAt);
            $query = substr($query, 0, $fragmentAt);
        }

        $pairs = explode('&', $query);

        foreach ($pairs as $index => $pair) {
            $equalsAt = strpos($pair, '=');

            if ($equalsAt === false) {
                continue;
            }

            $name = substr($pair, 0, $equalsAt);

            if ($this->isSensitiveKey(urldecode($name))) {
                $pairs[$index] = $name . '=' . self::REDACTED;
            }
        }

        return $base . '?' . implode('&', $pairs) . $fragment;
    }

    /**
     * Cache keys routinely embed identifiers that are credentials in
     * themselves — the session id, when sessions live in the cache store.
     *
     * @param mixed $key
     * @return string
     */
    public function cacheKey($key): string
    {
        $key = is_scalar($key) ? (string) $key : '';

        if (preg_match('/^[A-Za-z0-9]{40}$/', $key) || $this->isSensitiveKey($key)) {
            return self::REDACTED;
        }

        return $key;
    }

    /**
     * Message of an exception, without bound values.
     *
     * A `QueryException` interpolates every binding into its message, which
     * would carry password hashes and tokens past all the redaction above.
     * The driver's own message plus the SQL with placeholders says the same
     * thing without them.
     *
     * @param Throwable $e
     * @return string
     */
    public function exceptionMessage(Throwable $e): string
    {
        try {
            if ($e instanceof \Illuminate\Database\QueryException && method_exists($e, 'getSql')) {
                $previous = $e->getPrevious();
                $driverMessage = $previous ? $previous->getMessage() : 'Query failed';

                return $driverMessage . ' (SQL: ' . $e->getSql() . ')';
            }
        } catch (Throwable $ignored) {
            // Fall through to the raw message.
        }

        return (string) $e->getMessage();
    }

    /**
     * @param array $data
     * @param string $mask
     * @param bool $flattenObjects
     * @param int $depth
     * @return array
     */
    protected function redactArray(array $data, string $mask, bool $flattenObjects, int $depth): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            if ($this->isSensitiveKey($key)) {
                $clean[$key] = $mask;

                continue;
            }

            if (is_array($value)) {
                $clean[$key] = $depth >= self::MAX_DEPTH
                    ? '[TRUNCATED]'
                    : $this->redactArray($value, $mask, $flattenObjects, $depth + 1);
            } elseif ($flattenObjects && is_object($value)) {
                $clean[$key] = get_class($value);
            } elseif (is_resource($value)) {
                $clean[$key] = '[resource]';
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    /**
     * @param string $value
     * @return string
     */
    protected function normalize(string $value): string
    {
        return strtolower(str_replace('-', '_', $value));
    }

    /**
     * @return string
     */
    protected function pattern(): string
    {
        if ($this->pattern !== null) {
            return $this->pattern;
        }

        $keys = $this->defaultKeys;

        try {
            $configured = config('sqs-telemetry.redact.keys');

            if (is_array($configured) && $configured !== []) {
                $keys = $configured;
            }

            $extra = config('sqs-telemetry.redact.extra_keys');

            if (is_string($extra)) {
                $extra = explode(',', $extra);
            }

            if (is_array($extra)) {
                $keys = array_merge($keys, $extra);
            }
        } catch (Throwable $e) {
            // No container (plain unit use): the defaults apply.
        }

        $quoted = [];

        foreach ($keys as $key) {
            $key = is_string($key) ? $this->normalize(trim($key)) : '';

            if ($key !== '') {
                $quoted[$key] = preg_quote($key, '/');
            }
        }

        if ($quoted === []) {
            foreach ($this->defaultKeys as $key) {
                $quoted[$key] = preg_quote($key, '/');
            }
        }

        return $this->pattern = '/' . implode('|', $quoted) . '/';
    }
}
