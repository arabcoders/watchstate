<?php

declare(strict_types=1);

namespace Tests\Backends\Jellyfin;

use App\Backends\Jellyfin\Action\GetMetaData;
use App\Backends\Jellyfin\Action\GetSessions;
use App\Backends\Jellyfin\Action\ParseWebhook;
use App\Backends\Jellyfin\JellyfinClient;
use App\Backends\Jellyfin\JellyfinGuid;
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
    /** @param array<string> $expectedEvents */
    #[TestWith(['PlaybackProgress', 678415, 3600, [ProcessProgressEvent::NAME]], 'progress')]
    #[TestWith(['PlaybackFinished', 678415, 3600, [ProcessProgressEvent::NAME]], 'stopped')]
    #[TestWith(['PlaybackFinished', 643624, 3600, []], 'repeated_stop')]
    #[TestWith(['PlaybackFinished', 0, 3600, [ProcessPushEvent::NAME]], 'completed')]
    #[TestWith(['PlaybackFinished', 678415, 0, [ProcessPushEvent::NAME]], 'disabled')]
    #[TestWith(['PlaybackFinished', 60000, 3600, [ProcessPushEvent::NAME]], 'at_minimum')]
    #[TestWith(['TogglePlayed', 643624, 3600, [ProcessPushEvent::NAME]], 'manual')]
    #[TestWith(['PlaybackFinished', 643624, 3600, [ProcessPushEvent::NAME], 60], 'recent')]
    public function test_rewatch_save(
        string $reason,
        int $position,
        int $threshold,
        array $expectedEvents,
        int $age = 86400,
    ): void {
        $this->initTempApp();
        $context = $this->makeContext(JellyfinClient::CLIENT_NAME);
        $user = $context->userContext;
        $events = new EventsRepository($user->db->getDBLayer());
        Container::add(EventsRepository::class, $events);
        $item = $this->stoppedRewatch($context, GetSessions::class, $threshold);
        $item['UserData']['PlaybackPositionTicks'] = $position * 10_000;
        Container::add(GetMetaData::class, fn() => new GetMetaData(
            $this->makeHttpClient($this->makeResponse($item)),
            $this->logger,
            $user->cache,
        ));

        $body = $this->fixture('webhook_jellyfin');
        $body['NotificationType'] = 'UserDataSaved';
        $body['SaveReason'] = $reason;
        $body['PlaybackPositionTicks'] = $item['UserData']['PlaybackPositionTicks'];
        $request = new ServerRequest('POST', $context->backendUrl)->withParsedBody($body);
        $guid = new JellyfinGuid($this->logger)->withContext($context);
        $result = new ParseWebhook($user->cache)($context, $guid, $request);
        self::assertTrue($result->isSuccessful(), $result->error?->format() ?? '');
        $report = $result->response;
        self::assertInstanceOf(iState::class, $report);

        $original = StateEntity::fromArray($report->getAll());
        $original->watched = 1;
        $original->updated = time() - $age;
        $original->setExtra([]);
        $original->setMeta(iState::COLUMN_META_DATA_PROGRESS, '643624');
        $original->setMeta(iState::COLUMN_META_DATA_PLAYED_AT, (string) $original->updated);
        $user->db->insert($original);
        $user->mapper->loadData();

        $user->mapper->add($report, [
            Options::STATE_UPDATE_EVENT => static fn(iState $state) => queue_push($state, userContext: $user),
        ])->commit();

        $stored = $user->db->get($original);
        self::assertNotNull($stored);
        self::assertTrue($stored->isWatched());
        self::assertSame($original->updated, $stored->updated);
        self::assertSame(0 === $threshold ? 0 : $position, $stored->getPlayProgress());
        self::assertSame($expectedEvents, array_column($events->findAll(), EventsTable::COLUMN_EVENT));
    }
}
