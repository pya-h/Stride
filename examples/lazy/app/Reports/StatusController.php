<?php

declare(strict_types=1);

namespace Example\Lazy\Reports;

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

/**
 * Deliberately depends on nothing, so handling /reports/boot never
 * constructs the expensive provider.
 */
#[Controller('/reports')]
final class StatusController
{
    #[Get('/boot')]
    public function boot(): array
    {
        return ['builds' => SlowReportGenerator::$builds];
    }
}
