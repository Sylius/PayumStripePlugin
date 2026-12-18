<?php

declare(strict_types=1);

namespace Tests\FluxSE\SyliusPayumStripePlugin\Behat\Mocker\Api;

use LogicException;
use Stripe\HttpClient\ClientInterface;

final class RejectUnexpectedStripeRequests implements ClientInterface
{
    /** @var string[] */
    private array $requests = [];

    /**
     * @param 'v1'|'v2' $apiMode
     * @param int|null $maxNetworkRetries
     */
    public function request(
        $method,
        $absUrl,
        $headers,
        $params,
        $hasFile,
        $apiMode = 'v1',
        $maxNetworkRetries = null
    ): array {
        $endpoint = parse_url($absUrl, \PHP_URL_PATH);
        $request = sprintf('%s %s', strtoupper($method), is_string($endpoint) ? $endpoint : '/');
        $this->requests[] = $request;

        throw new LogicException(sprintf('Unexpected Stripe API request: %s.', $request));
    }

    public function assertNoRequests(): void
    {
        if ([] !== $this->requests) {
            throw new LogicException(sprintf('Unexpected Stripe API requests: %s.', implode(', ', $this->requests)));
        }
    }
}
