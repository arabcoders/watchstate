<?php

declare(strict_types=1);

namespace Tests\Backends\MediaBrowser;

use App\Backends\Common\Cache;
use App\Backends\Common\Context;
use App\Backends\Jellyfin\Action\GetSessions;
use App\Libs\Config;
use App\Libs\ConfigFile;
use App\Libs\Container;
use App\Libs\Database\PDO\PDOAdapter;
use App\Libs\Entity\StateEntity;
use App\Libs\Entity\StateInterface;
use App\Libs\Extends\HttpClient;
use App\Libs\Extends\LogMessageProcessor;
use App\Libs\Extends\MockHttpClient;
use App\Libs\TestCase;
use App\Libs\Uri;
use App\Libs\UserContext;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\HttpClient\Response\MockResponse;

abstract class MediaBrowserTestCase extends TestCase
{
    protected ?TestHandler $handler = null;
    protected ?Logger $logger = null;

    private array $fixtures = [];

    protected function setUp(): void
    {
        parent::setUp();

        new ReflectionProperty(GetSessions::class, 'sessionsCache')->setValue(null, []);

        $this->handler = new TestHandler();
        $this->logger = new Logger('test', [$this->handler], [new LogMessageProcessor()]);

        Container::reinitialize();
        Container::add(StateInterface::class, fn() => new StateEntity([]));
        Container::add(LoggerInterface::class, fn() => $this->logger);
    }

    protected function makeContext(string $clientName, array $opts = []): Context
    {
        $cache = new Cache($this->logger, new Psr16Cache(new ArrayAdapter()));
        $db = $this->createDb($this->logger);

        $userContext = new UserContext(
            name: $clientName,
            config: new ConfigFile(
                file: __DIR__ . '/../../Fixtures/test_servers.yaml',
                autoSave: false,
                autoCreate: false,
            ),
            mapper: $this->createMapper($cache, $db),
            cache: $cache->getInterface(),
            db: $db,
        );

        return new Context(
            clientName: $clientName,
            backendName: $clientName,
            backendUrl: new Uri('http://mediabrowser.test'),
            cache: $cache,
            userContext: $userContext,
            logger: $this->logger,
            backendId: 'backend-1',
            backendToken: 'token-1',
            backendUser: 'user-1',
            backendHeaders: [
                'Accept' => 'application/json',
                'Authorization' => 'MediaBrowser Token="token-1", UserId="user-1"',
            ],
            trace: true === ($opts['trace'] ?? false),
            options: $opts,
        );
    }

    protected function fixture(string $key): array
    {
        if (empty($this->fixtures)) {
            $this->fixtures = json_decode(
                json: (string) file_get_contents(__DIR__ . '/../../Fixtures/mediabrowser_data.json'),
                associative: true,
            );
        }

        return $this->fixtures[$key] ?? [];
    }

    /**
     * @param class-string<GetSessions> $sessions
     * @return array<string,mixed>
     */
    protected function stoppedRewatch(Context $context, string $sessions, int $threshold = 3600): array
    {
        Config::save('progress.threshold', $threshold);
        Config::save('progress.minThreshold', 180);
        Config::save('progress.minimum', 60_000);

        Container::add($sessions, fn() => new $sessions(
            $this->makeHttpClient($this->makeResponse([])),
            $this->logger,
            $context->userContext->cache,
        ));

        $item = $this->fixture('metadata');
        $item['UserData']['Played'] = true;
        $item['UserData']['LastPlayedDate'] = '2026-12-22T14:58:39+11:00';
        $item['UserData']['PlaybackPositionTicks'] = 6_784_150_000;
        return $item;
    }

    protected function makeHttpClient(MockResponse ...$responses): HttpClient
    {
        return new HttpClient(new MockHttpClient($responses));
    }

    protected function makeResponse(array|string $body, int $status = 200, array $headers = []): MockResponse
    {
        $payload = is_array($body) ? json_encode($body) : $body;

        return new MockResponse($payload, [
            'http_code' => $status,
            'response_headers' => $headers,
        ]);
    }

    private function createMapper(Cache $cache, PDOAdapter $db): \App\Libs\Mappers\Import\DirectMapper
    {
        return new \App\Libs\Mappers\Import\DirectMapper(
            logger: $this->logger,
            db: $db,
            cache: $cache->getInterface(),
        );
    }
}
