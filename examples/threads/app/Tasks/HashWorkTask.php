<?php

declare(strict_types=1);

namespace Example\Threads\Tasks;

use Stride\Attributes\ParallelTask;

/**
 * Compile-time validated stateless task: concrete, zero required constructor
 * arguments, and transferable readonly DTO input/output types.
 */
#[ParallelTask]
final class HashWorkTask
{
    public function __invoke(HashWorkInput $input): HashWorkResult
    {
        $hash = $input->payload;
        $rounds = max(1, $input->rounds);
        for ($i = 0; $i < $rounds; $i++) {
            $hash = hash('sha256', $hash);
        }

        return new HashWorkResult(
            label: $input->label,
            digest: $hash,
            pid: getmypid() ?: 0,
        );
    }
}
