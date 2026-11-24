<?php

declare(strict_types=1);

namespace App\Bulk;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Runs a single-action controller method for one bulk item: a synthetic request carries the body of the single action and the capability
 * of that action (`x-item-capability`), so `Access` decides exactly as it does for the single call.
 */
final readonly class BulkCall
{
    public function __construct(private RequestStack $requests)
    {
    }

    /**
     * @template T
     *
     * @param array<string, mixed>   $body
     * @param \Closure(Request): T   $action
     *
     * @return T
     */
    public function run(Request $base, string $capability, array $body, \Closure $action): mixed
    {
        $request = Request::create($base->getPathInfo(), 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $base->getClientIp() ?? '127.0.0.1'], json_encode($body === [] ? new \stdClass() : $body, JSON_THROW_ON_ERROR));
        foreach ($base->attributes->all() as $key => $value) {
            str_starts_with((string) $key, '_') && !in_array($key, ['_controller', '_route', '_route_params', '_cap'], true) && $request->attributes->set($key, $value);
        }
        $request->attributes->set('_cap', $capability);

        $this->requests->push($request);
        try {
            return $action($request);
        } finally {
            $this->requests->pop();
        }
    }
}
