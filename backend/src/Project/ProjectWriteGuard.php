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

    public function __construct(
        private CsrfTokenManagerInterface $tokens,
        private ApiTokenRequestMatcher $tokenRequests,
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
        if ($this->tokenRequests->matches($request)) {
            return null;
        }

        $token = new CsrfToken(self::CSRF_TOKEN_ID, $request->headers->get('X-CSRF-Token', ''));

        return $this->tokens->isTokenValid($token)
            ? null
            : new JsonResponse(['error' => 'invalid_csrf_token'], Response::HTTP_FORBIDDEN, ['Cache-Control' => 'no-store']);
    }
}
