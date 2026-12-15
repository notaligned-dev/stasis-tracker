<?php

namespace App\Controller;

use App\Account\AccountAccess;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

#[Route('/api/auth')]
final class AccountAccessController
{
    public const CSRF_TOKEN_ID = 'accountAccess';

    public function __construct(private AccountAccess $access, private CsrfTokenManagerInterface $tokens)
    {
    }

    #[Route('/invite/check', methods: ['POST'])]
    public function invite(Request $request): JsonResponse
    {
        if (!$this->authorized($request)) {
            return $this->result('invalid_csrf_token', 403);
        }
        $email = $this->access->invitationAddress($this->field($request, 'token'));

        return null === $email ? $this->result('invalid_link', 404) : $this->response(['email' => $email]);
    }

    #[Route('/invite/register', methods: ['POST'])]
    public function register(Request $request): JsonResponse
    {
        if (!$this->authorized($request)) {
            return $this->result('invalid_csrf_token', 403);
        }
        $error = $this->access->register(
            $this->field($request, 'token'), $this->field($request, 'login'),
            $this->field($request, 'password'), $this->field($request, 'confirmation'),
        );

        return $this->actionResult($error, 201);
    }

    #[Route('/recovery/request', methods: ['POST'])]
    public function requestRecovery(Request $request): JsonResponse
    {
        if (!$this->authorized($request)) {
            return $this->result('invalid_csrf_token', 403);
        }
        $accepted = $this->access->requestRecovery($this->field($request, 'email'), $request->getClientIp() ?? 'unknown');

        return $accepted ? $this->response(['status' => 'accepted'], 202) : $this->result('invalid_email', 422);
    }

    #[Route('/recovery/check', methods: ['POST'])]
    public function checkReset(Request $request): JsonResponse
    {
        if (!$this->authorized($request)) {
            return $this->result('invalid_csrf_token', 403);
        }

        return $this->access->canReset($this->field($request, 'token'))
            ? $this->response(['status' => 'ok'])
            : $this->result('invalid_link', 404);
    }

    #[Route('/recovery/reset', methods: ['POST'])]
    public function reset(Request $request): JsonResponse
    {
        if (!$this->authorized($request)) {
            return $this->result('invalid_csrf_token', 403);
        }
        $error = $this->access->reset(
            $this->field($request, 'token'), $this->field($request, 'password'), $this->field($request, 'confirmation'),
        );

        return $this->actionResult($error, 200);
    }

    private function authorized(Request $request): bool
    {
        return $this->tokens->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $this->field($request, '_csrf_token')));
    }

    private function field(Request $request, string $name): string
    {
        $value = $request->request->all()[$name] ?? null;

        return is_string($value) ? $value : '';
    }

    private function actionResult(?string $error, int $success): JsonResponse
    {
        return match ($error) {
            null => $this->response(['status' => 'ok'], $success),
            'invalid_link' => $this->result($error, 404),
            'login_taken' => $this->result($error, 409),
            default => $this->result($error, 422),
        };
    }

    private function result(string $error, int $status): JsonResponse
    {
        return $this->response(['error' => $error], $status);
    }

    private function response(array $body, int $status = 200): JsonResponse
    {
        return new JsonResponse($body, $status, [
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}

