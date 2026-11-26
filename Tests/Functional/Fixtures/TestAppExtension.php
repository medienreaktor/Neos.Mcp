<?php
declare(strict_types=1);

namespace Neos\Mcp\Tests\Functional\Fixtures;

use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Extension\Apps\ToolVisibility;
use Mcp\Schema\Extension\Apps\UiToolMeta;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Tool;
use Neos\Mcp\McpAppExtension;
use Neos\OpenApi\Mcp\CustomTool;
use Neos\OpenApi\Mcp\OperationCaller;
use Neos\OpenApi\Mcp\UiResource;

/**
 * An MCP App showing the caller's account: the tool showMe reads it through getMe and opens ui://test/me
 */
final class TestAppExtension implements McpAppExtension
{
    public const string VIEW = 'ui://test/me';

    public function tools(): array
    {
        return [new class implements CustomTool {
            public function definition(): Tool
            {
                return new Tool(
                    name: 'showMe',
                    title: 'Show me',
                    inputSchema: ['type' => 'object', 'properties' => new \stdClass()],
                    description: 'Shows the account',
                    annotations: null,
                    meta: ['ui' => new UiToolMeta(TestAppExtension::VIEW)],
                );
            }

            public function operations(): array
            {
                return ['getMe'];
            }

            public function call(array $arguments, OperationCaller $operations): CallToolResult
            {
                $me = $operations->call('getMe');
                return new CallToolResult([new TextContent('Showing your account')], $me->isError, ['me' => $me->structuredContent]);
            }
        }];
    }

    public function uiResources(): array
    {
        return [new UiResource(self::VIEW, 'me', static fn (): string => '<!doctype html><title>Me</title>')];
    }

    public function operationToolMeta(): array
    {
        return ['getMe' => ['ui' => new UiToolMeta(visibility: [ToolVisibility::Model, ToolVisibility::App])]];
    }
}
