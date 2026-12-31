<?php

declare(strict_types=1);

namespace Tests\Backends\MediaBrowser;

use App\Backends\Common\Context;
use App\Backends\Emby\Action\GetMetaData as EmbyGetMetaData;
use App\Backends\Jellyfin\Action\GetMetaData as JellyfinGetMetaData;
use App\Libs\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

class GetMetaDataTest extends MediaBrowserTestCase
{
    /** Verify that each user's playback position survives cache reuse. */
    #[DataProvider('provideBackends')]
    public function test_metadata_cache(string $clientName, string $actionClass): void
    {
        $item = $this->fixture('metadata');
        $unplayed = $item;
        $unplayed['UserData']['PlaybackPositionTicks'] = 0;
        $http = $this->makeHttpClient($this->makeResponse($item), $this->makeResponse($unplayed));
        $action = new $actionClass($http, $this->logger, new Psr16Cache(new ArrayAdapter()));
        $first = $this->makeContext($clientName);
        $second = new Context(...array_replace(get_object_vars($first), ['backendUser' => 'user-2']));

        foreach ([[$first, $item], [$second, $unplayed]] as [$context, $expected]) {
            $result = $action($context, 'item-1', [Options::IS_GENERIC => true]);
            $cached = $action($context, 'item-1');

            $this->assertTrue($result->isSuccessful());
            $this->assertFalse($result->extra['cached']);
            $this->assertSame($expected, $result->response);
            $this->assertTrue($cached->extra['cached']);
            $this->assertSame($expected, $cached->response);
        }
    }

    /** @return array<array{string,class-string<JellyfinGetMetaData>}> */
    public static function provideBackends(): array
    {
        return [
            ['Jellyfin', JellyfinGetMetaData::class],
            ['Emby',     EmbyGetMetaData::class],
        ];
    }
}
