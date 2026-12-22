<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Data;

use JsonSerializable;
use RaceProof\Laravel\Exceptions\InvalidRacePlan;
use RaceProof\Laravel\Support\Input;
use RaceProof\Laravel\Support\RequestData;

final readonly class ParticipantSpec implements JsonSerializable
{
    /**
     * @param  array<string, mixed>|null  $payload
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $cookies
     * @param  string|null  $method  set together with $uri when this participant sends its own request
     */
    public function __construct(
        public ?array $payload = null,
        public array $headers = [],
        public array $cookies = [],
        public ?AuthSpec $auth = null,
        public ?BootstrapSpec $bootstrap = null,
        public ?string $method = null,
        public ?string $uri = null,
    ) {
        if (($method === null) !== ($uri === null)) {
            throw new InvalidRacePlan('A participant request needs both a method and a URI.');
        }

        if ($method !== null && $uri !== null) {
            RequestData::validateTarget($method, $uri);
        }

        if ($payload !== null) {
            RequestData::validatePayload($payload, 'participant.payload');
        }

        RequestData::validateHeaders($headers, 'participant.headers');
        RequestData::validateCookies($cookies, 'participant.cookies');
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $payload = $data['payload'] ?? null;
        $auth = $data['auth'] ?? null;
        $bootstrap = $data['bootstrap'] ?? null;

        return new self(
            payload: $payload === null ? null : Input::mapValue($payload, 'participant.payload'),
            headers: Input::stringMap($data, 'headers'),
            cookies: Input::stringMap($data, 'cookies'),
            auth: $auth === null ? null : AuthSpec::fromArray(Input::mapValue($auth, 'participant.auth')),
            bootstrap: $bootstrap === null
                ? null
                : BootstrapSpec::fromArray(Input::mapValue($bootstrap, 'participant.bootstrap')),
            method: Input::optionalString($data, 'method'),
            uri: Input::optionalString($data, 'uri'),
        );
    }

    public function request(RequestSpec $default): RequestSpec
    {
        return new RequestSpec(
            method: $this->method ?? $default->method,
            uri: $this->uri ?? $default->uri,
            payload: $this->payload ?? $default->payload,
            headers: array_merge($default->headers, $this->headers),
            cookies: array_merge($default->cookies, $this->cookies),
            json: $this->method !== null || $default->json,
        );
    }

    /** Queue jobs have no HTTP request, so a queue race allows only these. */
    public function configuresBootstrapOnly(): bool
    {
        return $this->method === null
            && $this->payload === null
            && $this->headers === []
            && $this->cookies === []
            && $this->auth === null;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'payload' => $this->payload,
            'headers' => (object) $this->headers,
            'cookies' => (object) $this->cookies,
            'auth' => $this->auth,
            'bootstrap' => $this->bootstrap,
            'method' => $this->method,
            'uri' => $this->uri,
        ];
    }
}
