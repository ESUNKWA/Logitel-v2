<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Guard for an accepted advisory (composer.json → config.audit.ignore, PKSA-t3j2-z489-s8s7 /
 * GHSA-4829-mfp9-g3rr): the two-argument form of whereRelation(), wherePivot() and whereNot() lets
 * user input pick the SQL operator (« <> » matches every row), and Laravel 12.x has no fix. The
 * application never calls them, which is what makes the advisory harmless here. If this test
 * fails: use where()/whereHas() instead, or remove the exception only once Laravel ships a fix.
 */
class NoVulnerableQueryOperatorsTest extends TestCase
{
    private const DIRECTORIES = ['app', 'routes', 'database', 'resources/views', 'config'];

    public function test_the_application_never_calls_the_operator_injectable_query_methods(): void
    {
        $root = dirname(__DIR__, 2);
        $found = [];

        foreach (self::DIRECTORIES as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                foreach (file($file->getPathname()) as $number => $line) {
                    if (preg_match('/\b(or)?(whereRelation|wherePivot|whereNot)\s*\(/i', $line)) {
                        $found[] = substr($file->getPathname(), strlen($root) + 1).':'.($number + 1);
                    }
                }
            }
        }

        $this->assertSame([], $found, 'whereRelation()/wherePivot()/whereNot() are exposed to operator injection on Laravel 12 (GHSA-4829-mfp9-g3rr): '.implode(', ', $found));
    }
}
