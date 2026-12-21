<?php

declare(strict_types=1);

namespace Tests\FluxSE\SyliusPayumStripePlugin\Behat\Mocker\Api;

use LogicException;

final class CheckoutSessionRequestBarrier
{
    public function synchronize(callable $operation): void
    {
        $directory = getenv('STRIPE_CHECKOUT_REQUEST_BARRIER');
        if (false === $directory || '' === $directory) {
            $operation();

            return;
        }

        $lock = fopen($directory . '/api.lock', 'c');
        if (false === $lock) {
            throw new LogicException(sprintf('Unable to open Checkout Session API lock in "%s".', $directory));
        }

        try {
            if (false === flock($lock, \LOCK_EX)) {
                throw new LogicException(sprintf('Unable to lock Checkout Session API in "%s".', $directory));
            }

            $operation();
        } finally {
            flock($lock, \LOCK_UN);
            fclose($lock);
        }
    }

    public function pauseFirstResponse(): void
    {
        $directory = getenv('STRIPE_CHECKOUT_REQUEST_BARRIER');
        if (false === $directory || '' === $directory || 'first' !== getenv('STRIPE_CHECKOUT_REQUEST_NAME')) {
            return;
        }

        $marker = $directory . '/response-first';
        if (is_file($marker)) {
            return;
        }

        if (false === file_put_contents($marker, '1')) {
            throw new LogicException('Unable to publish the first Stripe response marker.');
        }

        $releaseFile = $directory . '/release-first';
        $timeoutAt = hrtime(true) + 20_000_000_000;
        while (!is_file($releaseFile)) {
            if (hrtime(true) >= $timeoutAt) {
                throw new LogicException('Timed out waiting to release the first Stripe response.');
            }

            usleep(10_000);
        }
    }
}
