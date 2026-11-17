<?php
declare(strict_types=1);

namespace Neos\Mcp\Tests\Functional;

use Neos\Flow\Tests\FunctionalTestCase;
use Neos\Mcp\Controller\McpController;
use Neos\Mcp\McpServers;
use Neos\Mcp\ToolCatalogs;
use Neos\OpenApi\FlowAdapter\CompiledApis;
use PHPUnit\Framework\Attributes\Test;

class McpControllerTest extends FunctionalTestCase
{
    /**
     * @var array<string, mixed>
     */
    private array $servers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->servers = (new \ReflectionProperty(McpServers::class, 'servers'))->getValue($this->objectManager->get(McpServers::class));
    }

    protected function tearDown(): void
    {
        $this->inject($this->objectManager->get(McpServers::class), 'servers', $this->servers);
        parent::tearDown();
    }

    #[Test]
    public function theServerMustBeServedAsItsOwnProtectedResource(): void
    {
        $this->assertServedAsResource('neos');

        // the API's resource, whose tokens Neos.OAuth would check this server's requests against
        $this->inject($this->objectManager->get(McpServers::class), 'servers', $this->servers + ['nested' => ['uriPrefix' => 'api/mcp', 'protectedResource' => 'Neos.Mcp:Neos']]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(1792000203);
        $this->assertServedAsResource('nested');
    }

    #[Test]
    public function toolCatalogsAreBuiltOnce(): void
    {
        $api = $this->objectManager->get(CompiledApis::class)->get('neos');
        $toolCatalogs = $this->objectManager->get(ToolCatalogs::class);

        $catalog = $toolCatalogs->for($api, null, []);

        self::assertEquals($catalog, $toolCatalogs->for($api, null, []));
        self::assertNotEquals($catalog->names(), $toolCatalogs->for($api, null, ['Users'])->names());
    }

    private function assertServedAsResource(string $serverName): void
    {
        $controller = $this->objectManager->get(McpController::class);
        (new \ReflectionMethod($controller, 'assertServedAsResource'))->invoke($controller, $serverName, $this->objectManager->get(McpServers::class)->protectedResource($serverName));
    }
}
