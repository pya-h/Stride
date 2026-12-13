<?php

declare(strict_types=1);

namespace Stride\Tests\Integration;

use Stride\Application;
use Stride\Testing\TestClient;

use function Stride\Tests\assertSame;
use function Stride\Tests\buildProject;
use function Stride\Tests\test;

/** @return array<string, string> */
function manyRoutes(): array
{
    $methods = '';
    for ($index = 1; $index <= 2_500; $index++) {
        $methods .= <<<PHP
    #[Get('/s{$index}')]
    public function s{$index}(): array
    {
        return ['i' => {$index}];
    }

    #[Get('/p{$index}/{id:int}')]
    public function p{$index}(int \$id): array
    {
        return ['i' => {$index}, 'id' => \$id];
    }


PHP;
    }

    return [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(controllers: [C::class])]
final class AppModule
{
}
PHP,
        'app/C.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Controller;\nuse Stride\\Attributes\\Get;\n\n#[Controller('')]\nfinal class C\n{\n" . $methods . "}\n",
    ];
}

test('five thousand routes build and resolve without a pattern ceiling', function (): void {
    [$root, $result] = buildProject('scale-5000', manyRoutes());

    assertSame(5_000, count($result->graph->routes));

    $client = new TestClient(Application::create($result->graph->appModule, root: $root));
    assertSame(['i' => 1], json_decode($client->get('/s1')->body, true));
    assertSame(['i' => 2_500], json_decode($client->get('/s2500')->body, true));
    assertSame(['i' => 1, 'id' => 7], json_decode($client->get('/p1/7')->body, true));
    assertSame(['i' => 2_500, 'id' => 9], json_decode($client->get('/p2500/9')->body, true));
    assertSame(404, $client->get('/p2500/not-an-int')->status);
    assertSame(404, $client->get('/s2501')->status);
});
