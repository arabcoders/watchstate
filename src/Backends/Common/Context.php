<?php

declare(strict_types=1);

namespace App\Backends\Common;

use App\Libs\Options;
use App\Libs\UserContext;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface as iLogger;
use ReflectionObject;

final readonly class Context
{
    /**
     * Make backend context for classes to work with.
     *
     * @param string $clientName Backend client name.
     * @param string $backendName Backend name.
     * @param UriInterface $backendUrl Backend URL.
     * @param Cache $cache A global cache for backend.
     * @param UserContext $userContext User context.
     * @param iLogger|null $logger Logger to use.
     * @param string|int|null $backendId Backend id.
     * @param string|int|null $backendToken Backend access token
     * @param string|int|null $backendUser Backend user id.
     * @param array $backendHeaders Headers to pass for backend requests.
     * @param bool $trace Enable debug tracing mode.
     * @param array $options optional options.
     */
    public function __construct(
        public string $clientName,
        public string $backendName,
        public UriInterface $backendUrl,
        public Cache $cache,
        public UserContext $userContext,
        public ?iLogger $logger = null,
        public string|int|null $backendId = null,
        #[\SensitiveParameter]
        public string|int|null $backendToken = null,
        public string|int|null $backendUser = null,
        public array $backendHeaders = [],
        public bool $trace = false,
        public array $options = [],
    ) {}

    /**
     * Get HTTP client options for backend requests.
     *
     * @return array HTTP client options.
     */
    public function getHttpOptions(): array
    {
        $opts = ['headers' => $this->backendHeaders];

        if (true === ag_exists($this->options, 'client')) {
            $opts = [...$opts, ...ag($this->options, 'client', [])];
        }

        return $opts;
    }

    /**
     * Check if the used token is limited access token.
     *
     * @param bool $withUser Include user check.
     *
     * @return bool
     */
    public function isLimitedToken(bool $withUser = false): bool
    {
        $status = true === (bool) ag($this->options, Options::IS_LIMITED_TOKEN, false);
        return true === $withUser ? $status && null !== $this->backendUser : $status;
    }

    /**
     * Webhooks and ordinary lookups share item metadata only within the same account.
     */
    public function getMetadataCacheKey(string|int $id): string
    {
        return r('metadata_{client}_{backend}_{user}_{id}', [
            'client' => $this->clientName,
            'backend' => '' === (string) $this->backendId ? $this->backendName : $this->backendId,
            'user' => '' === (string) $this->backendUser ? 'local_' . $this->userContext->name : $this->backendUser,
            'id' => $id,
        ]);
    }

    /**
     * Add a logger to the context, and return a new instance.
     *
     * @param iLogger $logger
     *
     * @return static A new instance with the logger.
     */
    public function withLogger(iLogger $logger): self
    {
        return new Context(...array_replace_recursive($this->getProperties(), ['logger' => $logger]));
    }

    /**
     * Add a user context to the backend context, and return a new instance.
     *
     * @param UserContext $userContext User context.
     *
     * @return static A new instance with the user context.
     */
    public function withUserContext(UserContext $userContext): self
    {
        return new Context(...array_replace_recursive($this->getProperties(), ['userContext' => $userContext]));
    }

    /**
     * Get all properties of the instance.
     *
     * @return array<string, mixed> Get all properties of the context.
     */
    private function getProperties(): array
    {
        $props = [];

        foreach (new ReflectionObject($this) as $prop) {
            $props[$prop->getName()] = $this->{$prop->getName()};
        }

        return $props;
    }
}
