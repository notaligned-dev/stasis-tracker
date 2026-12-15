<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
#[ORM\UniqueConstraint(name: 'uniq_app_user_login', columns: ['login'])]
#[ORM\UniqueConstraint(name: 'uniq_app_user_api_token_hash', columns: ['api_token_hash'])]
#[ORM\UniqueConstraint(name: 'uniq_app_user_email', columns: ['email'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private string $password;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $apiTokenHash = null;

    #[ORM\Column(length: 254, nullable: true)]
    private ?string $email = null;

    #[ORM\Column(type: 'bigint', nullable: true)]
    private ?int $passwordChangedUs = null;

    public function __construct(
        #[ORM\Column(length: 64)]
        private string $login,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public static function isValidLogin(string $login): bool
    {
        return 1 === preg_match('/\A[^\s\p{C}\p{Z}]{1,64}\z/u', $login);
    }

    public function getUserIdentifier(): string
    {
        return $this->login;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPasswordHash(string $hash): void
    {
        $this->password = $hash;
    }

    #[\Deprecated]
    public function eraseCredentials(): void
    {
    }

    public function __serialize(): array
    {
        $data = (array) $this;
        unset($data["\0".self::class."\0apiTokenHash"], $data["\0".self::class."\0email"], $data["\0".self::class."\0passwordChangedUs"]);
        // Symfony uses the checksum to invalidate sessions when the password changes.
        $data["\0".self::class."\0password"] = hash('crc32c', $this->password);

        return $data;
    }
}
