<?php

namespace Tests\Unit\Service;

// HttpHelperErrorResponse shares a file with HttpHelper (not PSR-4 autoloadable)
require_once __DIR__ . '/../../../src/AppBundle/Service/HttpHelper.php';

use AppBundle\Service\HttpHelperErrorResponse;
use PHPUnit\Framework\TestCase;

class HttpHelperErrorResponseTest extends TestCase
{
    public function testGetStatusCodeReturns500(): void
    {
        $response = new HttpHelperErrorResponse('Something went wrong');
        $this->assertSame(500, $response->getStatusCode());
    }

    public function testGetHeadersReturnsEmptyArray(): void
    {
        $response = new HttpHelperErrorResponse('error');
        $this->assertSame([], $response->getHeaders());
    }

    public function testGetHeaderReturnsEmptyString(): void
    {
        $response = new HttpHelperErrorResponse('error');
        $this->assertSame('', $response->getHeader('Content-Type'));
    }

    public function testGetBodyIsAJsonApiError(): void
    {
        // The pages decode the body as JSON: a network error must come back in
        // the format of the API errors, with the reason in "message".
        $response = new HttpHelperErrorResponse('Connection timed out');
        $body = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('error', $body['type']);
        $this->assertSame(500, $body['status']);
        $this->assertSame('api_unreachable', $body['code']);
        $this->assertStringContainsString('Connection timed out', $body['message']);
    }

    public function testGetBodyStaysValidJsonWithInvalidUtf8(): void
    {
        $response = new HttpHelperErrorResponse("bad \xB1 byte");
        $this->assertIsArray(json_decode($response->getBody(), true));
    }
}
