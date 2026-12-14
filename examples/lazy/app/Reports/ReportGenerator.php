<?php

declare(strict_types=1);

namespace Example\Lazy\Reports;

/**
 * The consumer depends on this interface, resolved through the module's
 * binding to SlowReportGenerator.
 */
interface ReportGenerator
{
    public function generate(string $name): string;

    public function format(string $name, string $suffix = '!'): string;
}
