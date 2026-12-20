<?php

declare(strict_types=1);

namespace App\Controller;

use App\Board\TaskSubtasks;
use App\Entity\User;
use App\Project\ProjectWriteGuard;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/tasks/{taskId}', requirements: ['taskId' => '\d+', 'childId' => '\d+'])]
final class TaskSubtaskController
{
    public function __construct(private TaskSubtasks $subtasks, private ProjectWriteGuard $writes)
    {
    }

    #[Route('/subtask-candidates', methods: ['GET'])]
    public function candidates(#[CurrentUser] ?User $user, string $taskId, Request $request): JsonResponse
    {
        if (null === $user) {
            return $this->respond('unauthenticated');
        }
        $query = $request->query->all()['query'] ?? '';
        if (!is_string($query) || mb_strlen($query) > 255 || str_contains($query, "\0")) {
            return $this->respond('invalid_subtask');
        }
        $id = $this->id($taskId);
        $items = null === $id ? null : $this->subtasks->candidates($id, $user->getId(), trim($query));

        return $this->respond($items ?? 'task_not_found');
    }

    #[Route('/subtasks', methods: ['POST'])]
    #[Route('', methods: ['PATCH'])]
    public function save(#[CurrentUser] ?User $user, string $taskId, Request $request): JsonResponse
    {
        if ($denied = $this->writes->denial($user, $request)) {
            return $denied;
        }
        $id = $this->id($taskId);
        if (null === $id) {
            return $this->respond('task_not_found');
        }
        $payload = $this->payload($request);
        $creating = $request->isMethod('POST');
        if (null === $payload || [] === $payload || array_diff(array_keys($payload), ['name', 'description'])) {
            return $this->respond('invalid_subtask');
        }
        foreach ($payload as $value) {
            if (!is_string($value) || str_contains($value, "\0")) {
                return $this->respond('invalid_subtask');
            }
        }
        $name = isset($payload['name']) ? trim($payload['name']) : null;
        if ((null === $name && $creating) || '' === $name || (null !== $name && mb_strlen($name) > 255)) {
            return $this->respond('invalid_subtask');
        }
        $description = $payload['description'] ?? null;

        return $this->writes->inTaskContext($user, $request, fn () => $creating
            ? $this->respond($this->subtasks->create($id, $user->getId(), $name, $description ?? ''), 201)
            : $this->respond($this->subtasks->edit($id, $user->getId(), $name, $description)));
    }

    #[Route('/subtasks/{childId}', methods: ['PUT', 'DELETE'])]
    public function relationship(#[CurrentUser] ?User $user, string $taskId, string $childId, Request $request): JsonResponse
    {
        if ($denied = $this->writes->denial($user, $request)) {
            return $denied;
        }
        $parent = $this->id($taskId);
        $child = $this->id($childId);
        if (null === $parent || null === $child) {
            return $this->respond('task_not_found');
        }
        if ($request->isMethod('PUT')) {
            return $this->writes->inTaskContext($user, $request,
                fn () => $this->respond($this->subtasks->link($parent, $child, $user->getId())));
        }
        $target = $this->target($request, optional: true);
        if (null === $target) {
            return $this->respond('invalid_subtask');
        }

        return $this->writes->inTaskContext($user, $request,
            fn () => $this->respond($this->subtasks->detach($parent, $child, $user->getId(), ...$target)));
    }

    #[Route('/placements', methods: ['POST'])]
    public function place(#[CurrentUser] ?User $user, string $taskId, Request $request): JsonResponse
    {
        if ($denied = $this->writes->denial($user, $request)) {
            return $denied;
        }
        $id = $this->id($taskId);
        $target = $this->target($request);
        if (null === $id || null === $target) {
            return $this->respond(null === $id ? 'task_not_found' : 'invalid_subtask');
        }

        return $this->writes->inTaskContext($user, $request,
            fn () => $this->respond($this->subtasks->place($id, $user->getId(), ...$target)));
    }

    private function target(Request $request, bool $optional = false): ?array
    {
        $body = $this->payload($request);
        if ($optional && ('' === $request->getContent() || [] === $body)) {
            return [null, null];
        }
        if (null === $body || count($body) !== 2 || !is_int($body['projectId'] ?? null) || !is_int($body['sectionId'] ?? null)) {
            return null;
        }
        $project = $this->id((string) $body['projectId']);
        $section = $this->id((string) $body['sectionId']);

        return null === $project || null === $section ? null : [$project, $section];
    }

    private function payload(Request $request): ?array
    {
        $payload = json_decode($request->getContent());

        return $payload instanceof \stdClass ? get_object_vars($payload) : null;
    }

    private function id(string $value): ?int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);

        return false === $id || (string) $id !== $value ? null : $id;
    }

    private function respond(array|string $data, int $success = 200): JsonResponse
    {
        $status = match ($data) {
            'unauthenticated' => 401,
            'invalid_subtask' => 400,
            'task_not_found', 'section_not_found' => 404,
            'subtask_unavailable', 'subtask_placement_required', 'placement_exists' => 409,
            default => $success,
        };

        return new JsonResponse(is_string($data) ? ['error' => $data] : $data, $status, ['Cache-Control' => 'no-store']);
    }
}
