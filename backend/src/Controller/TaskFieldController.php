<?php

declare(strict_types=1);

namespace App\Controller;

use App\Board\TaskFields;
use App\Entity\User;
use App\Project\Projects;
use App\Project\ProjectTaskFields;
use App\Project\ProjectWriteGuard;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class TaskFieldController
{
    public function __construct(
        private TaskFields $fields,
        private ProjectTaskFields $definitions,
        private Projects $projects,
        private ProjectWriteGuard $writes,
    ) {
    }

    #[Route('/api/projects/{id}/task-fields', methods: ['GET'])]
    public function definitions(#[CurrentUser] ?User $user, string $id): JsonResponse
    {
        $projectId = $this->ownedProject($user, $id, includeArchived: true);

        return $projectId instanceof JsonResponse ? $projectId : $this->respond($this->definitions->list($projectId));
    }

    #[Route('/api/projects/{id}/task-fields', methods: ['POST'])]
    #[Route('/api/projects/{id}/task-fields/{key}', methods: ['PATCH'])]
    public function saveDefinition(#[CurrentUser] ?User $user, string $id, Request $request, ?string $key = null): JsonResponse
    {
        if (null !== $denial = $this->writes->denial($user, $request)) {
            return $denial;
        }
        $projectId = $this->ownedProject($user, $id);
        if ($projectId instanceof JsonResponse) {
            return $projectId;
        }
        if ($request->isMethod('PATCH') && null === $key) {
            return $this->error('task_field_not_found', 404);
        }
        $input = json_decode($request->getContent(), true);
        $expected = null === $key ? ['name', 'type'] : ['name'];
        if (!is_array($input) || array_diff($expected, array_keys($input))
            || array_diff(array_keys($input), [...$expected, 'options'])
            || (array_key_exists('options', $input) && !is_array($input['options']))) {
            return $this->error('invalid_task_field', 422);
        }

        try {
            $field = null === $key
                ? $this->definitions->create($projectId, $input['name'], $input['type'], $input['options'] ?? null)
                : $this->definitions->rename($projectId, $key, $input['name'], $input['options'] ?? null);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }

        return null === $field ? $this->error('task_field_not_found', 404) : $this->respond($field, null === $key ? 201 : 200);
    }

    #[Route('/api/tasks/{taskId}/fields', methods: ['GET'])]
    public function values(#[CurrentUser] ?User $user, string $taskId): JsonResponse
    {
        if (null === $user) {
            return $this->error('unauthenticated', 401);
        }
        $id = $this->positiveId($taskId);
        $values = null === $id ? null : $this->fields->list($id, $user->getId());

        return $this->taskValues($values);
    }

    #[Route('/api/tasks/{taskId}/fields/{key}', methods: ['PATCH'])]
    public function saveValue(#[CurrentUser] ?User $user, string $taskId, string $key, Request $request): JsonResponse
    {
        if (null !== $denial = $this->writes->denial($user, $request)) {
            return $denial;
        }
        $id = $this->positiveId($taskId);
        if (null === $id) {
            return $this->taskValues(null);
        }
        $input = json_decode($request->getContent());
        try {
            return $this->writes->inTaskContext($user, $request, fn () => $this->taskValues(
                $this->fields->change($id, $user->getId(), $key, $input instanceof \stdClass ? $input : new \stdClass()),
            ));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 'task_field_not_found' === $exception->getMessage() ? 404 : 422);
        }
    }

    private function ownedProject(?User $user, string $reference, bool $includeArchived = false): int|JsonResponse
    {
        if (null === $user) {
            return $this->error('unauthenticated', 401);
        }
        $id = $this->positiveId($reference);

        return null !== $id && null !== $this->projects->findOwnedBy($user, $id, $includeArchived)
            ? $id : $this->error('project_not_found', 404);
    }

    private function positiveId(string $value): ?int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);

        return false === $id || (string) $id !== $value ? null : $id;
    }

    private function taskValues(?array $values): JsonResponse
    {
        return null === $values ? $this->error('task_not_found', 404) : $this->respond($values);
    }

    private function error(string $error, int $status): JsonResponse
    {
        return $this->respond(['error' => $error], $status);
    }

    private function respond(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store']);
    }
}
