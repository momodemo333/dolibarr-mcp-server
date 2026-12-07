<?php

declare(strict_types=1);

namespace DolibarrMcp;

use DolibarrMcp\Client\ApiSchemaClient;
use DolibarrMcp\Client\DolibarrClient;
use DolibarrMcp\Config\ConnectionConfig;
use DolibarrMcp\Resources\GuideResources;
use DolibarrMcp\Config\EnvironmentInfo;
use DolibarrMcp\Config\Version;
use DolibarrMcp\Extension\ExtensionRegistrar;
use DolibarrMcp\Extension\ToolExtension;
use DolibarrMcp\Sql\SqlCapabilityInterface;
use DolibarrMcp\Support\FieldMapper;
use DolibarrMcp\Support\LlmFriendlyReferenceHandler;
use DolibarrMcp\Tools\ActionTools;
use DolibarrMcp\Tools\ContactTools;
use DolibarrMcp\Tools\CrudTools;
use DolibarrMcp\Tools\FileGenerationTools;
use DolibarrMcp\Tools\DocumentTools;
use DolibarrMcp\Tools\EnvironmentTools;
use DolibarrMcp\Tools\ExplorerTools;
use DolibarrMcp\Tools\ExtrafieldTools;
use DolibarrMcp\Tools\Gated\SqlTools;
use DolibarrMcp\Tools\LineTools;
use DolibarrMcp\Tools\ProjectTools;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use Mcp\Capability\Registry\ReferenceHandler;
use Mcp\Server;
use Mcp\Server\Session\FileSessionStore;
use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\Http\Middleware\ProtocolVersionMiddleware;
use Mcp\Server\Transport\StdioTransport;
use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class Bootstrap
{
    /**
     * Load environment variables from .env file.
     * Existing env vars (e.g. passed by parent process) take priority.
     */
    public static function loadEnv(): void
    {
        $envFile = dirname(__DIR__) . '/.env';
        if (!file_exists($envFile)) {
            return;
        }

        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            if (str_starts_with(trim($line), '#')) {
                continue;
            }
            if (str_contains($line, '=')) {
                [$key] = explode('=', trim($line), 2);
                if (getenv($key) === false) {
                    putenv(trim($line));
                }
            }
        }
    }

    /**
     * Build the DI container with all services registered.
     *
     * @param ConnectionConfig|null $config Explicit connection settings (recommended,
     *                                      request-scoped). When null, falls back to
     *                                      the DOLIBARR_URL / DOLIBARR_API_KEY
     *                                      environment variables at first use.
     */
    public static function createContainer(
        ?ConnectionConfig $config = null,
        ?SqlCapabilityInterface $sqlCapability = null,
        ?EnvironmentInfo $environment = null,
        bool $allowLocalWrites = false,
    ): Container {
        $container = new Container();

        // Connection settings (lazy: env is only read if no explicit config)
        $container->set(ConnectionConfig::class, fn() => $config ?? ConnectionConfig::fromEnvironment());

        // Clients
        $container->set(DolibarrClient::class, function (Container $c) {
            $cfg = $c->get(ConnectionConfig::class);
            return new DolibarrClient($cfg->baseUrl, $cfg->apiKey, $cfg->timeout, null, $cfg->entity);
        });
        $container->set(ApiSchemaClient::class, function (Container $c) {
            $cfg = $c->get(ConnectionConfig::class);
            return new ApiSchemaClient($cfg->baseUrl, $cfg->apiKey, $cfg->entity);
        });

        // Support
        $container->set(FieldMapper::class, fn() => new FieldMapper());

        // Tools
        $container->set(ExplorerTools::class, fn(Container $c) => new ExplorerTools(
            $c->get(ApiSchemaClient::class),
        ));
        $container->set(CrudTools::class, fn(Container $c) => new CrudTools(
            $c->get(DolibarrClient::class),
            $c->get(FieldMapper::class),
        ));
        $container->set(DocumentTools::class, fn(Container $c) => new DocumentTools(
            $c->get(DolibarrClient::class),
            $allowLocalWrites,
        ));
        $container->set(LineTools::class, fn(Container $c) => new LineTools(
            $c->get(DolibarrClient::class),
            $c->get(FieldMapper::class),
        ));
        $container->set(ActionTools::class, fn(Container $c) => new ActionTools(
            $c->get(DolibarrClient::class),
            $c->get(FieldMapper::class),
        ));
        $container->set(ExtrafieldTools::class, fn(Container $c) => new ExtrafieldTools(
            $c->get(DolibarrClient::class),
        ));
        $container->set(ContactTools::class, fn(Container $c) => new ContactTools(
            $c->get(DolibarrClient::class),
            $c->get(FieldMapper::class),
        ));
        $container->set(FileGenerationTools::class, fn(Container $c) => new FileGenerationTools(
            $c->get(DolibarrClient::class),
        ));
        $container->set(ProjectTools::class, fn(Container $c) => new ProjectTools(
            $c->get(DolibarrClient::class),
            $environment,
        ));

        $container->set(EnvironmentTools::class, fn() => new EnvironmentTools($environment));

        // Gated tools: only reachable when the host granted the capability.
        // Registered unconditionally so the container can build them, but the
        // discovery pass below hides them when the capability is null.
        $container->set(SqlTools::class, fn() => new SqlTools($sqlCapability));

        // Resources (usage guides served to MCP clients)
        $container->set(GuideResources::class, fn() => new GuideResources());

        return $container;
    }

    /**
     * Build the MCP server with attribute-based tool discovery.
     *
     * @param string|null $sessionDir When set, sessions are persisted on disk so they
     *                                survive across PHP-FPM requests (required for the
     *                                Streamable HTTP transport). When null, the SDK's
     *                                in-memory store is used (fine for stdio).
     * @param iterable<ToolExtension> $extensions Tools provided by other modules, handed
     *                                over by the host (see ToolExtension). A tool breaking
     *                                a rule is skipped and logged, never fatal.
     */
    public static function buildServer(
        ?Container $container = null,
        ?string $sessionDir = null,
        ?ConnectionConfig $config = null,
        ?SqlCapabilityInterface $sqlCapability = null,
        ?EnvironmentInfo $environment = null,
        iterable $extensions = [],
    ): Server {
        $container ??= self::createContainer($config, $sqlCapability, $environment);

        // Without a host-granted database capability the gated tools are not
        // discovered at all, so they never reach tools/list. Deny-by-default is
        // structural: an entry point that grants nothing (stdio, standalone
        // HTTP) cannot expose SQL access even by mistake.
        $excludeDirs = $sqlCapability === null ? ['Tools/Gated'] : [];

        $builder = Server::builder()
            ->setServerInfo('Dolibarr MCP Server', Version::SERVER)
            ->setContainer($container)
            ->setReferenceHandler(new LlmFriendlyReferenceHandler(new ReferenceHandler($container)))
            ->setDiscovery(dirname(__DIR__), ['src'], $excludeDirs);

        if ($sessionDir !== null) {
            $builder->setSession(new FileSessionStore($sessionDir));
        }

        $registrar = new ExtensionRegistrar();
        $registrar->register($builder, $container, $extensions);
        foreach ($registrar->rejected() as $reason) {
            error_log('[dolibarr-mcp-server] extension tool skipped: ' . $reason);
        }

        return $builder->build();
    }

    /**
     * Bootstrap and run the MCP server on stdio (blocking, for CLI usage).
     */
    public static function run(string $transport = 'stdio'): void
    {
        self::loadEnv();

        if ($transport === 'http') {
            // Legacy entry point: handle a single HTTP request and emit the response.
            self::emit(self::handleHttpRequest());
            return;
        }

        // stdio: the server runs on the user's own computer, so writing a
        // downloaded file to a local path is legitimate. Every other entry
        // point leaves local writes off (see DocumentTools).
        $server = self::buildServer(self::createContainer(allowLocalWrites: true));
        $server->run(new StdioTransport());
    }

    /**
     * Handle one Streamable HTTP request (per-request model, PHP-FPM friendly).
     *
     * No daemon, no event loop: the caller (public/index.php, or a Dolibarr
     * module endpoint) invokes this once per incoming HTTP request and emits
     * the returned PSR-7 response.
     *
     * Note: the SDK's DnsRebindingProtectionMiddleware is intentionally not
     * installed — its default allowlist is localhost-only, which would reject
     * any real deployment. Host validation is the web server's job here.
     *
     * @param ServerRequestInterface|null $request    Defaults to the current request (superglobals).
     * @param string|null                 $sessionDir Where to persist MCP sessions between requests.
     * @param iterable<ToolExtension>     $extensions Tools provided by other modules (see buildServer()).
     */
    public static function handleHttpRequest(
        ?ServerRequestInterface $request = null,
        ?string $sessionDir = null,
        ?ConnectionConfig $config = null,
        ?SqlCapabilityInterface $sqlCapability = null,
        ?EnvironmentInfo $environment = null,
        iterable $extensions = [],
    ): ResponseInterface {
        $request ??= ServerRequest::fromGlobals();
        $sessionDir ??= sys_get_temp_dir() . '/dolibarr-mcp-sessions';

        $server = self::buildServer(null, $sessionDir, $config, $sqlCapability, $environment, $extensions);

        $httpFactory = new HttpFactory();
        $transport = new StreamableHttpTransport(
            $request,
            $httpFactory,
            $httpFactory,
            null,
            [new CorsMiddleware(), new ProtocolVersionMiddleware()],
        );

        return $server->run($transport);
    }

    /**
     * Send a PSR-7 response to the SAPI output (status line, headers, body).
     */
    public static function emit(ResponseInterface $response): void
    {
        if (!headers_sent()) {
            http_response_code($response->getStatusCode());
            foreach ($response->getHeaders() as $name => $values) {
                foreach ($values as $i => $value) {
                    header($name . ': ' . $value, $i === 0);
                }
            }
        }

        $body = $response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        while (!$body->eof()) {
            echo $body->read(8192);
            if (connection_status() !== CONNECTION_NORMAL) {
                break;
            }
        }
    }
}
