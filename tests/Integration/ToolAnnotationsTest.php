<?php

declare(strict_types=1);

namespace DolibarrMcp\Tests\Integration;

use DolibarrMcp\Bootstrap;
use DolibarrMcp\Config\ConnectionConfig;
use GuzzleHttp\Psr7\ServerRequest;
use Mcp\Capability\Attribute\McpTool;
use PHPUnit\Framework\TestCase;

/**
 * Every tool must say whether it writes.
 *
 * Clients act on these hints: Microsoft 365 Copilot asks the user to confirm
 * every call of a tool that is not marked readOnlyHint, reads included (seen
 * at a customer, 2026-12). A tool without annotations is treated as a write
 * that may destroy data, so a forgotten annotation is not harmless.
 *
 * Adding a tool means adding it to EXPECTED below, on purpose: the test fails
 * for a tool it does not know.
 */
final class ToolAnnotationsTest extends TestCase
{
    /** tool name => [readOnly, destructive, idempotent] */
    private const EXPECTED = [
        // Reads
        'dolibarr_list' => [true, false, true],
        'dolibarr_get' => [true, false, true],
        'dolibarr_documents_list' => [true, false, true],
        'dolibarr_documents_download' => [true, false, true],
        'dolibarr_get_contacts' => [true, false, true],
        'dolibarr_api_explorer' => [true, false, true],
        'dolibarr_environment' => [true, false, true],
        'dolibarr_sql_query' => [true, false, true],
        'dolibarr_sql_schema' => [true, false, true],
        // Writes
        'dolibarr_create' => [false, false, false],
        'dolibarr_update' => [false, true, true],
        'dolibarr_delete' => [false, true, true],
        'dolibarr_documents_upload' => [false, true, false],
        'dolibarr_documents_builddoc' => [false, true, true],
        'dolibarr_documents_delete' => [false, true, true],
        'dolibarr_action' => [false, true, false],
        'dolibarr_files_create' => [false, false, false],
        'dolibarr_add_line' => [false, false, false],
        'dolibarr_create_from' => [false, false, false],
        'dolibarr_link_contact' => [false, true, false],
        'dolibarr_extrafield_update' => [false, true, true],
        'dolibarr_extrafield_delete' => [false, true, true],
        'dolibarr_add_time_spent' => [false, false, false],
        'dolibarr_update_time_spent' => [false, true, true],
    ];

    /**
     * Declared tools, gated ones included (they are not in every tools/list).
     *
     * @return array<string, McpTool>
     */
    private function declaredTools(): array
    {
        $root = dirname(__DIR__, 2) . '/src/Tools';
        $tools = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($root) + 1, -4);
            $class = 'DolibarrMcp\\Tools\\' . str_replace('/', '\\', $relative);
            if (!class_exists($class)) {
                continue;
            }
            foreach ((new \ReflectionClass($class))->getMethods() as $method) {
                foreach ($method->getAttributes(McpTool::class) as $attribute) {
                    $tool = $attribute->newInstance();
                    $tools[$tool->name ?? $method->getName()] = $tool;
                }
            }
        }

        return $tools;
    }

    public function testEveryDeclaredToolHasCompleteAnnotations(): void
    {
        $tools = $this->declaredTools();
        $this->assertNotEmpty($tools);

        foreach ($tools as $name => $tool) {
            $this->assertArrayHasKey($name, self::EXPECTED, "$name is not classified: add it to EXPECTED as a read or a write");
            $a = $tool->annotations;
            $this->assertNotNull($a, "$name has no annotations");
            $this->assertNotNull($a->readOnlyHint, "$name: readOnlyHint missing");
            $this->assertNotNull($a->destructiveHint, "$name: destructiveHint missing");
            $this->assertNotNull($a->idempotentHint, "$name: idempotentHint missing");
            $this->assertFalse($a->openWorldHint ?? true, "$name: openWorldHint must be false (only the user's Dolibarr is reached)");
            $this->assertSame(self::EXPECTED[$name], [$a->readOnlyHint, $a->destructiveHint, $a->idempotentHint], "$name: wrong hints");
        }
        $this->assertSame([], array_values(array_diff(array_keys(self::EXPECTED), array_keys($tools))), 'EXPECTED lists a tool that no longer exists');
    }

    public function testToolsListCarriesTheAnnotations(): void
    {
        $sessionDir = sys_get_temp_dir() . '/dolibarr-mcp-annot-test-' . uniqid();
        try {
            $rpc = function (string $method, array $params, ?string $session) use ($sessionDir): array {
                $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream'];
                if ($session !== null) {
                    $headers['Mcp-Session-Id'] = $session;
                }
                $response = Bootstrap::handleHttpRequest(
                    new ServerRequest('POST', 'https://example.org/mcp.php', $headers, json_encode([
                        'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params,
                    ])),
                    $sessionDir,
                    new ConnectionConfig('https://dolibarr.invalid', 'test-key'),
                );

                return [json_decode((string) $response->getBody(), true), $response->getHeaderLine('Mcp-Session-Id')];
            };
            [, $session] = $rpc('initialize', [
                'protocolVersion' => '2025-06-18',
                'capabilities' => (object) [],
                'clientInfo' => ['name' => 'phpunit', 'version' => '1'],
            ], null);
            [$body] = $rpc('tools/list', [], $session);
        } finally {
            array_map('unlink', glob($sessionDir . '/*') ?: []);
            @rmdir($sessionDir);
        }

        $listed = $body['result']['tools'];
        $this->assertGreaterThan(10, count($listed));
        foreach ($listed as $tool) {
            $name = $tool['name'];
            $this->assertArrayHasKey('annotations', $tool, "$name: no annotations in tools/list");
            [$readOnly, $destructive, $idempotent] = self::EXPECTED[$name];
            $this->assertSame($readOnly, $tool['annotations']['readOnlyHint'], "$name: readOnlyHint");
            $this->assertSame($destructive, $tool['annotations']['destructiveHint'], "$name: destructiveHint");
            $this->assertSame($idempotent, $tool['annotations']['idempotentHint'], "$name: idempotentHint");
            $this->assertFalse($tool['annotations']['openWorldHint'], "$name: openWorldHint");
        }
    }
}
