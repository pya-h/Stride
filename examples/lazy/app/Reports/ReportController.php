<?php

declare(strict_types=1);

namespace Example\Lazy\Reports;

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller('/reports')]
final class ReportController
{
    public function __construct(private readonly ReportGenerator $reports) {}

    #[Get('/{name}')]
    public function show(string $name): array
    {
        return ['report' => $this->reports->generate($name), 'builds' => SlowReportGenerator::$builds];
    }

    #[Get('/format/{name}')]
    public function format(string $name): array
    {
        return ['formatted' => $this->reports->format($name), 'builds' => SlowReportGenerator::$builds];
    }
}
