<?php

namespace App\Entity;

use App\Repository\ServicePeriodRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: ServicePeriodRepository::class)]
#[ORM\Table(name: 'service_period')]
#[ORM\UniqueConstraint(name: 'unique_period_per_tenant', columns: ['tenant_id', 'year', 'month'])]
#[ORM\HasLifecycleCallbacks]
class ServicePeriod
{
    public const STATUS_OPEN = 'open';
    public const STATUS_CLOSED = 'closed';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Tenant::class, inversedBy: 'servicePeriods')]
    #[ORM\JoinColumn(name: 'tenant_id', referencedColumnName: 'id', nullable: false)]
    private ?Tenant $tenant = null;

    /** Label like "2026-01" */
    #[ORM\Column(type: Types::STRING, length: 7)]
    private ?string $label = null;

    #[ORM\Column(type: Types::INTEGER)]
    #[Assert\Range(min: 2000, max: 2100)]
    private ?int $year = null;

    #[ORM\Column(type: Types::INTEGER)]
    #[Assert\Range(min: 1, max: 12)]
    private ?int $month = null;

    #[ORM\Column(type: Types::STRING, length: 10)]
    private string $status = self::STATUS_OPEN;

    #[ORM\OneToMany(targetEntity: ClientServicePeriod::class, mappedBy: 'period', cascade: ['persist', 'remove'])]
    private $rows;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $createdAt = null;

    public function __construct()
    {
        $this->rows = new \Doctrine\Common\Collections\ArrayCollection();
    }

    public static function labelFor(int $year, int $month): string
    {
        return sprintf('%04d-%02d', $year, $month);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function setTenant(?Tenant $tenant): static
    {
        $this->tenant = $tenant;

        return $this;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function setLabel(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getYear(): ?int
    {
        return $this->year;
    }

    public function setYear(int $year): static
    {
        $this->year = $year;
        $this->label = self::labelFor($year, $this->month ?? 1);

        return $this;
    }

    public function getMonth(): ?int
    {
        return $this->month;
    }

    public function setMonth(int $month): static
    {
        $this->month = $month;
        $this->label = self::labelFor($this->year ?? (int) date('Y'), $month);

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;

        return $this;
    }

    /**
     * @return \Doctrine\Common\Collections\Collection<int, ClientServicePeriod>
     */
    public function getRows(): \Doctrine\Common\Collections\Collection
    {
        return $this->rows;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    #[ORM\PrePersist]
    public function setCreatedAtValue(): void
    {
        $this->createdAt = new \DateTimeImmutable();
    }
}
