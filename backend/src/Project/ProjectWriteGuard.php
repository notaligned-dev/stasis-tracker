<?php

namespace App\Project;

use App\Entity\User;
use App\Security\ApiTokenRequestMatcher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class ProjectWriteGuard
{
    public const CSRF_TOKEN_ID = 'projects';
    private const ACCOUNT_HEADER = 'X-Stasis-Account-Id';
    private const PROJECT_HEADER = 'X-Stasis-Project-Id';

    public function __construct(
        private CsrfTokenManagerInterface $tokens,
        private ApiTokenRequestMatcher $tokenRequests,
        private Projects $projects,
    ) {
    }

    public function denial(?User $user, Request $request): ?JsonResponse
    {
        if (null === $user) {
            return new JsonResponse(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED, ['Cache-Control' => 'no-store']);
        }

        $expectedAccount = $request->headers->get(self::ACCOUNT_HEADER);
        if (null !== $expectedAccount && (string) $user->getId() !== $expectedAccount) {
            return new JsonResponse(['error' => 'session_changed'], Response::HTTP_CONFLICT, ['Cache-Control' => 'no-store']);
        }

        // Only a user authenticated by the stateless firewall can write without a session token.
        if (!$this->tokenRequests->matches($request)) {
            $token = new CsrfToken(self::CSRF_TOKEN_ID, $request->headers->get('X-CSRF-Token', ''));
            if (!$this->tokens->isTokenValid($token)) {
                return new JsonResponse(['error' => 'invalid_csrf_token'], Response::HTTP_FORBIDDEN, ['Cache-Control' => 'no-store']);
            }
        }

        $context = $request->headers->get(self::PROJECT_HEADER);
        if (null !== $context) {
            $id = $this->projectId($context);
            if (false === $id || !$this->projects->canWriteFrom($user, $id)) {
                return $this->projectNotFound();
            }
        }

        return null;
    }

    /** Run the write after authentication and CSRF validation by denial(). */
    public function inTaskContext(User $user, Request $request, callable $write): JsonResponse
    {
        $context = $request->headers->get(self::PROJECT_HEADER);
        if (null === $context) {
            return $write();
        }

        $id = $this->projectId($context);

        return (false === $id ? null : $this->projects->writeInContext($user, $id, $write)) ?? $this->projectNotFound();
    }

    private function projectId(string $context): int|false
    {
        return filter_var($context, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
    }

    private function projectNotFound(): JsonResponse
    {
        return new JsonResponse(['error' => 'project_not_found'], Response::HTTP_NOT_FOUND, ['Cache-Control' => 'no-store']);
    }
}
