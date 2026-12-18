<?php

declare(strict_types=1);

namespace Tests\FluxSE\SyliusPayumStripePlugin\Behat\Context\Ui\Shop;

use Behat\Mink\Driver\BrowserKitDriver;
use Behat\MinkExtension\Context\RawMinkContext;
use DateTimeImmutable;
use Doctrine\Persistence\ObjectManager;
use Payum\Core\Payum;
use Payum\Core\Request\GetToken;
use Payum\Core\Security\TokenInterface;
use Payum\Core\Storage\IdentityInterface;
use RuntimeException;
use Sylius\Behat\Page\Shop\Checkout\CompletePageInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\Repository\OrderRepositoryInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;
use Tests\FluxSE\SyliusPayumStripePlugin\Behat\Mocker\Api\StatefulCheckoutSessionStorage;
use Webmozart\Assert\Assert;

final class StripeCheckoutSessionConcurrencyContext extends RawMinkContext
{
    private ?string $directory = null;

    private ?string $firstReturnUrl = null;

    private const CHECKOUT_URL = 'https://checkout.stripe.com/c/pay/cs_A';

    /** @var Process[] */
    private array $processes = [];

    public function __construct(
        private StatefulCheckoutSessionStorage $stripe,
        private CompletePageInterface $summaryPage,
        private OrderRepositoryInterface $orderRepository,
        private ObjectManager $objectManager,
        private Payum $payum,
        private string $environment,
        private bool $debug,
    ) {
    }

    /** @AfterScenario @stripe_checkout_session_concurrency */
    public function cleanUpRequests(): void
    {
        foreach ($this->processes as $process) {
            if ($process->isRunning()) {
                $process->stop(0);
            }
        }

        $this->processes = [];
        $this->firstReturnUrl = null;
        if (null !== $this->directory) {
            (new Filesystem())->remove($this->directory);
            $this->directory = null;
        }
    }

    /** @When I confirm my order with two overlapping captures and no session lock */
    public function iConfirmMyOrderWithOverlappingCaptures(): void
    {
        $first = $this->captureConcurrently();
        $this->releaseFirst();
        $this->assertCheckoutRedirect($first);
    }

    /** @When I pay an order whose payment was created three days ago */
    public function iPayAnOrderWithAnOldPayment(): void
    {
        $url = $this->prepareCaptures(false);
        $payment = $this->order()->getLastPayment();
        Assert::notNull($payment);
        $payment->setCreatedAt(new DateTimeImmutable('-3 days'));
        $this->objectManager->flush();

        $this->assertCheckoutRedirect($this->startRequest($url, 'old-payment', false));
    }

    /** @When the second capture reaches Checkout while the first response is delayed */
    public function theSecondCaptureReachesCheckout(): void
    {
        $this->captureConcurrently();
    }

    /** @When the first capture resumes after the webhook */
    public function theFirstCaptureResumes(): void
    {
        $this->releaseFirst();
        $this->firstReturnUrl = $this->finishRequest($this->processes[0], 302);
    }

    /** @When I follow the first capture's return URL */
    public function iFollowTheFirstCaptureReturnUrl(): void
    {
        Assert::string($this->firstReturnUrl);
        Assert::notSame($this->firstReturnUrl, self::CHECKOUT_URL);
        $this->getSession()->visit($this->firstReturnUrl);
        Assert::same($this->getSession()->getStatusCode(), 200);
    }

    /** @When I retry the same capture after Stripe rejects the Checkout parameters */
    public function iRetryAfterStripeRejectsTheParameters(): void
    {
        $url = $this->prepareCaptures(false);
        $invalid = $this->startRequest($url, 'invalid', false);
        Assert::same($this->finishRequest($invalid, 500), null);
        Assert::same($this->stripe->getSessions(), []);
        $payment = $this->order()->getLastPayment();
        Assert::notNull($payment);
        Assert::keyNotExists($payment->getDetails(), 'id');
        Assert::same($payment->getState(), PaymentInterface::STATE_NEW);

        $retry = $this->startRequest($url, 'retry', false);
        $this->assertCheckoutRedirect($retry);
    }

    /** @When I use a capture token after its payment was cancelled */
    public function iUseACaptureTokenForACancelledPayment(): void
    {
        $url = $this->prepareCaptures(false);
        $payment = $this->order()->getLastPayment();
        Assert::notNull($payment);
        $payment->setState(PaymentInterface::STATE_CANCELLED);
        $this->objectManager->flush();

        $request = $this->startRequest($url, 'cancelled-payment', false);
        Assert::notSame($this->finishRequest($request, 302), self::CHECKOUT_URL);
        Assert::same($this->stripe->getSessions(), []);
    }

    /** @When I retry my capture after losing the response and Stripe session :sessionId expires */
    public function iRetryAfterTheSessionExpires(string $sessionId): void
    {
        $url = $this->prepareCaptures(false);
        $first = $this->startRequest($url, 'first', false);
        $this->waitForMarker('response-first', $first);
        $first->stop(0);
        $this->stripe->expireSession($sessionId);

        $retry = $this->startRequest($url, 'retry', false);
        $location = $this->finishRequest($retry, 302);
        Assert::string($location);
        Assert::notSame($location, self::CHECKOUT_URL);
        Assert::same(array_keys($this->stripe->getSessions()), [$sessionId]);
        $this->assertCreationWasReplayed();
    }

    /** @When I confirm my order with duplicate captures and a native file session lock */
    public function iConfirmMyOrderWithSerializedCaptures(): void
    {
        $url = $this->prepareCaptures(true);
        $first = $this->startRequest($url, 'first', true);
        $this->waitForMarker('response-first', $first);
        $second = $this->startRequest($url, 'second', true);
        $this->waitForMarker('started-second', $second);
        Assert::false(is_file($this->path('entered-second')));
        $this->releaseFirst();
        $this->assertCheckoutRedirect($first);
        $this->assertCheckoutRedirect($second);
    }

    /** @Then Stripe should have created only session :sessionId for the order payment */
    public function stripeShouldHaveCreatedOnlyOneSession(string $sessionId): void
    {
        Assert::same(array_keys($this->stripe->getSessions()), [$sessionId]);
        $order = $this->order();
        Assert::count($order->getPayments(), 1);
        Assert::eq($order->getLastPayment()?->getId(), $this->identityForSession($sessionId)->getId());
    }

    private function captureConcurrently(): Process
    {
        $url = $this->prepareCaptures(false);
        $order = $this->order();
        $payment = $order->getLastPayment();
        Assert::notNull($payment);
        $method = $payment->getMethod();
        Assert::isInstanceOf($method, PaymentMethodInterface::class);
        $gatewayName = $method->getGatewayConfig()?->getGatewayName();
        Assert::string($gatewayName);
        $otherToken = $this->payum->getTokenFactory()->createCaptureToken(
            $gatewayName,
            $payment,
            'sylius_shop_order_show',
            ['tokenValue' => $order->getTokenValue(), '_locale' => 'en_US'],
        );
        // The second token is issued from the CLI router context, but both clicks come from the same shop.
        $otherUrl = Request::create($url)->getSchemeAndHttpHost() . Request::create($otherToken->getTargetUrl())->getRequestUri();
        Assert::notSame($url, $otherUrl);

        $first = $this->startRequest($url, 'first', false);
        $this->waitForMarker('response-first', $first);
        $second = $this->startRequest($otherUrl, 'second', false);
        $this->assertCheckoutRedirect($second);
        $this->assertCreationWasReplayed();

        return $first;
    }

    private function assertCreationWasReplayed(): void
    {
        Assert::count(array_filter($this->stripe->getRequests(), static fn (array $operation): bool => 'replay_create_session' === $operation['operation']), 1);
    }

    private function prepareCaptures(bool $nativeSession): string
    {
        $url = $this->confirmOrderUntilCaptureRedirect();
        Assert::same($this->stripe->getSessions(), []);
        Assert::same($this->order()->getLastPayment()?->getDetails(), []);

        $this->directory = sys_get_temp_dir() . '/stripe-checkout-' . bin2hex(random_bytes(8));
        (new Filesystem())->mkdir($this->path('sessions'), 0700);
        if ($nativeSession) {
            (new Filesystem())->dumpFile($this->path('sessions/sess_stripecheckoutconcurrency'), serialize([]));
        }

        return $url;
    }

    private function confirmOrderUntilCaptureRedirect(): string
    {
        $driver = $this->getSession()->getDriver();
        Assert::isInstanceOf($driver, BrowserKitDriver::class);
        $client = $driver->getClient();
        $followRedirects = $client->isFollowingRedirects();
        $client->followRedirects(false);

        try {
            $this->summaryPage->confirmOrder();
            for ($redirect = 0; $redirect < 10; ++$redirect) {
                $response = $client->getResponse();
                Assert::isInstanceOf($response, Response::class);
                Assert::true($response->isRedirection());
                $url = $response->headers->get('Location');
                Assert::string($url);
                if (str_contains($url, '/payment/capture/')) {
                    return $url;
                }

                $client->followRedirect();
            }
        } finally {
            $client->followRedirects($followRedirects);
        }

        throw new RuntimeException('The shop did not redirect to a Payum capture token.');
    }

    private function startRequest(string $url, string $name, bool $nativeSession): Process
    {
        $process = new Process([
            \PHP_BINARY,
            dirname(__DIR__, 3) . '/Resources/fixtures/concurrent_checkout_request.php',
        ], dirname(__DIR__, 5), [
            'STRIPE_CHECKOUT_REQUEST_BARRIER' => $this->directory,
            'STRIPE_CHECKOUT_REQUEST_NAME' => $name,
        ]);
        $process->setInput(json_encode([
            'url' => $url,
            'directory' => $this->directory,
            'request_name' => $name,
            'native_session' => $nativeSession,
            'environment' => $this->environment,
            'debug' => $this->debug,
        ], \JSON_THROW_ON_ERROR));
        $process->setTimeout(25);
        $process->start();
        $this->processes[] = $process;

        return $process;
    }

    private function waitForMarker(string $marker, Process $process): void
    {
        $deadline = microtime(true) + 20;
        while (!is_file($this->path($marker))) {
            $process->checkTimeout();
            if (!$process->isRunning() || microtime(true) > $deadline) {
                throw new RuntimeException(sprintf(
                    'Capture did not reach "%s". stdout: %s stderr: %s',
                    $marker,
                    $process->getOutput(),
                    $process->getErrorOutput()
                ));
            }

            usleep(10000);
        }
    }

    private function releaseFirst(): void
    {
        (new Filesystem())->touch($this->path('release-first'));
    }

    private function assertCheckoutRedirect(Process $request): void
    {
        Assert::same($this->finishRequest($request, 302), self::CHECKOUT_URL);
    }

    private function finishRequest(Process $process, int $status): ?string
    {
        Assert::same($process->wait(), 0, $process->getErrorOutput());
        $result = json_decode($process->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
        Assert::isArray($result);
        Assert::same($result['status'], $status, $process->getErrorOutput());
        $location = $result['location'];
        Assert::nullOrString($location);

        return $location;
    }

    private function identityForSession(string $sessionId): IdentityInterface
    {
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

        return $identity;
    }

    private function order(): OrderInterface
    {
        $this->objectManager->clear();
        $orders = $this->orderRepository->findAll();
        Assert::count($orders, 1);
        Assert::isInstanceOf($orders[0], OrderInterface::class);

        return $orders[0];
    }

    private function path(string $name): string
    {
        Assert::notNull($this->directory);

        return $this->directory . '/' . $name;
    }
}
