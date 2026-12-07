<?php

declare(strict_types=1);

namespace DolibarrMcp\Tests\Tools;

use DolibarrMcp\Client\DolibarrClient;
use DolibarrMcp\Tools\DocumentTools;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DocumentToolsTest extends TestCase
{
    private DolibarrClient&MockObject $client;
    private DocumentTools $tools;

    protected function setUp(): void
    {
        $this->client = $this->createMock(DolibarrClient::class);
        $this->tools = new DocumentTools($this->client);
    }

    public function testListDocumentsCallsCorrectEndpoint(): void
    {
        $this->client->expects($this->once())
            ->method('get')
            ->with('documents', ['modulepart' => 'invoice', 'id' => 42])
            ->willReturn([['name' => 'FA001.pdf']]);

        $result = json_decode($this->tools->listDocuments('invoice', 42), true);
        $this->assertTrue($result['success']);
        $this->assertCount(1, $result['documents']);
    }

    public function testListDocumentsHandles404(): void
    {
        $this->client->expects($this->once())
            ->method('get')
            ->willThrowException(new \RuntimeException('Dolibarr API error (404): Not found'));

        $result = json_decode($this->tools->listDocuments('invoice', 999), true);
        $this->assertTrue($result['success']);
        $this->assertEmpty($result['documents']);
    }

    public function testUploadDocumentPostsData(): void
    {
        $this->client->expects($this->once())
            ->method('post')
            ->with('documents/upload', $this->callback(fn($data) =>
                $data['filename'] === 'test.txt' &&
                $data['modulepart'] === 'invoice' &&
                $data['ref'] === 'FA001'
            ))
            ->willReturn('OK');

        $result = json_decode($this->tools->uploadDocument('invoice', 'FA001', 'test.txt', 'hello'), true);
        $this->assertTrue($result['success']);
    }

    public function testUploadToThirdpartyById(): void
    {
        // "Modulepart thirdparty not implemented yet": the core only accepts the
        // thirdparty directory as subdir, without ref
        $this->client->expects($this->once())->method('get')
            ->with('thirdparties/10011')->willReturn(['id' => '10011', 'name' => 'X']);
        $this->client->expects($this->once())->method('post')
            ->with('documents/upload', $this->callback(fn($d) =>
                $d['modulepart'] === 'societe' && $d['ref'] === '' && $d['subdir'] === '10011'
                && $d['filename'] === 'photo.jpg' && $d['fileencoding'] === 'base64'))
            ->willReturn('photo.jpg');

        $result = json_decode($this->tools->uploadDocument('thirdparty', '10011', 'photo.jpg', 'aGk=', 'base64'), true);
        $this->assertTrue($result['success']);
        $this->assertStringContainsString('societe/10011', $result['message']);
    }

    public function testUploadToThirdpartyByExactNameKeepsSubdir(): void
    {
        $this->client->expects($this->once())->method('get')
            ->with('thirdparties', ['sqlfilters' => "(t.nom:=:'Vivatherm srl')", 'limit' => 5])
            ->willReturn([['id' => '42', 'name' => 'Vivatherm srl']]);
        $this->client->expects($this->once())->method('post')
            ->with('documents/upload', $this->callback(fn($d) =>
                $d['modulepart'] === 'societe' && $d['ref'] === '' && $d['subdir'] === '42/chantier'));

        $this->tools->uploadDocument('societe', 'Vivatherm srl', 'a.jpg', 'aGk=', 'base64', '/chantier/');
    }

    public function testUploadToThirdpartyRefusesAmbiguousName(): void
    {
        $this->client->method('get')->willReturn([['id' => '1'], ['id' => '2']]);
        $this->client->expects($this->never())->method('post');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ids 1, 2');

        $this->tools->uploadDocument('thirdparty', 'Dupont', 'a.jpg', 'aGk=', 'base64');
    }

    public function testUploadToThirdpartyUnknownName(): void
    {
        $this->client->method('get')->willThrowException(new \RuntimeException('Dolibarr API error (404): Not found'));
        $this->client->expects($this->never())->method('post');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No thirdparty named');

        $this->tools->uploadDocument('thirdparty', 'Inconnu', 'a.jpg', 'aGk=', 'base64');
    }

    public function testUploadToThirdpartyNameWithQuoteAsksForId(): void
    {
        $this->client->expects($this->never())->method('get');
        $this->expectException(\InvalidArgumentException::class);

        $this->tools->uploadDocument('thirdparty', "L'Atelier", 'a.jpg', 'aGk=', 'base64');
    }

    public function testDownloadDocumentCallsCorrectEndpoint(): void
    {
        $this->client->expects($this->once())
            ->method('get')
            ->with('documents/download', [
                'modulepart' => 'facture',
                'original_file' => 'FA001/FA001.pdf',
            ])
            ->willReturn(['content' => 'base64data']);

        $result = json_decode($this->tools->downloadDocument('facture', 'FA001/FA001.pdf'), true);
        $this->assertTrue($result['success']);
    }

    public function testDownloadDocumentSavesToDisk(): void
    {
        $tmpFile = sys_get_temp_dir() . '/dolibarr_test_' . uniqid() . '.pdf';

        $this->client->expects($this->once())
            ->method('get')
            ->with('documents/download', [
                'modulepart' => 'facture',
                'original_file' => 'FA001/FA001.pdf',
            ])
            ->willReturn(['content' => base64_encode('fake pdf content')]);

        $result = json_decode((new DocumentTools($this->client, true))->downloadDocument('facture', 'FA001/FA001.pdf', $tmpFile), true);

        $this->assertTrue($result['success']);
        $this->assertSame($tmpFile, $result['saved_to']);
        $this->assertSame(16, $result['size']);
        $this->assertArrayNotHasKey('content', $result);
        $this->assertFileExists($tmpFile);
        $this->assertSame('fake pdf content', file_get_contents($tmpFile));

        unlink($tmpFile);
    }

    public function testDownloadDocumentSavesToDiskCreatesDirectory(): void
    {
        $tmpDir = sys_get_temp_dir() . '/dolibarr_test_' . uniqid();
        $tmpFile = $tmpDir . '/subdir/FA001.pdf';

        $this->client->expects($this->once())
            ->method('get')
            ->willReturn(['content' => base64_encode('test')]);

        $result = json_decode((new DocumentTools($this->client, true))->downloadDocument('facture', 'FA001/FA001.pdf', $tmpFile), true);

        $this->assertTrue($result['success']);
        $this->assertFileExists($tmpFile);

        unlink($tmpFile);
        rmdir($tmpDir . '/subdir');
        rmdir($tmpDir);
    }

    public function testDownloadDocumentWithoutSaveToPathReturnsBase64(): void
    {
        $this->client->expects($this->once())
            ->method('get')
            ->willReturn(['content' => 'base64data']);

        $result = json_decode($this->tools->downloadDocument('facture', 'FA001/FA001.pdf'), true);

        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('content', $result);
        $this->assertArrayNotHasKey('saved_to', $result);
    }

    public function testDownloadDocumentSaveToPathStringContent(): void
    {
        $tmpFile = sys_get_temp_dir() . '/dolibarr_test_' . uniqid() . '.txt';

        $this->client->expects($this->once())
            ->method('get')
            ->willReturn(base64_encode('hello world'));

        $result = json_decode((new DocumentTools($this->client, true))->downloadDocument('facture', 'FA001/note.txt', $tmpFile), true);

        $this->assertTrue($result['success']);
        $this->assertSame('hello world', file_get_contents($tmpFile));

        unlink($tmpFile);
    }

    public function testBuildDocumentPutsData(): void
    {
        $this->client->expects($this->once())
            ->method('put')
            ->with('documents/builddoc', $this->callback(fn($data) =>
                $data['modulepart'] === 'invoice' &&
                $data['doctemplate'] === 'crabe'
            ))
            ->willReturn('OK');

        $result = json_decode($this->tools->buildDocument('invoice', 'FA001/FA001.pdf', 'crabe'), true);
        $this->assertTrue($result['success']);
    }

    public function testDeleteDocumentCallsCorrectEndpoint(): void
    {
        $this->client->expects($this->once())
            ->method('delete')
            ->with('documents', [
                'modulepart' => 'facture',
                'original_file' => 'FA001/note.txt',
            ]);

        $result = json_decode($this->tools->deleteDocument('facture', 'FA001/note.txt'), true);
        $this->assertTrue($result['success']);
    }

    private const EMAPIEXT_STATUS = [
        'module' => 'emapiext',
        'version' => '1.0.0',
        'endpoints' => [
            ['key' => 'timespent.list', 'active' => true],
            ['key' => 'documents.build', 'active' => true],
        ],
    ];

    public function testBuildInterventionWithEmapiextResolvesRef(): void
    {
        $this->client->expects($this->exactly(2))
            ->method('get')
            ->willReturnCallback(function (string $endpoint, array $params = []) {
                if ($endpoint === 'emapiext/status') {
                    return self::EMAPIEXT_STATUS;
                }
                $this->assertSame('interventions', $endpoint);
                $this->assertSame("(t.ref:=:'FI2612-0003')", $params['sqlfilters']);
                return [['id' => '7', 'ref' => 'FI2612-0003']];
            });
        $this->client->expects($this->never())->method('put');
        $this->client->expects($this->once())
            ->method('post')
            ->with('emapiext/documents/build', ['element' => 'intervention', 'id' => 7, 'model' => 'soleil', 'langcode' => 'fr_FR'])
            ->willReturn(['element' => 'intervention', 'id' => 7, 'relative_path' => 'FI2612-0003/FI2612-0003.pdf']);

        $result = json_decode($this->tools->buildDocument('intervention', 'FI2612-0003/FI2612-0003.pdf', 'soleil'), true);
        $this->assertTrue($result['success']);
        $this->assertStringContainsString('FI2612-0003/FI2612-0003.pdf', $result['message']);
    }

    /**
     * @dataProvider interventionAliases
     */
    public function testInterventionAliasesUseEmapiextWithGivenId(string $alias): void
    {
        $this->client->expects($this->once())
            ->method('get')
            ->with('emapiext/status')
            ->willReturn(self::EMAPIEXT_STATUS);
        $this->client->expects($this->once())
            ->method('post')
            ->with('emapiext/documents/build', $this->callback(fn($d) => $d['element'] === 'intervention' && $d['id'] === 12 && !isset($d['model'])))
            ->willReturn(['relative_path' => 'FI1/FI1.pdf']);

        $result = json_decode($this->tools->buildDocument($alias, 'FI1/FI1.pdf', '', 'fr_FR', 12), true);
        $this->assertTrue($result['success']);
    }

    public static function interventionAliases(): array
    {
        return [['intervention'], ['interventions'], ['fichinter'], ['Ficheinter']];
    }

    public function testBuildInterventionWithoutEmapiextExplainsAndNeverCallsCore(): void
    {
        $this->client->expects($this->once())
            ->method('get')
            ->with('emapiext/status')
            ->willThrowException(new \RuntimeException('Dolibarr API error (404): Not Found'));
        $this->client->expects($this->never())->method('put');
        $this->client->expects($this->never())->method('post');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Generating the PDF of an intervention needs the free emapiext module: https://github.com/momodemo333/emapiext/releases/latest');
        $this->tools->buildDocument('intervention', 'FI1/FI1.pdf');
    }

    public function testBuildInterventionWhenEmapiextBuildEndpointDisabled(): void
    {
        $status = self::EMAPIEXT_STATUS;
        $status['endpoints'][1]['active'] = false;
        $this->client->method('get')->willReturn($status);
        $this->client->expects($this->never())->method('post');

        $this->expectExceptionMessage('needs the free emapiext module');
        $this->tools->buildDocument('fichinter', 'FI1/FI1.pdf', '', 'fr_FR', 3);
    }

    public function testEmapiextStatusFetchedOncePerRequest(): void
    {
        $this->client->expects($this->once())->method('get')->with('emapiext/status')->willReturn(self::EMAPIEXT_STATUS);
        $this->client->expects($this->exactly(2))->method('post')->willReturn(['relative_path' => 'x']);

        $this->tools->buildDocument('intervention', 'FI1/FI1.pdf', '', 'fr_FR', 1);
        $this->tools->buildDocument('intervention', 'FI2/FI2.pdf', '', 'fr_FR', 2);
    }

    public function testBuildInterventionUnknownRefRefused(): void
    {
        $this->client->method('get')->willReturnCallback(fn(string $e) => $e === 'emapiext/status'
            ? self::EMAPIEXT_STATUS
            : throw new \RuntimeException('Dolibarr API error (404): No intervention found'));
        $this->client->expects($this->never())->method('post');

        $this->expectExceptionMessage("No object with ref 'FI-NOPE' in interventions");
        $this->tools->buildDocument('intervention', 'FI-NOPE/FI-NOPE.pdf');
    }

    public function testBuildInterventionAmbiguousRefRefused(): void
    {
        $this->client->method('get')->willReturnCallback(fn(string $e) => $e === 'emapiext/status'
            ? self::EMAPIEXT_STATUS
            : [['id' => 4], ['id' => 9]]);
        $this->client->expects($this->never())->method('post');

        $this->expectExceptionMessage('ids 4, 9');
        $this->tools->buildDocument('intervention', 'FI1/FI1.pdf');
    }

    public function testBuildInterventionRefWithQuoteRefused(): void
    {
        $this->client->method('get')->willReturn(self::EMAPIEXT_STATUS);
        $this->client->expects($this->never())->method('post');

        $this->expectException(\InvalidArgumentException::class);
        $this->tools->buildDocument('intervention', "FI'1/x.pdf");
    }

    public function testEmapiextStatusServerErrorIsNotMistakenForAbsence(): void
    {
        $this->client->method('get')->willThrowException(new \RuntimeException('Dolibarr API error (401): Unauthorized'));

        $this->expectExceptionMessage('(401)');
        $this->tools->buildDocument('intervention', 'FI1/FI1.pdf', '', 'fr_FR', 1);
    }

    public function testSupplierOrderGoesThroughEmapiext(): void
    {
        $this->client->method('get')->willReturn(self::EMAPIEXT_STATUS);
        $this->client->expects($this->once())
            ->method('post')
            ->with('emapiext/documents/build', $this->callback(fn($d) => $d['element'] === 'supplier_order' && $d['id'] === 5))
            ->willReturn([]);

        $this->tools->buildDocument('supplier_order', 'CF1/CF1.pdf', '', 'fr_FR', 5);
    }

    public function testInvoiceBuilddocStillUsesCoreAndNeverAsksEmapiext(): void
    {
        $this->client->expects($this->never())->method('get');
        $this->client->expects($this->never())->method('post');
        $this->client->expects($this->once())
            ->method('put')
            ->with('documents/builddoc', ['modulepart' => 'invoice', 'original_file' => 'FA1/FA1.pdf', 'doctemplate' => '', 'langcode' => 'fr_FR'])
            ->willReturn(['filename' => 'FA1.pdf']);

        $result = json_decode($this->tools->buildDocument('invoice', 'FA1/FA1.pdf'), true);
        $this->assertTrue($result['success']);
    }

    public function testSaveToPathRefusedByDefault(): void
    {
        $target = sys_get_temp_dir() . '/mcp-a01-' . bin2hex(random_bytes(4)) . '/x.php';
        $this->client->expects($this->never())->method('get');

        try {
            $this->tools->downloadDocument('facture', 'FA1/x.txt', $target);
            $this->fail('save_to_path must be refused when local writes are off');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('save_to_path is not available', $e->getMessage());
        }
        $this->assertFileDoesNotExist($target);
        $this->assertDirectoryDoesNotExist(dirname($target));
    }

    public function testDownloadWithoutSaveToPathStillWorksByDefault(): void
    {
        $this->client->method('get')->willReturn(['content' => base64_encode('hi')]);
        $result = json_decode($this->tools->downloadDocument('facture', 'FA1/x.txt'), true);
        $this->assertTrue($result['success']);
    }

    public function testSaveToPathAllowedWhenHostEnablesLocalWrites(): void
    {
        $tools = new DocumentTools($this->client, true);
        $dir = sys_get_temp_dir() . '/mcp-a01-' . bin2hex(random_bytes(4));
        $this->client->method('get')->willReturn(['content' => base64_encode('PDF')]);

        $result = json_decode($tools->downloadDocument('facture', 'FA1/FA1.pdf', $dir . '/FA1.pdf'), true);
        $this->assertSame(3, $result['size']);
        $this->assertSame('PDF', file_get_contents($dir . '/FA1.pdf'));
        unlink($dir . '/FA1.pdf');
        rmdir($dir);
    }

    public function testContainerBuiltForHttpHostsRefusesLocalWrites(): void
    {
        $container = \DolibarrMcp\Bootstrap::createContainer(new \DolibarrMcp\Config\ConnectionConfig('https://erp.example/api/index.php/', 'k'));
        $tools = $container->get(DocumentTools::class);
        $this->expectException(\InvalidArgumentException::class);
        $tools->downloadDocument('facture', 'FA1/x', '/tmp/should-not-exist-' . bin2hex(random_bytes(4)));
    }
}
