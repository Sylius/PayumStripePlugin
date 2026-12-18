<?php

declare(strict_types=1);

namespace FluxSE\SyliusPayumStripePlugin\Action\StripeCheckoutSession;

use FluxSE\PayumStripe\Action\StatusPaymentIntentAction;
use FluxSE\SyliusPayumStripePlugin\CheckoutSession\OpenCheckoutSessionFinder;
use Payum\Core\Bridge\Spl\ArrayObject;

final class CheckoutPaymentIntentStatusAction extends StatusPaymentIntentAction
{
    private OpenCheckoutSessionFinder $sessions;

    public function __construct(OpenCheckoutSessionFinder $sessions)
    {
        $this->sessions = $sessions;
    }

    protected function isSpecialCanceledStatus(ArrayObject $model): bool
    {
        // A declined card can still be replaced while its Checkout Session is open.
        return parent::isSpecialCanceledStatus($model) && null === $this->sessions->find($this->gateway, $model);
    }
}
