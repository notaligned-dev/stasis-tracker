<?php

declare(strict_types=1);

namespace App\Controller;

use App\Board\TaskCompletion;
use App\Entity\User;
use App\Project\ProjectWriteGuard;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class TaskCompletionController
{
    public function __construct(private TaskCompletion $completion, private ProjectWriteGuard $writes)
    {
    }

    #[Route('/api/tasks/{taskId}/completion', methods: ['PUT'])]
    public function set(#[CurrentUser] ?User $user, string $taskId, Request $request): JsonResponse
    {
        if ($denied = $this->writes->denial($user, $request)) {
            return $denied;
        }
        $id = filter_var($taskId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        $result = ['error' => 'task_not_found'];
        if (false === $id || (string) $id !== $taskId) {
            return $this->respond($result, 404);
        }
        $data = json_decode($request->getContent(), true);
        if (!is_array($data) || count($data) !== 1 || !is_bool($data['completed'] ?? null)) {
            return $this->respond(['error' => 'invalid_completion'], 400);
        }

        return $this->writes->inTaskContext($user, $request, function () use ($id, $user, $data): JsonResponse {
            $result = $this->completion->set($id, $user->getId(), $data['completed']);
            if (null === $result) {
                return $this->respond(['error' => 'task_not_found'], 404);
            }

            return $this->respond($result, isset($result['error']) ? 409 : 200);
        });
    }

    private function respond(array $data, int $status): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store']);
    }
}

