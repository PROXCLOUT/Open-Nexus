<?php

declare(strict_types=1);

namespace App\Api;

use App\Nexusd\NexusdException;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** One place that turns every API exception into problem+json. */
#[AsEventListener]
final readonly class ExceptionListener
{
    private const HTTP_CODES = [
        401 => 'auth.unauthorized',
        403 => 'auth.forbidden',
        404 => 'route.not_found',
        405 => 'route.method_not_allowed',
    ];

    public function __construct(private ProblemResponder $problems, private LoggerInterface $logger)
    {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        if (!str_starts_with($request->getPathInfo(), '/api/')) {
            return;
        }

        $e = $event->getThrowable();
        [$status, $code, $params] = match (true) {
            $e instanceof ProblemException => [$e->status, $e->errorCode, $e->params],
            $e instanceof NexusdException => self::fromNexusd($e),
            $e instanceof AccessDeniedException => [403, self::HTTP_CODES[403], []],
            $e instanceof HttpExceptionInterface => [$e->getStatusCode(), self::HTTP_CODES[$e->getStatusCode()] ?? 'request.invalid', []],
            default => [500, 'internal.error', []],
        };
        if ($status >= 500) {
            $this->logger->error($e->getMessage(), ['exception' => $e]);
        }

        $event->setResponse($this->problems->respond($request, $status, $code, $params));
    }

    /**
     * nexusd statuses are never forwarded (a nexusd 401 must not log the user out): only "missing" and "exists"
     * have a meaning for the client, everything else is a bad gateway.
     *
     * @return array{int, string, array<string, string>}
     */
    private static function fromNexusd(NexusdException $e): array
    {
        return match (true) {
            $e->errorCode === 'cell.pending_deletion' => [409, 'environment.not_ready', ['status' => 'pending_deletion']], // the environment was deleted, its cell waits for the purge
            str_ends_with($e->errorCode, '.not_found') => [404, $e->errorCode, []],
            str_ends_with($e->errorCode, '.exists') => [409, $e->errorCode, []],
            str_starts_with($e->errorCode, 'nexusd.') => [502, $e->errorCode, []], // unavailable, key_missing
            default => [502, 'nexusd.error', ['code' => $e->errorCode]],
        };
    }
}
