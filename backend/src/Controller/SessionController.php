<?php

namespace App\Controller;

use App\Entity\User;
use App\Project\ProjectWriteGuard;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;
use Symfony\Component\Security\Http\Event\LogoutEvent;

#[Route('/api/auth')]
final class SessionController implements AuthenticationSuccessHandlerInterface, AuthenticationFailureHandlerInterface
{
    private const NO_STORE = ['Cache-Control' => 'no-store'];

    #[Route('/csrf', methods: ['GET'])]
    public function csrf(CsrfTokenManagerInterface $tokens): JsonResponse
    {
        return new JsonResponse([
            'login' => $tokens->getToken('authenticate')->getValue(),
            'logout' => $tokens->getToken('logout')->getValue(),
            'accountAccess' => $tokens->getToken(AccountAccessController::CSRF_TOKEN_ID)->getValue(),
            'projects' => $tokens->getToken(ProjectWriteGuard::CSRF_TOKEN_ID)->getValue(),
        ], headers: self::NO_STORE);
    }

    #[Route('/me', methods: ['GET'])]
    public function me(#[CurrentUser] ?User $user): JsonResponse
    {
        return $this->userResponse($user);
    }

    #[Route('/login', name: 'auth_login', methods: ['POST'])]
    #[Route('/logout', name: 'auth_logout', methods: ['POST'])]
    public function unsupportedRequest(): JsonResponse
    {
        return new JsonResponse(['error' => 'invalid_request'], Response::HTTP_BAD_REQUEST);
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token): Response
    {
        return $this->userResponse($token->getUser());
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        if ($exception instanceof InvalidCsrfTokenException) {
            return new JsonResponse(['error' => 'invalid_csrf_token'], Response::HTTP_FORBIDDEN);
        }

        return new JsonResponse(['error' => 'invalid_credentials'], Response::HTTP_UNAUTHORIZED);
    }

    #[AsEventListener(priority: 10, dispatcher: 'security.event_dispatcher.main')]
    public function onLogout(LogoutEvent $event): void
    {
        $event->setResponse(new Response(status: Response::HTTP_NO_CONTENT));
    }

    private function userResponse(?UserInterface $user): JsonResponse
    {
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED, self::NO_STORE);
        }

        return new JsonResponse(['id' => $user->getId(), 'login' => $user->getUserIdentifier()], headers: self::NO_STORE);
    }
}
