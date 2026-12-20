<?php

namespace App\Controller;

use App\Entity\ProjectSection;
use App\Entity\User;
use App\Project\ProjectOrganizationException;
use App\Project\Projects;
use App\Project\ProjectWriteGuard;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/project-sections')]
final class ProjectSectionController
{
    public function __construct(private Projects $projects, private ProjectWriteGuard $writeGuard)
    {
    }

    #[Route('', methods: ['GET'])]
    public function list(#[CurrentUser] ?User $user): JsonResponse
    {
        if (null === $user) {
            return $this->respond(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->respond(array_map($this->sectionData(...), $this->projects->listSectionsFor($user)));
    }

    #[Route('', methods: ['POST'])]
    public function create(#[CurrentUser] ?User $user, Request $request): JsonResponse
    {
        if ($denied = $this->writeGuard->denial($user, $request)) {
            return $denied;
        }

        if (null === $name = $this->readName($request)) {
            return $this->respond(['error' => 'invalid_project_section'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $section = $this->projects->createSection($user, $name);
        } catch (ProjectOrganizationException $error) {
            return $this->respond(['error' => $error->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->respond($this->sectionData($section), Response::HTTP_CREATED);
    }

    #[Route('/{id<\d{1,10}>}', methods: ['PATCH'])]
    public function rename(int $id, #[CurrentUser] ?User $user, Request $request): JsonResponse
    {
        if ($denied = $this->writeGuard->denial($user, $request)) {
            return $denied;
        }
        if ($id < 1 || $id > 2147483647) {
            return $this->sectionNotFound();
        }
        if (null === $name = $this->readName($request)) {
            return $this->respond(['error' => 'invalid_project_section'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $section = $this->projects->renameSection($user, $id, $name);
        } catch (ProjectOrganizationException $error) {
            return $this->respond(['error' => $error->getMessage()], Response::HTTP_CONFLICT);
        }

        return null === $section ? $this->sectionNotFound() : $this->respond($this->sectionData($section));
    }

    #[Route('/{id<\d{1,10}>}', methods: ['DELETE'])]
    public function delete(int $id, #[CurrentUser] ?User $user, Request $request): JsonResponse
    {
        if ($denied = $this->writeGuard->denial($user, $request)) {
            return $denied;
        }
        if ($id < 1 || $id > 2147483647 || !$this->projects->deleteSection($user, $id)) {
            return $this->sectionNotFound();
        }

        return $this->respond(['id' => $id]);
    }

    private function readName(Request $request): ?string
    {
        $payload = json_decode($request->getContent());
        if (!$payload instanceof \stdClass || ['name'] !== array_keys(get_object_vars($payload))
            || !is_string($payload->name) || str_contains($payload->name, "\0")) {
            return null;
        }

        $name = trim($payload->name);

        return 1 === preg_match('/\S/u', $name) && mb_strlen($name, 'UTF-8') <= ProjectSection::NAME_MAX_LENGTH ? $name : null;
    }

    private function sectionNotFound(): JsonResponse
    {
        return $this->respond(['error' => 'project_section_not_found'], Response::HTTP_NOT_FOUND);
    }

    private function sectionData(ProjectSection $section): array
    {
        return ['id' => $section->getId(), 'name' => $section->getName(), 'ownerId' => $section->getOwnerId()];
    }

    private function respond(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store']);
    }
}
