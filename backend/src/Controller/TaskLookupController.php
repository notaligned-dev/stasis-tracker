<?php

namespace App\Controller;

use App\Board\TaskLookup;
use App\Entity\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class TaskLookupController
{
    #[Route('/api/tasks/{reference}', methods: ['GET'])]
    public function read(#[CurrentUser] ?User $user, string $reference, TaskLookup $lookup): JsonResponse
    {
        $headers = ['Cache-Control' => 'no-store'];
        if (null === $user) {
            return new JsonResponse(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED, $headers);
        }

        $task = $lookup->find($user, $reference);

        return null === $task
            ? new JsonResponse(['error' => 'task_not_found'], Response::HTTP_NOT_FOUND, $headers)
            : new JsonResponse($task, Response::HTTP_OK, $headers);
    }
}
