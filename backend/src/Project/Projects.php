<?php

namespace App\Project;

use App\Board\Boards;
use App\Entity\Project;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

final class Projects
{
    public function __construct(private EntityManagerInterface $manager, private Boards $boards)
    {
    }

    /** @return list<Project> */
    public function listFor(User $user): array
    {
        return $this->visibleTo($user)->orderBy('project.id', 'ASC')->getQuery()->getResult();
    }

    /** @return list<int> */
    public function visibleIds(User $user): array
    {
        return $this->visibleTo($user)->select('project.id')->getQuery()->getSingleColumnResult();
    }

    public function findVisibleTo(User $user, int $id): ?Project
    {
        return $this->visibleTo($user)
            ->andWhere('project.id = :id')
            ->setParameter('id', $id)
            ->getQuery()->getOneOrNullResult();
    }

    public function findOwnedBy(User $user, int $id): ?Project
    {
        return $this->manager->getRepository(Project::class)->findOneBy(['id' => $id, 'owner' => $user]);
    }

    public function findAccountByLogin(string $login): ?User
    {
        return $this->manager->getRepository(User::class)->findOneBy(['login' => $login]);
    }

    public function addMember(Project $project, User $member): void
    {
        // PostgreSQL handles concurrent invitations and retries using the composite key.
        $this->manager->getConnection()->executeStatement(
            'INSERT INTO project_member (project_id, user_id) VALUES (?, ?) ON CONFLICT (project_id, user_id) DO NOTHING',
            [$project->getId(), $member->getId()],
        );
    }

    public function removeMember(Project $project, int $userId): void
    {
        $this->manager->getConnection()->delete('project_member', ['project_id' => $project->getId(), 'user_id' => $userId]);
    }

    public function create(User $owner, string $name, string $description): Project
    {
        return $this->manager->wrapInTransaction(function () use ($owner, $name, $description): Project {
            $project = new Project($owner, $name, $description);
            $this->manager->persist($project);
            $this->manager->flush();
            $this->boards->initialize($project->getId());

            return $project;
        });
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

    private function visibleTo(User $user): QueryBuilder
    {
        return $this->manager->createQueryBuilder()
            ->select('project')
            ->from(Project::class, 'project')
            ->where('project.owner = :user OR :user MEMBER OF project.members')
            ->setParameter('user', $user);
    }
}
