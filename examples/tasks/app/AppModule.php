<?php

declare(strict_types=1);

namespace Example\Tasks;

use Example\Tasks\Tasks\TasksModule;
use Stride\Attributes\Module;

#[Module(imports: [TasksModule::class])]
final class AppModule
{
}
