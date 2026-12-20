<?php

namespace App\Project;

use App\Board\Boards;
use App\Board\TaskSubtaskStore;
use App\Database\Sql;
use App\Entity\Project;
use App\Entity\ProjectSection;
use App\Entity\User;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

final class Projects
{
    public function __construct(
        private EntityManagerInterface $manager,
        private Boards $boards,
        private TaskSubtaskStore $subtasks,
    )
    {
    }

    /** @return list<Project> */
    public function listFor(User $user, bool $archived = false): array
    {
        return $this->visibleTo($user)
            ->andWhere($archived ? 'project.archivedAt IS NOT NULL' : 'project.archivedAt IS NULL')
            ->orderBy('project.id', 'ASC')->getQuery()->getResult();
    }

    public function findVisibleTo(User $user, int $id): ?Project
    {
        return $this->visibleTo($user)
            ->andWhere('project.id = :id')
            ->setParameter('id', $id)
            ->getQuery()->getOneOrNullResult();
    }

    public function findOwnedBy(User $user, int $id, bool $includeArchived = false): ?Project
    {
        return $this->manager->getRepository(Project::class)->findOneBy(
            ['id' => $id, 'owner' => $user] + ($includeArchived ? [] : ['archivedAt' => null]),
        );
    }

    public function canWriteFrom(User $user, int $id): bool
    {
        return null !== $this->visibleTo($user)->select('project.id')
            ->andWhere('project.id = :id AND project.archivedAt IS NULL')
            ->setParameter('id', $id)->getQuery()->getOneOrNullResult();
    }

    public function writeInContext(User $user, int $projectId, callable $write): mixed
    {
        return $this->manager->getConnection()->transactional(function () use ($user, $projectId, $write): mixed {
            // Project archive uses the same lock. Take it before the task and placement locks.
            $this->subtasks->lockStructure();

            return $this->canWriteFrom($user, $projectId) ? $write() : null;
        });
    }

    public function setArchived(User $user, int $id, bool $archived): ?Project
    {
        return $this->manager->wrapInTransaction(function () use ($user, $id, $archived): ?Project {
            $this->subtasks->lockStructure();
            $project = $this->lockOwnedProject($user, $id);
            $project?->setArchived($archived);

            return $project;
        });
    }

    private function lockOwnedProject(User $user, int $id): ?Project
    {
        return $this->manager->createQueryBuilder()
            ->select('project')->from(Project::class, 'project')
            ->where('project.id = :id AND project.owner = :user')
            ->setParameter('id', $id)->setParameter('user', $user)
            ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getOneOrNullResult();
    }

    /** @return list<ProjectSection> */
    public function listSectionsFor(User $user): array
    {
        $visibleProjects = $this->visibleTo($user)
            ->andWhere('project.archivedAt IS NULL')->select('IDENTITY(project.projectSection)');
        $query = $this->manager->createQueryBuilder()
            ->select('section')
            ->from(ProjectSection::class, 'section')
            ->where('section.owner = :user OR section.id IN ('.$visibleProjects->getDQL().')')
            ->setParameter('user', $user)
            ->orderBy('section.id', 'ASC');

        return $query->getQuery()->getResult();
    }

    public function createSection(User $owner, string $name): ProjectSection
    {
        $section = new ProjectSection($owner, $name);
        $this->manager->persist($section);
        try {
            $this->manager->flush();
        } catch (UniqueConstraintViolationException $error) {
            throw new ProjectOrganizationException('project_section_name_taken', previous: $error);
        }

        return $section;
    }

    public function renameSection(User $owner, int $id, string $name): ?ProjectSection
    {
        try {
            return $this->manager->wrapInTransaction(function () use ($owner, $id, $name): ?ProjectSection {
                $section = $this->findOwnedSection($owner, $id, LockMode::PESSIMISTIC_WRITE);
                $section?->rename($name);

                return $section;
            });
        } catch (UniqueConstraintViolationException $error) {
            throw new ProjectOrganizationException('project_section_name_taken', previous: $error);
        }
    }

    public function deleteSection(User $owner, int $id): bool
    {
        // The foreign key ungroups projects atomically with the section deletion.
        return 1 === $this->manager->getConnection()->delete('project_section', [
            'id' => $id,
            'owner_id' => $owner->getId(),
        ]);
    }

    private function findOwnedSection(User $owner, int $id, LockMode $lock): ?ProjectSection
    {
        return $this->manager->createQueryBuilder()
            ->select('section')
            ->from(ProjectSection::class, 'section')
            ->where('section.id = :id AND section.owner = :owner')
            ->setParameter('id', $id)
            ->setParameter('owner', $owner)
            ->getQuery()
            ->setLockMode($lock)
            ->getOneOrNullResult();
    }

    public function findAccountByLogin(string $login): ?User
    {
        return $this->manager->getRepository(User::class)->findOneBy(['login' => $login]);
    }

    public function addMember(Project $project, User $member): bool
    {
        $db = $this->manager->getConnection();

        return $db->transactional(function () use ($db, $project, $member): bool {
            if (!ProjectWriteLock::active($db, $project->getId())) {
                return false;
            }
            $duplicate = Sql::isMysql($db)
                ? ' ON DUPLICATE KEY UPDATE user_id = project_member.user_id'
                : ' ON CONFLICT (project_id, user_id) DO NOTHING';
            $db->executeStatement(
                'INSERT INTO project_member (project_id, user_id) VALUES (?, ?)'.$duplicate,
                [$project->getId(), $member->getId()],
            );

            return true;
        });
    }

    public function removeMember(Project $project, int $userId): bool
    {
        $db = $this->manager->getConnection();

        return $db->transactional(function () use ($db, $project, $userId): bool {
            if (!ProjectWriteLock::active($db, $project->getId())) {
                return false;
            }
            $db->delete('project_member', ['project_id' => $project->getId(), 'user_id' => $userId]);

            return true;
        });
    }

    public function create(User $owner, array $fields): Project
    {
        return $this->manager->wrapInTransaction(function () use ($owner, $fields): Project {
            $project = new Project($owner, $fields['name'], $fields['description'] ?? '');
            $this->organize($project, $fields);
            $this->manager->persist($project);
            $this->flushProject();
            $this->boards->initialize($project->getId());

            return $project;
        });
    }

    public function update(User $user, int $id, array $fields): ?Project
    {
        return $this->manager->wrapInTransaction(function () use ($user, $id, $fields): ?Project {
            $project = $this->lockOwnedProject($user, $id);
            if (null === $project || null !== $project->getArchivedAt()) {
                return null;
            }
            $this->organize($project, $fields);
            $project->updateDetails($fields['name'] ?? null, $fields['description'] ?? null);
            $this->flushProject();

            return $project;
        });
    }

    private function organize(Project $project, array $fields): void
    {
        if (array_key_exists('projectSectionId', $fields)) {
            $sectionId = $fields['projectSectionId'];
            $section = null === $sectionId ? null
                : $this->findOwnedSection($project->getOwner(), $sectionId, LockMode::PESSIMISTIC_READ);
            if (null !== $sectionId && null === $section) {
                throw new ProjectOrganizationException('project_section_not_found');
            }
            $project->setProjectSection($section);
        }
        if (array_key_exists('code', $fields)) {
            $project->setCode($fields['code']);
        }
    }

    private function flushProject(): void
    {
        try {
            $this->manager->flush();
        } catch (UniqueConstraintViolationException $error) {
            throw new ProjectOrganizationException('project_code_taken', previous: $error);
        }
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
