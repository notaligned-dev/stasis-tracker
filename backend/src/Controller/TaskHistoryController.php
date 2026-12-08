<?php

declare(strict_types=1);

namespace App\Controller;

use App\Board\TaskHistoryTimeline;
use App\Entity\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class TaskHistoryController
{
    public function __construct(private TaskHistoryTimeline $history)
    {
    }

    #[Route('/api/tasks/{taskId}/history', methods: ['GET'])]
    public function list(#[CurrentUser] ?User $user, string $taskId, Request $request): JsonResponse
    {
        if (null === $user) {
            return $this->respond(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $page = $this->history->list($user, $taskId, $request->query->all()['cursor'] ?? null);
        } catch (\InvalidArgumentException $exception) {
            return $this->respond(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return null === $page
            ? $this->respond(['error' => 'task_not_found'], Response::HTTP_NOT_FOUND)
            : $this->respond($page, Response::HTTP_OK);
    }

    private function respond(array $data, int $status): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store']);
    }
}
