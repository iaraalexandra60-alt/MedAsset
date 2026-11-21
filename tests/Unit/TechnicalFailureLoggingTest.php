<?php

declare(strict_types=1);

namespace MedAsset\Tests\Unit;

use MedAsset\Tests\Support\ErrorLogCapture;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function MedAsset\log_technical_failure;

/**
 * The private log line of a technical failure contains only safe
 * diagnostic fields, never the exception message (ARCHITECTURE.md
 * section 8; CLAUDE.md: no credentials in logs).
 */
final class TechnicalFailureLoggingTest extends TestCase
{
    public function testDatabaseFailureIsLoggedWithoutTheMessage(): void
    {
        // A realistic PostgreSQL message can contain row values.
        $exception = new PDOException(
            'SQLSTATE[23514]: Check violation: Failing row contains '
            . '(7, The monitor emits an intermittent beep., $2y$12$fictionalhashvalue, demo-password-123)'
        );
        $exception->errorInfo = ['23514', 7, 'new row violates check constraint'];

        $capture = new ErrorLogCapture();
        log_technical_failure('submit_fault_report', $exception);
        $log = $capture->stop();

        $this->assertMatchesRegularExpression(
            '#MedAsset technical failure: operation=submit_fault_report exception=PDOException sqlstate=23514 at tests/Unit/TechnicalFailureLoggingTest\.php:\d+#',
            $log
        );
        foreach (['Failing row', 'intermittent beep', '$2y$', 'demo-password-123', 'check constraint'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $log);
        }
        $this->assertSame(1, substr_count(trim($log), "\n") + 1, 'Exactly one line.');
    }

    public function testOtherFailuresHaveNoSqlState(): void
    {
        $capture = new ErrorLogCapture();
        log_technical_failure('web request', new RuntimeException('Unsupported MEDASSET_ENV value.'));
        $log = $capture->stop();

        $this->assertStringContainsString('operation=web request exception=RuntimeException at ', $log);
        $this->assertStringNotContainsString('sqlstate=', $log);
        $this->assertStringNotContainsString('Unsupported MEDASSET_ENV', $log);
    }

    public function testUnexpectedSqlStateAndOperationCharactersAreNotWritten(): void
    {
        $exception = new PDOException('irrelevant');
        $exception->errorInfo = ["23514\nforged line", 0, ''];

        $capture = new ErrorLogCapture();
        log_technical_failure("approve\nforged", $exception);
        $log = $capture->stop();

        $this->assertStringNotContainsString('sqlstate=', $log);
        $this->assertStringNotContainsString('forged line', $log);
        $this->assertStringContainsString('operation=approveforged exception=PDOException', $log);
    }
}
