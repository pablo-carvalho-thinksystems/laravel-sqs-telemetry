<?php

namespace Pablocarvalho\SqsTelemetry\Tests\Feature;

use Illuminate\Database\QueryException;
use Pablocarvalho\SqsTelemetry\Services\RequestSanitizer;
use Pablocarvalho\SqsTelemetry\Tests\TestCase;

/**
 * One set of redaction rules for every capture path.
 *
 * Each case here is a leak that existed while request, headers and log context
 * each had a list of their own. Query bindings are covered separately, by
 * QueryBindingSanitizerTest.
 */
class RequestSanitizerTest extends TestCase
{
    protected function sanitizer(): RequestSanitizer
    {
        return new RequestSanitizer();
    }

    public function test_payload_fields_are_masked_by_substring_at_any_depth()
    {
        $clean = $this->sanitizer()->payload([
            'name' => 'Ana',
            'password' => 'a',
            'current_password' => 'b',
            'new_password' => 'c',
            'Password' => 'd',
            'api_key' => 'e',
            '_token' => 'f',
            'card_number' => '4111',
            'user' => ['email' => 'ana@example.com', 'password' => 'g', 'profile' => ['cpf' => '123']],
        ]);

        $this->assertSame('Ana', $clean['name']);
        $this->assertSame('ana@example.com', $clean['user']['email']);

        foreach (['password', 'current_password', 'new_password', 'Password', 'api_key', '_token', 'card_number'] as $key) {
            $this->assertSame('********', $clean[$key], $key);
        }

        $this->assertSame('********', $clean['user']['password']);
        $this->assertSame('********', $clean['user']['profile']['cpf']);
    }

    public function test_credential_headers_are_dropped_whatever_their_name()
    {
        $clean = $this->sanitizer()->headers([
            'authorization' => ['Bearer x'],
            'cookie' => ['a=b'],
            'x-api-key' => ['k'],
            'x-xsrf-token' => ['t'],
            'proxy-authorization' => ['p'],
            'php-auth-pw' => ['pw'],
            'accept' => ['text/html', 'application/json'],
        ]);

        $this->assertSame(['accept' => 'text/html, application/json'], $clean);
    }

    public function test_url_query_credentials_are_redacted()
    {
        $sanitizer = $this->sanitizer();

        $this->assertSame(
            'https://app.test/download/5?expires=1700000000&signature=[REDACTED]#top',
            $sanitizer->url('https://app.test/download/5?expires=1700000000&signature=abc123#top')
        );
        $this->assertSame(
            'https://api.test/v1?access_token=[REDACTED]&page=2',
            $sanitizer->url('https://api.test/v1?access_token=zzz&page=2')
        );
        $this->assertSame(
            'https://[REDACTED]@api.test/v1',
            $sanitizer->url('https://user:pass@api.test/v1')
        );
        $this->assertSame('https://app.test/users?page=2', $sanitizer->url('https://app.test/users?page=2'));
        $this->assertSame('/relative', $sanitizer->url('/relative'));
    }

    public function test_session_ids_do_not_travel_as_cache_keys()
    {
        $sanitizer = $this->sanitizer();

        $this->assertSame('[REDACTED]', $sanitizer->cacheKey(str_repeat('aB3', 13) . 'x'));
        $this->assertSame('[REDACTED]', $sanitizer->cacheKey('user:5:api_token'));
        $this->assertSame('products:featured', $sanitizer->cacheKey('products:featured'));
    }

    public function test_log_context_is_redacted_and_objects_are_flattened()
    {
        $clean = $this->sanitizer()->context([
            'user_id' => 5,
            'Authorization' => 'Bearer x',
            'request' => ['headers' => ['x-api-key' => 'k']],
            'model' => new \stdClass(),
            'exception' => new \RuntimeException('x'),
            '__sqs_telemetry' => true,
        ]);

        $this->assertSame([
            'user_id' => 5,
            'Authorization' => '[REDACTED]',
            'request' => ['headers' => ['x-api-key' => '[REDACTED]']],
            'model' => 'stdClass',
        ], $clean);
    }

    public function test_a_query_exception_is_reported_without_its_bound_values()
    {
        $previous = new \PDOException('SQLSTATE[23000]: Integrity constraint violation');
        $sql = 'insert into "users" ("email", "password") values (?, ?)';

        $exception = (new \ReflectionClass(QueryException::class))->getConstructor()->getNumberOfParameters() >= 4
            ? new QueryException('testing', $sql, ['a@a', 'HASH-SECRETO'], $previous)
            : new QueryException($sql, ['a@a', 'HASH-SECRETO'], $previous);

        $this->assertStringContainsString('HASH-SECRETO', $exception->getMessage());

        $message = $this->sanitizer()->exceptionMessage($exception);

        $this->assertStringNotContainsString('HASH-SECRETO', $message);
        $this->assertStringContainsString('Integrity constraint violation', $message);
        $this->assertStringContainsString($sql, $message);
    }

    public function test_hosts_can_extend_the_list()
    {
        config(['sqs-telemetry.redact.extra_keys' => 'rg, X-Tenant-Secret-Id']);

        $clean = $this->sanitizer()->payload(['rg' => '12.345.678-9', 'nome' => 'Ana']);

        $this->assertSame('********', $clean['rg']);
        $this->assertSame('Ana', $clean['nome']);
    }
}
