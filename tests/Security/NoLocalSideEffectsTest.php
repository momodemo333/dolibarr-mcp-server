<?php

declare(strict_types=1);

namespace DolibarrMcp\Tests\Security;

use PHPUnit\Framework\TestCase;

/**
 * Embedded in a web server, every tool argument is untrusted input (a prompt
 * injection can steer the AI). A tool must not touch the local filesystem or
 * open a URL of its own: everything goes through DolibarrClient, which only
 * talks to the instance. This test fails when new code adds such a call, so
 * that it gets the same review as save_to_path (local writes off by default).
 */
class NoLocalSideEffectsTest extends TestCase
{
    private const FORBIDDEN = '/\b(file_put_contents|fopen|fwrite|mkdir|rmdir|unlink|rename|copy|symlink|tempnam|move_uploaded_file|curl_init|fsockopen|stream_socket_client|exec|shell_exec|system|passthru|proc_open|popen)\s*\(/';

    /** Reviewed exceptions: file => functions allowed there. */
    private const ALLOWED = [
        'Tools/DocumentTools.php' => ['mkdir', 'file_put_contents'], // save_to_path, stdio only
    ];

    public function testToolsAndClientsHaveNoUnreviewedLocalSideEffect(): void
    {
        $root = dirname(__DIR__, 2) . '/src/';
        $found = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($root));
            $code = (string) file_get_contents($file->getPathname());
            // Drop comments so prose cannot trip the check.
            $code = preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $code);
            if (preg_match_all(self::FORBIDDEN, (string) $code, $m)) {
                foreach (array_unique($m[1]) as $fn) {
                    if (!in_array($fn, self::ALLOWED[$relative] ?? [], true)) {
                        $found[] = "{$relative}: {$fn}()";
                    }
                }
            }
        }
        $this->assertSame([], $found, 'Unreviewed local side effect in src/');
    }
}
