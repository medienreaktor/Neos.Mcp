<?php
declare(strict_types=1);

namespace Neos\Mcp\Controller;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Configuration\ConfigurationManager;
use Neos\Flow\Mvc\ActionRequest;
use Neos\Flow\Mvc\Controller\ControllerInterface;
use Neos\Flow\ObjectManagement\ObjectManagerInterface;
use Neos\Mcp\McpAppExtension;
use Neos\Mcp\McpServers;
use Neos\Mcp\ToolCatalogs;
use Neos\OAuth\Security\AuthorizationServerMetadata;
use Neos\OAuth\Security\IssuerNotConfigured;
use Neos\OAuth\Security\OAuthContext;
use Neos\OAuth\Security\ProtectedResources;
use Neos\OpenApi\FlowAdapter\CompiledApis;
use Neos\OpenApi\Http\AuthContextProvider;
use Neos\OpenApi\Mcp\ExposedApi;
use Neos\OpenApi\Mcp\McpServer;
use Neos\OpenApi\Mcp\ServerInfo;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Log\LoggerInterface;

/**
 * The endpoint of the MCP server `__server` (see McpRoutesProvider): checks the access token, then hands the request
 * to medienreaktor/neos-openapi-mcp, which offers the operations of the server's APIs as tools
 *
 * The tools run in this request: their operations see the same authenticated token, which is bound to this server
 * (RFC 8707), and the same scope and privilege checks apply as over the API itself
 */
#[Flow\Scope('singleton')]
final readonly class McpController implements ControllerInterface
{
    public function __construct(
        private McpServers $servers,
        private CompiledApis $compiledApis,
        private ToolCatalogs $toolCatalogs,
        private OAuthContext $oauthContext,
        private ProtectedResources $protectedResources,
        private AuthorizationServerMetadata $authorizationServer,
        private ObjectManagerInterface $objectManager,
        private ConfigurationManager $configurationManager,
        private LoggerInterface $logger,
    ) {
    }

    public function processRequest(ActionRequest $request): ResponseInterface
    {
        $serverName = $request->getInternalArgument('__server');
        if (!is_string($serverName)) {
            throw new \InvalidArgumentException('Missing internal argument "__server"', 1792000201);
        }
        $httpRequest = $request->getHttpRequest();
        $protectedResource = $this->servers->protectedResource($serverName);
        if ($protectedResource !== null) {
            $this->assertServedAsResource($serverName, $protectedResource);
        }
        if ($protectedResource !== null && $this->oauthContext->authenticatedGrant() === null) {
            return $this->unauthorized($protectedResource, $httpRequest->hasHeader('Authorization'));
        }
        // Flow's body parsing may have read the stream already
        if ($httpRequest->getBody()->isSeekable()) {
            $httpRequest->getBody()->rewind();
        }
        return $this->server($serverName)->handle($httpRequest);
    }

    private function server(string $serverName): McpServer
    {
        $factory = new HttpFactory();
        $includedTags = $this->servers->includedTags($serverName);
        $apis = [];
        $authContextProviders = [];
        foreach ($this->servers->apis($serverName) as $apiName) {
            $apis[] = new ExposedApi(
                $this->toolCatalogs->for($this->compiledApis->get($apiName), $includedTags !== [] ? $includedTags : null, $this->servers->excludedTags($serverName)),
                $this->compiledApis->requestHandler($apiName),
                '/' . $this->compiledApis->uriPrefix($apiName),
            );
            $authContextProvider = $this->authContextProvider($apiName);
            if ($authContextProvider !== null) {
                $authContextProviders[get_class($authContextProvider)] = $authContextProvider;
            }
        }
        if (count($authContextProviders) > 1) {
            throw new \InvalidArgumentException(sprintf('The APIs of the MCP server "%s" have different authContextProviders, which is not supported yet', $serverName), 1792000202);
        }
        $customTools = [];
        $uiResources = [];
        $operationToolMeta = [];
        foreach ($this->servers->appExtensions($serverName) as $objectName) {
            $extension = $this->objectManager->get($objectName);
            if (!$extension instanceof McpAppExtension) {
                throw new \InvalidArgumentException(sprintf('The app extension "%s" of the MCP server "%s" does not implement %s', $objectName, $serverName, McpAppExtension::class), 1792000204);
            }
            array_push($customTools, ...$extension->tools());
            array_push($uiResources, ...$extension->uiResources());
            foreach ($extension->operationToolMeta() as $toolName => $meta) {
                $operationToolMeta[$toolName] = array_replace($operationToolMeta[$toolName] ?? [], $meta);
            }
        }

        return new McpServer(
            new ServerInfo(
                $serverName,
                $this->servers->version($serverName),
                title: $this->servers->title($serverName),
                instructions: $this->servers->instructions($serverName),
            ),
            $apis,
            $factory,
            $factory,
            $factory,
            array_map(
                fn (string $objectName): MiddlewareInterface => $this->objectManager->get($objectName),
                $this->servers->operationMiddlewares($serverName),
            ),
            array_values($authContextProviders)[0] ?? null,
            [
                // MCP clients aren't browsers: no cross-origin access
                new CorsMiddleware(),
                new DnsRebindingProtectionMiddleware($this->allowedHosts($serverName), responseFactory: $factory, streamFactory: $factory),
            ],
            $this->logger,
            handshakeEra: $this->servers->handshakeEra($serverName),
            customTools: $customTools,
            uiResources: $uiResources,
            operationToolMeta: $operationToolMeta,
        );
    }

    /**
     * Neos.OAuth checks a token's audience against the resource whose path the request is under. That must be the
     * server's own resource, or tokens of another one would be accepted, e.g. of the API with the server under
     * `api/mcp`: such a configuration fails loudly instead
     */
    private function assertServedAsResource(string $serverName, string $protectedResource): void
    {
        $uriPrefix = $this->servers->uriPrefix($serverName);
        $match = null;
        $matchLength = -1;
        foreach ($this->protectedResources->all() as $key => $resource) {
            $path = trim($resource['path'], '/');
            if (str_starts_with($uriPrefix . '/', $path . '/') && strlen($path) > $matchLength) {
                $match = $key;
                $matchLength = strlen($path);
            }
        }
        if ($match !== $protectedResource) {
            throw new \InvalidArgumentException(sprintf('The MCP server "%s" is served under "%s", which is %s, not of its protectedResource "%s": give that resource the path "%s"', $serverName, $uriPrefix, $match !== null ? sprintf('the path of the protected resource "%s"', $match) : 'no protected resource\'s path', $protectedResource, $uriPrefix), 1792000203);
        }
    }

    /**
     * The API's authContextProvider as configured for the FlowAdapter, which also decides which tools a caller sees
     */
    private function authContextProvider(string $apiName): ?AuthContextProvider
    {
        $objectName = $this->configurationManager->getConfiguration(
            ConfigurationManager::CONFIGURATION_TYPE_SETTINGS,
            sprintf('Neos.OpenApi.FlowAdapter.apis.%s.authContextProvider', $apiName),
        );
        if (!is_string($objectName) || $objectName === '') {
            return null;
        }
        $authContextProvider = $this->objectManager->get($objectName);
        return $authContextProvider instanceof AuthContextProvider ? $authContextProvider : null;
    }

    /**
     * @return list<string>
     */
    private function allowedHosts(string $serverName): array
    {
        $allowedHosts = $this->servers->allowedHosts($serverName);
        try {
            $issuerHost = parse_url($this->authorizationServer->issuer(), PHP_URL_HOST);
            if (is_string($issuerHost)) {
                $allowedHosts[] = $issuerHost;
            }
        } catch (IssuerNotConfigured) {
        }
        return array_values(array_unique($allowedHosts));
    }

    /**
     * Points the client to the resource's metadata (RFC 9728), where it finds the authorization server
     */
    private function unauthorized(string $protectedResource, bool $tokenGiven): ResponseInterface
    {
        $parameters = [];
        try {
            $parameters[] = sprintf('resource_metadata="%s"', $this->protectedResources->metadataUrl($protectedResource));
        } catch (IssuerNotConfigured) {
        }
        if ($tokenGiven) {
            // invalid, expired, revoked, or issued for another resource
            $parameters[] = 'error="invalid_token"';
        }
        return new Response(401, ['WWW-Authenticate' => rtrim('Bearer ' . implode(', ', $parameters)), 'Content-Type' => 'application/json'], json_encode(['error' => 'unauthorized', 'error_description' => 'An access token for this MCP server is required'], JSON_THROW_ON_ERROR));
    }
}
