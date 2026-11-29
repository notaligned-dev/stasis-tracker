<?php

namespace App\Controller;

use App\Entity\Project;
use App\Entity\User;
use App\Project\Projects;
use App\Security\ApiTokenRequestMatcher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/projects')]
final class ProjectController
{
    public const CSRF_TOKEN_ID = 'projects';

    public function __construct(
        private Projects $projects,
        private CsrfTokenManagerInterface $tokens,
        private ApiTokenRequestMatcher $tokenRequests,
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
        if ($denied = $this->denyWrite($user, $request)) {
            return $denied;
        }

        $fields = $this->fields($request);
        if (!isset($fields['name'])) {
            return $this->respond(['error' => 'invalid_project'], Response::HTTP_BAD_REQUEST);
        }

        $project = $this->projects->create($user, $fields['name'], $fields['description'] ?? '');

        return $this->respond($this->projectData($project), Response::HTTP_CREATED);
    }

    #[Route('/{id}', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function update(#[CurrentUser] ?User $user, string $id, Request $request): JsonResponse
    {
        if ($denied = $this->denyWrite($user, $request)) {
            return $denied;
        }

        $fields = $this->fields($request);
        if (null === $fields) {
            return $this->respond(['error' => 'invalid_project'], Response::HTTP_BAD_REQUEST);
        }

        $projectId = $this->positiveId($id);
        if (null === $projectId) {
            return $this->projectResponse(null);
        }

        return $this->projectResponse($this->projects->update($user, $projectId, $fields['name'] ?? null, $fields['description'] ?? null));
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
        if ($denied = $this->denyWrite($user, $request)) {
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

        $this->projects->addMember($project, $member);

        return $this->respond($this->memberData($member, 'member'));
    }

    #[Route('/{id}/members/{userId}', requirements: ['id' => '\d+', 'userId' => '\d+'], methods: ['DELETE'])]
    public function removeMember(#[CurrentUser] ?User $user, string $id, string $userId, Request $request): JsonResponse
    {
        if ($denied = $this->denyWrite($user, $request)) {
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

        $this->projects->removeMember($project, $memberId);

        return $this->respond(['id' => $memberId]);
    }

    private function ownedProject(User $user, string $id): ?Project
    {
        $projectId = $this->positiveId($id);

        return null === $projectId ? null : $this->projects->findOwnedBy($user, $projectId);
    }

    private function denyWrite(?User $user, Request $request): ?JsonResponse
    {
        if (null === $user) {
            return $this->respond(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        // Only a user authenticated by the stateless firewall can write without a session token.
        if ($this->tokenRequests->matches($request)) {
            return null;
        }

        $token = new CsrfToken(self::CSRF_TOKEN_ID, $request->headers->get('X-CSRF-Token', ''));

        return $this->tokens->isTokenValid($token)
            ? null
            : $this->respond(['error' => 'invalid_csrf_token'], Response::HTTP_FORBIDDEN);
    }

    /** @return array{name?: string, description?: string}|null */
    private function fields(Request $request): ?array
    {
        $payload = json_decode($request->getContent());
        if (!$payload instanceof \stdClass) {
            return null;
        }

        $fields = get_object_vars($payload);
        foreach ($fields as $field => $value) {
            if (!in_array($field, ['name', 'description'], true) || !is_string($value) || str_contains($value, "\0")) {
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

    private function positiveId(string $id): ?int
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
        ];
    }

    private function respond(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store']);
    }
}
