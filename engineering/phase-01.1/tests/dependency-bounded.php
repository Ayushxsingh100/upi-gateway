<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

require __DIR__.'/../concurrency/workers.php';

try {
    bootWorkers($argv);

    $cases = [
        ['12.01', 'fixture-01@example.invalid', true],
        ['100000.00', null, true],
        ['12.345', null, false],
        ['0.99', null, false],
        ['12.01', 'invalid-address', false],
    ];
    foreach ($cases as [$amount, $email, $expected]) {
        $request = Request::create('/api/v1/orders', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'],
            json_encode(['amount' => $amount, 'customer_email' => $email], JSON_THROW_ON_ERROR));
        $validator = Validator::make($request->json()->all(), [
            'amount' => ['required', 'numeric', 'min:1', 'max:100000', 'decimal:0,2'],
            'customer_email' => ['nullable', 'email', 'max:255'],
        ]);
        checkFixture($validator->passes() === $expected, 'Bounded JSON, amount or email contract changed.');
    }
    echo "PASS DEP-BOUNDED-JSON ordinary JSON amounts and email validation\n";

    $routes = new RouteCollection();
    $routes->add('order', new Route('/orders/{id}'));
    $generator = new UrlGenerator($routes, new RequestContext('', 'GET', 'gateway.invalid', 'https'));
    checkFixture($generator->generate('order', ['id' => 'fixture-1'], UrlGenerator::ABSOLUTE_URL)
        === 'https://gateway.invalid/orders/fixture-1', 'Generated origin or path changed.');
    checkFixture($generator->generate('order', ['id' => 'fixture-1']) === '/orders/fixture-1', 'Relative URL changed.');
    echo "PASS DEP-BOUNDED-ROUTE ordinary absolute and relative URL origin\n";
} catch (Throwable $problem) {
    fwrite(STDERR, 'Dependency compatibility check failed: '.$problem->getMessage().PHP_EOL);
    exit(1);
}
