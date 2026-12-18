<?php

declare(strict_types=1);

namespace FluxSE\SyliusPayumStripePlugin\CheckoutSession;

use Payum\Core\Security\TokenInterface;
use Payum\Core\Storage\IdentityInterface;
use Payum\Core\Storage\StorageInterface;

final class CheckoutTokenStorage implements StorageInterface
{
    private StorageInterface $storage;

    private CheckoutTokens $tokens;

    public function __construct(StorageInterface $storage, CheckoutTokens $tokens)
    {
        $this->storage = $storage;
        $this->tokens = $tokens;
    }

    public function create(): object
    {
        return $this->storage->create();
    }

    public function support($model): bool
    {
        return $this->storage->support($model);
    }

    public function update($model): void
    {
        $this->storage->update($model);
    }

    public function delete($model): void
    {
        // Signed Checkout references have no record to delete.
        if ($model instanceof TokenInterface && 0 === strpos($model->getHash(), CheckoutTokens::PREFIX)) {
            return;
        }

        $this->storage->delete($model);
    }

    public function find($id): ?object
    {
        if (is_string($id) && 0 === strpos($id, CheckoutTokens::PREFIX)) {
            return $this->tokens->find($id, CheckoutTokens::RETURN);
        }

        return $this->storage->find($id);
    }

    public function findBy(array $criteria): array
    {
        return $this->storage->findBy($criteria);
    }

    public function identify($model): IdentityInterface
    {
        return $this->storage->identify($model);
    }
}
