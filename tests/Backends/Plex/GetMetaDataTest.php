<?php

declare(strict_types=1);

namespace Tests\Backends\Plex;

use App\Backends\Common\Context;
use App\Backends\Plex\Action\GetMetaData;
use App\Libs\Options;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

class GetMetaDataTest extends PlexTestCase
{
    /** Verify that each user's playback position survives cache reuse. */
    public function test_metadata_cache(): void
    {
        $item = ['MediaContainer' => ['Metadata' => [['ratingKey' => '1', 'viewOffset' => 90000]]]];
        $unplayed = ['MediaContainer' => ['Metadata' => [['ratingKey' => '1']]]];
        $http = $this->makeHttpClient($this->makeResponse($item), $this->makeResponse($unplayed));
        $action = new GetMetaData($http, $this->logger, new Psr16Cache(new ArrayAdapter()));
        $context = $this->makeContext();

        foreach ([1 => $item, 2 => $unplayed] as $user => $expected) {
            $target = new Context(...array_replace(get_object_vars($context), ['backendUser' => $user]));
            $result = $action($target, '1', [Options::IS_GENERIC => true]);
            $cached = $action($target, '1');

            $this->assertTrue($result->isSuccessful());
            $this->assertFalse($result->extra['cached']);
            $this->assertSame($expected, $result->response);
            $this->assertTrue($cached->extra['cached']);
            $this->assertSame($expected, $cached->response);
        }
    }

    /** Plex connections can omit the backend user ID. */
    public function test_missing_user_id(): void
    {
        $first = $this->makeContext();
        $second = new Context(...array_replace(get_object_vars($first), [
            'userContext' => $this->createUserContext('other'),
        ]));

        $this->assertNotSame($first->getMetadataCacheKey('1'), $second->getMetadataCacheKey('1'));
    }

    /** A failed metadata request returns an error. */
    public function test_metadata_error(): void
    {
        $response = $this->makeResponse(['error' => 'nope'], 500);
        $http = $this->makeHttpClient($response);
        $cache = new Psr16Cache(new ArrayAdapter());
        $context = $this->makeContext();

        $action = new GetMetaData($http, $this->logger, $cache);
        $result = $action($context, '1');

        $this->assertFalse($result->isSuccessful());
        $this->assertNotNull($result->error);
    }
}
