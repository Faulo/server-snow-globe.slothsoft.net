<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe;

use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\UploadedFile;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Slothsoft\Core\ServerEnvironment;
use Slothsoft\Farah\Kernel;
use Slothsoft\Farah\Module\Module;
use Slothsoft\Farah\RequestStrategy\LookupAssetStrategy;
use Slothsoft\Farah\RequestStrategy\LookupPageStrategy;
use Symfony\Component\Filesystem\Filesystem;

final class BugsTest extends TestCase {

    private const SERVER = 'https://example.test';
    private const META = '{"version":"0.1.0","branch":"develop","build":30,"waiting":true}';
    private const LOG = [
        'timestamp' => '2027-01-02T16:30:45.1234567Z',
        'type' => 'warning',
        'message' => 'Terrain unavailable',
        'stackTrace' => "Load()\nTick()"
    ];
    private string $original;
    private string $root;
    private string $directory;

    protected function setUp(): void {
        Module::clearAllCachedAssets();
        $this->original = ServerEnvironment::getDataDirectory();
        $this->root = sys_get_temp_dir() . '/bugs-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->root);
        ServerEnvironment::setDataDirectory($this->root);
        $this->directory = $this->root . '/' . Module::getConfig('slothsoft.snow-globe.bugs.directory');
    }

    protected function tearDown(): void {
        ServerEnvironment::setDataDirectory($this->original);
        Module::clearAllCachedAssets();
        (new Filesystem())->remove($this->root);
    }

    private function upload(string $bytes, string $metadata = self::META): ServerRequest {
        $file = new UploadedFile(Utils::streamFor($bytes), strlen($bytes), UPLOAD_ERR_OK, '../../client.php', 'image/jpeg');
        return (new ServerRequest('POST', self::SERVER . '/ReportBug'))
            ->withParsedBody(['metadata' => $metadata])
            ->withUploadedFiles(['screenshot' => $file]);
    }

    private function jpeg(): string {
        ob_start();
        imagejpeg(imagecreatetruecolor(30, 60));
        return (string) ob_get_clean();
    }

    public function testReportMetadataSchemaIsAFarahAsset(): void {
        $asset = (new LookupAssetStrategy())->process(new ServerRequest('GET', self::SERVER . '/slothsoft@snow-globe.slothsoft.net/bug-metadata-schema'));
        self::assertSame(200, $asset->getStatusCode());
        self::assertStringStartsWith('application/json', $asset->getHeaderLine('content-type'));
        $schema = json_decode((string) $asset->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['version', 'branch', 'build'], $schema['required']);
        self::assertFalse($schema['additionalProperties']);
    }

    public function testEmptyReportRequestReturnsNoContentAndStoresNothing(): void {
        $response = (new LookupPageStrategy())->process(new ServerRequest('GET', self::SERVER . '/ReportBug'));
        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertSame([], (new BugStore($this->directory))->reports());
    }

    public function testFarahPublishesMetadataAndSeparateJpeg(): void {
        $strategy = new LookupPageStrategy();
        $response = $strategy->process($this->upload($this->jpeg() . 'not-pixels'));
        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        $index = $strategy->process(new ServerRequest('GET', self::SERVER . '/Bugs'));
        self::assertStringStartsWith('application/json', $index->getHeaderLine('content-type'));
        $reports = json_decode((string) $index->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(1, $reports);
        $report = $reports[0];
        self::assertSame(30, $report['metadata']['build']);
        self::assertTrue($report['metadata']['waiting']);
        self::assertSame(json_decode(self::META, true), $report['metadata']);
        $stored = (new BugStore($this->directory))->reports()[0];
        self::assertSame($report['metadata'], $stored['metadata']);
        self::assertArrayNotHasKey('screenshotUrl', $stored);
        self::assertStringStartsWith((string) Kernel::getPublicOrigin() . '/', $report['screenshotUrl']);
        parse_str((string) parse_url($report['screenshotUrl'], PHP_URL_QUERY), $query);
        self::assertSame(['id' => $report['id']], $query);
        $image = (new LookupAssetStrategy())->process((new ServerRequest('GET', $report['screenshotUrl']))->withQueryParams($query));
        self::assertStringStartsWith('image/jpeg', $image->getHeaderLine('content-type'));
        $bytes = (string) $image->getBody();
        self::assertStringNotContainsString('not-pixels', $bytes);
        $size = getimagesizefromstring($bytes);
        self::assertIsArray($size);
        self::assertSame([30, 60], array_slice($size, 0, 2));
    }

    /** @param list<array<string, mixed>> $logs */
    private function withLogs(array $logs): ServerRequest {
        $metadata = json_decode(self::META, true) + ['logs' => $logs];
        return $this->upload($this->jpeg(), json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function testStructuredLogsRoundTripThroughTheIndex(): void {
        $logs = [self::LOG, ['type' => 'exception', 'message' => 'Höhe 🏂'] + self::LOG, ['type' => 'error'] + self::LOG];
        $strategy = new LookupPageStrategy();
        $response = $strategy->process($this->withLogs($logs));
        self::assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        $index = $strategy->process(new ServerRequest('GET', self::SERVER . '/Bugs'));
        $reports = json_decode((string) $index->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($logs, $reports[0]['metadata']['logs']);
    }

    public function testLogBudgetCountsUtf8JsonBytes(): void {
        $entry = ['message' => '雪'] + self::LOG;
        $overhead = strlen(json_encode([$entry], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $entry['message'] .= str_repeat('x', 1048576 - $overhead);
        $strategy = new LookupPageStrategy();
        $over = ['message' => $entry['message'] . 'x'] + $entry;
        self::assertSame(400, $strategy->process($this->withLogs([$over]))->getStatusCode());
        self::assertDirectoryDoesNotExist($this->directory);
        self::assertSame(204, $strategy->process($this->withLogs([$entry]))->getStatusCode());
    }

    public function testLogEntriesAreStrictlyValidated(): void {
        $strategy = new LookupPageStrategy();
        foreach ([['type' => 'log'], ['timestamp' => 'yesterday'], ['extra' => true], ['message' => 42]] as $invalid) {
            self::assertSame(400, $strategy->process($this->withLogs([$invalid + self::LOG]))->getStatusCode());
        }
        self::assertSame(204, $strategy->process($this->withLogs([]))->getStatusCode());
    }

    public function testUnknownMetadataRejectsTheEntireReport(): void {
        $metadata = json_decode(self::META, true) + ['unexpected' => 'extra'];
        $request = $this->upload($this->jpeg(), json_encode($metadata, JSON_THROW_ON_ERROR));
        $response = (new LookupPageStrategy())->process($request);
        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('unexpected', (string) $response->getBody());
        self::assertDirectoryDoesNotExist($this->directory);
    }

    public function testValidationErrorNamesTheFieldAndExpectedType(): void {
        $metadata = ['speed' => 'fast'] + json_decode(self::META, true);
        $request = $this->upload($this->jpeg(), json_encode($metadata, JSON_THROW_ON_ERROR));
        $response = (new LookupPageStrategy())->process($request);
        self::assertSame(400, $response->getStatusCode());
        $message = (string) $response->getBody();
        self::assertStringContainsString('/speed', $message);
        self::assertStringContainsString('number', $message);
    }

    public function testInvalidRequestsDoNotPublish(): void {
        $strategy = new LookupPageStrategy();
        $image = new ServerRequest('GET', self::SERVER . '/BugScreenshot');
        self::assertSame(400, $strategy->process($this->upload($this->jpeg())->withUploadedFiles([]))->getStatusCode());
        self::assertSame(400, $strategy->process($this->upload($this->jpeg())->withParsedBody(null))->getStatusCode());
        self::assertSame(400, $strategy->process($this->upload('fake'))->getStatusCode());
        self::assertSame(400, $strategy->process($this->upload($this->jpeg(), '{'))->getStatusCode());
        self::assertSame(400, $strategy->process($this->upload($this->jpeg(), '{}'))->getStatusCode());
        foreach (['{"build":-1}', '{"waiting":1}', '{"branch":"other"}', '{"version":"  "}'] as $invalid) {
            $data = json_decode($invalid, true) + json_decode(self::META, true);
            self::assertSame(400, $strategy->process($this->upload($this->jpeg(), json_encode($data, JSON_THROW_ON_ERROR)))->getStatusCode(), $invalid);
        }
        self::assertSame(400, $strategy->process($this->upload(str_repeat('x', 4194305)))->getStatusCode());
        self::assertSame(400, $strategy->process($image->withQueryParams(['id' => '../file']))->getStatusCode());
        self::assertSame(404, $strategy->process($image->withQueryParams(['id' => str_repeat('a', 32)]))->getStatusCode());
        self::assertSame([], (new BugStore($this->directory))->reports());
    }

    public function testReportsInReverseOrder(): void {
        $store = new BugStore($this->directory);
        $save = fn() => $store->save(['build' => 30], $this->upload($this->jpeg())->getUploadedFiles()['screenshot']);
        $first = $save();
        $second = $save();
        self::assertSame([$second, $first], $store->reports());
    }
}
