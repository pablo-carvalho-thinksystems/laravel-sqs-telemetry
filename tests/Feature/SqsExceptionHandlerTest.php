<?php

namespace Pablocarvalho\SqsTelemetry\Tests\Feature;

use Exception;
use Mockery;
use Pablocarvalho\SqsTelemetry\Handlers\SqsExceptionHandler;
use Pablocarvalho\SqsTelemetry\Services\AiExceptionAnalyzer;
use Pablocarvalho\SqsTelemetry\Services\CodeContextFetcher;
use Pablocarvalho\SqsTelemetry\Services\ReportedExceptions;
use Pablocarvalho\SqsTelemetry\Services\RequestSanitizer;
use Pablocarvalho\SqsTelemetry\Services\Sampler;
use Pablocarvalho\SqsTelemetry\Services\SqsBuffer;
use Pablocarvalho\SqsTelemetry\Tests\TestCase;

class SqsExceptionHandlerTest extends TestCase
{
    public function test_handler_adds_exception_to_buffer()
    {
        config([
            'sqs-telemetry.enabled' => true,
            'sqs-telemetry.project' => 'test-project',
        ]);
        
        $bufferMock = Mockery::mock(SqsBuffer::class);
        $fetcherMock = Mockery::mock(CodeContextFetcher::class);
        $aiMock = Mockery::mock(AiExceptionAnalyzer::class);

        $fetcherMock->shouldReceive('fetchContext')->andReturn(null);
        $aiMock->shouldReceive('isEnabled')->andReturn(false);

        $bufferMock->shouldReceive('addException')->once()->with(Mockery::on(function ($data) {
            return $data['project'] === 'test-project'
                && $data['class'] === Exception::class
                && $data['message'] === 'Test Exception'
                && isset($data['stack_trace'])
                && array_key_exists('ai_resolution_report', $data)
                && $data['ai_resolution_report'] === null;
        }));

        $handler = new SqsExceptionHandler($bufferMock, $fetcherMock, $aiMock, new Sampler(), new ReportedExceptions(), new RequestSanitizer());
        $handler->report(new Exception('Test Exception'));
    }

    public function test_handler_does_not_add_when_disabled()
    {
        config(['sqs-telemetry.enabled' => false]);
        
        $bufferMock = Mockery::mock(SqsBuffer::class);
        $fetcherMock = Mockery::mock(CodeContextFetcher::class);
        $aiMock = Mockery::mock(AiExceptionAnalyzer::class);

        $bufferMock->shouldReceive('addException')->never();
        
        $handler = new SqsExceptionHandler($bufferMock, $fetcherMock, $aiMock, new Sampler(), new ReportedExceptions(), new RequestSanitizer());
        $handler->report(new Exception('Test Exception'));
    }

    public function test_handler_includes_ai_report_when_enabled()
    {
        config([
            'sqs-telemetry.enabled' => true,
            'sqs-telemetry.project' => 'test-project',
        ]);
        
        $bufferMock = Mockery::mock(SqsBuffer::class);
        $fetcherMock = Mockery::mock(CodeContextFetcher::class);
        $aiMock = Mockery::mock(AiExceptionAnalyzer::class);

        $e = new Exception('AI Test Exception');
        $context = ['file' => 'test.php', 'line' => 10, 'snippet' => 'echo "bug";'];

        $fetcherMock->shouldReceive('fetchContext')->with($e)->andReturn($context);
        $aiMock->shouldReceive('isEnabled')->andReturn(true);
        $aiMock->shouldReceive('generateReport')->with($e, $context)->andReturn('Mocked AI Report Markdown');

        // The report is not produced while the exception is being reported —
        // that would be time the user spends waiting on an API call. The
        // entry goes in without it, along with the work that fills it in.
        $enrich = null;

        $bufferMock->shouldReceive('addException')->once()->with(
            Mockery::on(function ($data) {
                return $data['project'] === 'test-project'
                    && $data['class'] === Exception::class
                    && $data['message'] === 'AI Test Exception'
                    && $data['ai_resolution_report'] === null;
            }),
            Mockery::on(function ($callback) use (&$enrich) {
                $enrich = $callback;

                return is_callable($callback);
            })
        );

        $handler = new SqsExceptionHandler($bufferMock, $fetcherMock, $aiMock, new Sampler(), new ReportedExceptions(), new RequestSanitizer());
        $handler->report($e);

        $this->assertSame(['ai_resolution_report' => 'Mocked AI Report Markdown'], $enrich());
    }

    public function test_the_ai_report_is_merged_into_the_entry_when_the_buffer_drains()
    {
        $sent = [];
        $transport = new class($sent) implements \Pablocarvalho\SqsTelemetry\Contracts\Transport
        {
            public $sent;

            public function __construct(array &$sent)
            {
                $this->sent = &$sent;
            }

            public function sendBatch(array $messages): void
            {
                foreach ($messages as $message) {
                    $this->sent[] = $message;
                }
            }
        };

        $buffer = new SqsBuffer($transport);
        $calls = 0;

        $buffer->addException(['class' => 'A', 'ai_resolution_report' => null], function () use (&$calls) {
            $calls++;

            return ['ai_resolution_report' => 'relatório'];
        });
        $buffer->addException(['class' => 'B', 'ai_resolution_report' => null]);

        $this->assertSame(0, $calls, 'nada de IA antes do flush');

        $buffer->flush();
        $buffer->flush();

        $this->assertSame(1, $calls);
        $this->assertSame('relatório', $sent[0]['ai_resolution_report']);
        $this->assertNull($sent[1]['ai_resolution_report']);
    }

    public function test_the_ai_code_context_is_not_read_when_ai_is_disabled()
    {
        config(['sqs-telemetry.enabled' => true]);

        $bufferMock = Mockery::mock(SqsBuffer::class);
        $fetcherMock = Mockery::mock(CodeContextFetcher::class);
        $aiMock = Mockery::mock(AiExceptionAnalyzer::class);

        $aiMock->shouldReceive('isEnabled')->andReturn(false);
        $fetcherMock->shouldNotReceive('fetchContext');
        $bufferMock->shouldReceive('addException')->once();

        $handler = new SqsExceptionHandler($bufferMock, $fetcherMock, $aiMock, new Sampler(), new ReportedExceptions(), new RequestSanitizer());
        $handler->report(new Exception('sem IA'));
    }

    public function test_distinct_exceptions_thrown_in_a_loop_are_all_reported()
    {
        // PHP reuses a freed object's hash for the next allocation, so a
        // registry of bare hashes takes every new exception for the last one.
        $reported = new ReportedExceptions();
        $claimed = 0;

        for ($i = 0; $i < 50; $i++) {
            try {
                throw new \RuntimeException("erro {$i}");
            } catch (\Throwable $e) {
                $claimed += $reported->claim($e) ? 1 : 0;
            }

            unset($e);
        }

        $this->assertSame(50, $claimed);
    }

    public function test_handler_reports_the_same_exception_only_once()
    {
        config([
            'sqs-telemetry.enabled' => true,
            'sqs-telemetry.project' => 'test-project',
        ]);

        $bufferMock = Mockery::mock(SqsBuffer::class);
        $fetcherMock = Mockery::mock(CodeContextFetcher::class);
        $aiMock = Mockery::mock(AiExceptionAnalyzer::class);

        $fetcherMock->shouldReceive('fetchContext')->andReturn(null);
        $aiMock->shouldReceive('isEnabled')->andReturn(false);

        // The host's reporting hook and the MessageLogged listener both see an
        // uncaught exception; the shared registry keeps that to one message.
        $bufferMock->shouldReceive('addException')->once();

        $handler = new SqsExceptionHandler($bufferMock, $fetcherMock, $aiMock, new Sampler(), new ReportedExceptions(), new RequestSanitizer());

        $e = new Exception('Reported twice');
        $handler->report($e);
        $handler->report($e);
    }

    public function test_handler_reports_distinct_exceptions_separately()
    {
        config([
            'sqs-telemetry.enabled' => true,
            'sqs-telemetry.project' => 'test-project',
        ]);

        $bufferMock = Mockery::mock(SqsBuffer::class);
        $fetcherMock = Mockery::mock(CodeContextFetcher::class);
        $aiMock = Mockery::mock(AiExceptionAnalyzer::class);

        $fetcherMock->shouldReceive('fetchContext')->andReturn(null);
        $aiMock->shouldReceive('isEnabled')->andReturn(false);

        $bufferMock->shouldReceive('addException')->twice();

        $handler = new SqsExceptionHandler($bufferMock, $fetcherMock, $aiMock, new Sampler(), new ReportedExceptions(), new RequestSanitizer());

        $first = new Exception('First');
        $second = new Exception('Second');

        $handler->report($first);
        $handler->report($second);
    }
}
