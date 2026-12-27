<?php

namespace App\Entity;

use App\Repository\ClientServicePeriodRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: ClientServicePeriodRepository::class)]
#[ORM\Table(name: 'client_service_period')]
#[ORM\UniqueConstraint(name: 'unique_client_period', columns: ['client_id', 'period_id'])]
#[ORM\HasLifecycleCallbacks]
class ClientServicePeriod
{
    /** All possible statuses, in rotation order (click = next) */
    public const STATUS_TODO = 'todo';
    public const STATUS_DONE = 'done';
    public const STATUS_ZERO = 'zero';
    public const STATUS_NOT_NEEDED = 'not_needed';

    public const STATUSES = [
        self::STATUS_TODO,
        self::STATUS_DONE,
        self::STATUS_ZERO,
        self::STATUS_NOT_NEEDED,
    ];

    /**
     * The 6 services, each a column on this row.
     * key = column name, value = [code (short title), label (full name)]
     * Order = spreadsheet column order.
     */
    public const SERVICES = [
        'paga' => ['PAGA', 'Tatim në paga dhe kontribute'],
        'wr' => ['WR', 'Tatimi i mbajtur në burim — qira'],
        'ql' => ['QL', 'Tatimi tremujor'],
        'tvsh' => ['TVSH', 'Tatimi në värën e shtuar'],
        'librat_atk' => ['LIBRAT ATK', 'Librat kontabël dhe dokumentacioni (ATK)'],
        'pranimi' => ['PRANIMI', 'Pranimi i dokumentacionit të realizimit'],
    ];

    public static function nextStatus(string $current): string
    {
        $i = array_search($current, self::STATUSES, true);
        if ($i === false) {
            return self::STATUS_TODO;
        }

        return self::STATUSES[($i + 1) % count(self::STATUSES)];
    }

    public static function isValidService(string $field): bool
    {
        return array_key_exists($field, self::SERVICES);
    }

    public static function isValidStatus(string $status): bool
    {
        return in_array($status, self::STATUSES, true);
    }

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Client::class, inversedBy: 'periodRows')]
    #[ORM\JoinColumn(name: 'client_id', referencedColumnName: 'id', nullable: false)]
    private ?Client $client = null;

    #[ORM\ManyToOne(targetEntity: ServicePeriod::class, inversedBy: 'rows')]
    #[ORM\JoinColumn(name: 'period_id', referencedColumnName: 'id', nullable: false)]
    private ?ServicePeriod $period = null;

    #[ORM\Column(type: Types::STRING, length: 20)]
    #[Assert\Choice(choices: self::STATUSES)]
    private string $paga = self::STATUS_TODO;

    #[ORM\Column(type: Types::STRING, length: 20)]
    #[Assert\Choice(choices: self::STATUSES)]
    private string $wr = self::STATUS_TODO;

    #[ORM\Column(type: Types::STRING, length: 20)]
    #[Assert\Choice(choices: self::STATUSES)]
    private string $ql = self::STATUS_TODO;

    #[ORM\Column(type: Types::STRING, length: 20)]
    #[Assert\Choice(choices: self::STATUSES)]
    private string $tvsh = self::STATUS_TODO;

    #[ORM\Column(type: Types::STRING, length: 20)]
    #[Assert\Choice(choices: self::STATUSES)]
    private string $libratAtk = self::STATUS_TODO;

    #[ORM\Column(type: Types::STRING, length: 20)]
    #[Assert\Choice(choices: self::STATUSES)]
    private string $pranimi = self::STATUS_TODO;

    /** Client-level comment for this period (the KOMENTE column) */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $comment = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $updatedAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getClient(): ?Client
    {
        return $this->client;
    }

    public function setClient(?Client $client): static
    {
        $this->client = $client;

        return $this;
    }

    public function getPeriod(): ?ServicePeriod
    {
        return $this->period;
    }

    public function setPeriod(?ServicePeriod $period): static
    {
        $this->period = $period;

        return $this;
    }

    public function getStatus(string $service): ?string
    {
        return match ($service) {
            'paga' => $this->paga,
            'wr' => $this->wr,
            'ql' => $this->ql,
            'tvsh' => $this->tvsh,
            'librat_atk' => $this->libratAtk,
            'pranimi' => $this->pranimi,
            default => null,
        };
    }

    public function setStatus(string $service, string $status): static
    {
        if (!self::isValidService($service) || !self::isValidStatus($status)) {
            throw new \InvalidArgumentException(sprintf('Invalid service "%s" or status "%s"', $service, $status));
        }

        match ($service) {
            'paga' => $this->paga = $status,
            'wr' => $this->wr = $status,
            'ql' => $this->ql = $status,
            'tvsh' => $this->tvsh = $status,
            'librat_atk' => $this->libratAtk = $status,
            'pranimi' => $this->pranimi = $status,
        };

        return $this;
    }

    /** All six statuses keyed by service column */
    public function getStatuses(): array
    {
        return [
            'paga' => $this->paga,
            'wr' => $this->wr,
            'ql' => $this->ql,
            'tvsh' => $this->tvsh,
            'librat_atk' => $this->libratAtk,
            'pranimi' => $this->pranimi,
        ];
    }

    public function getComment(): ?string
    {
        return $this->comment;
    }

    public function setComment(?string $comment): static
    {
        $this->comment = $comment;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    #[ORM\PrePersist]
    public function setCreatedAtValue(): void
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    #[ORM\PreUpdate]
    public function setUpdatedAtValue(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
