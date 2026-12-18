<?php

declare(strict_types=1);

namespace FluxSE\SyliusPayumStripePlugin\CheckoutSession;

use FluxSE\SyliusPayumStripePlugin\Api\Payum\AfterUrlProviderInterface;
use JsonException;
use Payum\Core\Model\Token;
use Payum\Core\Storage\StorageInterface;
use Sylius\Bundle\PayumBundle\Model\GatewayConfigInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Webmozart\Assert\Assert;

final class CheckoutTokens
{
    public const PREFIX = 'stripe_checkout_v1.';

    public const NOTIFY = 'notify';

    public const RETURN = 'return';

    private const RETURN_LIFETIME = 172800;

    private StorageInterface $payments;

    private UrlGeneratorInterface $urls;

    private string $secret;

    private AfterUrlProviderInterface $returnProvider;

    private ?string $returnOrigin;

    public function __construct(
        StorageInterface $payments,
        UrlGeneratorInterface $urls,
        string $secret,
        AfterUrlProviderInterface $returnProvider,
        ?string $returnOrigin = null
    ) {
        Assert::stringNotEmpty($secret);
        $this->payments = $payments;
        $this->urls = $urls;
        $this->secret = $secret;
        $this->returnProvider = $returnProvider;
        $this->returnOrigin = $returnOrigin;
    }

    public function createNotifyToken(PaymentInterface $payment, string $gateway): Token
    {
        return $this->create($payment, $gateway, self::NOTIFY);
    }

    public function createReturnUrl(PaymentInterface $payment, string $gateway): string
    {
        return $this->create($payment, $gateway, self::RETURN)->getTargetUrl();
    }

    public function find(string $hash, string $purpose): ?Token
    {
        $parts = explode('.', $hash);
        if (count($parts) !== 4 || self::PREFIX !== $parts[0] . '.' || $purpose !== $parts[1] ||
            !hash_equals($this->signature(implode('.', array_slice($parts, 0, 3))), $parts[3])
        ) {
            return null;
        }

        $encoded = base64_decode(strtr($parts[2], '-_', '+/'), true);
        if (false === $encoded) {
            return null;
        }

        try {
            $claims = json_decode($encoded, true, 4, \JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return null;
        }
        if (!is_array($claims) || !is_string($claims['payment'] ?? null) || !is_string($claims['gateway'] ?? null) ||
            !is_int($claims['created_at'] ?? null)
        ) {
            return null;
        }
        $payment = $this->payments->find($claims['payment']);
        if (!$payment instanceof PaymentInterface) {
            return null;
        }
        $createdAt = $payment->getCreatedAt();
        if (null === $createdAt || $createdAt->getTimestamp() !== $claims['created_at']) {
            return null;
        }

        // The cart payment can be much older than its Stripe session or intent.
        $stripeCreatedAt = $payment->getDetails()['created'] ?? null;
        if (self::RETURN === $purpose && is_int($stripeCreatedAt) && time() >= $stripeCreatedAt + self::RETURN_LIFETIME) {
            return null;
        }

        $method = $payment->getMethod();
        $config = $method instanceof PaymentMethodInterface ? $method->getGatewayConfig() : null;
        if (!$config instanceof GatewayConfigInterface || 'stripe_checkout_session' !== ($config->getConfig()['factory'] ?? $config->getFactoryName()) ||
            $config->getGatewayName() !== $claims['gateway']
        ) {
            return null;
        }

        return $this->create($payment, $claims['gateway'], $purpose);
    }

    private function create(PaymentInterface $payment, string $gateway, string $purpose): Token
    {
        $id = $payment->getId();
        Assert::true(is_int($id) || is_string($id));
        $createdAt = $payment->getCreatedAt();
        Assert::notNull($createdAt);
        $claims = json_encode([
            'payment' => (string) $id,
            'gateway' => $gateway,
            'created_at' => $createdAt->getTimestamp(),
        ], \JSON_THROW_ON_ERROR);
        $payload = self::PREFIX . $purpose . '.' . rtrim(strtr(base64_encode($claims), '+/', '-_'), '=');
        $token = new Token();
        $token->setGatewayName($gateway);
        $token->setDetails($this->payments->identify($payment));
        $token->setHash($payload . '.' . $this->signature($payload));
        $token->setTargetUrl('');
        if (self::RETURN === $purpose) {
            $order = $payment->getOrder();
            Assert::notNull($order);
            $route = $this->returnProvider->getAfterPath($payment);
            $parameters = array_replace(
                ['_locale' => $order->getLocaleCode()],
                $this->returnProvider->getAfterParameters($payment),
                ['payum_token' => $token->getHash()],
            );
            $token->setTargetUrl($this->buildReturnUrl($route, $parameters));
        }

        return $token;
    }

    /** @param array<string, mixed> $parameters */
    private function buildReturnUrl(string $route, array $parameters): string
    {
        if (0 === strpos($route, 'https://') || 0 === strpos($route, 'http://')) {
            [$url, $fragment] = array_pad(explode('#', $route, 2), 2, null);
            [$path, $queryString] = array_pad(explode('?', $url, 2), 2, '');
            $query = array_filter(explode('&', $queryString), static function (string $pair) use ($parameters): bool {
                $name = urldecode(explode('=', $pair, 2)[0]);
                $key = explode('[', $name, 2)[0];

                return '' !== $pair && !array_key_exists($key, $parameters);
            });
            $query[] = http_build_query($parameters, '', '&', \PHP_QUERY_RFC3986);

            return $path . '?' . implode('&', $query) . (null === $fragment ? '' : '#' . $fragment);
        }

        if (null === $this->returnOrigin) {
            return $this->urls->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
        }

        return rtrim($this->returnOrigin, '/') . $this->urls->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_PATH);
    }

    private function signature(string $payload): string
    {
        return hash_hmac('sha256', $payload, $this->secret);
    }
}
