<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Targeted inputs and test fonts against HarfBuzz's results (tools/targeted): no difference beyond the known ones
 * (tools/targeted/known.json). Skipped when the corpus fonts are not available (set OTS_FONTS to their folder).
 */
final class TargetedTest extends TestCase
{
    public function testNoNewDifferencesFromHarfBuzz(): void
    {
        $T = dirname(__DIR__) . '/tools/targeted';
        /** @var ?array{skipped: int, cases: int, failed: array<string, mixed>} $out */
        $out = json_decode(
            (string) shell_exec(
                escapeshellarg(PHP_BINARY)
                    . ' -d xdebug.mode=off -d memory_limit=2G '
                    . escapeshellarg("{$T}/check.php")
                    . ' '
                    . escapeshellarg(dirname(__DIR__)),
            ),
            true,
        );
        $this->assertIsArray($out, 'check.php ran');
        if ($out['skipped'] > ($out['cases'] / 2)) {
            $this->markTestSkipped("{$out['skipped']} of {$out['cases']} cases without their font (set OTS_FONTS)");
        }
        /** @var array{failed: array<string, mixed>} $knownFile */
        $knownFile = json_decode((string) file_get_contents("{$T}/known.json"), true);
        $known = $knownFile['failed'];
        $new = array_diff_key($out['failed'], $known);
        $this->assertSame([], $new, 'new differences from HarfBuzz (case => set)');
        $fixed = array_diff_key($known, $out['failed']);
        if ($fixed !== []) {
            fwrite(STDERR, count($fixed) . " known differences no longer occur: update tools/targeted/known.json\n");
        }
    }
}
