<?php
declare(strict_types=1);

namespace Neos\Mcp;

use Neos\Cache\Frontend\VariableFrontend;
use Neos\Flow\Annotations as Flow;
use Neos\OpenApi\Compilation\CompiledApi;
use Neos\OpenApi\Mcp\ToolCatalog;

/**
 * The tool catalogs of the MCP servers' APIs, built once and cached
 *
 * Building a catalog converts and bundles every schema of the API's document, which is not work to repeat on every
 * request with a token. The cache entry is keyed by the compiled API itself, so a changed API or tag selection gets a
 * catalog of its own and none is ever outdated
 */
#[Flow\Scope('singleton')]
final class ToolCatalogs
{
    /**
     * Set in Objects.yaml
     */
    protected VariableFrontend $cache;

    /**
     * @param list<string>|null $includeTags
     * @param list<string> $excludeTags
     */
    public function for(CompiledApi $api, ?array $includeTags, array $excludeTags): ToolCatalog
    {
        $identifier = hash('xxh128', serialize([$api, $includeTags, $excludeTags]));
        $catalog = $this->cache->get($identifier);
        if ($catalog instanceof ToolCatalog) {
            return $catalog;
        }
        $catalog = ToolCatalog::fromCompiledApi($api, $includeTags, $excludeTags);
        $this->cache->set($identifier, $catalog);
        return $catalog;
    }
}
