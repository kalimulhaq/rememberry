<?php

namespace Kalimulhaq\Rememberry\Support;

use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * Turns a response into a plain array that any cache store can keep, and back.
 *
 * Only the status, the whitelisted headers and the body are kept. A response object is never stored.
 * A body that is not valid UTF-8 is kept as base64, because a database cache store can reject raw bytes.
 *
 * @phpstan-type Envelope array{status: int, headers: array<string, array<int, string|null>>, body: string, base64: bool}
 */
class ResponseEnvelope
{
    /**
     * @param  array<int, string>  $headers  Header names to keep, any case.
     * @return Envelope
     */
    public static function make(BaseResponse $response, array $headers): array
    {
        $keep = array_map('strtolower', $headers);
        $body = (string) $response->getContent();
        $base64 = ! mb_check_encoding($body, 'UTF-8');

        return [
            'status' => $response->getStatusCode(),
            'headers' => array_intersect_key($response->headers->all(), array_flip($keep)),
            'body' => $base64 ? base64_encode($body) : $body,
            'base64' => $base64,
        ];
    }

    /**
     * @param  Envelope  $envelope
     */
    public static function response(array $envelope): Response
    {
        $body = $envelope['base64'] ? (string) base64_decode($envelope['body'], true) : $envelope['body'];

        return new Response($body, $envelope['status'], $envelope['headers']);
    }

    /**
     * Whether a value that came out of the cache has the shape of an envelope.
     *
     * @phpstan-assert-if-true Envelope $value
     */
    public static function is(mixed $value): bool
    {
        return is_array($value)
            && is_int($value['status'] ?? null)
            && is_array($value['headers'] ?? null)
            && is_string($value['body'] ?? null)
            && is_bool($value['base64'] ?? null);
    }
}
