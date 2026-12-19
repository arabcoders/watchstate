<?php
/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace Tests\Libs;

use App\Libs\Config;
use App\Libs\Enums\Http\Status;
use App\Libs\ServeStatic;
use App\Libs\TestCase;
use Nyholm\Psr7\ServerRequest;

class ServeStaticTest extends TestCase
{
    private ?ServeStatic $server = null;
    private string $dataPath = __DIR__ . '/../Fixtures/static_data';

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = new ServeStatic(realpath($this->dataPath));
    }

    private function createRequest(string $method, string $uri, array $headers = []): ServerRequest
    {
        return new ServerRequest($method, $uri, $headers);
    }

    public function test_error_responses()
    {
        $this->checkException(
            closure: fn() => $this->server->serve($this->createRequest('GET', '/nonexistent')),
            reason: 'If file does not exist, A NotFoundException should be thrown.',
            exception: \League\Route\Http\Exception\NotFoundException::class,
            exceptionMessage: 'not found',
            exceptionCode: Status::NOT_FOUND->value,
        );

        $this->checkException(
            closure: function () {
                Config::save('webui.path', '/nonexistent');
                return new ServeStatic()->serve($this->createRequest('GET', '/nonexistent'));
            },
            reason: 'If file does not exist, A NotFoundException should be thrown.',
            exception: \League\Route\Http\Exception\BadRequestException::class,
            exceptionMessage: 'The static path',
            exceptionCode: Status::SERVICE_UNAVAILABLE->value,
        );

        $this->checkException(
            closure: fn() => $this->server->serve($this->createRequest('PUT', '/nonexistent.md')),
            reason: 'Non-idempotent methods should not be allowed on static files.',
            exception: \League\Route\Http\Exception\BadRequestException::class,
            exceptionMessage: 'is not allowed',
        );

        // -- Check for LFI vulnerability.
        $this->checkException(
            closure: fn() => $this->server->serve($this->createRequest('GET', '/../../../composer.json')),
            reason: 'Should not allow serving files outside the static directory.',
            exception: \League\Route\Http\Exception\BadRequestException::class,
            exceptionMessage: 'is invalid.',
            exceptionCode: Status::BAD_REQUEST->value,
        );

        $this->checkException(
            closure: fn() => new ServeStatic()->serve($this->createRequest('GET', '/guides/../README.md')),
            reason: 'Guide routes should not break out of the guides directory.',
            exception: \League\Route\Http\Exception\BadRequestException::class,
            exceptionMessage: 'is invalid.',
            exceptionCode: Status::BAD_REQUEST->value,
        );

        $this->checkException(
            closure: fn() => new ServeStatic()->serve($this->createRequest('GET', '/screenshots/../README.md')),
            reason: 'Screenshot routes should not break out of the screenshots directory.',
            exception: \League\Route\Http\Exception\BadRequestException::class,
            exceptionMessage: 'is invalid.',
            exceptionCode: Status::BAD_REQUEST->value,
        );

        $this->checkException(
            closure: fn() => new ServeStatic()->serve($this->createRequest('GET', '/guides/openapi/../../../README.md')),
            reason: 'OpenAPI guide routes should not resolve outside the explicit spec aliases.',
            exception: \League\Route\Http\Exception\NotFoundException::class,
            exceptionMessage: 'not found',
            exceptionCode: Status::NOT_FOUND->value,
        );

        // -- Check for invalid root static path.
        $this->checkException(
            closure: fn() => new ServeStatic('/nonexistent')->serve($this->createRequest('GET', '/test.html')),
            reason: 'Should throw exception if the static path does not exist.',
            exception: \League\Route\Http\Exception\BadRequestException::class,
            exceptionMessage: 'The static path',
            exceptionCode: Status::SERVICE_UNAVAILABLE->value,
        );

        $this->checkException(
            closure: fn() => $this->server->serve($this->createRequest('GET', '/test2/foo/bar')),
            reason: 'If file does not exist, A NotFoundException should be thrown.',
            exception: \League\Route\Http\Exception\NotFoundException::class,
            exceptionMessage: 'not found',
            exceptionCode: Status::NOT_FOUND->value,
        );

        $this->checkException(
            closure: fn() => $this->server->serve($this->createRequest('GET', '/')),
            reason: 'If file does not exist, A NotFoundException should be thrown.',
            exception: \League\Route\Http\Exception\NotFoundException::class,
            exceptionMessage: 'not found',
            exceptionCode: Status::NOT_FOUND->value,
        );
    }

    public function test_responses()
    {
        $response = $this->server->serve($this->createRequest('GET', '/test.html'));
        $this->assertEquals(Status::OK->value, $response->getStatusCode());
        $this->assertEquals('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertEquals(file_get_contents($this->dataPath . '/test.html'), (string) $response->getBody());
        $this->assertSame(filesize($this->dataPath . '/test.html'), $response->getBody()->getSize());

        $response = new ServeStatic()->serve($this->createRequest('GET', '/guides/identities.md'));
        $this->assertEquals(Status::OK->value, $response->getStatusCode());
        $this->assertEquals('text/markdown; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertEquals(file_get_contents(__DIR__ . '/../../guides/identities.md'), (string) $response->getBody());

        $response = new ServeStatic()->serve($this->createRequest('GET', '/guides/openapi/plex.json'));
        $this->assertEquals(Status::OK->value, $response->getStatusCode());
        $this->assertEquals('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertEquals(
            file_get_contents(__DIR__ . '/../../src/Backends/Plex/plex-openapi-stable.json'),
            (string) $response->getBody(),
        );

        $response = new ServeStatic()->serve($this->createRequest('HEAD', '/guides/openapi/jellyfin.json'));
        $this->assertEquals(Status::OK->value, $response->getStatusCode());
        $this->assertEquals('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('', (string) $response->getBody());

        // -- test screenshots serving, as screenshots path is not in public directory and not subject
        // -- to same path restrictions as other files.
        $response = $this->server->serve($this->createRequest('GET', '/screenshots/index.jpg'));
        $this->assertEquals(Status::OK->value, $response->getStatusCode());
        $this->assertEquals('image/jpeg', $response->getHeaderLine('Content-Type'));
        $this->assertEquals(
            file_get_contents(__DIR__ . '/../../screenshots/index.jpg'),
            (string) $response->getBody(),
        );

        // -- There are similar rules for .md files test them.
        $response = $this->server->serve($this->createRequest('GET', '/README.md'));
        $this->assertEquals(Status::OK->value, $response->getStatusCode());
        $this->assertEquals('text/markdown; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertEquals(file_get_contents(__DIR__ . '/../../README.md'), (string) $response->getBody());

        // -- Check directory serving.
        $response = $this->server->serve($this->createRequest('GET', '/test'));
        $this->assertEquals(Status::OK->value, $response->getStatusCode());
        $this->assertEquals('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertEquals(
            file_get_contents(__DIR__ . '/../Fixtures/static_data/test/index.html'),
            (string) $response->getBody(),
        );

        $response = $this->server->serve($this->createRequest('GET', '/test.html', [
            'if-modified-since' => gmdate('D, d M Y H:i:s T', filemtime($this->dataPath . '/test.html')),
        ]));

        $this->assertEquals(Status::NOT_MODIFIED->value, $response->getStatusCode());
        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));

        // -- check for deep index lookup.
        $response = $this->server->serve($this->createRequest('GET', '/test/view/action/1'));
        $this->assertEquals(Status::OK->value, $response->getStatusCode());
        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $this->assertEquals('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertEquals(
            file_get_contents(__DIR__ . '/../Fixtures/static_data/test/index.html'),
            (string) $response->getBody(),
        );

        $response = $this->server->serve($this->createRequest('GET', '/test/view/1'));
        $this->assertEquals(Status::OK->value, $response->getStatusCode());

        $response = $this->server->serve($this->createRequest('GET', '/test.html', [
            'if-modified-since' => '$$ INVALID DATA',
        ]));

        $this->assertEquals(
            Status::OK->value,
            $response->getStatusCode(),
            'If the date is invalid, the file should be served as normal.',
        );
    }

    public function test_favicon()
    {
        $response = $this->server->serve($this->createRequest('GET', '/favicon.ico'));

        $this->assertEquals(Status::OK->value, $response->getStatusCode());
        $this->assertEquals('image/x-icon', $response->getHeaderLine('Content-Type'));
        $this->assertEquals("icon content\n", (string) $response->getBody());
    }

    public function test_apple_icon_rewrite()
    {
        $response = $this->server->serve($this->createRequest('GET', '/apple-touch-icon.deadbeef1234.png'));

        $this->assertEquals(Status::OK->value, $response->getStatusCode());
        $this->assertEquals("logo content\n", (string) $response->getBody());
        $this->assertSame('public, max-age=31536000, immutable', $response->getHeaderLine('Cache-Control'));
    }

    public function test_html_cache(): void
    {
        foreach (['GET', 'HEAD'] as $method) {
            $response = $this->server->serve($this->createRequest($method, '/test.html'));

            $this->assertSame(Status::OK->value, $response->getStatusCode());
            $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        }
    }

    public function test_asset_cache(): void
    {
        $this->initTempDir();
        $server = new ServeStatic(self::$tmpPath);
        mkdir(self::$tmpPath . '/assets/builds', 0o755, true);
        mkdir(self::$tmpPath . '/assets/fonts');

        foreach ([
            '/assets/CCY7lA2m.js' => 'public, max-age=31536000, immutable',
            '/assets/entry.CCY7lA2m.css' => 'public, max-age=31536000, immutable',
            '/assets/fonts/' . str_repeat('a', 32) . '.woff2' => 'public, max-age=31536000, immutable',
            '/assets/builds/latest.json' => 'public, max-age=0, must-revalidate',
        ] as $path => $cacheControl) {
            file_put_contents(self::$tmpPath . $path, 'fixture');
            $response = $server->serve($this->createRequest('GET', $path));

            $this->assertSame(Status::OK->value, $response->getStatusCode(), $path);
            $this->assertSame($cacheControl, $response->getHeaderLine('Cache-Control'), $path);
            $this->assertSame('/assets/builds/latest.json' === $path, $response->hasHeader('X-No-AccessLog'), $path);
        }

        $response = $server->serve($this->createRequest('GET', '/assets/builds/latest.json?t=123'));
        $this->assertSame('1', $response->getHeaderLine('X-No-AccessLog'));

        file_put_contents(self::$tmpPath . '/assets/index.html', '<html>fallback</html>');
        $response = $server->serve($this->createRequest('GET', '/assets/Missing1.js'));

        $this->assertSame(Status::NOT_FOUND->value, $response->getStatusCode());
        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
    }
}
