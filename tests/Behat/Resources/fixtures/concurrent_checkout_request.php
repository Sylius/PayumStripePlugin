<?php

declare(strict_types=1);

use Stripe\ApiRequestor;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockFileSessionStorage;
use Tests\FluxSE\SyliusPayumStripePlugin\Application\Kernel;
use Tests\FluxSE\SyliusPayumStripePlugin\Behat\Mocker\Api\RejectUnexpectedStripeRequests;

try {
    require dirname(__DIR__, 4) . '/tests/Application/config/bootstrap.php';

    $stripeHttpClient = new RejectUnexpectedStripeRequests();
    ApiRequestor::setHttpClient($stripeHttpClient);

    $input = json_decode((string) file_get_contents('php://stdin'), true, 512, \JSON_THROW_ON_ERROR);
    if (
        !is_array($input) ||
        !is_string($input['url'] ?? null) ||
        !is_string($input['directory'] ?? null) ||
        !is_string($input['environment'] ?? null) ||
        !is_bool($input['debug'] ?? null)
    ) {
        throw new RuntimeException('Worker input must contain url, directory, environment and debug.');
    }

    $url = $input['url'];
    $directory = $input['directory'];

    $sessionDirectory = $directory . '/sessions';
    if (!is_dir($sessionDirectory) && !mkdir($sessionDirectory, 0777, true) && !is_dir($sessionDirectory)) {
        throw new RuntimeException(sprintf('Unable to create session directory "%s".', $sessionDirectory));
    }

    $storage = new MockFileSessionStorage($sessionDirectory, 'RACESESSID');
    $storage->setId('stripecheckoutconcurrency');
    $session = new Session($storage);
    $session->start();
    if ('stripecheckoutconcurrency' !== $session->getId()) {
        throw new RuntimeException('The worker did not retain the shared session ID.');
    }

    $request = Request::create($url, 'GET', [], ['RACESESSID' => $session->getId()]);
    $request->setSession($session);

    $kernel = new Kernel($input['environment'], $input['debug']);
    $kernel->boot();

    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    $stripeHttpClient->assertNoRequests();
    if ($session->isStarted()) {
        $session->save();
    }

    echo json_encode([
        'status' => $response->getStatusCode(),
        'location' => $response->headers->get('Location'),
    ], \JSON_THROW_ON_ERROR);
    $kernel->shutdown();
} catch (Throwable $exception) {
    fwrite(\STDERR, $exception->getMessage());
    exit(1);
}
