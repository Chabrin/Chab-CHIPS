<?php

namespace Tests\Feature;

use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * A route that names a controller or a method that does not exist loads fine and then fails when someone opens it, and it makes
 * `php artisan route:list` stop. This catches that for the payroll deduction screens (Scheduled Deductions, HELB Loans, Akiba upload),
 * where a route was once written without its controller's namespace and for a method that had not been written.
 */
class RoutesPointToRealControllersTest extends TestCase
{
    private const PREFIXES = ['payroll/scheduled-deduction', 'payroll/helbloans', 'ajax/deductions/helb', 'payroll/akiba-uploads'];

    private function deductionRoutes(): array
    {
        return array_values(array_filter(
            iterator_to_array(Route::getRoutes()),
            fn (LaravelRoute $route) => collect(self::PREFIXES)->contains(fn ($prefix) => str_starts_with(ltrim($route->uri(), '/'), $prefix))
        ));
    }

    public function test_every_deduction_route_has_a_controller_and_a_method_that_exist(): void
    {
        $routes = $this->deductionRoutes();
        $this->assertGreaterThan(30, count($routes), 'the routes were found');

        $broken = [];
        foreach ($routes as $route) {
            $action = $route->getAction();
            if (!isset($action['controller'])) {
                continue; // a closure
            }
            [$class, $method] = explode('@', $action['controller']) + [1 => '__invoke'];
            if (!class_exists($class) || !method_exists($class, $method)) {
                $broken[] = implode('|', $route->methods()) . ' /' . ltrim($route->uri(), '/') . ' -> ' . $action['controller'];
            }
        }

        $this->assertSame([], $broken, 'these routes point at a controller or method that does not exist');
    }

    public function test_the_route_list_command_works(): void
    {
        $this->artisan('route:list', ['--path' => 'payroll/scheduled-deductions'])->assertSuccessful();
    }
}
