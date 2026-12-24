<?php

declare(strict_types=1);

namespace Tests\Backends\Emby;

use App\Backends\Emby\Action\GetMetaData;
use App\Backends\Emby\Action\GetSessions;
use App\Backends\Emby\Action\ParseWebhook;
use App\Backends\Emby\EmbyClient;
use App\Backends\Emby\EmbyGuid;
use App\Libs\Container;
use App\Libs\Entity\StateEntity;
use App\Libs\Entity\StateInterface as iState;
use App\Libs\Options;
use App\Listeners\ProcessProgressEvent;
use App\Listeners\ProcessPushEvent;
use App\Model\Events\EventsRepository;
use App\Model\Events\EventsTable;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Backends\MediaBrowser\MediaBrowserTestCase;

class RewatchTest extends MediaBrowserTestCase
{
    /**
     * @param array<string> $expectedEvents
     * @param array<string,bool> $itemFields
     */
    #[TestWith([678415, 3600, [ProcessProgressEvent::NAME], 678415], 'stopped')]
    #[TestWith([643624, 3600, [], 643624], 'repeated_stop')]
    #[TestWith([678415, 0, [ProcessPushEvent::NAME], 0], 'disabled')]
    #[TestWith([60000, 3600, [ProcessPushEvent::NAME], 60000], 'at_minimum')]
    #[TestWith([643624, 3600, [ProcessPushEvent::NAME], 643624, 60], 'recent')]
    #[TestWith([678415, 3600, [ProcessProgressEvent::NAME], 678415, 86400, ['Played' => true]], 'explicit_played')]
    #[TestWith([643624, 3600, [], 643624, 86400, ['Played' => true]], 'explicit_played_repeated_stop')]
    #[TestWith([60000, 3600, [ProcessPushEvent::NAME], 60000, 86400, ['Played' => true]], 'explicit_played_at_minimum')]
    #[TestWith([643624, 3600, [ProcessPushEvent::NAME], 643624, 60, ['Played' => true]], 'explicit_played_recent')]
    #[TestWith([5400000, 3600, [ProcessPushEvent::NAME], 0, 86400, [], true], 'completed')]
    #[TestWith([5400000, 0, [ProcessPushEvent::NAME], 0, 86400, [], true], 'completed_disabled')]
    #[TestWith([5400000, 3600, [ProcessPushEvent::NAME], 0, 86400, ['Played' => true], true], 'explicit_played_completed')]
    #[TestWith([678415, 3600, [ProcessPushEvent::NAME], 678415, 86400, [], false, false], 'unplayed_on_backend')]
    public function test_stop(
        int $position,
        int $threshold,
        array $expectedEvents,
        int $expectedProgress,
        int $age = 86400,
        array $itemFields = [],
        bool $isCompleted = false,
        bool $isPlayed = true,
    ): void {
        $this->initTempApp();
        $context = $this->makeContext(EmbyClient::CLIENT_NAME);
        $user = $context->userContext;
        $events = new EventsRepository($user->db->getDBLayer());
        Container::add(EventsRepository::class, $events);
        $item = $this->stoppedRewatch($context, GetSessions::class, $threshold);
        $item['UserData']['Played'] = $isPlayed;
        $item['UserData']['PlaybackPositionTicks'] = $position * 10_000;
        Container::add(GetMetaData::class, fn() => new GetMetaData(
            $this->makeHttpClient($this->makeResponse($item)),
            $this->logger,
            $user->cache,
        ));

        // -- Emby 4.11 does not include Item.Played in playback events, and keeps the position on completed ones.
        $body = $this->fixture('webhook_emby');
        unset($body['Item']['Played']);
        $body['Item'] = [...$body['Item'], ...$itemFields];
        $body['Event'] = 'playback.stop';
        $body['PlaybackInfo'] = [
            'PlayedToCompletion' => $isCompleted,
            'PositionTicks' => $position * 10_000,
        ];

        $request = new ServerRequest('POST', $context->backendUrl)->withParsedBody($body);
        $guid = new EmbyGuid($this->logger)->withContext($context);
        $result = new ParseWebhook($this->logger)($context, $guid, $request);
        self::assertTrue($result->isSuccessful(), $result->error?->format() ?? '');
        $report = $result->response;
        self::assertInstanceOf(iState::class, $report);

        $original = StateEntity::fromArray($report->getAll());
        $original->watched = 1;
        $original->updated = time() - $age;
        $original->setExtra([]);
        $original->setMeta(iState::COLUMN_WATCHED, '1');
        $original->setMeta(iState::COLUMN_META_DATA_PROGRESS, '643624');
        $original->setMeta(iState::COLUMN_META_DATA_ADDED_AT, (string) make_date($body['Item']['DateCreated'])->getTimestamp());
        $original->setMeta(iState::COLUMN_META_DATA_PLAYED_AT, (string) $original->updated);
        $user->db->insert($original);
        $user->mapper->loadData();

        $user->mapper->add($report, [
            Options::AFTER => make_date(time() - 30),
            Options::STATE_UPDATE_EVENT => static fn(iState $state) => queue_push($state, userContext: $user),
        ])->commit();

        $stored = $user->db->get($original);
        self::assertNotNull($stored);
        self::assertSame($isPlayed, $stored->isWatched());
        if (true === $isPlayed) {
            self::assertSame($original->updated, $stored->updated);
        }
        self::assertSame($expectedProgress, $stored->getPlayProgress());
        self::assertSame($expectedEvents, array_column($events->findAll(), EventsTable::COLUMN_EVENT));
    }
}
