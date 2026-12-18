<?php

declare(strict_types=1);

namespace Tests\FluxSE\SyliusPayumStripePlugin\Behat\Context\Ui\Shop;

use Behat\Mink\Driver\BrowserKitDriver;
use Behat\MinkExtension\Context\RawMinkContext;
use Doctrine\Persistence\ObjectManager;
use Payum\Core\Payum;
use Payum\Core\Request\Authorize;
use Payum\Core\Request\GetToken;
use Payum\Core\Security\TokenInterface;
use Payum\Core\Storage\IdentityInterface;
use Stripe\Checkout\Session;
use Stripe\Event;
use Stripe\PaymentIntent;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\OrderPaymentStates;
use Sylius\Component\Core\Repository\OrderRepositoryInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;
use Tests\FluxSE\SyliusPayumStripePlugin\Behat\Mocker\Api\StatefulCheckoutSessionStorage;
use Webmozart\Assert\Assert;

final class StripeCheckoutSessionLifecycleContext extends RawMinkContext
{
    public function __construct(
        private StatefulCheckoutSessionStorage $stripe,
        private OrderRepositoryInterface $orderRepository,
        private ObjectManager $objectManager,
        private Payum $payum,
        private RouterInterface $router
    ) {
    }

    /** @BeforeScenario @stripe_checkout_session_lifecycle
     *  @AfterScenario @stripe_checkout_session_lifecycle
     */
    public function resetStripe(): void
    {
        $this->stripe->stop();
    }

    /** @Given Stripe creates the PaymentIntent :creationTime */
    public function stripeCreatesThePaymentIntent(string $creationTime): void
    {
        Assert::oneOf($creationTime, ['when the session is created', 'when the payment is confirmed']);
        $this->stripe->start('when the payment is confirmed' === $creationTime);
    }

    /** @Then Stripe session :sessionId should reference the current order payment */
    public function stripeSessionShouldReferenceTheCurrentOrderPayment(string $sessionId): void
    {
        $payment = $this->paymentForSession($sessionId);
        Assert::same($this->order()->getLastPayment()?->getId(), $payment->getId());
        Assert::count($this->stripe->getSessions(), 1);
        $this->assertStoredResourceMatchesSession($payment, $sessionId);
        Assert::same($this->getSession()->getCurrentUrl(), $this->stripe->getSession($sessionId)['url']);
    }

    /** @When I return to the shop using Stripe session :sessionId :result URL */
    public function iReturnUsingTheCheckoutUrl(string $sessionId, string $result): void
    {
        Assert::oneOf($result, ['cancellation', 'success']);
        $url = $this->stripe->getSession($sessionId)['cancellation' === $result ? 'cancel_url' : 'success_url'];
        Assert::string($url);
        $this->getSession()->visit($url);
        Assert::same($this->getSession()->getStatusCode(), 200);
    }

    /** @When Stripe reports :interruption for session :sessionId */
    public function stripeReportsAnInterruption(string $interruption, string $sessionId): void
    {
        $intentId = $this->stripe->getSession($sessionId)['payment_intent'];
        Assert::string($intentId);
        $parameters = match ($interruption) {
            'card declined' => ['last_payment_error' => ['code' => 'card_declined']],
            'customer authentication required' => ['status' => PaymentIntent::STATUS_REQUIRES_ACTION],
            default => throw new \LogicException(sprintf('Unknown Checkout interruption "%s".', $interruption)),
        };
        $this->stripe->updatePaymentIntent($intentId, $parameters);
    }

    /** @When I reopen the shop payment page without following the Stripe cancellation URL */
    public function iReopenTheShopPaymentPage(): void
    {
        $url = $this->router->generate('sylius_shop_order_show', [
            'tokenValue' => $this->order()->getTokenValue(),
            '_locale' => 'en_US',
        ]);
        $this->getSession()->visit($url);
    }

    /** @Then Stripe should still have only session :sessionId for the same payment */
    public function stripeShouldStillHaveOnlyOneSession(string $sessionId): void
    {
        Assert::same(array_keys($this->stripe->getSessions()), [$sessionId]);
        $this->assertStoredResourceMatchesSession($this->paymentForSession($sessionId), $sessionId);
        Assert::same($this->getSession()->getCurrentUrl(), $this->stripe->getSession($sessionId)['url']);
    }

    /** @Then Stripe session :sessionId should have status :status */
    public function stripeSessionShouldHaveStatus(string $sessionId, string $status): void
    {
        Assert::same($this->stripe->getSession($sessionId)['status'], $status);
    }

    /** @Then Stripe session :sessionId should be expired */
    public function stripeSessionShouldBeExpired(string $sessionId): void
    {
        Assert::same($this->stripe->getSession($sessionId)['status'], Session::STATUS_EXPIRED);
    }

    /** @Then Stripe session :sessionId should reference a new payment for the same order as :previousSessionId */
    public function stripeSessionShouldReferenceANewPayment(string $sessionId, string $previousSessionId): void
    {
        $previousPayment = $this->paymentForSession($previousSessionId);
        $payment = $this->paymentForSession($sessionId);
        Assert::notEq($payment->getId(), $previousPayment->getId());
        Assert::same($payment->getOrder()?->getId(), $previousPayment->getOrder()?->getId());
        Assert::count($this->order()->getPayments(), 2);
        Assert::count($this->stripe->getSessions(), 2);
        $this->assertStoredResourceMatchesSession($payment, $sessionId);
    }

    /** @Then Stripe session :previousSessionId should have expired before session :sessionId was created */
    public function stripeSessionShouldHaveExpiredBeforeTheNextWasCreated(string $previousSessionId, string $sessionId): void
    {
        $operations = array_map(static fn (array $request): string => $request['operation'] . ':' . $request['id'], $this->stripe->getRequests());
        $expired = array_search('expire_session:' . $previousSessionId, $operations, true);
        $created = array_search('create_session:' . $sessionId, $operations, true);
        Assert::integer($expired);
        Assert::integer($created);
        Assert::lessThan($expired, $created);
    }

    /** @When I complete Stripe session :sessionId and deliver its signed webhook without returning to the shop */
    public function iCompleteStripeSessionAndDeliverItsWebhook(string $sessionId): void
    {
        $this->stripe->complete($sessionId);
        $payload = json_encode([
            'id' => 'evt_completed_' . $sessionId,
            'object' => 'event',
            'type' => Event::CHECKOUT_SESSION_COMPLETED,
            'data' => ['object' => $this->stripe->getSession($sessionId)],
        ], \JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $payload, 'whsec_test');
        $url = $this->router->generate('payum_notify_do_unsafe', ['gateway' => 'stripe_checkout_session']);
        $driver = $this->getSession()->getDriver();
        Assert::isInstanceOf($driver, BrowserKitDriver::class);
        $client = $driver->getClient();
        $client->request('POST', $url, [], [], [
            'HTTP_STRIPE_SIGNATURE' => sprintf('t=%d,v1=%s', $timestamp, $signature),
        ], $payload);
        $response = $client->getResponse();
        Assert::isInstanceOf($response, Response::class);
        Assert::true($response->isSuccessful());
    }

    /** @When I submit another Payum authorization for Stripe session :sessionId */
    public function iSubmitAnotherAuthorization(string $sessionId): void
    {
        $payment = $this->paymentForSession($sessionId);
        $order = $payment->getOrder();
        Assert::notNull($order);
        $token = $this->payum->getTokenFactory()->createAuthorizeToken(
            'stripe_checkout_session',
            $payment,
            'sylius_shop_order_show',
            ['tokenValue' => $order->getTokenValue(), '_locale' => $order->getLocaleCode()],
        );
        $reply = $this->payum->getGateway('stripe_checkout_session')->execute(new Authorize($token), true);

        Assert::null($reply);
    }

    /** @Then Stripe session :sessionId should still await manual capture */
    public function stripeSessionShouldStillAwaitManualCapture(string $sessionId): void
    {
        $intentId = $this->stripe->getSession($sessionId)['payment_intent'];
        Assert::string($intentId);
        Assert::same($this->stripe->retrievePaymentIntent($intentId)->status, PaymentIntent::STATUS_REQUIRES_CAPTURE);
    }

    /** @Then the payment for Stripe session :sessionId should be completed and the order paid */
    public function thePaymentShouldBeCompletedAndTheOrderPaid(string $sessionId): void
    {
        $payment = $this->paymentForSession($sessionId);
        Assert::same($payment->getState(), PaymentInterface::STATE_COMPLETED);
        $this->assertStoredResourceMatchesSession($payment, $sessionId);
        $details = $payment->getDetails();
        if (PaymentIntent::OBJECT_NAME === ($details['object'] ?? null)) {
            Assert::same($details['status'] ?? null, PaymentIntent::STATUS_SUCCEEDED);
        } else {
            Assert::same($details['status'] ?? null, Session::STATUS_COMPLETE);
            Assert::same($details['payment_status'] ?? null, Session::PAYMENT_STATUS_PAID);
        }
        Assert::same($this->order()->getPaymentState(), OrderPaymentStates::STATE_PAID);
    }

    /** @Then the payment for Stripe session :sessionId should have state :state */
    public function thePaymentShouldHaveState(string $sessionId, string $state): void
    {
        Assert::same($this->paymentForSession($sessionId)->getState(), $state);
    }

    private function paymentForSession(string $sessionId): PaymentInterface
    {
        $this->objectManager->clear();
        $metadata = $this->stripe->getSession($sessionId)['metadata'];
        Assert::isArray($metadata);
        $hash = $metadata['token_hash'];
        Assert::string($hash);
        $request = new GetToken($hash);
        $this->payum->getGateway('stripe_checkout_session')->execute($request);
        $token = $request->getToken();
        Assert::isInstanceOf($token, TokenInterface::class);
        $identity = $token->getDetails();
        Assert::isInstanceOf($identity, IdentityInterface::class);
        $payment = $this->payum->getStorage($identity->getClass())->find($identity);
        Assert::isInstanceOf($payment, PaymentInterface::class);

        return $payment;
    }

    private function order(): OrderInterface
    {
        $this->objectManager->clear();
        $orders = $this->orderRepository->findAll();
        Assert::count($orders, 1);
        Assert::isInstanceOf($orders[0], OrderInterface::class);

        return $orders[0];
    }

    private function assertStoredResourceMatchesSession(PaymentInterface $payment, string $sessionId): void
    {
        $session = $this->stripe->getSession($sessionId);
        $expectedId = $session['payment_intent'] ?? $sessionId;
        Assert::same($payment->getDetails()['id'] ?? null, $expectedId);
    }
}
