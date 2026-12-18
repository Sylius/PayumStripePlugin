<?php

declare(strict_types=1);

namespace FluxSE\SyliusPayumStripePlugin\Action\StripeCheckoutSession;

use FluxSE\SyliusPayumStripePlugin\CheckoutSession\CheckoutTokens;
use Payum\Core\Action\ActionInterface;
use Payum\Core\Exception\LogicException;
use Payum\Core\Exception\RequestNotSupportedException;
use Payum\Core\Request\GetToken;

final class GetCheckoutNotificationTokenAction implements ActionInterface
{
    private CheckoutTokens $tokens;

    public function __construct(CheckoutTokens $tokens)
    {
        $this->tokens = $tokens;
    }

    /** @param GetToken $request */
    public function execute($request): void
    {
        RequestNotSupportedException::assertSupports($this, $request);

        $token = $this->tokens->find($request->getHash(), CheckoutTokens::NOTIFY);
        if (null === $token) {
            throw new LogicException('Invalid Stripe Checkout notification token.');
        }

        $request->setToken($token);
    }

    public function supports($request): bool
    {
        return $request instanceof GetToken && 0 === strpos($request->getHash(), CheckoutTokens::PREFIX);
    }
}
