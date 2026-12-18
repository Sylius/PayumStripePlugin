<?php

declare(strict_types=1);

namespace Tests\FluxSE\SyliusPayumStripePlugin\Behat\Mocker\Api;

use FluxSE\PayumStripe\Request\Api\Resource\AllSession;
use FluxSE\PayumStripe\Request\Api\Resource\CapturePaymentIntent;
use FluxSE\PayumStripe\Request\Api\Resource\CreateSession;
use FluxSE\PayumStripe\Request\Api\Resource\ExpireSession;
use FluxSE\PayumStripe\Request\Api\Resource\RetrievePaymentIntent;
use FluxSE\PayumStripe\Request\Api\Resource\RetrieveSession;
use FluxSE\PayumStripe\Request\Api\Resource\UpdatePaymentIntent;
use Payum\Core\Action\ActionInterface;
use Payum\Core\Exception\RequestNotSupportedException;
use Stripe\ErrorObject;
use Stripe\Exception\IdempotencyException;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentIntent;

final class StatefulCheckoutSessionAction implements ActionInterface
{
    private bool $conflictSent = false;

    public function __construct(
        private StatefulCheckoutSessionStorage $storage,
        private CheckoutSessionRequestBarrier $barrier
    ) {
    }

    public function execute($request): void
    {
        RequestNotSupportedException::assertSupports($this, $request);

        $this->barrier->synchronize(function () use ($request): void {
            $this->executeApiRequest($request);
        });

        if ($request instanceof CreateSession) {
            $this->barrier->pauseFirstResponse();
        }
    }

    private function executeApiRequest(mixed $request): void
    {
        if ($request instanceof CreateSession) {
            $idempotencyKey = $request->getOptions()['idempotency_key'] ?? null;
            if ('invalid' === getenv('STRIPE_CHECKOUT_REQUEST_NAME')) {
                throw InvalidRequestException::factory(
                    'Stripe rejected the line items.',
                    400,
                    stripeCode: ErrorObject::CODE_PARAMETER_MISSING,
                    stripeParam: 'line_items',
                );
            }

            if (is_string($idempotencyKey) && 'second' === getenv('STRIPE_CHECKOUT_REQUEST_NAME') && !$this->conflictSent) {
                $this->conflictSent = true;

                throw IdempotencyException::factory(
                    'The first request is still in progress.',
                    409,
                    stripeCode: ErrorObject::CODE_IDEMPOTENCY_KEY_IN_USE,
                );
            }

            $request->setApiResource($this->storage->createSession(
                $request->getParameters(),
                is_string($idempotencyKey) ? $idempotencyKey : null,
            ));

            return;
        }

        if ($request instanceof RetrieveSession) {
            $request->setApiResource($this->storage->retrieveSession($request->getId()));

            return;
        }

        if ($request instanceof AllSession) {
            $request->setApiResources($this->storage->allSessions($request->getParameters() ?? []));

            return;
        }

        if ($request instanceof ExpireSession) {
            $request->setApiResource($this->storage->expireSession($request->getId()));

            return;
        }

        if ($request instanceof RetrievePaymentIntent) {
            $request->setApiResource($this->storage->retrievePaymentIntent($request->getId()));

            return;
        }

        if ($request instanceof CapturePaymentIntent) {
            $request->setApiResource($this->storage->updatePaymentIntent($request->getId(), ['status' => PaymentIntent::STATUS_SUCCEEDED]));

            return;
        }

        if ($request instanceof UpdatePaymentIntent) {
            $request->setApiResource($this->storage->updatePaymentIntent($request->getId(), $request->getParameters()));
        }
    }

    public function supports($request): bool
    {
        return $this->storage->isEnabled() && (
            $request instanceof CapturePaymentIntent ||
            $request instanceof CreateSession ||
            $request instanceof RetrieveSession ||
            $request instanceof AllSession ||
            $request instanceof ExpireSession ||
            $request instanceof RetrievePaymentIntent ||
            $request instanceof UpdatePaymentIntent
        );
    }
}
