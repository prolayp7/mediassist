<?php

namespace Tests\App\Services\Agent;

use App\Services\Agent\AgentRequestValidationException;
use App\Services\Agent\AgentRequestValidator;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\Test\CIUnitTestCase;
use Config\AgentGuardrails;

final class AgentRequestValidatorTest extends CIUnitTestCase
{
    public function testDecodesJsonObjectAndKeepsUserDataUntrusted(): void
    {
        $request = $this->request(
            '{"message":"hello","user_id":999}',
            'application/json; charset=utf-8'
        );

        $payload = (new AgentRequestValidator())->decodeJsonObject($request);

        $this->assertSame('hello', $payload['message']);
        $this->assertSame(999, $payload['user_id']);
    }

    public function testRejectsUnsupportedContentType(): void
    {
        $this->expectException(AgentRequestValidationException::class);
        $this->expectExceptionMessage('Unsupported request format.');

        (new AgentRequestValidator())->decodeJsonObject(
            $this->request('{}', 'text/plain')
        );
    }

    public function testRejectsOversizedBodyUsingConfiguredLimit(): void
    {
        $config = new AgentGuardrails();
        $config->maxRequestBytes = 8;

        $this->expectException(AgentRequestValidationException::class);
        $this->expectExceptionMessage('Request is too large.');

        (new AgentRequestValidator($config))->decodeJsonObject(
            $this->request('{"message":"too long"}', 'application/json')
        );
    }

    public function testRejectsMalformedJsonAndNonObjectPayloads(): void
    {
        foreach (['{"message":', '[]'] as $body) {
            try {
                (new AgentRequestValidator())->decodeJsonObject(
                    $this->request($body, 'application/json')
                );
                $this->fail('Invalid JSON payload was accepted.');
            } catch (AgentRequestValidationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function testRejectsControlCharactersWithoutEchoingInput(): void
    {
        $request = $this->request(
            '{"message":"bad\u0000input"}',
            'application/json'
        );

        try {
            (new AgentRequestValidator())->decodeJsonObject($request);
            $this->fail('A control character was accepted.');
        } catch (AgentRequestValidationException $exception) {
            $this->assertSame('invalid_structure', $exception->errorCategory());
            $this->assertStringNotContainsString('bad', $exception->getMessage());
        }
    }

    public function testNormalizesUnicodeToCanonicalForm(): void
    {
        $payload = (new AgentRequestValidator())->decodeJsonObject(
            $this->request(
                '{"message":"e\u0301"}',
                'application/json'
            )
        );

        $this->assertSame("\u{00E9}", $payload['message']);
    }

    private function request(string $body, string $contentType): RequestInterface
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getHeaderLine')
            ->willReturnCallback(static fn (string $name): string => match ($name) {
                'Content-Type' => $contentType,
                'Content-Length' => (string) strlen($body),
                default => '',
            });
        $request->method('getBody')->willReturn($body);

        return $request;
    }
}
