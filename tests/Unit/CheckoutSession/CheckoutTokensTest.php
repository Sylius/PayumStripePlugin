<?php

declare(strict_types=1);

namespace Tests\FluxSE\SyliusPayumStripePlugin\Unit\CheckoutSession;

use DateTimeImmutable;
use FluxSE\SyliusPayumStripePlugin\Api\Payum\AfterUrlProvider;
use FluxSE\SyliusPayumStripePlugin\CheckoutSession\CheckoutTokenStorage;
use FluxSE\SyliusPayumStripePlugin\CheckoutSession\CheckoutTokens;
use Payum\Core\Action\GetTokenAction;
use Payum\Core\Model\Identity;
use Payum\Core\Model\Token;
use Payum\Core\Request\GetToken;
use Payum\Core\Storage\StorageInterface;
use PHPUnit\Framework\TestCase;
use Sylius\Bundle\PayumBundle\Model\GatewayConfigInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class CheckoutTokensTest extends TestCase
{
    public function testTheStableNotificationReferenceResolvesOnlyForTheWebhook(): void
    {
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn(42);
        $payment->method('getCreatedAt')->willReturn(new DateTimeImmutable('2026-01-01'));
        $method = $this->createMock(PaymentMethodInterface::class);
        $config = $this->createMock(GatewayConfigInterface::class);
        $config->method('getGatewayName')->willReturn('stripe');
        $config->method('getFactoryName')->willReturn('stripe_checkout_session');
        $method->method('getGatewayConfig')->willReturn($config);
        $payment->method('getMethod')->willReturn($method);
        $identity = new Identity(42, PaymentInterface::class);
        $payments = $this->createMock(StorageInterface::class);
        $payments->method('identify')->with($payment)->willReturn($identity);
        $payments->expects(self::once())->method('find')->with('42')->willReturn($payment);
        $tokens = new CheckoutTokens($payments, $this->createMock(UrlGeneratorInterface::class), 'test-secret', new AfterUrlProvider('checkout_return'));

        $hash = $tokens->createNotifyToken($payment, 'stripe')->getHash();
        self::assertSame($hash, $tokens->createNotifyToken($payment, 'stripe')->getHash());

        $legacy = new Token();
        $legacy->setHash('existing-payum-token');
        $storage = $this->createMock(StorageInterface::class);
        $storage->expects(self::exactly(2))->method('find')->with($legacy->getHash())->willReturn($legacy);
        $browserStorage = new CheckoutTokenStorage($storage, $tokens);
        $getToken = new GetTokenAction(new CheckoutTokenStorage($storage, $tokens, CheckoutTokens::NOTIFY));

        $request = new GetToken($hash);
        $getToken->execute($request);
        self::assertSame($identity, $request->getToken()->getDetails());
        self::assertNull($browserStorage->find($hash));

        $legacyRequest = new GetToken($legacy->getHash());
        $getToken->execute($legacyRequest);
        self::assertSame($legacy, $legacyRequest->getToken());
        self::assertSame($legacy, $browserStorage->find($legacy->getHash()));
    }

    public function testTamperingAndUseAsAReturnTokenAreRejectedBeforeLoadingThePayment(): void
    {
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn(42);
        $payment->method('getCreatedAt')->willReturn(new DateTimeImmutable('2026-01-01'));
        $payments = $this->createMock(StorageInterface::class);
        $payments->method('identify')->willReturn(new Identity(42, PaymentInterface::class));
        $payments->expects(self::never())->method('find');
        $tokens = new CheckoutTokens($payments, $this->createMock(UrlGeneratorInterface::class), 'test-secret', new AfterUrlProvider('checkout_return'));

        $hash = $tokens->createNotifyToken($payment, 'stripe')->getHash();
        self::assertNull($tokens->find($hash . 'a', CheckoutTokens::NOTIFY));
        self::assertNull($tokens->find($hash, CheckoutTokens::RETURN));
    }

    public function testTheReturnReferenceExpiresFromStripeCreationRatherThanCartCreation(): void
    {
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn(42);
        $payment->method('getCreatedAt')->willReturn(new DateTimeImmutable('-5 days'));
        $payment->method('getDetails')->willReturnOnConsecutiveCalls(
            ['created' => (new DateTimeImmutable('-1 hour'))->getTimestamp()],
            ['created' => (new DateTimeImmutable('-3 days'))->getTimestamp()],
        );
        $order = $this->createMock(OrderInterface::class);
        $order->method('getLocaleCode')->willReturn('en_US');
        $payment->method('getOrder')->willReturn($order);
        $method = $this->createMock(PaymentMethodInterface::class);
        $config = $this->createMock(GatewayConfigInterface::class);
        $config->method('getGatewayName')->willReturn('stripe');
        $config->method('getFactoryName')->willReturn('stripe_checkout_session');
        $method->method('getGatewayConfig')->willReturn($config);
        $payment->method('getMethod')->willReturn($method);
        $payments = $this->createMock(StorageInterface::class);
        $payments->method('identify')->willReturn(new Identity(42, PaymentInterface::class));
        $payments->expects(self::exactly(2))->method('find')->with('42')->willReturn($payment);
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->expects(self::exactly(2))->method('generate')->willReturnCallback(
            static function (string $route, array $parameters, int $type): string {
                self::assertSame('checkout_return', $route);
                self::assertSame('en_US', $parameters['_locale']);
                self::assertSame(UrlGeneratorInterface::ABSOLUTE_PATH, $type);

                return '/return?' . http_build_query($parameters);
            },
        );
        $tokens = new CheckoutTokens($payments, $urls, 'test-secret', new AfterUrlProvider('checkout_return'), 'https://shop.example.com:8443');

        $url = $tokens->createReturnUrl($payment, 'stripe');
        self::assertStringStartsWith('https://shop.example.com:8443/return?', $url);
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        $hash = $query['payum_token'] ?? null;
        self::assertIsString($hash);
        $storage = $this->createMock(StorageInterface::class);
        $storage->expects(self::never())->method('find');
        $browserStorage = new CheckoutTokenStorage($storage, $tokens);
        $notifyStorage = new CheckoutTokenStorage($storage, $tokens, CheckoutTokens::NOTIFY);

        self::assertNull($notifyStorage->find($hash));
        $returnToken = $browserStorage->find($hash);
        self::assertInstanceOf(Token::class, $returnToken);
        self::assertSame($url, $returnToken->getTargetUrl());
        self::assertNull($browserStorage->find($hash));
    }

    public function testAnAbsoluteReturnUrlKeepsItsParametersAndReplacesThePayumToken(): void
    {
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn(42);
        $payment->method('getCreatedAt')->willReturn(new DateTimeImmutable());
        $order = $this->createMock(OrderInterface::class);
        $order->method('getLocaleCode')->willReturn('en_US');
        $payment->method('getOrder')->willReturn($order);
        $payments = $this->createMock(StorageInterface::class);
        $payments->method('identify')->willReturn(new Identity(42, PaymentInterface::class));
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->expects(self::never())->method('generate');
        $provider = new AfterUrlProvider('https://store.example.com:8443/return?status=pending&utm.source=email&tag=one&tag=two&payum_token=old&payum_token%5B%5D=old#summary');
        $tokens = new CheckoutTokens($payments, $urls, 'test-secret', $provider);

        $url = $tokens->createReturnUrl($payment, 'stripe');
        self::assertSame(8443, parse_url($url, \PHP_URL_PORT));
        self::assertSame('summary', parse_url($url, \PHP_URL_FRAGMENT));
        $rawQuery = (string) parse_url($url, \PHP_URL_QUERY);
        self::assertStringContainsString('utm.source=email&tag=one&tag=two', $rawQuery);
        self::assertStringNotContainsString('payum_token%5B%5D', $rawQuery);
        parse_str($rawQuery, $query);
        self::assertSame('pending', $query['status']);
        self::assertSame('en_US', $query['_locale']);
        self::assertIsString($query['payum_token']);
        self::assertStringStartsWith(CheckoutTokens::PREFIX . CheckoutTokens::RETURN . '.', $query['payum_token']);
    }
}
