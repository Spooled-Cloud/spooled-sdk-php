<?php

declare(strict_types=1);

namespace Spooled\Tests\Unit\Examples;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Runs every example as a reader would, against tests/Support/fake-api.php.
 */
#[CoversNothing]
final class ExamplesTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    /** @var resource|null */
    private static $server = null;

    private static string $directory;

    private static string $baseUrl;

    public static function setUpBeforeClass(): void
    {
        self::$directory = sys_get_temp_dir() . '/spooled-examples-' . bin2hex(random_bytes(6));
        mkdir(self::$directory);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($probe);
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        self::$baseUrl = 'http://' . $address;

        $process = proc_open(
            [PHP_BINARY, '-S', $address, '-t', self::$directory, self::ROOT . '/tests/Support/fake-api.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        self::assertNotFalse($process);
        self::$server = $process;

        for ($i = 0; $i < 100 && @file_get_contents(self::$baseUrl . '/health') === false; $i++) {
            usleep(50_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
        array_map(unlink(...), glob(self::$directory . '/*') ?: []);
        rmdir(self::$directory);
    }

    /** @return array<string, array{0: string, 1: list<string>, 2?: string}> */
    public static function examples(): array
    {
        return [
            'basic-usage' => ['basic-usage', ['Created job: job-1', 'Newest jobs in queue: 1', 'Cancelled job']],
            'error-handling' => ['error-handling', ['AuthenticationError, HTTP 401', 'NotFoundError', '- priority: Priority must be', 'returned the first job', 'ConflictError', 'CircuitBreakerOpenError', 'Done!']],
            'scheduled-jobs' => ['scheduled-jobs', ['Created job: job-1', 'Schedule paused: yes', 'Schedule deleted.']],
            'workflow-example' => ['workflow-example', ['Total jobs: 5', 'Final workflow status: completed']],
            'webhook-ingestion-example' => ['webhook-ingestion-example', ['Created job from webhook: job-1', 'Done!']],
            'worker-example' => ['worker-example', ['Job completed: job-1', 'Worker stopped. Completed: 1, Failed: 0'], 'Job completed: job-1'],
            'realtime-example' => ['realtime-example', ['Created test job job-1', 'Event on realtime-test: job.created', 'Done!'], 'Event on realtime-test: job.created'],
        ];
    }

    /** @param list<string> $expected */
    #[Test]
    #[DataProvider('examples')]
    public function anExampleRunsWithoutAnErrorOrAWarning(string $name, array $expected, ?string $interruptAfter = null): void
    {
        if ($interruptAfter !== null && (!function_exists('pcntl_fork') || !function_exists('posix_kill'))) {
            $this->markTestSkipped('needs the pcntl and posix extensions');
        }

        [$exitCode, $output] = $this->runExample($name, ['API_KEY' => 'sp_test_key', 'BASE_URL' => self::$baseUrl], $interruptAfter);

        foreach ($expected as $text) {
            $this->assertStringContainsString($text, $output);
        }
        $this->assertSame(0, $exitCode, $output);
        // Line 0 is a complaint about php.ini, not about the example.
        $this->assertDoesNotMatchRegularExpression('/\b(Warning|Notice|Deprecated|Fatal error): .* on line [1-9]/', $output);
    }

    #[Test]
    public function noExampleHasAnAddressOfItsOwn(): void
    {
        foreach (glob(self::ROOT . '/examples/*.php') ?: [] as $file) {
            $name = basename($file, '.php');
            if ($name === 'bootstrap' || ($name === 'grpc-example' && !extension_loaded('grpc'))) {
                continue;
            }

            [$exitCode, $output] = $this->runExample($name, ['API_KEY' => 'sp_test_key']);

            $this->assertSame(2, $exitCode, $name);
            $this->assertStringContainsString('Set BASE_URL', $output);
        }
    }

    /**
     * @param array<string, string> $settings
     * @param string|null $interruptAfter Press Ctrl+C once this was printed
     * @return array{int, string}
     */
    private function runExample(string $name, array $settings, ?string $interruptAfter = null): array
    {
        $environment = array_diff_key(getenv(), ['API_KEY' => 1, 'BASE_URL' => 1, 'GRPC_ADDRESS' => 1]);
        $log = self::$directory . "/{$name}.log";
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', self::ROOT . "/examples/{$name}.php"],
            [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']],
            $pipes,
            null,
            $settings + $environment,
        );
        $this->assertNotFalse($process);

        $giveUpAt = microtime(true) + 60;
        do {
            usleep(50_000);
            $status = proc_get_status($process);
            if ($interruptAfter !== null && str_contains((string) file_get_contents($log), $interruptAfter)) {
                proc_terminate($process, 2); // Ctrl+C
                $interruptAfter = null;
            }
        } while ($status['running'] && microtime(true) < $giveUpAt);

        if ($status['running']) {
            proc_terminate($process, 9);
        }
        proc_close($process);

        return [$status['running'] ? -1 : $status['exitcode'], (string) file_get_contents($log)];
    }
}
