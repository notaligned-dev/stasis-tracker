<?php

namespace App\Controller;

use App\Entity\Project;
use App\Entity\User;
use App\Project\ProjectOrganizationException;
use App\Project\Projects;
use App\Project\ProjectWriteGuard;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/projects')]
final class ProjectController
{
    public function __construct(
        private Projects $projects,
        private ProjectWriteGuard $writeGuard,
    ) {
    }

    #[Route('', methods: ['GET'])]
    public function list(#[CurrentUser] ?User $user): JsonResponse
    {
        if (null === $user) {
            return $this->respond(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->respond(array_map($this->projectData(...), $this->projects->listFor($user)));
    }

    #[Route('/archive', methods: ['GET'])]
    public function archive(#[CurrentUser] ?User $user): JsonResponse
    {
        return null === $user
            ? $this->respond(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED)
            : $this->respond(array_map($this->projectData(...), $this->projects->listFor($user, archived: true)));
    }

    #[Route('/{id}/archive', requirements: ['id' => '\d+'], methods: ['POST', 'DELETE'])]
    public function changeArchive(#[CurrentUser] ?User $user, string $id, Request $request): JsonResponse
    {
        if ($denied = $this->writeGuard->denial($user, $request)) {
            return $denied;
        }
        $projectId = $this->positiveId($id);

        return $this->projectResponse(null === $projectId ? null
            : $this->projects->setArchived($user, $projectId, $request->isMethod('POST')));
    }

    #[Route('/{id}', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(#[CurrentUser] ?User $user, string $id): JsonResponse
    {
        if (null === $user) {
            return $this->respond(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $projectId = $this->positiveId($id);

        return $this->projectResponse(null === $projectId ? null : $this->projects->findVisibleTo($user, $projectId));
    }

    #[Route('', methods: ['POST'])]
    public function create(#[CurrentUser] ?User $user, Request $request): JsonResponse
    {
        if ($denied = $this->writeGuard->denial($user, $request)) {
            return $denied;
        }

        try {
            $fields = $this->fields($request);
            if (!isset($fields['name'])) {
                return $this->respond(['error' => 'invalid_project'], Response::HTTP_BAD_REQUEST);
            }

            $project = $this->projects->create($user, $fields);
        } catch (ProjectOrganizationException $error) {
            return $this->organizationError($error);
        }

        return $this->respond($this->projectData($project), Response::HTTP_CREATED);
    }

    #[Route('/{id}', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function update(#[CurrentUser] ?User $user, string $id, Request $request): JsonResponse
    {
        if ($denied = $this->writeGuard->denial($user, $request)) {
            return $denied;
        }

        $projectId = $this->positiveId($id);
        if (null === $projectId) {
            return $this->projectResponse(null);
        }

        try {
            $fields = $this->fields($request);
            if (null === $fields) {
                return $this->respond(['error' => 'invalid_project'], Response::HTTP_BAD_REQUEST);
            }

            return $this->projectResponse($this->projects->update($user, $projectId, $fields));
        } catch (ProjectOrganizationException $error) {
            return $this->organizationError($error);
        }
    }

    #[Route('/{id}/members', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function members(#[CurrentUser] ?User $user, string $id): JsonResponse
    {
        if (null === $user) {
            return $this->respond(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $projectId = $this->positiveId($id);
        $project = null === $projectId ? null : $this->projects->findVisibleTo($user, $projectId);
        if (null === $project) {
            return $this->projectNotFound();
        }

        $members = [$this->memberData($project->getOwner(), 'owner')];
        foreach ($project->getMembers() as $member) {
            $members[] = $this->memberData($member, 'member');
        }

        return $this->respond($members);
    }

    #[Route('/{id}/members', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function addMember(#[CurrentUser] ?User $user, string $id, Request $request): JsonResponse
    {
        if ($denied = $this->writeGuard->denial($user, $request)) {
            return $denied;
        }

        $project = $this->ownedProject($user, $id);
        if (null === $project) {
            return $this->projectNotFound();
        }

        $payload = json_decode($request->getContent());
        if (!$payload instanceof \stdClass || ['login'] !== array_keys(get_object_vars($payload))
            || !is_string($payload->login) || !User::isValidLogin($payload->login)) {
            return $this->respond(['error' => 'invalid_project_member'], Response::HTTP_BAD_REQUEST);
        }

        $member = $this->projects->findAccountByLogin($payload->login);
        if (null === $member) {
            return $this->respond(['error' => 'user_not_found'], Response::HTTP_NOT_FOUND);
        }
        if ($member->getId() === $project->getOwnerId()) {
            return $this->respond(['error' => 'project_owner'], Response::HTTP_CONFLICT);
        }

        return $this->projects->addMember($project, $member)
            ? $this->respond($this->memberData($member, 'member')) : $this->projectNotFound();
    }

    #[Route('/{id}/members/{userId}', requirements: ['id' => '\d+', 'userId' => '\d+'], methods: ['DELETE'])]
    public function removeMember(#[CurrentUser] ?User $user, string $id, string $userId, Request $request): JsonResponse
    {
        if ($denied = $this->writeGuard->denial($user, $request)) {
            return $denied;
        }

        $project = $this->ownedProject($user, $id);
        if (null === $project) {
            return $this->projectNotFound();
        }
        $memberId = $this->positiveId($userId);
        if (null === $memberId) {
            return $this->respond(['error' => 'invalid_project_member'], Response::HTTP_BAD_REQUEST);
        }
        if ($memberId === $project->getOwnerId()) {
            return $this->respond(['error' => 'project_owner'], Response::HTTP_CONFLICT);
        }

        return $this->projects->removeMember($project, $memberId)
            ? $this->respond(['id' => $memberId]) : $this->projectNotFound();
    }

    private function ownedProject(User $user, string $id): ?Project
    {
        $projectId = $this->positiveId($id);

        return null === $projectId ? null : $this->projects->findOwnedBy($user, $projectId);
    }

    /** @return array{name?: string, description?: string, code?: ?string, projectSectionId?: ?int}|null */
    private function fields(Request $request): ?array
    {
        $payload = json_decode($request->getContent());
        if (!$payload instanceof \stdClass) {
            return null;
        }

        $fields = get_object_vars($payload);
        foreach ($fields as $field => $value) {
            if ('code' === $field) {
                $fields[$field] = $this->projectCode($value);
            } elseif ('projectSectionId' === $field) {
                if (null !== $value && (!is_int($value) || null === $this->positiveId($value))) {
                    throw new ProjectOrganizationException('invalid_project_section');
                }
            } elseif (!in_array($field, ['name', 'description'], true) || !is_string($value) || str_contains($value, "\0")) {
                return null;
            }
        }

        if (isset($fields['name'])) {
            $name = trim($fields['name']);
            if (1 !== preg_match('/\S/u', $name) || mb_strlen($name, 'UTF-8') > Project::NAME_MAX_LENGTH) {
                return null;
            }
            $fields['name'] = $name;
        }

        return [] === $fields ? null : $fields;
    }

    private function projectCode(mixed $value): ?string
    {
        if (null === $value) {
            return null;
        }
        if (!is_string($value) || str_contains($value, "\0")
            || 1 !== preg_match('/\A[A-Za-z][A-Za-z0-9]{0,7}\z/', trim($value))) {
            throw new ProjectOrganizationException('invalid_project_code');
        }

        return strtoupper(trim($value));
    }

    private function organizationError(ProjectOrganizationException $error): JsonResponse
    {
        $reason = $error->getMessage();
        $status = match ($reason) {
            'project_code_taken' => Response::HTTP_CONFLICT,
            'project_section_not_found' => Response::HTTP_NOT_FOUND,
            default => Response::HTTP_BAD_REQUEST,
        };

        return $this->respond(['error' => $reason], $status);
    }

    private function positiveId(int|string $id): ?int
    {
        $id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);

        return false === $id ? null : $id;
    }

    private function projectResponse(?Project $project): JsonResponse
    {
        return null === $project
            ? $this->projectNotFound()
            : $this->respond($this->projectData($project));
    }

    private function projectNotFound(): JsonResponse
    {
        return $this->respond(['error' => 'project_not_found'], Response::HTTP_NOT_FOUND);
    }

    private function memberData(User $user, string $role): array
    {
        return ['id' => $user->getId(), 'login' => $user->getUserIdentifier(), 'role' => $role];
    }

    private function projectData(Project $project): array
    {
        return [
            'id' => $project->getId(),
            'name' => $project->getName(),
            'description' => $project->getDescription(),
            'ownerId' => $project->getOwnerId(),
        ] + array_filter([
            'code' => $project->getCode(),
            'projectSectionId' => $project->getProjectSectionId(),
            'archivedAt' => $project->getArchivedAt()?->format(\DateTimeInterface::ATOM),
        ], static fn (mixed $value): bool => null !== $value);
    }

    private function respond(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store']);
    }
}
