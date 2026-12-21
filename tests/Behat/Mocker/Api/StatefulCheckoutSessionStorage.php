<?php

declare(strict_types=1);

namespace Tests\FluxSE\SyliusPayumStripePlugin\Behat\Mocker\Api;

use LogicException;
use Psr\Cache\CacheItemPoolInterface;
use Stripe\Checkout\Session;
use Stripe\Collection;
use Stripe\PaymentIntent;

final class StatefulCheckoutSessionStorage
{
    private const CACHE_KEY = 'tests_stateful_checkout_session_api';

    public function __construct(private CacheItemPoolInterface $cacheItemPool)
    {
    }

    public function start(bool $deferredPaymentIntent = true): void
    {
        $this->save([
            'enabled' => true,
            'deferred_payment_intent' => $deferredPaymentIntent,
            'sessions' => [],
            'idempotent_sessions' => [],
            'payment_intents' => [],
            'requests' => [],
        ]);
    }

    public function stop(): void
    {
        $this->cacheItemPool->deleteItem(self::CACHE_KEY);
    }

    public function isEnabled(): bool
    {
        $state = $this->cacheItemPool->getItem(self::CACHE_KEY)->get();

        return is_array($state) && ($state['enabled'] ?? false) === true;
    }

    /** @return array<string, array<string, mixed>> */
    public function getSessions(): array
    {
        return $this->state()['sessions'];
    }

    /**
     * @return array<int, array{operation: string, id: string|null, parameters: array<string, mixed>}>
     */
    public function getRequests(): array
    {
        return $this->state()['requests'];
    }

    /** @return array<string, mixed> */
    public function getSession(string $id): array
    {
        $sessions = $this->state()['sessions'];
        if (!isset($sessions[$id])) {
            throw new LogicException(sprintf('Unknown Checkout Session "%s".', $id));
        }

        return $sessions[$id];
    }

    public function complete(string $id): void
    {
        $state = $this->state();
        if (!isset($state['sessions'][$id])) {
            throw new LogicException(sprintf('Unknown Checkout Session "%s".', $id));
        }

        $session = $state['sessions'][$id];
        if (Session::STATUS_OPEN !== $session['status']) {
            throw new LogicException(sprintf('Checkout Session "%s" is not open and cannot be completed.', $id));
        }

        $paymentIntentId = $session['payment_intent'];
        if (!is_string($paymentIntentId) || '' === $paymentIntentId) {
            $paymentIntentId = 'pi_' . substr($id, 3);
        }

        $paymentIntent = $state['payment_intents'][$paymentIntentId] ?? [
            'id' => $paymentIntentId,
            'object' => PaymentIntent::OBJECT_NAME,
            'created' => time(),
            'capture_method' => $this->getCaptureMethod($session),
            'metadata' => $this->getPaymentIntentMetadata($session),
            'client_secret' => $paymentIntentId . '_secret_test',
        ];
        $manualCapture = PaymentIntent::CAPTURE_METHOD_MANUAL === $paymentIntent['capture_method'];
        $paymentIntent['status'] = $manualCapture ? PaymentIntent::STATUS_REQUIRES_CAPTURE : PaymentIntent::STATUS_SUCCEEDED;
        $state['payment_intents'][$paymentIntentId] = $paymentIntent;
        $state['sessions'][$id]['status'] = Session::STATUS_COMPLETE;
        $state['sessions'][$id]['payment_status'] = Session::PAYMENT_STATUS_PAID;
        $state['sessions'][$id]['payment_intent'] = $paymentIntentId;
        $this->save($state);
    }

    /** @param array<string, mixed> $parameters */
    public function createSession(array $parameters, ?string $idempotencyKey = null): Session
    {
        $state = $this->state();
        if (null !== $idempotencyKey && isset($state['idempotent_sessions'][$idempotencyKey])) {
            $previous = $state['idempotent_sessions'][$idempotencyKey];
            if ($previous['parameters'] !== $parameters) {
                throw new LogicException('An idempotency key was reused with different Checkout Session parameters.');
            }

            $this->appendRequest($state, 'replay_create_session', $previous['response']['id'], $parameters);
            $this->save($state);

            return Session::constructFrom($previous['response']);
        }

        $suffix = $this->getSuffix(count($state['sessions']));
        $sessionId = 'cs_' . $suffix;
        $paymentIntentId = $state['deferred_payment_intent'] ? null : 'pi_' . $suffix;

        $session = array_merge($parameters, [
            'id' => $sessionId,
            'object' => Session::OBJECT_NAME,
            'status' => Session::STATUS_OPEN,
            'payment_status' => Session::PAYMENT_STATUS_UNPAID,
            'payment_intent' => $paymentIntentId,
            'created' => time(),
            'expires_at' => $parameters['expires_at'] ?? time() + 86400,
            'url' => 'https://checkout.stripe.com/c/pay/' . $sessionId,
            'metadata' => $parameters['metadata'] ?? [],
        ]);
        $state['sessions'][$sessionId] = $session;
        if (null !== $idempotencyKey) {
            $state['idempotent_sessions'][$idempotencyKey] = ['parameters' => $parameters, 'response' => $session];
        }

        if (null !== $paymentIntentId) {
            $state['payment_intents'][$paymentIntentId] = [
                'id' => $paymentIntentId,
                'object' => PaymentIntent::OBJECT_NAME,
                'created' => time(),
                'status' => PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD,
                'capture_method' => $this->getCaptureMethod($session),
                'metadata' => $this->getPaymentIntentMetadata($session),
                'client_secret' => $paymentIntentId . '_secret_test',
            ];
        }

        $this->appendRequest($state, 'create_session', $sessionId, $parameters);
        $this->save($state);

        return Session::constructFrom($session);
    }

    public function retrieveSession(string $id): Session
    {
        $state = $this->state();
        if (!isset($state['sessions'][$id])) {
            throw new LogicException(sprintf('Unknown Checkout Session "%s".', $id));
        }

        $session = $state['sessions'][$id];
        $this->appendRequest($state, 'retrieve_session', $id, []);
        $this->save($state);

        return Session::constructFrom($session);
    }

    /** @param array<string, mixed> $parameters */
    public function allSessions(array $parameters): Collection
    {
        $state = $this->state();
        $sessions = array_values($state['sessions']);
        $paymentIntentId = $parameters['payment_intent'] ?? null;
        if (is_string($paymentIntentId)) {
            $sessions = array_values(array_filter(
                $sessions,
                static fn (array $session): bool => ($session['payment_intent'] ?? null) === $paymentIntentId,
            ));
        }

        $this->appendRequest($state, 'list_sessions', null, $parameters);
        $this->save($state);

        return Collection::constructFrom(['data' => $sessions]);
    }

    public function expireSession(string $id): Session
    {
        $state = $this->state();
        if (!isset($state['sessions'][$id])) {
            throw new LogicException(sprintf('Unknown Checkout Session "%s".', $id));
        }

        if (Session::STATUS_OPEN !== $state['sessions'][$id]['status']) {
            throw new LogicException(sprintf('Checkout Session "%s" is not open and cannot be expired.', $id));
        }

        $state['sessions'][$id]['status'] = Session::STATUS_EXPIRED;
        $paymentIntentId = $state['sessions'][$id]['payment_intent'] ?? null;
        if (is_string($paymentIntentId) && isset($state['payment_intents'][$paymentIntentId])) {
            $state['payment_intents'][$paymentIntentId]['status'] = PaymentIntent::STATUS_CANCELED;
        }

        $this->appendRequest($state, 'expire_session', $id, []);
        $this->save($state);

        return Session::constructFrom($state['sessions'][$id]);
    }

    public function retrievePaymentIntent(string $id): PaymentIntent
    {
        $state = $this->state();
        if (!isset($state['payment_intents'][$id])) {
            throw new LogicException(sprintf('Unknown PaymentIntent "%s".', $id));
        }

        $paymentIntent = $state['payment_intents'][$id];
        $this->appendRequest($state, 'retrieve_payment_intent', $id, []);
        $this->save($state);

        return PaymentIntent::constructFrom($paymentIntent);
    }

    /** @param array<string, mixed> $parameters */
    public function updatePaymentIntent(string $id, array $parameters): PaymentIntent
    {
        $state = $this->state();
        if (!isset($state['payment_intents'][$id])) {
            throw new LogicException(sprintf('Unknown PaymentIntent "%s".', $id));
        }

        $paymentIntent = $state['payment_intents'][$id];
        $metadata = $paymentIntent['metadata'] ?? [];
        $updatedMetadata = $parameters['metadata'] ?? [];
        if (is_array($metadata) && is_array($updatedMetadata)) {
            $parameters['metadata'] = array_merge($metadata, $updatedMetadata);
        }
        $paymentIntent = array_merge($paymentIntent, $parameters);
        $paymentIntent['id'] = $id;
        $paymentIntent['object'] = PaymentIntent::OBJECT_NAME;
        $state['payment_intents'][$id] = $paymentIntent;

        $this->appendRequest($state, 'update_payment_intent', $id, $parameters);
        $this->save($state);

        return PaymentIntent::constructFrom($paymentIntent);
    }

    /** @return array{enabled: bool, deferred_payment_intent: bool, sessions: array<string, array<string, mixed>>, idempotent_sessions: array<string, array{parameters: array<string, mixed>, response: array{id: string, ...}}>, payment_intents: array<string, array<string, mixed>>, requests: array<int, array{operation: string, id: string|null, parameters: array<string, mixed>}>} */
    private function state(): array
    {
        $state = $this->cacheItemPool->getItem(self::CACHE_KEY)->get();
        if (
            !is_array($state) ||
            ($state['enabled'] ?? false) !== true ||
            !is_bool($state['deferred_payment_intent'] ?? null) ||
            !is_array($state['sessions'] ?? null) ||
            !is_array($state['idempotent_sessions'] ?? null) ||
            !is_array($state['payment_intents'] ?? null) ||
            !is_array($state['requests'] ?? null)
        ) {
            throw new LogicException('Stateful Checkout Session API storage is not enabled.');
        }

        /** @var array{enabled: bool, deferred_payment_intent: bool, sessions: array<string, array<string, mixed>>, idempotent_sessions: array<string, array{parameters: array<string, mixed>, response: array{id: string, ...}}>, payment_intents: array<string, array<string, mixed>>, requests: array<int, array{operation: string, id: string|null, parameters: array<string, mixed>}>} $validatedState */
        $validatedState = $state;

        return $validatedState;
    }

    /**
     * @param array{enabled: bool, deferred_payment_intent: bool, sessions: array<string, array<string, mixed>>, idempotent_sessions: array<string, array{parameters: array<string, mixed>, response: array{id: string, ...}}>, payment_intents: array<string, array<string, mixed>>, requests: array<int, array{operation: string, id: string|null, parameters: array<string, mixed>}>} $state
     * @param array<string, mixed> $parameters
     */
    private function appendRequest(array &$state, string $operation, ?string $id, array $parameters): void
    {
        $state['requests'][] = [
            'operation' => $operation,
            'id' => $id,
            'parameters' => $parameters,
        ];
    }

    /** @param array<string, mixed> $state */
    private function save(array $state): void
    {
        $item = $this->cacheItemPool->getItem(self::CACHE_KEY);
        $item->set($state);
        $this->cacheItemPool->save($item);
    }

    private function getSuffix(int $index): string
    {
        $suffix = '';
        do {
            $suffix = chr(65 + ($index % 26)) . $suffix;
            $index = intdiv($index, 26) - 1;
        } while ($index >= 0);

        return $suffix;
    }

    /** @param array<string, mixed> $session */
    private function getCaptureMethod(array $session): string
    {
        $paymentIntentData = $session['payment_intent_data'] ?? null;
        if (is_array($paymentIntentData) && is_string($paymentIntentData['capture_method'] ?? null)) {
            return $paymentIntentData['capture_method'];
        }

        return PaymentIntent::CAPTURE_METHOD_AUTOMATIC;
    }

    /** @param array<string, mixed> $session
     *  @return array<string, string>
     */
    private function getPaymentIntentMetadata(array $session): array
    {
        $paymentIntentData = $session['payment_intent_data'] ?? null;
        if (!is_array($paymentIntentData) || !is_array($paymentIntentData['metadata'] ?? null)) {
            return [];
        }

        $metadata = [];
        foreach ($paymentIntentData['metadata'] as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $metadata[$key] = $value;
            }
        }

        return $metadata;
    }
}
