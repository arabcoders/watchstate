<?php

declare(strict_types=1);

namespace App\Libs;

use App\Libs\Enums\Http\Status;
use finfo;
use League\Route\Http\Exception\BadRequestException;
use League\Route\Http\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface as iResponse;
use Psr\Http\Message\ServerRequestInterface as iRequest;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use SplFileInfo;
use Throwable;

final class ServeStatic implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    private ?finfo $mimeType = null;

    private const string FINGERPRINTED_ASSET = '#^/assets/(?:(?:[^/]+\.)?[A-Za-z0-9_-]{8}\.(?:css|js)|fonts/[A-Za-z0-9_-]{32,}\.woff2)$#D';

    private const array CONTENT_TYPE = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'html' => 'text/html; charset=utf-8',
        'woff2' => 'font/woff2',
        'ico' => 'image/x-icon',
        'json' => 'application/json; charset=utf-8',
        'md' => 'text/markdown; charset=utf-8',
    ];

    /**
     * @var list<array{match:string,path:string,regex?:bool,static?:bool,immutable?:bool}>
     */
    private const array FILES = [
        [
            'match' => '/API.md',
            'path' => __DIR__ . '/../../API.md',
        ],
        [
            'match' => '/README.md',
            'path' => __DIR__ . '/../../README.md',
        ],
        [
            'match' => '/NEWS.md',
            'path' => __DIR__ . '/../../NEWS.md',
        ],
        [
            'match' => '/FAQ.md',
            'path' => __DIR__ . '/../../FAQ.md',
        ],
        [
            'match' => '/guides/API.md',
            'path' => __DIR__ . '/../../API.md',
        ],
        [
            'match' => '/guides/README.md',
            'path' => __DIR__ . '/../../README.md',
        ],
        [
            'match' => '/guides/NEWS.md',
            'path' => __DIR__ . '/../../NEWS.md',
        ],
        [
            'match' => '/guides/FAQ.md',
            'path' => __DIR__ . '/../../FAQ.md',
        ],
        [
            'match' => '/guides/openapi/plex.json',
            'path' => __DIR__ . '/../Backends/Plex/plex-openapi-stable.json',
        ],
        [
            'match' => '/guides/openapi/jellyfin.json',
            'path' => __DIR__ . '/../Backends/Jellyfin/jellyfin-openapi-stable.json',
        ],
        [
            'match' => '/guides/openapi/emby.json',
            'path' => __DIR__ . '/../Backends/Emby/emby-openapi-stable.json',
        ],
        [
            'match' => '#^/apple-touch-icon\.[a-f0-9]{12}\.png$#',
            'path' => '/images/logo.png',
            'regex' => true,
            'static' => true,
            'immutable' => true,
        ],
    ];

    private const array MD_IMAGES = [
        '/screenshots' => __DIR__ . '/../../screenshots',
        '/guides' => __DIR__ . '/../../guides',
    ];

    public function __construct(
        private ?string $staticPath = null,
    ) {
        if (null === $this->staticPath) {
            $this->staticPath = Config::get('webui.path', __DIR__ . '/../../public/exported');
        }
    }

    /**
     * Serve Static Resources.
     *
     * @param iRequest $request the request object
     *
     * @return iResponse the response object
     * @throws BadRequestException if incorrect path was given.
     * @throws NotFoundException if file was not found.
     */
    public function serve(iRequest $request): iResponse
    {
        if (false === in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            throw new BadRequestException(
                message: r("Method '{method}' is not allowed.", ['method' => $request->getMethod()]),
                code: Status::METHOD_NOT_ALLOWED->value,
            );
        }

        // -- as we alter the static path for .md files, we need to keep the original path
        // -- do not mutate the original path. as it may be used in other requests.
        $staticPath = $this->staticPath;
        $requestPath = $request->getUri()->getPath();

        foreach (self::FILES as $file) {
            $matches = ag($file, 'regex', false) ? 1 === preg_match($file['match'], $requestPath) : $file['match'] === $requestPath;
            if (false === $matches) {
                continue;
            }

            $filePath = $file['static'] ?? false ? fix_path($staticPath . $file['path']) : $file['path'];

            return $this->serveFile($request, new SplFileInfo($filePath), immutable: $file['immutable'] ?? false);
        }

        // -- check if the request path is in the MD_IMAGES array
        foreach (self::MD_IMAGES as $key => $value) {
            if (!str_starts_with($requestPath, $key)) {
                continue;
            }

            $staticPath = realpath($value);
            $requestPath = after($requestPath, $key);
            if (empty($requestPath)) {
                $requestPath = '/';
            }
            break;
        }

        if (false === ($realBasePath = realpath($staticPath))) {
            throw new BadRequestException(
                message: r("The static path '{path}' doesn't exists.", ['path' => $staticPath]),
                code: Status::SERVICE_UNAVAILABLE->value,
            );
        }

        $filePath = fix_path($staticPath . $requestPath);
        if (is_dir($filePath)) {
            $filePath .= '/index.html';
        }

        if (!file_exists($filePath)) {
            $this->logger?->debug("File '{file}' is not found.", ['file' => $filePath]);
            if (true === str_starts_with($request->getUri()->getPath(), '/assets/')) {
                return api_error(
                    r("404: Path '{file}' is not found.", ['file' => $requestPath]),
                    Status::NOT_FOUND,
                    headers: ['Cache-Control' => 'no-store'],
                );
            }

            $checkIndex = fix_path($staticPath . $this->deepIndexLookup($staticPath, $requestPath));
            if (false === file_exists($checkIndex) || false === is_file($checkIndex)) {
                throw new NotFoundException(r("Path '{file}' is not found.", [
                    'file' => $requestPath,
                ]), code: Status::NOT_FOUND->value);
            }
            $filePath = $checkIndex;
        }

        $filePath = realpath($filePath);
        if (false === $filePath || false === str_starts_with($filePath, $realBasePath)) {
            throw new BadRequestException(
                message: r("Request '{file}' is invalid.", ['file' => $requestPath]),
                code: Status::BAD_REQUEST->value,
            );
        }

        $response = $this->serveFile($request, new SplFileInfo($filePath));
        if ('/assets/builds/latest.json' === $request->getUri()->getPath()) {
            return $response->withHeader('X-No-AccessLog', '1');
        }

        return $response;
    }

    private function serveFile(iRequest $request, SplFileInfo $file, bool $immutable = false): iResponse
    {
        $cacheControl = match (true) {
            'html' === strtolower($file->getExtension()) => 'no-store',
            $immutable, 1 === preg_match(self::FINGERPRINTED_ASSET, $request->getUri()->getPath()) => 'public, max-age=31536000, immutable',
            default => 'public, max-age=0, must-revalidate',
        };

        $ifModifiedSince = $request->getHeaderLine('if-modified-since');

        if (!empty($ifModifiedSince) && false !== $file->getMTime()) {
            try {
                $ifModifiedSince = make_date($ifModifiedSince)->getTimestamp();
                if ($ifModifiedSince >= $file->getMTime()) {
                    return api_response(Status::NOT_MODIFIED, headers: [
                        'Cache-Control' => $cacheControl,
                        'Last-Modified' => gmdate('D, d M Y H:i:s T', $file->getMTime()),
                    ]);
                }
            } catch (Throwable) {
            }
        }

        $headers = [
            'Date' => gmdate('D, d M Y H:i:s T'),
            'Content-Length' => $file->getSize(),
            'Last-Modified' => gmdate('D, d M Y H:i:s T', $file->getMTime()),
            'Content-Type' => $this->getMimeType($file),
            'Cache-Control' => $cacheControl,
        ];

        $stream = 'GET' === $request->getMethod() ? Stream::make($file->getRealPath()) : null;

        return api_response(Status::OK, body: $stream, headers: $headers);
    }

    /**
     * Get the content type of the file.
     *
     * @param SplFileInfo $file the file object
     *
     * @return string
     */
    private function getMimeType(SplFileInfo $file): string
    {
        if (array_key_exists($file->getExtension(), self::CONTENT_TYPE)) {
            return self::CONTENT_TYPE[$file->getExtension()];
        }

        if (null === $this->mimeType) {
            $this->mimeType = new finfo(FILEINFO_MIME_TYPE);
        }

        $mime = $this->mimeType->file($file->getRealPath());

        return false === $mime ? 'application/octet-stream' : $mime;
    }

    private function deepIndexLookup(string $base, string $path): string
    {
        // -- paths may look like /parent/id/child, do a deep lookup for index.html at each level
        // return the first index.html found
        $path = fix_path($path);
        if ('/' === $path || empty($path)) {
            return $path;
        }

        $paths = explode('/', $path);
        $count = count($paths);
        $index = $count - 1;

        if ($index < 2) {
            return $path;
        }

        for ($i = $index; $i > 0; $i--) {
            $check = implode('/', array_slice($paths, 0, $i)) . '/index.html';
            if (file_exists($base . $check)) {
                return $check;
            }
        }

        return $path;
    }
}
