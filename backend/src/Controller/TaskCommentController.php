<?php

declare(strict_types=1);

namespace App\Controller;

use App\Board\TaskComments;
use App\Entity\User;
use App\Project\ProjectWriteGuard;
use App\Security\ApiTokenRequestMatcher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/tasks/{taskId}/comments')]
final class TaskCommentController
{
    public function __construct(
        private TaskComments $comments,
        private ProjectWriteGuard $writes,
        private ApiTokenRequestMatcher $tokenRequests,
    ) {
    }

    #[Route(methods: ['GET'])]
    public function list(#[CurrentUser] ?User $user, string $taskId): JsonResponse
    {
        if (null === $user) {
            return $this->respond(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->found($this->comments->list($user, $taskId), Response::HTTP_OK);
    }

    #[Route(methods: ['POST'])]
    public function create(#[CurrentUser] ?User $user, string $taskId, Request $request): JsonResponse
    {
        if (null !== $denial = $this->writes->denial($user, $request)) {
            return $denial;
        }

        $input = json_decode($request->getContent());
        try {
            $comment = $this->comments->create(
                $user,
                $taskId,
                $input instanceof \stdClass ? $input : null,
                $this->tokenRequests->matches($request),
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->respond(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->found($comment, Response::HTTP_CREATED);
    }

    private function found(?array $data, int $status): JsonResponse
    {
        return null === $data
            ? $this->respond(['error' => 'task_not_found'], Response::HTTP_NOT_FOUND)
            : $this->respond($data, $status);
    }

    private function respond(array $data, int $status): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store']);
    }
}
