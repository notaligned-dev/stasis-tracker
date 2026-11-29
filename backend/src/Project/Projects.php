<?php

namespace App\Project;

use App\Entity\Project;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

final class Projects
{
    public function __construct(private EntityManagerInterface $manager)
    {
    }

    /** @return list<Project> */
    public function listFor(User $user): array
    {
        return $this->manager->getRepository(Project::class)->findBy(['owner' => $user], ['id' => 'ASC']);
    }

    public function findOwnedBy(User $user, int $id): ?Project
    {
        return $this->manager->getRepository(Project::class)->findOneBy(['id' => $id, 'owner' => $user]);
    }

    public function create(User $owner, string $name, string $description): Project
    {
        $project = new Project($owner, $name, $description);
        $this->manager->persist($project);
        $this->manager->flush();

        return $project;
    }

    public function update(User $user, int $id, ?string $name, ?string $description): ?Project
    {
        $project = $this->findOwnedBy($user, $id);
        if (null !== $project) {
            $project->updateDetails($name, $description);
            $this->manager->flush();
        }

        return $project;
    }
}
