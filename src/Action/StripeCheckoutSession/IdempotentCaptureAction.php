<?php

declare(strict_types=1);

namespace FluxSE\SyliusPayumStripePlugin\Action\StripeCheckoutSession;

use ArrayAccess;
use ArrayObject;
use FluxSE\PayumStripe\Action\StripeCheckoutSession\CaptureAction;
use FluxSE\PayumStripe\Request\Api\Resource\CreateSession;
use FluxSE\SyliusPayumStripePlugin\CheckoutSession\CheckoutTokens;
use FluxSE\SyliusPayumStripePlugin\CheckoutSession\OpenCheckoutSessionFinder;
use LogicException;
use Payum\Core\Request\Authorize;
use Payum\Core\Request\Capture;
use Payum\Core\Request\Generic;
use Payum\Core\Request\Sync;
use Payum\Core\Security\TokenInterface;
use Stripe\ApiResource;
use Stripe\Checkout\Session;
use Stripe\ErrorObject;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;
use Sylius\Component\Core\Model\PaymentInterface;
use Webmozart\Assert\Assert;

final class IdempotentCaptureAction extends CaptureAction
{
    private CheckoutTokens $tokens;

    private OpenCheckoutSessionFinder $sessions;

    public function __construct(CheckoutTokens $tokens, OpenCheckoutSessionFinder $sessions)
    {
        $this->tokens = $tokens;
        $this->sessions = $sessions;
    }

    public function supports($request): bool
    {
        if (!$request instanceof Capture && !$request instanceof Authorize) {
            return false;
        }

        $payment = $request->getFirstModel();
        $model = $request->getModel();

        if (!$model instanceof ArrayAccess || !$payment instanceof PaymentInterface || null === $payment->getId()) {
            return false;
        }

        // The admin capture handler uses a token without a browser return URL.
        $token = $request->getToken();

        return !$request instanceof Capture ||
            PaymentInterface::STATE_AUTHORIZED !== $payment->getState() ||
            !$model->offsetExists('id') ||
            (null !== $token && !empty($token->getAfterUrl()));
    }

    /** @param Capture|Authorize $request */
    public function execute($request): void
    {
        $payment = $request->getFirstModel();
        Assert::isInstanceOf($payment, PaymentInterface::class);
        if (!in_array($payment->getState(), [PaymentInterface::STATE_CART, PaymentInterface::STATE_NEW], true)) {
            return;
        }

        // @phpstan-ignore argument.type (The upstream method uses supports() and also handles Authorize.)
        parent::execute($request);
    }

    public function createNotifyToken(Generic $request): TokenInterface
    {
        $payment = $request->getFirstModel();
        Assert::isInstanceOf($payment, PaymentInterface::class);

        return $this->tokens->createNotifyToken($payment, $this->getRequestToken($request)->getGatewayName());
    }

    protected function createApiResource(ArrayObject $model, Generic $request): ApiResource
    {
        $payment = $request->getFirstModel();
        Assert::isInstanceOf($payment, PaymentInterface::class);
        $parameters = $model->getArrayCopy();
        if ($request instanceof Authorize) {
            if ('payment_intent_data' !== $this->detectModeData($model)) {
                throw new LogicException('Only a payment Checkout Session can authorize a payment.');
            }

            $intent = $parameters['payment_intent_data'];
            Assert::isArray($intent);
            $intent['capture_method'] = PaymentIntent::CAPTURE_METHOD_MANUAL;
            $parameters['payment_intent_data'] = $intent;
        }

        $returnUrl = $this->tokens->createReturnUrl($payment, $this->getRequestToken($request)->getGatewayName());
        $parameters['success_url'] = $returnUrl;
        $parameters['cancel_url'] = $returnUrl;
        $create = new CreateSession($parameters, ['idempotency_key' => $this->buildIdempotencyKey($payment)]);

        for ($retry = 0; ; ++$retry) {
            try {
                $this->gateway->execute($create);

                return $create->getApiResource();
            } catch (ApiErrorException $exception) {
                if ($retry >= 4 || ErrorObject::CODE_IDEMPOTENCY_KEY_IN_USE !== $exception->getStripeCode()) {
                    throw $exception;
                }

                usleep(100000 * (2 ** $retry));
            }
        }
    }

    protected function render(ApiResource $captureResource, Generic $request): void
    {
        $model = $request->getModel();
        Assert::isInstanceOf($model, ArrayAccess::class);
        // A replay contains the original creation response, even after the session closed.
        if ($this->sessions->canBeOpen($model) && $captureResource instanceof Session &&
            Session::STATUS_OPEN === $captureResource->status && !empty($captureResource->url)
        ) {
            parent::render($captureResource, $request);
        }
    }

    protected function processNotNew(ArrayObject $model, Generic $request): void
    {
        // This is a pending checkout. The upstream capture action handles authorized payments.
        $this->gateway->execute(new Sync($model));
        $session = $this->sessions->find($this->gateway, $model);
        if (null !== $session) {
            $this->render($session, $request);
        }
    }

    private function buildIdempotencyKey(PaymentInterface $payment): string
    {
        $order = $payment->getOrder();
        Assert::notNull($order);
        $orderToken = $order->getTokenValue();
        Assert::stringNotEmpty($orderToken);

        return 'sylius-checkout-v1-' . hash('sha256', json_encode([$orderToken, $payment->getId()], \JSON_THROW_ON_ERROR));
    }
}
