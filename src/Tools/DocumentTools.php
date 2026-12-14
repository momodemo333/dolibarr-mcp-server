<?php

declare(strict_types=1);

namespace DolibarrMcp\Tools;

use DolibarrMcp\Client\DolibarrClient;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;

class DocumentTools
{
    private const THIRDPARTY_MODULEPARTS = ['thirdparty', 'thirdparties', 'societe', 'company'];

    /**
     * Elements whose PDF the Dolibarr core API cannot build but the free emapiext
     * module can: alias => [emapiext element, REST endpoint used to find the id from the ref].
     */
    private const EMAPIEXT_BUILD_ELEMENTS = [
        'intervention' => ['intervention', 'interventions'],
        'interventions' => ['intervention', 'interventions'],
        'fichinter' => ['intervention', 'interventions'],
        'ficheinter' => ['intervention', 'interventions'],
        'supplier_order' => ['supplier_order', 'supplierorders'],
        'commande_fournisseur' => ['supplier_order', 'supplierorders'],
        'supplier_proposal' => ['supplier_proposal', 'supplierproposals'],
        'expensereport' => ['expensereport', 'expensereports'],
        'project' => ['project', 'projects'],
        'projet' => ['project', 'projects'],
        'ticket' => ['ticket', 'tickets'],
    ];

    private const EMAPIEXT_LABELS = [
        'intervention' => 'an intervention',
        'supplier_order' => 'a supplier order',
        'supplier_proposal' => 'a supplier proposal',
        'expensereport' => 'an expense report',
        'project' => 'a project',
        'ticket' => 'a ticket',
    ];

    private const EMAPIEXT_URL = 'https://github.com/momodemo333/emapiext/releases/latest';

    /** emapiext/status, fetched once per request: null = not fetched yet, false = absent. */
    private array|false|null $emapiextStatus = null;

    /**
     * @param bool $allowLocalWrites Whether save_to_path may write on the machine running
     *                               this server. Only the stdio entry point (the server runs
     *                               on the user's own computer) turns it on. Embedded in a web
     *                               server, the path would be chosen by a remote caller (or by
     *                               a prompt injection), so it stays off.
     */
    public function __construct(private DolibarrClient $client, private bool $allowLocalWrites = false) {}

    /**
     * True when emapiext is installed and its documents/build endpoint is exposed.
     */
    private function emapiextCanBuild(): bool
    {
        if ($this->emapiextStatus === null) {
            try {
                $status = $this->client->get('emapiext/status');
                $this->emapiextStatus = is_array($status) ? $status : false;
            } catch (\RuntimeException $e) {
                if (!preg_match('/\((404|501)\)/', $e->getMessage())) {
                    throw $e;
                }
                $this->emapiextStatus = false;
            }
        }
        if ($this->emapiextStatus === false) {
            return false;
        }
        foreach ($this->emapiextStatus['endpoints'] ?? [] as $endpoint) {
            if (is_array($endpoint) && ($endpoint['key'] ?? '') === 'documents.build') {
                return (bool) ($endpoint['active'] ?? false);
            }
        }
        return false;
    }

    /**
     * Object id from its exact ref, looked up on its REST endpoint; refuses rather than guesses.
     */
    private function resolveIdFromRef(string $endpoint, string $ref): int
    {
        if ($ref === '' || strpbrk($ref, "'\\") !== false) {
            throw new \InvalidArgumentException("Cannot find the object from the file path: pass its numeric id (from dolibarr_list {$endpoint}).");
        }
        try {
            $rows = $this->client->get($endpoint, ['sqlfilters' => "(t.ref:=:'{$ref}')", 'limit' => 5]);
        } catch (\RuntimeException $e) {
            if (strpos($e->getMessage(), '404') === false) {
                throw $e;
            }
            $rows = [];
        }
        $ids = is_array($rows) ? array_values(array_filter(array_map(fn($r) => (int) (is_array($r) ? ($r['id'] ?? 0) : 0), $rows))) : [];
        if (count($ids) === 1) {
            return $ids[0];
        }
        if ($ids === []) {
            throw new \RuntimeException("No object with ref '{$ref}' in {$endpoint}. Find it with dolibarr_list {$endpoint} and pass its numeric id.");
        }
        throw new \RuntimeException("Several objects have the ref '{$ref}' in {$endpoint} (ids " . implode(', ', $ids) . '). Pass the numeric id of the right one.');
    }

    /**
     * Thirdparty id from its id or exact name; refuses rather than guesses.
     */
    private function resolveThirdpartyId(string $ref): int
    {
        $ref = trim($ref);
        if ($ref === '') {
            throw new \InvalidArgumentException('ref is required: give the thirdparty numeric id (from dolibarr_list thirdparties).');
        }
        if (ctype_digit($ref)) {
            $found = $this->client->get('thirdparties/' . $ref);
            if (!is_array($found) || (int) ($found['id'] ?? 0) <= 0) {
                throw new \RuntimeException("Thirdparty {$ref} not found.");
            }
            return (int) $found['id'];
        }
        if (strpbrk($ref, "'\\") !== false) {
            throw new \InvalidArgumentException("Cannot look up the thirdparty '{$ref}' by name: give its numeric id instead (from dolibarr_list thirdparties).");
        }
        try {
            $rows = $this->client->get('thirdparties', ['sqlfilters' => "(t.nom:=:'{$ref}')", 'limit' => 5]);
        } catch (\RuntimeException $e) {
            if (strpos($e->getMessage(), '404') === false) {
                throw $e;
            }
            $rows = [];
        }
        $ids = is_array($rows) ? array_values(array_filter(array_map(fn($r) => (int) (is_array($r) ? ($r['id'] ?? 0) : 0), $rows))) : [];
        if (count($ids) === 1) {
            return $ids[0];
        }
        if ($ids === []) {
            throw new \RuntimeException("No thirdparty named '{$ref}'. Find it with dolibarr_list thirdparties and pass its numeric id as ref.");
        }
        throw new \RuntimeException("Several thirdparties are named '{$ref}' (ids " . implode(', ', $ids) . '). Ask the user which one, then pass its numeric id as ref.');
    }

    #[McpTool(
        name: 'dolibarr_documents_list',
        description: 'List documents attached to a Dolibarr element (thirdparty, invoice, order, proposal, etc.). Use English module names: thirdparty, invoice, order, proposal, supplier_invoice, supplier_order, product, member, project, expensereport, contract. Provide either id or ref to identify the element.',
        annotations: new ToolAnnotations(readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false),
    )]
    public function listDocuments(
        #[Schema(description: 'Module type: thirdparty, invoice, order, proposal, supplier_invoice, supplier_order, product, member, project, expensereport, contract')]
        string $modulepart,
        #[Schema(description: 'Element ID (provide either id or ref)')]
        ?int $id = null,
        #[Schema(description: 'Element reference (provide either id or ref)')]
        ?string $ref = null,
        #[Schema(description: 'Sort field: fullname, relativename, name, date, size')]
        ?string $sortfield = null,
        #[Schema(description: 'Sort order: asc or desc')]
        ?string $sortorder = null
    ): string {
        $ref = ($ref === '' || $ref === 'null') ? null : $ref;
        $sortfield = ($sortfield === '' || $sortfield === 'null') ? null : $sortfield;
        $sortorder = ($sortorder === '' || $sortorder === 'null') ? null : $sortorder;

        $params = ['modulepart' => $modulepart];

        if ($id !== null) {
            $params['id'] = $id;
        }
        if ($ref !== null) {
            $params['ref'] = $ref;
        }
        if ($sortfield !== null) {
            $params['sortfield'] = $sortfield;
        }
        if ($sortorder !== null) {
            $params['sortorder'] = $sortorder;
        }

        try {
            $result = $this->client->get('documents', $params);
            return json_encode([
                'success' => true,
                'modulepart' => $modulepart,
                'documents' => $result,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (\Exception $e) {
            if (strpos($e->getMessage(), '404') !== false) {
                return json_encode([
                    'success' => true,
                    'modulepart' => $modulepart,
                    'documents' => [],
                    'message' => 'No documents found for this element',
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            }
            throw $e;
        }
    }

    #[McpTool(
        name: 'dolibarr_documents_upload',
        description: 'Upload a document to a Dolibarr element (it appears in the element\'s "Attached files" tab). Supports text or base64 encoded files (photos, PDF...). Use English module names: invoice, order, supplier_order, proposal, product, member, project, expensereport, contact, thirdparty. For text files use fileencoding="", for binary files use fileencoding="base64". For a thirdparty, ref is its numeric id (preferred) or its exact name.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false),
    )]
    public function uploadDocument(
        #[Schema(description: 'Module type: invoice, order, supplier_order, proposal, product, member, project, expensereport, contact, thirdparty')]
        string $modulepart,
        #[Schema(description: 'Element reference (e.g., FA2501942 for invoice, PR001 for product). For a thirdparty: its numeric id (preferred) or its exact name.')]
        string $ref,
        #[Schema(description: 'Filename with extension (e.g., document.pdf, image.png)')]
        string $filename,
        #[Schema(description: 'File content (text or base64 encoded)')]
        string $filecontent,
        #[Schema(description: 'Encoding: empty for text, "base64" for binary files')]
        string $fileencoding = '',
        #[Schema(description: 'Subdirectory within the element folder (optional)')]
        string $subdir = '',
        #[Schema(description: 'Overwrite if file exists: 0=no, 1=yes')]
        int $overwriteifexists = 0
    ): string {
        // The core upload endpoint has no thirdparty case when a ref is given
        // ("Modulepart thirdparty not implemented yet", Dolibarr 18 to 22), but
        // it accepts the thirdparty directory as subdir without ref: the files
        // of thirdparty N live in societe/N, its "Attached files" tab.
        if (in_array(strtolower($modulepart), self::THIRDPARTY_MODULEPARTS, true)) {
            $socid = $this->resolveThirdpartyId($ref);
            $modulepart = 'societe';
            $subdir = $socid . ($subdir !== '' ? '/' . trim($subdir, '/') : '');
            $ref = '';
        }

        $data = [
            'filename' => $filename,
            'modulepart' => $modulepart,
            'ref' => $ref,
            'subdir' => $subdir,
            'filecontent' => $filecontent,
            'fileencoding' => $fileencoding,
            'overwriteifexists' => $overwriteifexists,
        ];

        $result = $this->client->post('documents/upload', $data);

        $target = $ref !== '' ? "{$modulepart}/{$ref}" : "{$modulepart}/{$subdir}";

        return json_encode([
            'success' => true,
            'result' => $result,
            'message' => "Document '{$filename}' uploaded to {$target}",
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    #[McpTool(
        name: 'dolibarr_documents_download',
        description: 'Download a document from Dolibarr. IMPORTANT: Use French module names for download: facture (not invoice), commande (not order), propal (not proposal). File path format: {reference}/{filename} e.g., "FA2501942/FA2501942.pdf". save_to_path (write the file to disk instead of returning base64) only works when this server runs on the user\'s own computer (stdio); it is refused when the server is embedded in Dolibarr.',
        annotations: new ToolAnnotations(readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false),
    )]
    public function downloadDocument(
        #[Schema(description: 'Module type: facture, order, propal, product, etc.')]
        string $modulepart,
        #[Schema(description: 'Relative path to file within modulepart (e.g., FA2501942/FA2501942.pdf)')]
        string $original_file,
        #[Schema(description: 'Optional local path to save the file to disk (e.g., /tmp/FA2501942.pdf). Only available when the server runs locally over stdio; refused otherwise. Leave empty to get the content.')]
        ?string $save_to_path = null
    ): string {
        $save_to_path = ($save_to_path === '' || $save_to_path === 'null') ? null : $save_to_path;
        if ($save_to_path !== null && !$this->allowLocalWrites) {
            throw new \InvalidArgumentException('save_to_path is not available on this server (it only works when the MCP server runs locally over stdio). Call again without save_to_path to get the content.');
        }

        $params = [
            'modulepart' => $modulepart,
            'original_file' => $original_file,
        ];

        $result = $this->client->get('documents/download', $params);

        if ($save_to_path !== null) {
            $dir = dirname($save_to_path);
            if (!is_dir($dir)) {
                if (!mkdir($dir, 0755, true)) {
                    throw new \RuntimeException("Cannot create directory: {$dir}");
                }
            }

            $content = is_array($result) && isset($result['content'])
                ? $result['content']
                : (is_string($result) ? $result : json_encode($result));

            $decoded = base64_decode($content, true);
            if ($decoded === false) {
                throw new \RuntimeException("Failed to decode base64 content for: {$original_file}");
            }

            $bytes = file_put_contents($save_to_path, $decoded);
            if ($bytes === false) {
                throw new \RuntimeException("Failed to write file to: {$save_to_path}");
            }

            return json_encode([
                'success' => true,
                'modulepart' => $modulepart,
                'file' => $original_file,
                'saved_to' => $save_to_path,
                'size' => $bytes,
                'message' => "File saved to {$save_to_path} ({$bytes} bytes)",
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return json_encode([
            'success' => true,
            'modulepart' => $modulepart,
            'file' => $original_file,
            'content' => $result,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    #[McpTool(
        name: 'dolibarr_documents_builddoc',
        description: 'Generate/build the PDF of an element. Core types: invoice, order, proposal, contract, shipment. Interventions (intervention/fichinter), supplier orders, supplier proposals, expense reports, projects and tickets need the free emapiext module installed in Dolibarr; this tool uses it automatically when present and says so when absent. File path format: {reference}/{reference}.pdf e.g., "FA2501942/FA2501942.pdf" (for emapiext types the reference finds the object; pass id if you already have it). Generate after validating: a draft gives a PDF with a provisional ref. Available templates depend on Dolibarr config (crabe, sponge, soleil, etc.).',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false),
    )]
    public function buildDocument(
        #[Schema(description: 'Module type: invoice, order, proposal, contract, shipment; with emapiext also intervention, supplier_order, supplier_proposal, expensereport, project, ticket')]
        string $modulepart,
        #[Schema(description: 'File path (e.g., FA2501942/FA2501942.pdf)')]
        string $original_file,
        #[Schema(description: 'PDF template name (e.g., crabe, sponge, soleil). Leave empty for default.')]
        string $doctemplate = '',
        #[Schema(description: 'Language code (e.g., fr_FR, en_US)')]
        string $langcode = 'fr_FR',
        #[Schema(description: 'Object id, optional: only used for types built through emapiext (intervention, ...); otherwise the object is found from the reference in original_file.')]
        int $id = 0
    ): string {
        $alias = strtolower(trim($modulepart));
        if (isset(self::EMAPIEXT_BUILD_ELEMENTS[$alias])) {
            return $this->buildWithEmapiext($alias, $original_file, $doctemplate, $langcode, $id);
        }

        $data = [
            'modulepart' => $modulepart,
            'original_file' => $original_file,
            'doctemplate' => $doctemplate,
            'langcode' => $langcode,
        ];

        $result = $this->client->put('documents/builddoc', $data);

        return json_encode([
            'success' => true,
            'result' => $result,
            'message' => "Document built: {$original_file}",
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    private function buildWithEmapiext(string $alias, string $original_file, string $doctemplate, string $langcode, int $id): string
    {
        [$element, $endpoint] = self::EMAPIEXT_BUILD_ELEMENTS[$alias];
        if (!$this->emapiextCanBuild()) {
            throw new \RuntimeException("Generating the PDF of " . self::EMAPIEXT_LABELS[$element] . " needs the free emapiext module: " . self::EMAPIEXT_URL . ' — or use the Generate button on the card.');
        }
        if ($id <= 0) {
            $ref = trim(explode('/', ltrim(trim($original_file), '/'))[0]);
            $id = $this->resolveIdFromRef($endpoint, $ref);
        }
        $data = ['element' => $element, 'id' => $id];
        if ($doctemplate !== '') {
            $data['model'] = $doctemplate;
        }
        if ($langcode !== '') {
            $data['langcode'] = $langcode;
        }
        $result = $this->client->post('emapiext/documents/build', $data);
        $path = is_array($result) ? (string) ($result['relative_path'] ?? '') : '';

        return json_encode([
            'success' => true,
            'result' => $result,
            'message' => 'Document built with emapiext: ' . ($path !== '' ? $path : "{$element} {$id}"),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    #[McpTool(
        name: 'dolibarr_documents_delete',
        description: 'Delete a document from Dolibarr. Use French module names for delete: facture (not invoice), commande (not order), propal (not proposal). File path format: {reference}/{filename} e.g., "FA2501942/note.txt". Use with caution - deletion is irreversible.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false),
    )]
    public function deleteDocument(
        #[Schema(description: 'Module type: invoice, product, thirdparty, etc.')]
        string $modulepart,
        #[Schema(description: 'Relative path to file within modulepart (e.g., PROD-001/image.jpg)')]
        string $original_file
    ): string {
        $params = [
            'modulepart' => $modulepart,
            'original_file' => $original_file,
        ];

        $this->client->delete('documents', $params);

        return json_encode([
            'success' => true,
            'message' => "Document deleted: {$modulepart}/{$original_file}",
        ], JSON_PRETTY_PRINT);
    }
}
