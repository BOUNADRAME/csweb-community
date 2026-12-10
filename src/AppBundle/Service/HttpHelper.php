<?php

namespace AppBundle\Service;

use Psr\Log\LoggerInterface;
use GuzzleHttp\Client;

// Fake Guzzle response class used
// when Guzzle exception doesn't have response
// so that clients can't treat the case as same
// as errors with response.
class HttpHelperErrorResponse {

    public function __construct(private $message)
    {
    }

    public function getStatusCode() {
        return 500;
    }

    public function getHeaders() {
        return [];
    }

    public function getHeader($h) {
        return '';
    }

    // Community layer: a JSON error, in the format of the API errors, so the
    // pages that decode the body show the reason instead of failing on
    // invalid JSON (the Sync Report then displayed "undefined").
    public function getBody() {
        return json_encode([
            'type'    => 'error',
            'status'  => 500,
            'code'    => 'api_unreachable',
            'message' => 'CSWeb could not reach its API: ' . $this->message,
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

}

// Helper class for making Guzzle http requests.
// Mostly handles correctly dealing with and logging
// Guzzle exceptions.
class HttpHelper {

    public function __construct(private Client $client, private $baseUri, private LoggerInterface $logger)
    {
    }

    public function request($method, $path, $body, $headers) {
        $uri = $this->baseUri . $path;
        $response = null;
        try {
            $response = $this->client->request($method, $uri, ['body' => $body, 'headers' => $headers]);
        } catch (\GuzzleHttp\Exception\RequestException $e) {
            // Community layer: was "$response->hasResponse()" on a null
            // $response, and the class name was resolved in this namespace.
            if ($e->hasResponse())
                $response = $e->getResponse();
            else
                $response = new HttpHelperErrorResponse($e->getMessage());
            $this->logger->error('RequestException calling: ' . $uri);
            $this->logger->error((string) $response->getBody());
        } catch (\Exception $e) {
            // Despite what Guzzle doc says, there are cases where
            // Guzzle throws an exception that is not derived
            // from RequestException.
            $response = new HttpHelperErrorResponse($e->getMessage());
            $this->logger->error('Exception calling: ' . $uri);
            $this->logger->error($e);
        }

        return $response;
    }

}
