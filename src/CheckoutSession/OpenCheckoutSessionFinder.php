<?php

declare(strict_types=1);

namespace FluxSE\SyliusPayumStripePlugin\CheckoutSession;

use ArrayAccess;
use FluxSE\PayumStripe\Request\Api\Resource\AllSession;
use FluxSE\PayumStripe\Request\Api\Resource\RetrieveSession;
use Payum\Core\GatewayInterface;
use Stripe\Checkout\Session;
use Stripe\PaymentIntent;
use Stripe\SetupIntent;

final class OpenCheckoutSessionFinder
{
    public function canBeOpen(ArrayAccess $details): bool
    {
        $status = $details['status'] ?? null;
        switch ($details['object'] ?? null) {
            case Session::OBJECT_NAME:
                return Session::STATUS_OPEN === $status;
            case PaymentIntent::OBJECT_NAME:
                return in_array($status, [
                    PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD,
                    PaymentIntent::STATUS_REQUIRES_CONFIRMATION,
                    PaymentIntent::STATUS_REQUIRES_ACTION,
                ], true);
            case SetupIntent::OBJECT_NAME:
                return SetupIntent::STATUS_REQUIRES_PAYMENT_METHOD === $status;
            default:
                return false;
        }
    }

    public function find(GatewayInterface $gateway, ArrayAccess $details): ?Session
    {
        $id = $details['id'] ?? null;
        if (!is_string($id) || '' === $id || !$this->canBeOpen($details)) {
            return null;
        }

        $object = $details['object'] ?? null;
        if (Session::OBJECT_NAME === $object) {
            $retrieve = new RetrieveSession($id);
            $gateway->execute($retrieve);
            $session = $retrieve->getApiResource();

            return $session instanceof Session && Session::STATUS_OPEN === $session->status ? $session : null;
        }

        if (PaymentIntent::OBJECT_NAME !== $object) {
            return null;
        }

        $list = new AllSession(['payment_intent' => $id]);
        $gateway->execute($list);
        foreach ($list->getApiResources() as $session) {
            if ($session instanceof Session && Session::STATUS_OPEN === $session->status) {
                return $session;
            }
        }

        return null;
    }
}
