<?php

declare(strict_types=1);

namespace Example\Lazy\Reports;

/**
 * Stands in for an expensive dependency (a database client, an HTTP client).
 * `$builds` makes construction observable from the app itself: with
 * `providers.auto_lazy` it stays 0 until a handler that needs it runs.
 */
final class SlowReportGenerator implements ReportGenerator
{
    public static int $builds = 0;

    public function __construct()
    {
        self::$builds++;
    }

    public function generate(string $name): string
    {
        return 'report:' . $name;
    }

    public function format(string $name, string $suffix = '!'): string
    {
        return strtoupper($name) . $suffix;
    }
}
