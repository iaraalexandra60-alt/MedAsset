<?php

declare(strict_types=1);

namespace MedAsset\Tests\Support;

/**
 * Redirects PHP's error_log() to a temporary file during a test, so the
 * test can inspect what would be written to the private server log.
 * The previous setting is restored by stop().
 */
final class ErrorLogCapture
{
    private string|false $previous;
    private string $file;

    public function __construct()
    {
        $this->previous = ini_get('error_log');
        $this->file = tempnam(sys_get_temp_dir(), 'medasset-log-');
        ini_set('error_log', $this->file);
    }

    /** Restores the previous setting and returns the captured lines. */
    public function stop(): string
    {
        ini_set('error_log', $this->previous === false ? '' : $this->previous);
        $contents = (string) file_get_contents($this->file);
        unlink($this->file);

        return $contents;
    }
}
