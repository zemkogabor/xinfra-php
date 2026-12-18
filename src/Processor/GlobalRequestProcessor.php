<?php

declare(strict_types=1);

namespace XInfra\Processor;

use XInfra\Event;
use XInfra\EventProcessor;

/**
 * Adds the current HTTP request (URL, method, client IP, user agent) from $_SERVER,
 * and the X-Request-Id header as the "request_id" tag.
 * Does nothing on the command line. Fields and tags that are already set are kept.
 */
final class GlobalRequestProcessor implements EventProcessor
{
    /** Request ids are kept only if they look like an id, not like free text. */
    private const string REQUEST_ID_PATTERN = '/^[A-Za-z0-9._-]{8,128}$/';

    /**
     * @param array<array-key, mixed>|null $server Defaults to $_SERVER at the time of the event
     * @param bool $trustForwardedHeaders Read X-Forwarded-For and X-Forwarded-Proto (set it when the app runs behind a proxy you control)
     */
    public function __construct(
        private readonly ?array $server = null,
        private readonly bool $trustForwardedHeaders = true,
    ) {}

    public function process(Event $event): Event
    {
        $server = $this->server ?? $_SERVER;

        if ($this->server === null && PHP_SAPI === 'cli') {
            return $event;
        }

        $requestId = self::getRequestId($server);

        if ($requestId !== null) {
            $event->tags['request_id'] ??= $requestId;
        }

        $uri = self::getString($server, 'REQUEST_URI');

        if ($uri === null) {
            return $event;
        }

        $event->request ??= [
            'url' => $this->buildUrl($server, $uri),
            'method' => self::getString($server, 'REQUEST_METHOD') ?? '',
        ];
        $event->ip ??= $this->getClientIp($server);
        $event->userAgent ??= self::getString($server, 'HTTP_USER_AGENT');

        return $event;
    }

    /**
     * @param array<array-key, mixed> $server
     */
    private function buildUrl(array $server, string $uri): string
    {
        $host = self::getString($server, 'HTTP_HOST') ?? self::getString($server, 'SERVER_NAME');

        if ($host === null) {
            return $uri;
        }

        return $this->getScheme($server) . '://' . $host . $uri;
    }

    /**
     * @param array<array-key, mixed> $server
     */
    private function getScheme(array $server): string
    {
        $forwardedProto = $this->trustForwardedHeaders ? self::getString($server, 'HTTP_X_FORWARDED_PROTO') : null;

        if ($forwardedProto !== null) {
            return strtolower(trim(explode(',', $forwardedProto)[0]));
        }

        $https = self::getString($server, 'HTTPS');

        return $https !== null && strtolower($https) !== 'off' ? 'https' : 'http';
    }

    /**
     * @param array<array-key, mixed> $server
     */
    private function getClientIp(array $server): ?string
    {
        $forwardedFor = $this->trustForwardedHeaders ? self::getString($server, 'HTTP_X_FORWARDED_FOR') : null;

        if ($forwardedFor !== null) {
            // The first address is the original client
            $first = trim(explode(',', $forwardedFor)[0]);

            if ($first !== '') {
                return $first;
            }
        }

        return self::getString($server, 'REMOTE_ADDR');
    }

    /**
     * The X-Request-Id header, set e.g. by nginx ($request_id). The same id is in the access log,
     * so xInfra can link the access log line to the events of the request.
     *
     * @param array<array-key, mixed> $server
     */
    private static function getRequestId(array $server): ?string
    {
        $requestId = self::getString($server, 'HTTP_X_REQUEST_ID');

        return $requestId !== null && preg_match(self::REQUEST_ID_PATTERN, $requestId) === 1 ? $requestId : null;
    }

    /**
     * @param array<array-key, mixed> $server
     */
    private static function getString(array $server, string $key): ?string
    {
        $value = $server[$key] ?? null;

        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value !== '' ? $value : null;
    }
}
