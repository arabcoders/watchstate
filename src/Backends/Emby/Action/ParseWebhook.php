<?php

declare(strict_types=1);

namespace App\Backends\Emby\Action;

use App\Backends\Common\CommonTrait;
use App\Backends\Common\Context;
use App\Backends\Common\Error;
use App\Backends\Common\GuidInterface as iGuid;
use App\Backends\Common\Levels;
use App\Backends\Common\Response;
use App\Backends\Emby\EmbyActionTrait;
use App\Backends\Emby\EmbyClient;
use App\Libs\Config;
use App\Libs\Entity\StateInterface as iState;
use App\Libs\Enums\Http\Status;
use App\Libs\Exceptions\Backends\InvalidArgumentException;
use App\Libs\Options;
use Psr\Http\Message\ServerRequestInterface as iRequest;
use Psr\Log\LoggerInterface as iLogger;
use Throwable;

/**
 * Class ParseWebhook
 *
 * This class is responsible for parsing a webhook payload from Emby backend.
 */
final class ParseWebhook
{
    use CommonTrait;
    use EmbyActionTrait;

    /**
     * @var string $action Action name
     */
    protected string $action = 'emby.parseWebhook';

    /**
     * @var array<string> Supported entity types.
     */
    protected const array WEBHOOK_ALLOWED_TYPES = [
        EmbyClient::TYPE_MOVIE,
        EmbyClient::TYPE_EPISODE,
    ];

    /**
     * @var array<string> Supported webhook events.
     */
    protected const array WEBHOOK_ALLOWED_EVENTS = [
        'item.markplayed',
        'item.markunplayed',
        'playback.scrobble',
        'playback.pause',
        'playback.unpause',
        'playback.start',
        'playback.stop',
        'library.new',
    ];

    /**
     * @var array<string> Events that should be marked as tainted.
     */
    protected const array WEBHOOK_TAINTED_EVENTS = [
        'playback.pause',
        'playback.unpause',
        'playback.start',
        'library.new',
    ];

    /**
     * @var array<string> Generic events that may not contain user id.
     */
    public const array WEBHOOK_GENERIC_EVENTS = ['library.new', 'system.notificationtest'];

    /**
     * @var array<string> Events that should be accepted and ignored.
     */
    public const array WEBHOOK_NOOP_EVENTS = ['system.notificationtest'];

    public function __construct(
        private iLogger $logger,
    ) {}

    /**
     * Wrap the parser in try response block.
     *
     * @param Context $context The context object.
     * @param iGuid $guid The guid object.
     * @param iRequest $request The request object.
     * @param array $opts Optional options.
     *
     * @return Response The response object.
     */
    public function __invoke(Context $context, iGuid $guid, iRequest $request, array $opts = []): Response
    {
        return $this->tryResponse(
            context: $context,
            fn: fn() => $this->parse($context, $guid, $request, $opts),
            action: $this->action,
        );
    }

    /**
     * Parse the Emby webhook payload.
     *
     * @param Context $context The context object.
     * @param iGuid $guid The guid object.
     * @param iRequest $request The request object.
     * @param array $opts Optional options.
     *
     * @return Response The response object.
     */
    private function parse(Context $context, iGuid $guid, iRequest $request, array $opts = []): Response
    {
        $logContext = [
            'action' => $this->action,
            'identity' => [
                'client' => $context->clientName,
                'backend' => $context->backendName,
                'user' => $context->userContext->name,
            ],
        ];

        if (null === ($json = $request->getParsedBody())) {
            return new Response(status: false, extra: [
                'http_code' => Status::BAD_REQUEST->value,
                'message' => r(
                    text: "Ignoring '{identity.user}@{identity.backend}' request. Invalid request, no payload.",
                    context: $logContext,
                ),
            ]);
        }

        $event = ag($json, 'Event', 'unknown');
        $type = ag($json, 'Item.Type', 'not_found');
        $id = ag($json, 'Item.Id');

        if (null === $type || false === in_array($type, self::WEBHOOK_ALLOWED_TYPES, true)) {
            return new Response(status: false, extra: [
                'http_code' => Status::OK->value,
                'message' => r(
                    text: "{identity.user}@{identity.backend}: Webhook content type '{type}' is not supported.",
                    context: [...$logContext, 'type' => $type],
                ),
            ]);
        }

        if (null === $event || false === in_array($event, self::WEBHOOK_ALLOWED_EVENTS, true)) {
            return new Response(status: false, extra: [
                'http_code' => Status::OK->value,
                'message' => r(
                    text: "{identity.user}@{identity.backend}: Webhook event type '{event}' is not supported.",
                    context: [...$logContext, 'event' => $event],
                ),
            ]);
        }

        if (null === $id) {
            return new Response(status: false, extra: [
                'http_code' => Status::BAD_REQUEST->value,
                'message' => r('{identity.user}@{identity.backend}: No item id was found in body.', $logContext),
            ]);
        }

        try {
            $obj = $this->getItemDetails(context: $context, id: $id, opts: [
                Options::LOG_CONTEXT => ['request' => $json],
                ...$opts,
            ]);

            $isRewatch = false;
            $isCompleted = false;

            if ('item.markplayed' === $event || 'playback.scrobble' === $event) {
                $isPlayed = 1;
                $lastPlayedAt = time();
            } elseif ('item.markunplayed' === $event) {
                $isPlayed = 0;
                $lastPlayedAt = make_date(ag($json, 'Item.DateCreated'))->getTimestamp();
            } else {
                $isPlayed = (int) (bool) ag(
                    $json,
                    [
                        'Item.Played',
                        'Item.PlayedToCompletion',
                        'PlaybackInfo.PlayedToCompletion',
                    ],
                    false,
                );

                if ('playback.stop' === $event) {
                    $isCompleted =
                        1 === $isPlayed && true === (bool) ag($json, ['Item.PlayedToCompletion', 'PlaybackInfo.PlayedToCompletion'], false);

                    // -- Emby keeps a watched item as played when a rewatch is stopped early, but the event may not say so.
                    $isRewatch = false === $isCompleted && (1 === $isPlayed || true === (bool) ag($obj, 'UserData.Played', false));

                    $isPlayed = true === $isRewatch ? 1 : $isPlayed;
                }

                $lastPlayedAt = 0 === $isPlayed ? make_date(ag($json, 'Item.DateCreated'))->getTimestamp() : time();
            }

            $logContext = [
                ...$logContext,
                'item' => [
                    'id' => ag($obj, 'Id'),
                    'type' => ag($obj, 'Type'),
                    'title' => match (ag($obj, 'Type')) {
                        EmbyClient::TYPE_MOVIE => r('{title} ({year})', [
                            'title' => ag($obj, ['Name', 'OriginalTitle'], '??'),
                            'year' => ag($obj, 'ProductionYear', '0000'),
                        ]),
                        EmbyClient::TYPE_EPISODE => trim(
                            r('{title} - ({season}x{episode})', [
                                'title' => ag($obj, 'SeriesName', '??'),
                                'season' => str_pad((string) ag($obj, 'ParentIndexNumber', 0), 2, '0', STR_PAD_LEFT),
                                'episode' => str_pad((string) ag($obj, 'IndexNumber', 0), 3, '0', STR_PAD_LEFT),
                            ]),
                        ),
                        default => throw new InvalidArgumentException(
                            r('[{client}: {backend}] Unexpected Content type [{type}] was received.', [
                                'client' => $context->clientName,
                                'backend' => $context->backendName,
                                'type' => $type,
                            ]),
                        ),
                    },
                    'year' => ag($obj, 'ProductionYear'),
                ],
            ];

            $fields = [
                iState::COLUMN_GUIDS => $guid->get(guids: ag($json, 'Item.ProviderIds', []), context: $logContext),
                iState::COLUMN_META_DATA => [
                    $context->backendName => [
                        iState::COLUMN_GUIDS => $guid->parse(
                            guids: ag($json, 'Item.ProviderIds', []),
                            context: $logContext,
                        ),
                    ],
                ],
                iState::COLUMN_EXTRA => [
                    $context->backendName => [
                        iState::COLUMN_EXTRA_EVENT => $event,
                        iState::COLUMN_EXTRA_DATE => make_date('now'),
                    ],
                ],
            ];

            if (false === in_array($event, self::WEBHOOK_TAINTED_EVENTS, true)) {
                $fields = array_replace_recursive($fields, [
                    iState::COLUMN_WATCHED => $isPlayed,
                    iState::COLUMN_UPDATED => $lastPlayedAt,
                    iState::COLUMN_META_DATA => [
                        $context->backendName => [
                            iState::COLUMN_WATCHED => (string) $isPlayed,
                            iState::COLUMN_META_DATA_PLAYED_AT => (string) $lastPlayedAt,
                        ],
                    ],
                ]);
            }

            if (null !== ($path = ag($json, 'Item.Path'))) {
                $fields[iState::COLUMN_META_DATA][$context->backendName][iState::COLUMN_META_PATH] = $path;
            }

            $allowUpdate = (int) Config::get('progress.threshold', 0);
            $progCheck = $allowUpdate || 0 === $isPlayed;

            $progress = null;
            if ($progCheck && null !== ($progress = ag($json, 'PlaybackInfo.PositionTicks', null))) {
                // -- Emby reports the last position on completed items, there is nothing left to resume.
                $progress = true === $isCompleted ? 0 : $progress;
                $fields[iState::COLUMN_META_DATA][$context->backendName][iState::COLUMN_META_DATA_PROGRESS] = (string) floor(
                    $progress / 1_00_00,
                ); // -- Convert to milliseconds.
            }

            $entity = $this->createEntity(
                context: $context,
                guid: $guid,
                item: $obj,
                opts: ['override' => $fields],
            )->setIsTainted(isTainted: true === in_array($event, self::WEBHOOK_TAINTED_EVENTS, true));

            if (true === $isRewatch) {
                $entity = $entity->setContext(Options::PROGRESS_SAVE, true);
            }

            if (
                1 === $isPlayed
                && null !== $progress
                && true === in_array(
                    $event,
                    [
                        'playback.pause',
                        'playback.unpause',
                        'playback.start',
                    ],
                    true,
                )
            ) {
                $entity = $entity->setContext(Options::REPLAY_PROGRESS, true);
            }

            if (false === $entity->hasGuids() && false === $entity->hasRelativeGuid()) {
                return new Response(
                    status: false,
                    error: new Error(
                        message: "Ignoring '{identity.user}@{identity.backend}' - '{title}' webhook event. No valid/supported external ids.",
                        context: [
                            'title' => $entity->getName(),
                            ...$logContext,
                            'context' => [
                                'attributes' => $request->getAttributes(),
                                'parsed' => $entity->getAll(),
                                'payload' => $request->getParsedBody(),
                            ],
                        ],
                        level: Levels::WARNING,
                    ),
                    extra: [
                        'http_code' => Status::OK->value,
                        'message' => r('{identity.user}@{identity.backend}: No valid/supported external ids.', $logContext),
                    ],
                );
            }

            return new Response(status: true, response: $entity);
        } catch (Throwable $e) {
            if (true === ag($opts, Options::IS_GENERIC, false)) {
                return new Response(status: false, extra: ['http_code' => Status::OK->value]);
            }

            return new Response(
                status: false,
                error: new Error(
                    message: "Failed during '{identity.user}@{identity.backend}' webhook event parsing. {exception.message}",
                    context: [
                        ...$logContext,
                        ...exception_log($e),
                        'context' => [
                            'attributes' => $request->getAttributes(),
                            'payload' => $request->getParsedBody(),
                        ],
                    ],
                    level: Levels::ERROR,
                    previous: $e,
                ),
                extra: [
                    'http_code' => Status::OK->value,
                    'message' => r('{user}@{backend}: Failed to process event check logs.', [
                        'client' => $context->clientName,
                        'backend' => $context->backendName,
                        'user' => $context->userContext->name,
                    ]),
                ],
            );
        }
    }
}
