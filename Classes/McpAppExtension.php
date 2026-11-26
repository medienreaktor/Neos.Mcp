<?php
declare(strict_types=1);

namespace Neos\Mcp;

use Neos\OpenApi\Mcp\CustomTool;
use Neos\OpenApi\Mcp\UiResource;

/**
 * Adds MCP Apps to an MCP server: tools that open views, and the views themselves
 *
 * Enabled per server in Neos.Mcp.servers.<server>.appExtensions by its object name. Its tools work through the
 * server's operations, with the caller's token, see CustomTool. Neos.Mcp ships none
 */
interface McpAppExtension
{
    /**
     * @return list<CustomTool>
     */
    public function tools(): array;

    /**
     * @return list<UiResource> the views the tools open
     */
    public function uiResources(): array;

    /**
     * The `_meta` of the server's operation tools, by tool name, e.g. to hide an operation only the views call from
     * the model: `['createThing' => ['ui' => new UiToolMeta(visibility: [ToolVisibility::App])]]`. That is a hint to
     * the host, the operation's own security still applies
     *
     * @return array<string, array<string, mixed>>
     */
    public function operationToolMeta(): array;
}
