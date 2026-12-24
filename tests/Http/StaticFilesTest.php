<?php

declare(strict_types=1);

namespace Crab\Tests\Http;

use Crab\Http\Factory;
use Crab\Http\Request;
use Crab\Http\StaticFiles;
use Crab\Routing\Router;
use PHPUnit\Framework\TestCase;

final class StaticFilesTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = (string) realpath(sys_get_temp_dir()) . '/crab-static-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o777, true);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testItServesFilesWithTypeLengthAndCacheHeaders(): void
    {
        file_put_contents($this->directory . '/favicon.svg', '<svg></svg>');
        $static = new StaticFiles($this->directory, new Factory());

        $response = $static->response(new Request('GET', '/favicon.svg'));

        self::assertNotNull($response);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('image/svg+xml', $response->getHeaderLine('Content-Type'));
        self::assertSame('11', $response->getHeaderLine('Content-Length'));
        self::assertSame('public, max-age=3600', $response->getHeaderLine('Cache-Control'));
        self::assertSame('<svg></svg>', (string) $response->getBody());
    }

    public function testItAnswersConditionalRequestsAndHead(): void
    {
        file_put_contents($this->directory . '/app.css', 'body {}');
        $static = new StaticFiles($this->directory, new Factory());
        $request = new Request('GET', '/app.css');
        $first = $static->response($request);

        self::assertNotNull($first);
        self::assertSame(200, $first->getStatusCode());
        self::assertSame(7, strlen((string) $first->getBody()));
        self::assertSame(304, $static->response(new Request('GET', '/app.css', [
            'If-None-Match' => $first->getHeaderLine('ETag'),
        ]))?->getStatusCode());
        self::assertSame(200, $static->response(new Request('HEAD', '/app.css'))?->getStatusCode());
    }

    public function testATagAProxyMadeWeakStillAnswersNotModified(): void
    {
        file_put_contents($this->directory . '/app.css', 'body {}');
        $static = new StaticFiles($this->directory, new Factory());
        $tag = $static->response(new Request('GET', '/app.css'))?->getHeaderLine('ETag');
        $ask = static fn(string $tags): ?int => $static->response(new Request('GET', '/app.css', [
            'If-None-Match' => $tags,
        ]))?->getStatusCode();

        self::assertSame(304, $ask("W/{$tag}"));
        self::assertSame(304, $ask("\"other\", W/{$tag}"));
        self::assertSame(200, $ask('W/"other"'));
    }

    public function testWhatABrowserRefusesWithoutItsTypeHasOne(): void
    {
        $static = new StaticFiles($this->directory, new Factory());
        foreach ([
            'pdf.worker.mjs' => 'text/javascript; charset=utf-8',
            'sqlite.wasm' => 'application/wasm',
            'inter.ttf' => 'font/ttf',
            'inter.otf' => 'font/otf',
        ] as $name => $type) {
            file_put_contents("{$this->directory}/{$name}", 'x');
            self::assertSame($type, $static->response(new Request('GET', "/{$name}"))?->getHeaderLine('Content-Type'));
        }
    }

    public function testItDoesNotEscapeThePublicRoot(): void
    {
        file_put_contents(dirname($this->directory) . '/outside.txt', 'outside');
        file_put_contents($this->directory . '/inside.txt', 'inside');
        $static = new StaticFiles($this->directory, new Factory());

        self::assertNull($static->response(new Request('GET', '/%2e%2e/outside.txt')));
        self::assertNull($static->response(new Request('GET', '/%2e%2e%2Foutside.txt')));
        self::assertSame('inside', (string) $static->response(new Request('GET', '/inside.txt'))?->getBody());
    }

    public function testRouterUsesStaticFilesOnlyAfterRoutesAndReturnsStatic405(): void
    {
        file_put_contents($this->directory . '/app.css', 'body {}');
        file_put_contents($this->directory . '/route.txt', 'file');
        $static = new StaticFiles($this->directory, new Factory());
        $router = new Router(null, null, null, $static);
        $router->get('/route.txt', static fn() => 'route');
        $router->post('/reserved.txt', static fn() => 'reserved');

        self::assertSame('route', (string) $router->handle(new Request('GET', '/route.txt'))->getBody());
        self::assertSame('body {}', (string) $router->handle(new Request('GET', '/app.css'))->getBody());
        self::assertSame(405, $router->handle(new Request('POST', '/app.css'))->getStatusCode());
        self::assertSame('GET, HEAD', $router->handle(new Request('POST', '/app.css'))->getHeaderLine('Allow'));
        self::assertSame(405, $router->handle(new Request('GET', '/reserved.txt'))->getStatusCode());
        self::assertSame('POST', $router->handle(new Request('GET', '/reserved.txt'))->getHeaderLine('Allow'));
    }

    public function testAPartOfAFileIsSentToWhoAsksForIt(): void
    {
        file_put_contents($this->directory . '/film.mp4', '0123456789');
        $static = new StaticFiles($this->directory, new Factory());
        $ask = static function (string $range, array $more = [], string $method = 'GET') use ($static): array {
            $answer = $static->response(new Request($method, '/film.mp4', ['Range' => $range, ...$more]));
            self::assertNotNull($answer);
            self::assertSame('bytes', $answer->getHeaderLine('Accept-Ranges'));
            return [$answer->getStatusCode(), $answer->getHeaderLine('Content-Range'), (string) $answer->getBody()];
        };

        self::assertSame([206, 'bytes 0-1/10', '01'], $ask('bytes=0-1'));
        self::assertSame([206, 'bytes 4-9/10', '456789'], $ask('bytes=4-'));
        self::assertSame([206, 'bytes 8-9/10', '89'], $ask('bytes=-2'));
        self::assertSame([206, 'bytes 0-9/10', '0123456789'], $ask('bytes=0-999'));
        self::assertSame([206, 'bytes 0-9/10', '0123456789'], $ask('bytes=-999'));
        self::assertSame([416, 'bytes */10', ''], $ask('bytes=10-'));
        // What is not understood, is of a file that has changed since, or is several parts, gets the whole.
        foreach (['bytes=5-2', 'bytes=-', 'lines=1-2', 'bytes=0-1,4-5'] as $other) {
            self::assertSame([200, '', '0123456789'], $ask($other));
        }
        self::assertSame(200, $ask('bytes=0-1', ['If-Range' => '"older"'])[0]);
        self::assertSame(200, $ask('bytes=0-1', [], 'HEAD')[0]);
        $file = $static->response(new Request('GET', '/film.mp4'));
        self::assertSame('video/mp4', $file?->getHeaderLine('Content-Type'));
        self::assertSame(206, $ask('bytes=0-1', ['If-Range' => (string) $file?->getHeaderLine('ETag')])[0]);
    }
}
