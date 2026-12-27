<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Database;

use InvalidArgumentException;

/** Deterministic naming only: does not select, create, or clean up a database. */
final class DatabaseNamespace
{
    /**
     * Build a lowercase ASCII database/schema identifier (at most 63 bytes).
     *
     * Pass null as the worker only for a serial run. Pass a distinct run ID
     * for each concurrent run sharing the same suite and database server.
     * An integer worker and its decimal string form are equivalent.
     *
     * @throws InvalidArgumentException If any supplied input is blank.
     */
    public static function forWorker(string $suite, string|int|null $worker = null, ?string $run = null): string
    {
        $token = $worker === null ? null : (string) $worker;
        if (trim($suite) === '' || ($token !== null && trim($token) === '') || ($run !== null && trim($run) === '')) {
            throw new InvalidArgumentException('Suite, worker token, and run ID must not be blank when supplied.');
        }

        $slug = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($suite)) ?? '', '_');
        $label = substr($slug === '' ? 'suite' : $slug, 0, 22);
        // Hash the original tuple so normalization, truncation and delimiters don't merge inputs.
        $digest = substr(hash('sha256', serialize([$suite, $token, $run])), 0, 32);

        return "ml_test_{$label}_{$digest}";
    }
}
