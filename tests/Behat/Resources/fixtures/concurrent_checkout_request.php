<?php

declare(strict_types=1);

use Stripe\ApiRequestor;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\NativeFileSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\MockFileSessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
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
        !is_string($input['request_name'] ?? null) ||
        !is_bool($input['native_session'] ?? null) ||
        !is_string($input['environment'] ?? null) ||
        !is_bool($input['debug'] ?? null)
    ) {
        throw new RuntimeException('Worker input must contain url, directory, request_name, native_session, environment and debug.');
    }

    $url = $input['url'];
    $directory = $input['directory'];
    $requestName = $input['request_name'];
    $nativeSession = $input['native_session'];
    if (1 !== preg_match('/^[a-zA-Z0-9._-]+$/D', $requestName)) {
        throw new RuntimeException('Worker request_name contains unsupported characters.');
    }

    $sessionDirectory = $directory . '/sessions';
    if (!is_dir($sessionDirectory) && !mkdir($sessionDirectory, 0777, true) && !is_dir($sessionDirectory)) {
        throw new RuntimeException(sprintf('Unable to create session directory "%s".', $sessionDirectory));
    }

    file_put_contents($directory . '/started-' . $requestName, '1');
    if ($nativeSession) {
        $storage = new NativeSessionStorage(
            [
                'name' => 'RACESESSID',
                'save_path' => $sessionDirectory,
                'use_cookies' => false,
                'serialize_handler' => 'php_serialize',
            ],
            new NativeFileSessionHandler($sessionDirectory),
        );
    } else {
        $storage = new MockFileSessionStorage($sessionDirectory, 'RACESESSID');
    }

    $storage->setId('stripecheckoutconcurrency');
    $session = new Session($storage);
    $session->start();
    if ('stripecheckoutconcurrency' !== $session->getId()) {
        throw new RuntimeException('The worker did not retain the shared session ID.');
    }
    file_put_contents($directory . '/entered-' . $requestName, '1');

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
