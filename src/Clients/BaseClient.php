<?php

/**
 * @package ThemePlate
 * @since   0.1.0
 */

namespace CardanoPress\Clients;

use CardanoPress\Dependencies\GuzzleHttp\Client as GuzzleClient;
use CardanoPress\Dependencies\GuzzleHttp\Exception\ConnectException;
use CardanoPress\Dependencies\GuzzleHttp\Exception\GuzzleException;
use CardanoPress\Dependencies\GuzzleHttp\Exception\RequestException;
use CardanoPress\Dependencies\GuzzleHttp\HandlerStack;
use CardanoPress\Dependencies\GuzzleHttp\Middleware;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Request;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response as BaseResponse;
use CardanoPress\Dependencies\GuzzleHttp\RetryMiddleware;
use CardanoPress\Dependencies\Psr\Http\Message\ResponseInterface;
use DateTime;
use Exception;
use JsonException;

/**
 * @phpstan-type Response array{
 *     status_code: int,
 *     data: mixed[],
 *     error?: string|mixed[],
 * }
 */
class BaseClient
{
    private GuzzleClient $client;

    /** @var Response */
    protected array $lastResponse = [
        'status_code' => 0,
        'data' => [],
    ];

    /**
     * Values masked in the errors this client returns, so they never reach the logs.
     *
     * @var string[]
     */
    protected array $secrets = [];

    public const RETRY_CODES = [429, 503];
    public const MAX_RETRIES = 5;
    public const MAX_DELAY = 3000;

    /**
     * @param string $baseUri
     * @param (callable(HandlerStack): void)|null $stacker
     */
    public function __construct(string $baseUri, ?callable $stacker = null)
    {
        $this->client = new GuzzleClient([
            'base_uri' => $baseUri,
            'timeout' => 10,
            'connect_timeout' => 10,
            'handler' => $this->createHandler($stacker),
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        ]);
    }

    /**
     * @param (callable(HandlerStack): void)|null $stacker
     *
     * @return HandlerStack
     */
    private function createHandler(?callable $stacker = null): HandlerStack
    {
        $stack = HandlerStack::create();
        $stack->push(Middleware::retry([$this, 'retryDecider'], [$this, 'retryDelay']));

        if (null !== $stacker) {
            $stacker($stack);
        }

        return $stack;
    }

    public function retryDecider(
        int $retries,
        Request $request,
        ?BaseResponse $response = null,
        ?Exception $exception = null
    ): bool {
        if ($retries >= static::MAX_RETRIES) {
            return false;
        }

        if ($exception instanceof ConnectException) {
            return true;
        }

        if (null !== $response && in_array($response->getStatusCode(), static::RETRY_CODES, true)) {
            return true;
        }

        return false;
    }

    public function retryDelay(int $numberOfRetries, ?ResponseInterface $response = null): int
    {
        if (null === $response || ! $response->hasHeader('Retry-After')) {
            return min(RetryMiddleware::exponentialDelay($numberOfRetries), static::MAX_DELAY);
        }

        $retryAfter = $response->getHeaderLine('Retry-After');

        if (! is_numeric($retryAfter)) {
            try {
                $retryAfter = (new DateTime($retryAfter))->getTimestamp() - time();
            } catch (Exception $e) {
                $retryAfter = 0;
            }
        }

        return (int) max(0, min((int) $retryAfter * 1000, static::MAX_DELAY));
    }

    /**
     * Make a request to the API endpoint
     *
     * @param  string                $method
     * @param  string                $endpoint
     * @param  array<string, mixed>  $options
     *
     * @return Response
     */
    public function request(string $method, string $endpoint, array $options = []): array
    {
        $failed = [
            'status_code' => 500,
            'data' => [],
        ];

        try {
            $value = $this->parseResponse($this->client->request($method, $endpoint, $options));
        } catch (RequestException $error) {
            $response = $error->getResponse();
            $value = null === $response
                ? $failed + ['error' => $error->getMessage()]
                : $this->parseResponse($response);
        } catch (GuzzleException $error) {
            $value = $failed + ['error' => $error->getMessage()];
        }

        if (isset($value['error'])) {
            $value['error'] = $this->redact($value['error']);
        }

        $this->lastResponse = $value;

        return $value;
    }

    /**
     * A success must carry a JSON object or array; an error keeps its HTTP status
     * and, without a usable JSON body, gets a message naming that status.
     *
     * @return Response
     */
    private function parseResponse(ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        $summary = trim('HTTP ' . $status . ' ' . $response->getReasonPhrase());

        try {
            $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $data = null;
        }

        if ($status >= 400) {
            return [
                'status_code' => $status,
                'data' => [],
                'error' => is_array($data) && [] !== $data ? $data : $summary,
            ];
        }

        if (! is_array($data)) {
            return [
                'status_code' => 502,
                'data' => [],
                'error' => 'Invalid response body, expected a JSON object or array: ' . $summary,
            ];
        }

        return [
            'status_code' => $status,
            'data' => $data,
        ];
    }

    /**
     * @param  string|mixed[] $error
     *
     * @return string|mixed[]
     */
    private function redact($error)
    {
        $secrets = array_filter($this->secrets, static fn (string $secret): bool => '' !== $secret);

        if ([] === $secrets) {
            return $error;
        }

        if (is_string($error)) {
            return str_replace($secrets, '[redacted]', $error);
        }

        array_walk_recursive($error, static function (&$item) use ($secrets): void {
            if (is_string($item)) {
                $item = str_replace($secrets, '[redacted]', $item);
            }
        });

        return $error;
    }

    /**
     * @return Response
     */
    public function getLastResponse(): array
    {
        return $this->lastResponse;
    }
}
