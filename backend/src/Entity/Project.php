<?php

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'idx_project_owner', columns: ['owner_id'])]
#[ORM\Index(name: 'idx_project_section', columns: ['project_section_id'])]
#[ORM\UniqueConstraint(name: 'uniq_project_code', columns: ['code'])]
class Project
{
    public const NAME_MAX_LENGTH = 255;
    public const CODE_MAX_LENGTH = 8;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** @var Collection<int, User> */
    #[ORM\ManyToMany(targetEntity: User::class)]
    #[ORM\JoinTable(name: 'project_member')]
    #[ORM\JoinColumn(name: 'project_id', nullable: false, onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $members;

    #[ORM\Column(length: self::CODE_MAX_LENGTH, nullable: true)]
    private ?string $code = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?ProjectSection $projectSection = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $archivedAt = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private User $owner,
        #[ORM\Column(length: self::NAME_MAX_LENGTH)]
        private string $name,
        #[ORM\Column(type: 'text')]
        private string $description,
    ) {
        $this->members = new ArrayCollection();
    }

    public function updateDetails(?string $name, ?string $description): void
    {
        $this->name = $name ?? $this->name;
        $this->description = $description ?? $this->description;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOwnerId(): ?int
    {
        return $this->owner->getId();
    }

    public function getOwner(): User
    {
        return $this->owner;
    }

    /** @return iterable<User> */
    public function getMembers(): iterable
    {
        return $this->members;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function setCode(?string $code): void
    {
        $this->code = $code;
    }

    public function getCode(): ?string
    {
        return $this->code;
    }

    public function setProjectSection(?ProjectSection $section): void
    {
        $this->projectSection = $section;
    }

    public function getProjectSectionId(): ?int
    {
        return $this->projectSection?->getId();
    }

    public function getArchivedAt(): ?\DateTimeImmutable
    {
        return $this->archivedAt;
    }

    public function setArchived(bool $archived): void
    {
        $this->archivedAt = $archived
            ? $this->archivedAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'))
            : null;
    }

    public function taskKey(int $taskId): ?string
    {
        return null === $this->code ? null : $this->code.'-'.$taskId;
    }
}
