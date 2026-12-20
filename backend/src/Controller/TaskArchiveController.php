<?php

declare(strict_types=1);

namespace App\Controller;

use App\Board\TaskArchive;
use App\Board\TaskArchiveStore;
use App\Board\TaskDeletion;
use App\Entity\User;
use App\Project\ProjectWriteGuard;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class TaskArchiveController
{
    public function __construct(private TaskArchive $archive, private TaskArchiveStore $store, private ProjectWriteGuard $guard)
    {
    }

    #[Route('/api/projects/{id}/archived-tasks', methods: ['GET'])]
    public function list(#[CurrentUser] ?User $user, string $id): JsonResponse
    {
        if (null === $user) {
            return $this->respond('unauthenticated', 401);
        }
        $projectId = $this->id($id);
        $data = null === $projectId ? null : $this->store->list($projectId, $user->getId());

        return null === $data ? $this->respond('project_not_found', 404) : $this->respond($data);
    }

    #[Route('/api/projects/{id}/tasks/{taskId}/archive-options', methods: ['GET'])]
    public function prepare(#[CurrentUser] ?User $user, string $id, string $taskId, Request $request): JsonResponse
    {
        if (null === $user) {
            return $this->respond('unauthenticated', 401);
        }
        $projectId = $this->id($id);
        $task = $this->id($taskId);
        $intent = $request->query->get('intent');
        if (!in_array($intent, ['unplace', 'archive'], true)) {
            return $this->respond('invalid_task_action', 400);
        }

        return $this->result(null === $projectId || null === $task
            ? 'task_not_found' : $this->archive->prepare($projectId, $task, $user, 'unplace' === $intent));
    }

    #[Route('/api/tasks/{taskId}/archive', methods: ['POST', 'DELETE'])]
    public function change(#[CurrentUser] ?User $user, string $taskId, Request $request): JsonResponse
    {
        if ($denied = $this->guard->denial($user, $request)) {
            return $denied;
        }
        $task = $this->id($taskId);
        if (null === $task) {
            return $this->respond('task_not_found', 404);
        }
        $archived = $request->isMethod('POST');
        $expected = null;
        if ('' !== $request->getContent()) {
            $body = json_decode($request->getContent());
            $expected = $body->projectIds ?? null;
            if (!$archived || !$body instanceof \stdClass || ['projectIds'] !== array_keys(get_object_vars($body))
                || !is_array($expected) || [] === $expected || !array_is_list($expected)
                || array_filter($expected, static fn ($value): bool => !is_int($value) || $value < 1 || $value > 2147483647)) {
                return $this->respond('invalid_task_action', 400);
            }
            sort($expected, SORT_NUMERIC);
        }

        return $this->guard->inTaskContext($user, $request,
            fn () => $this->result($this->archive->change($task, $user->getId(), $archived, $expected)));
    }

    #[Route('/api/tasks/{taskId}', methods: ['DELETE'])]
    public function delete(#[CurrentUser] ?User $user, string $taskId, Request $request, TaskDeletion $deletion): JsonResponse
    {
        if ($denied = $this->guard->denial($user, $request)) {
            return $denied;
        }
        $id = $this->id($taskId);
        if (null === $id) {
            return $this->respond('task_not_found', 404);
        }
        $body = json_decode($request->getContent());
        $confirmation = $body->confirmation ?? null;
        if (!$body instanceof \stdClass || ['confirmation'] !== array_keys(get_object_vars($body))
            || !is_string($confirmation) || 1 !== preg_match('/\A[0-9a-f]{64}\z/', $confirmation)) {
            return $this->respond('invalid_task_action', 400);
        }

        return $this->guard->inTaskContext($user, $request,
            fn () => $this->result($deletion->delete($id, $user, $confirmation)));
    }

    private function id(string $value): ?int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);

        return false === $id || (string) $id !== $value ? null : $id;
    }

    private function result(array|string $result): JsonResponse
    {
        return $this->respond($result, match ($result) {
            'task_not_found' => 404,
            'task_action_unavailable' => 409,
            default => 200,
        });
    }

    private function respond(array|string $data, int $status = 200): JsonResponse
    {
        return new JsonResponse(is_string($data) ? ['error' => $data] : $data, $status, ['Cache-Control' => 'no-store']);
    }
}
