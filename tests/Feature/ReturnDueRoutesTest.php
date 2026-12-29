<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Tests\TestCase;

/**
 * The return due routes must be reached by their own addresses. This app has wildcard routes such as /ajax/returns/{id}/summary that
 * take any word for the id, and the first route that fits wins, so an address placed under one of them is answered by the wrong
 * controller. Calling a controller directly cannot show that, only a request through the router can.
 */
class ReturnDueRoutesTest extends TestCase
{
    public function test_every_return_due_route_is_reached_by_its_own_address_and_not_by_an_earlier_wildcard_route(): void
    {
        $routes = app('router')->getRoutes();
        $due = collect($routes->getRoutes())->filter(fn (Route $route) => str_starts_with((string) $route->getName(), 'returns.due.'));

        $this->assertSame(['returns.due.page', 'returns.due.summary'], $due->map(fn (Route $route) => $route->getName())->sort()->values()->all());
        foreach ($due as $route) {
            $reached = $routes->match(Request::create('/' . ltrim($route->uri(), '/'), 'GET'));

            $this->assertSame($route->getName(), $reached->getName(), '/' . $route->uri() . ' is answered by ' . $reached->getActionName() . ' (' . $reached->uri() . ')');
        }
    }

    public function test_the_bar_and_the_card_are_given_the_summary_address_that_works(): void
    {
        $this->assertSame('/ajax/return-due/summary', route('returns.due.summary', [], false));
        $this->assertSame('/dashboard/returns-due', route('returns.due.page', [], false));
    }
}
