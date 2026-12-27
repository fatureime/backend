<?php

namespace App\Controller;

use App\Controller\Concern\ServiceTrackerAccessTrait;
use App\Entity\ClientServicePeriod;
use App\Entity\ServicePeriod;
use App\Entity\User;
use App\Repository\ClientRepository;
use App\Repository\ServicePeriodRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class ServicePeriodController extends AbstractController
{
    use ServiceTrackerAccessTrait;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ServicePeriodRepository $servicePeriodRepository,
        private ClientRepository $clientRepository
    ) {
    }

    #[Route('/api/service-periods', name: 'app_service_periods_list', methods: ['GET', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function listPeriods(Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        /** @var User $user */
        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureServiceTrackerAccess($user);

        $periods = $this->servicePeriodRepository->findAllByTenantOrdered($user->getTenant());

        return new JsonResponse(array_map(fn (ServicePeriod $p) => $this->serializePeriod($p), $periods), Response::HTTP_OK);
    }

    /**
     * Create a period. ROLE_ADMIN only.
     */
    #[Route('/api/service-periods', name: 'app_service_period_create', methods: ['POST', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function createPeriod(Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        /** @var User $user */
        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureServiceTrackerAccess($user);
        $this->ensureAdmin($user);

        $data = json_decode($request->getContent(), true) ?? [];
        $year = (int) ($data['year'] ?? 0);
        $month = (int) ($data['month'] ?? 0);

        if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
            return new JsonResponse(['error' => 'year/month invalid'], Response::HTTP_BAD_REQUEST);
        }

        $tenant = $user->getTenant();
        if ($this->servicePeriodRepository->findByYearMonth($tenant, $year, $month)) {
            return new JsonResponse(['error' => 'Period already exists'], Response::HTTP_CONFLICT);
        }

        $period = new ServicePeriod();
        $period->setTenant($tenant);
        $period->setYear($year);
        $period->setMonth($month);

        $this->entityManager->persist($period);
        $this->entityManager->flush();

        return new JsonResponse($this->serializePeriod($period), Response::HTTP_CREATED);
    }

    /**
     * Roll over: create the month after the tenant's latest period and copy one fresh
     * row per client (all services "todo", empty comment). ROLE_ADMIN only.
     * Optional body: {"fromPeriodId": int} — defaults to the latest period.
     */
    #[Route('/api/service-periods/rollover', name: 'app_service_period_rollover', methods: ['POST', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function rollover(Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        /** @var User $user */
        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureServiceTrackerAccess($user);
        $this->ensureAdmin($user);

        $tenant = $user->getTenant();

        $data = json_decode($request->getContent(), true) ?? [];
        if (isset($data['fromPeriodId'])) {
            $from = $this->servicePeriodRepository->find((int) $data['fromPeriodId']);
            if (!$from || $from->getTenant()->getId() !== $tenant->getId()) {
                return new JsonResponse(['error' => 'Source period not found'], Response::HTTP_NOT_FOUND);
            }
        } else {
            $from = $this->servicePeriodRepository->findLatest($tenant);
        }

        if (!$from) {
            return new JsonResponse(['error' => 'No existing period to roll over from'], Response::HTTP_BAD_REQUEST);
        }

        // next month
        $year = (int) $from->getYear();
        $month = (int) $from->getMonth() + 1;
        if ($month > 12) {
            $month = 1;
            $year++;
        }

        if ($this->servicePeriodRepository->findByYearMonth($tenant, $year, $month)) {
            return new JsonResponse(['error' => 'Next period already exists'], Response::HTTP_CONFLICT);
        }

        $newPeriod = new ServicePeriod();
        $newPeriod->setTenant($tenant);
        $newPeriod->setYear($year);
        $newPeriod->setMonth($month);
        $this->entityManager->persist($newPeriod);

        foreach ($this->clientRepository->findAllByTenantOrdered($tenant) as $client) {
            $row = new ClientServicePeriod();
            $row->setClient($client);
            $row->setPeriod($newPeriod); // all 6 services default to "todo", comment null
            $this->entityManager->persist($row);
        }

        $this->entityManager->flush();

        return new JsonResponse($this->serializePeriod($newPeriod), Response::HTTP_CREATED);
    }

    private function ensureAdmin(User $user): void
    {
        if (!in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            throw $this->createAccessDeniedException('Only admin users can manage periods');
        }
    }

    private function serializePeriod(ServicePeriod $period): array
    {
        return [
            'id' => $period->getId(),
            'label' => $period->getLabel(),
            'year' => $period->getYear(),
            'month' => $period->getMonth(),
            'status' => $period->getStatus(),
            'tenant_id' => $period->getTenant()?->getId(),
            'created_at' => $period->getCreatedAt()?->format('c'),
        ];
    }
}
