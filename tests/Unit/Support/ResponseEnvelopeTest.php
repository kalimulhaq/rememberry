<?php

namespace Kalimulhaq\Rememberry\Tests\Unit\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Kalimulhaq\Rememberry\Support\ResponseEnvelope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ResponseEnvelopeTest extends TestCase
{
    public function test_envelope_keeps_the_status_the_body_and_the_whitelisted_headers(): void
    {
        $response = new Response('hello', 201, ['Content-Type' => 'text/plain', 'X-Secret' => 'no', 'ETag' => '"abc"']);

        $envelope = ResponseEnvelope::make($response, ['Content-Type', 'etag']);

        $this->assertSame(201, $envelope['status']);
        $this->assertSame('hello', $envelope['body']);
        $this->assertFalse($envelope['base64']);
        $this->assertEqualsCanonicalizing(['content-type', 'etag'], array_keys($envelope['headers']));
    }

    public function test_header_names_of_the_whitelist_match_in_any_case(): void
    {
        $response = new Response('x', 200, ['Content-Language' => 'en']);

        $envelope = ResponseEnvelope::make($response, ['CONTENT-LANGUAGE']);

        $this->assertSame(['content-language' => ['en']], $envelope['headers']);
    }

    public function test_a_header_that_is_not_listed_is_dropped(): void
    {
        $response = new Response('x', 200, ['X-Secret' => 'no']);

        $this->assertSame([], ResponseEnvelope::make($response, ['content-type'])['headers']);
    }

    public function test_response_is_rebuilt_from_the_envelope(): void
    {
        $original = new JsonResponse(['a' => 1], 200, ['Content-Language' => 'en']);

        $rebuilt = ResponseEnvelope::response(ResponseEnvelope::make($original, ['content-type', 'content-language']));

        $this->assertInstanceOf(Response::class, $rebuilt);
        $this->assertSame(200, $rebuilt->getStatusCode());
        $this->assertSame('{"a":1}', $rebuilt->getContent());
        $this->assertSame('application/json', $rebuilt->headers->get('Content-Type'));
        $this->assertSame('en', $rebuilt->headers->get('Content-Language'));
    }

    public function test_a_body_that_is_not_utf_8_is_kept_as_base64_and_comes_back_unchanged(): void
    {
        $bytes = "\xff\x00\xfe\x80";

        $envelope = ResponseEnvelope::make(new Response($bytes), []);

        $this->assertTrue($envelope['base64']);
        $this->assertTrue(mb_check_encoding($envelope['body'], 'UTF-8'), 'the stored body is safe for every store');
        $this->assertSame($bytes, ResponseEnvelope::response($envelope)->getContent());
    }

    public function test_a_utf_8_body_is_kept_as_it_is(): void
    {
        $envelope = ResponseEnvelope::make(new Response('héllo wörld'), []);

        $this->assertFalse($envelope['base64']);
        $this->assertSame('héllo wörld', $envelope['body']);
    }

    public function test_envelope_holds_plain_values_only(): void
    {
        $envelope = ResponseEnvelope::make(new Response('x', 200, ['Content-Type' => 'text/plain']), ['content-type']);

        $this->assertSame($envelope, unserialize(serialize($envelope)));
        $this->assertSame($envelope, json_decode((string) json_encode($envelope), true));
    }

    // ── is() ─────────────────────────────────────────────────────────────────

    public function test_a_real_envelope_has_the_shape(): void
    {
        $this->assertTrue(ResponseEnvelope::is(ResponseEnvelope::make(new Response('x'), [])));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function notEnvelopes(): array
    {
        return [
            'null' => [null],
            'string' => ['abc'],
            'empty array' => [[]],
            'missing body' => [['status' => 200, 'headers' => [], 'base64' => false]],
            'missing base64' => [['status' => 200, 'headers' => [], 'body' => 'x']],
            'status as a string' => [['status' => '200', 'headers' => [], 'body' => 'x', 'base64' => false]],
            'headers as a string' => [['status' => 200, 'headers' => 'x', 'body' => 'x', 'base64' => false]],
            'body as an array' => [['status' => 200, 'headers' => [], 'body' => ['x'], 'base64' => false]],
            'base64 as an int' => [['status' => 200, 'headers' => [], 'body' => 'x', 'base64' => 0]],
        ];
    }

    #[DataProvider('notEnvelopes')]
    public function test_other_values_do_not_have_the_shape(mixed $value): void
    {
        $this->assertFalse(ResponseEnvelope::is($value));
    }
}
