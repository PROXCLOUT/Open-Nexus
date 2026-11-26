<?php

declare(strict_types=1);

namespace App\Tests\Contract;

use App\Security\Capabilities;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Yaml\Yaml;

/** Keeps contracts/openapi.yaml and the code in sync: every operation is routed under its operationId with its x-capability. */
final class ContractTest extends KernelTestCase
{
    private const METHODS = ['get', 'post', 'put', 'patch', 'delete'];

    /** @return array<string, array{string, string, string, string}> operationId => [method, path, capability, serverPrefix] */
    private static function operations(): array
    {
        $spec = Yaml::parseFile(dirname(__DIR__, 4).'/contracts/openapi.yaml');
        $operations = [];
        foreach ($spec['paths'] as $path => $item) {
            foreach (self::METHODS as $method) {
                if (!isset($item[$method])) {
                    continue;
                }
                $op = $item[$method];
                $prefix = ($item['servers'][0]['url'] ?? '/api/v1') === '/' ? '' : '/api/v1';
                $capability = $op['x-capability'] ?? (($op['security'] ?? null) === [] ? 'public' : 'authenticated');
                $operations[$op['operationId']] = [strtoupper($method), $prefix.$path, $capability];
            }
        }

        return $operations;
    }

    public function testContractHasAllOperations(): void
    {
        self::assertCount(668, self::operations());
    }

    public function testEveryOperationIsRoutedWithItsCapability(): void
    {
        self::bootKernel();
        $routes = self::getContainer()->get('router')->getRouteCollection();

        foreach (self::operations() as $id => [$method, $path, $capability]) {
            $route = $routes->get($id);
            self::assertNotNull($route, "operation {$id} is not routed");
            self::assertSame($path, $route->getPath(), "path of {$id}");
            self::assertContains($method, $route->getMethods(), "method of {$id}");
            self::assertSame($capability, $route->getDefault('_cap'), "capability of {$id}");
            self::assertTrue(Capabilities::exists($capability) || Capabilities::isScoped($capability), "capability {$capability} of {$id} is missing in the capability map");
        }
    }

    public function testNoRouteOutsideTheContract(): void
    {
        self::bootKernel();
        $known = array_keys(self::operations());
        foreach (self::getContainer()->get('router')->getRouteCollection() as $name => $route) {
            if (str_starts_with($route->getPath(), '/api/') || str_starts_with($route->getPath(), '/ai/')) {
                self::assertContains($name, $known, "route {$name} ({$route->getPath()}) is not in contracts/openapi.yaml");
            }
        }
    }

    public function testEveryCapabilityInTheMapIsUsedByTheContract(): void
    {
        $used = array_column(self::operations(), 2);
        foreach (array_diff(Capabilities::all(), ['automation.platform', 'support.impersonate.act', 'content.access', 'customer.notes.manage']) as $capability) { // checked in the body of the operation (platform automations, acting impersonation, customer content without a grant: ContentAccess, customer notes in updateCustomer)
            self::assertContains($capability, $used, "capability {$capability} is not used by any operation");
        }
    }
}
