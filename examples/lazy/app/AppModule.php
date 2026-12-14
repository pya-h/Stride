<?php

declare(strict_types=1);

namespace Example\Lazy;

use Example\Lazy\Reports\ReportController;
use Example\Lazy\Reports\ReportGenerator;
use Example\Lazy\Reports\SlowReportGenerator;
use Example\Lazy\Reports\StatusController;
use Stride\Attributes\Module;

#[Module(
    providers: [SlowReportGenerator::class],
    bindings: [ReportGenerator::class => SlowReportGenerator::class],
    controllers: [ReportController::class, StatusController::class],
)]
final class AppModule
{
}
