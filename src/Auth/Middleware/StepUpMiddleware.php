<?php

declare(strict_types=1);

namespace Pulsar\Auth\Middleware;

use InvalidArgumentException;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Pulsar\Auth\SecurityContext;
use Pulsar\Http\Message\Response;
use Pulsar\Http\Middleware\MiddlewareInterface;
use Pulsar\Http\ResponseStatus;
use Pulsar\Security\Session\SessionInterface;

use function sprintf;
use function str_contains;

/**
 * Route-level middleware requiring step-up authentication for sensitive operations.
 *
 * Checks for a per-identity step-up timestamp in the session. If missing or expired,
 * returns 403 Forbidden. Identity scoping prevents cross-account step-up inheritance.
 */
final readonly class StepUpMiddleware implements MiddlewareInterface
{
    private const string SESSION_KEY_PREFIX = '_pulsar_step_up';

    /** A step-up lasts at least a minute and at most an hour; the same bounds as TwoFactorConfig. */
    public const int MIN_TIMEOUT_MINUTES = 1;

    public const int MAX_TIMEOUT_MINUTES = 60;

    /**
     * @throws InvalidArgumentException When the timeout is outside MIN_TIMEOUT_MINUTES..MAX_TIMEOUT_MINUTES
     */
    public function __construct(
        private SessionInterface $session,
        private int $timeoutMinutes = 15,
    ) {
        if ($timeoutMinutes < self::MIN_TIMEOUT_MINUTES || $timeoutMinutes > self::MAX_TIMEOUT_MINUTES) {
            throw new InvalidArgumentException(sprintf(
                'A step-up lasts %d to %d minutes; %d was given.',
                self::MIN_TIMEOUT_MINUTES,
                self::MAX_TIMEOUT_MINUTES,
                $timeoutMinutes,
            ));
        }
    }

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        /** @var SecurityContext|null $securityContext */
        $securityContext = $request->getAttribute('_security_context');

        if ($securityContext === null) {
            return $this->forbiddenResponse($request);
        }

        $identity = $securityContext->identity();

        if (!$identity->isAuthenticated()) {
            return $this->forbiddenResponse($request);
        }

        $identityId = $identity->id();
        $sessionKey = self::SESSION_KEY_PREFIX . '[' . $identityId . ']';

        /** @var int|null $stepUpAt */
        $stepUpAt = $this->session->get($sessionKey);

        if ($stepUpAt === null) {
            return $this->forbiddenResponse($request);
        }

        $expiresAt = $stepUpAt + ($this->timeoutMinutes * 60);

        if (time() > $expiresAt) {
            return $this->forbiddenResponse($request);
        }

        return $handler->handle($request);
    }

    /**
     * Mark an identity as step-up authenticated in the session.
     */
    public static function markStepUpAuthenticated(SessionInterface $session, string $identityId): void
    {
        $sessionKey = self::SESSION_KEY_PREFIX . '[' . $identityId . ']';
        $session->set($sessionKey, time());
    }

    /**
     * When this identity last completed a step-up challenge, or null.
     *
     * A step-up challenge is a re-authentication, so `SensitiveOperationMiddleware`
     * accepts it in place of a fresh login when deciding whether a sensitive
     * operation may proceed. Without this reader the two controls would each
     * demand their own credential prompt for the same request.
     */
    public static function stepUpAuthenticatedAt(SessionInterface $session, string $identityId): ?int
    {
        if (!$session->isStarted()) {
            return null;
        }

        $sessionKey = self::SESSION_KEY_PREFIX . '[' . $identityId . ']';

        if (!$session->has($sessionKey)) {
            return null;
        }

        $stamp = $session->getInt($sessionKey, 0);

        return $stamp > 0 ? $stamp : null;
    }

    private function forbiddenResponse(ServerRequestInterface $request): ResponseInterface
    {
        if (str_contains($request->getHeaderLine('Accept'), 'application/json')) {
            return Response::json(
                ['error' => 'Step-up authentication required', 'status' => 403],
                ResponseStatus::Forbidden->value,
            );
        }

        return new Response(
            statusCode: ResponseStatus::Forbidden->value,
            body: 'Step-up authentication required',
        );
    }
}
