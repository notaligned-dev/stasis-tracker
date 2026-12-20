<?php

declare(strict_types=1);

namespace App\Controller;

use App\Board\TaskRelations;
use App\Board\TaskRelationType;
use App\Entity\User;
use App\Project\ProjectWriteGuard;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/tasks/{taskId}/relations')]
final class TaskRelationController
{
    public function __construct(private TaskRelations $relations, private ProjectWriteGuard $writes)
    {
    }

    #[Route('', methods: ['GET'])]
    #[Route('/candidates', methods: ['GET'], defaults: ['search' => true])]
    public function read(#[CurrentUser] ?User $user, string $taskId, Request $request, bool $search = false): JsonResponse
    {
        if (null === $user) {
            return $this->respond('unauthenticated');
        }
        $id = $this->taskId($taskId);
        if (null === $id) {
            return $this->respond('task_not_found');
        }
        if (!$search) {
            return $this->respond($this->relations->list($id, $user->getId()) ?? 'task_not_found');
        }
        $query = $request->query->all()['query'] ?? '';
        if (!is_string($query) || strlen($query) > 1024 || !mb_check_encoding($query, 'UTF-8') || str_contains($query, "\0")) {
            return $this->respond('invalid_relation');
        }

        return $this->respond($this->relations->candidates($id, $user->getId(), trim($query)) ?? 'task_not_found');
    }

    #[Route('', methods: ['POST'])]
    public function add(#[CurrentUser] ?User $user, string $taskId, Request $request): JsonResponse
    {
        if ($denied = $this->writes->denial($user, $request)) {
            return $denied;
        }
        $id = $this->taskId($taskId);
        if (null === $id) {
            return $this->respond('task_not_found');
        }
        $payload = json_decode($request->getContent());
        $target = $payload->taskId ?? null;
        $type = $payload->type ?? null;
        if (!$payload instanceof \stdClass || count(get_object_vars($payload)) !== 2
            || !is_int($target) || null === $this->taskId((string) $target)
            || !is_string($type) || null === $relationType = TaskRelationType::tryFrom($type)) {
            return $this->respond('invalid_relation');
        }

        return $this->writes->inTaskContext($user, $request,
            fn () => $this->respond($this->relations->add($id, $target, $relationType, $user->getId()), 201));
    }

    #[Route('/{relationId}', methods: ['DELETE'])]
    public function remove(#[CurrentUser] ?User $user, string $taskId, string $relationId, Request $request): JsonResponse
    {
        if ($denied = $this->writes->denial($user, $request)) {
            return $denied;
        }
        $id = $this->taskId($taskId);
        if (null === $id || 1 !== preg_match('/\A[1-9][0-9]{0,18}\z/', $relationId)
            || (19 === strlen($relationId) && strcmp($relationId, '9223372036854775807') > 0)) {
            return $this->respond('task_not_found');
        }

        return $this->writes->inTaskContext($user, $request,
            fn () => $this->respond($this->relations->remove($id, $relationId, $user->getId())));
    }

    private function taskId(string $value): ?int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);

        return false === $id || (string) $id !== $value ? null : $id;
    }

    private function respond(array|string $data, int $success = 200): JsonResponse
    {
        $status = match ($data) {
            'unauthenticated' => 401,
            'invalid_relation' => 400,
            'task_not_found' => 404,
            'relation_unavailable' => 409,
            default => $success,
        };

        return new JsonResponse(is_string($data) ? ['error' => $data] : $data, $status, ['Cache-Control' => 'no-store']);
    }
}
