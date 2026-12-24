<?php

declare(strict_types=1);

namespace Crab\Http;

use Crab\Contracts\Http\Factory as FactoryContract;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Serves files below an application's public directory.
 *
 * This is a fallback for requests that did not match an application route;
 * it is deliberately not a route itself. A missing file returns null so the
 * router can produce its normal 404 or 405 response.
 */
final readonly class StaticFiles
{
    /** @var array<string, string> */
    private const TYPES = [
        'avif' => 'image/avif',
        'css' => 'text/css; charset=utf-8',
        'gif' => 'image/gif',
        'html' => 'text/html; charset=utf-8',
        'ico' => 'image/x-icon',
        'jpeg' => 'image/jpeg',
        'jpg' => 'image/jpeg',
        'js' => 'text/javascript; charset=utf-8',
        'json' => 'application/json',
        'map' => 'application/json',
        'mjs' => 'text/javascript; charset=utf-8',
        'mp3' => 'audio/mpeg',
        'mp4' => 'video/mp4',
        'otf' => 'font/otf',
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'svg' => 'image/svg+xml',
        'ttf' => 'font/ttf',
        'txt' => 'text/plain; charset=utf-8',
        'wasm' => 'application/wasm',
        'webm' => 'video/webm',
        'webmanifest' => 'application/manifest+json',
        'webp' => 'image/webp',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'xml' => 'application/xml',
    ];

    public function __construct(
        private string $root,
        private FactoryContract $factory,
    ) {}

    /**
     * Returns a static response when the request names a readable file, or
     * null when the public directory has no such file.
     */
    public function response(ServerRequestInterface $request): ?ResponseInterface
    {
        $file = $this->file($request);
        if ($file === null) {
            return null;
        }
        if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return ErrorResponse::make($request, 405, headers: ['Allow' => 'GET, HEAD']);
        }
        $modified = filemtime($file);
        $size = filesize($file);
        if ($modified === false || $size === false) {
            return null;
        }
        $etag = '"' . $modified . '-' . $size . '"';
        $headers = [
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'public, max-age=3600',
            'Content-Type' => self::type($file),
            'ETag' => $etag,
            'Last-Modified' => gmdate('D, d M Y H:i:s', $modified) . ' GMT',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if ($this->notModified($request, $etag, $modified)) {
            return new Response(304, $headers);
        }
        $part = $this->part($request, $etag, $size);
        if ($part === false) {
            return new Response(416, [...$headers, 'Content-Range' => "bytes */{$size}"]);
        }
        if ($part === null) {
            return new Response(
                200,
                ['Content-Length' => (string) $size, ...$headers],
                $this->factory->createStreamFromFile($file),
            );
        }
        [$first, $last] = $part;
        $opened = @fopen($file, 'rb');
        if ($opened === false) {
            return null;
        }
        return new Response(
            206,
            [
                'Content-Length' => (string) ($last - $first + 1),
                'Content-Range' => "bytes {$first}-{$last}/{$size}",
                ...$headers,
            ],
            new StreamSlice($opened, $first, $last - $first + 1),
        );
    }

    private function file(ServerRequestInterface $request): ?string
    {
        $path = $request->getUri()->getPath();
        if ($path === '' || $path[0] !== '/') {
            return null;
        }
        $path = rawurldecode($path);
        if (str_contains($path, "\0") || str_contains($path, '\\')) {
            return null;
        }
        $segments = explode('/', ltrim($path, '/'));
        if ($segments === [] || in_array('', $segments, true)) {
            return null;
        }
        foreach ($segments as $segment) {
            if ($segment === '.' || $segment === '..') {
                return null;
            }
        }
        $root = realpath($this->root);
        if ($root === false || !is_dir($root)) {
            return null;
        }
        $candidate = $root . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);
        $file = realpath($candidate);
        if ($file === false || !is_file($file) || !is_readable($file)) {
            return null;
        }
        $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        return str_starts_with($file, $prefix) ? $file : null;
    }

    /**
     * The part of the file that is asked for, as a player of video does: some browsers play none that is only sent
     * whole. Several parts at once are answered with the whole file, which RFC 9110 allows.
     *
     * @return array{int, int}|false|null The first and the last byte, null for the whole, false for one it has not.
     */
    private function part(ServerRequestInterface $request, string $etag, int $size): array|false|null
    {
        $if = trim($request->getHeaderLine('If-Range'));
        if (
            preg_match('/^bytes=(\d{0,18})-(\d{0,18})$/D', trim($request->getHeaderLine('Range')), $asked) !== 1
            || $asked[1] === '' && $asked[2] === ''
            || $if !== '' && $if !== $etag
            || $request->getMethod() !== 'GET'
        ) {
            return null;
        }
        [, $from, $to] = $asked;
        // "-500" is the last 500 bytes.
        $first = $from === '' ? max(0, $size - (int) $to) : (int) $from;
        $last = $from === '' || $to === '' ? $size - 1 : min((int) $to, $size - 1);
        if ($from !== '' && $to !== '' && (int) $to < (int) $from) {
            return null;
        }
        return $first > $last ? false : [$first, $last];
    }

    private function notModified(ServerRequestInterface $request, string $etag, int $modified): bool
    {
        $matches = trim($request->getHeaderLine('If-None-Match'));
        if ($matches !== '') {
            foreach (explode(',', $matches) as $match) {
                // Compared weakly, as RFC 9110 has it here: a proxy that compresses the file, such as Cloudflare,
                // gives the browser our tag as a weak one, W/"...".
                $match = trim($match);
                if ($match === '*' || $match === $etag || $match === 'W/' . $etag) {
                    return true;
                }
            }
            return false;
        }
        $since = $request->getHeaderLine('If-Modified-Since');
        if ($since === '') {
            return false;
        }
        $timestamp = strtotime($since);
        return $timestamp !== false && $timestamp >= $modified;
    }

    private static function type(string $file): string
    {
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        return self::TYPES[$extension] ?? 'application/octet-stream';
    }
}
