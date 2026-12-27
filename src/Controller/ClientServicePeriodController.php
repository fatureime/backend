<?php

namespace App\Controller;

use App\Controller\Concern\ServiceTrackerAccessTrait;
use App\Entity\ClientServicePeriod;
use App\Entity\ServicePeriod;
use App\Entity\User;
use App\Repository\ClientRepository;
use App\Repository\ClientServicePeriodRepository;
use App\Repository\ServicePeriodRepository;
use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class ClientServicePeriodController extends AbstractController
{
    use ServiceTrackerAccessTrait;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClientServicePeriodRepository $rowRepository,
        private ServicePeriodRepository $periodRepository,
        private ClientRepository $clientRepository
    ) {
    }

    /**
     * Matrix payload for one period: period + service column definitions + rows (with client data).
     */
    #[Route('/api/client-service-periods', name: 'app_csp_matrix', methods: ['GET', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function matrix(Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        /** @var User $user */
        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureServiceTrackerAccess($user);

        $period = $this->findOwnedPeriod($user, (int) $request->query->get('periodId', 0));
        if (!$period) {
            return new JsonResponse(['error' => 'Period not found'], Response::HTTP_NOT_FOUND);
        }

        $rows = $this->rowRepository->findAllByPeriod($period);

        $services = [];
        foreach (ClientServicePeriod::SERVICES as $field => [$code, $label]) {
            $services[] = ['field' => $field, 'code' => $code, 'label' => $label];
        }

        $payloadRows = [];
        foreach ($rows as $row) {
            $client = $row->getClient();
            $payloadRows[] = [
                'id' => $row->getId(),
                'statuses' => $row->getStatuses(),
                'comment' => $row->getComment(),
                'updated_at' => $row->getUpdatedAt()?->format('c'),
                'client' => [
                    'id' => $client->getId(),
                    'name' => $client->getName(),
                    'nipt' => $client->getNipt(),
                    'username' => $client->getUsername(),
                    'password' => $client->getPassword(),
                ],
            ];
        }

        return new JsonResponse([
            'period' => [
                'id' => $period->getId(),
                'label' => $period->getLabel(),
                'year' => $period->getYear(),
                'month' => $period->getMonth(),
                'status' => $period->getStatus(),
            ],
            'services' => $services,
            'rows' => $payloadRows,
        ], Response::HTTP_OK);
    }

    /**
     * Update one service column's status on a row: PUT {field, status}
     */
    #[Route('/api/client-service-periods/{id}', name: 'app_csp_update', methods: ['PUT', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function updateRow(int $id, Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        /** @var User $user */
        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureServiceTrackerAccess($user);

        $row = $this->findOwnedRow($user, $id);
        if (!$row) {
            return new JsonResponse(['error' => 'Row not found'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $field = (string) ($data['field'] ?? '');
        $status = (string) ($data['status'] ?? '');

        if (!ClientServicePeriod::isValidService($field)) {
            return new JsonResponse(['error' => 'Invalid service field'], Response::HTTP_BAD_REQUEST);
        }
        if (!ClientServicePeriod::isValidStatus($status)) {
            return new JsonResponse(['error' => 'Invalid status'], Response::HTTP_BAD_REQUEST);
        }

        $row->setStatus($field, $status);
        $this->entityManager->flush();

        return new JsonResponse($this->serializeRow($row), Response::HTTP_OK);
    }

    /**
     * Rotate one service column to the next status: POST {field}
     * todo → done → zero → not_needed → todo
     */
    #[Route('/api/client-service-periods/{id}/rotate', name: 'app_csp_rotate', methods: ['POST', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function rotateRow(int $id, Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        /** @var User $user */
        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureServiceTrackerAccess($user);

        $row = $this->findOwnedRow($user, $id);
        if (!$row) {
            return new JsonResponse(['error' => 'Row not found'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $field = (string) ($data['field'] ?? '');
        if (!ClientServicePeriod::isValidService($field)) {
            return new JsonResponse(['error' => 'Invalid service field'], Response::HTTP_BAD_REQUEST);
        }

        $row->setStatus($field, ClientServicePeriod::nextStatus($row->getStatus($field)));
        $this->entityManager->flush();

        return new JsonResponse($this->serializeRow($row), Response::HTTP_OK);
    }

    /**
     * Autosave the client-level comment (KOMENTE): PUT {comment}
     */
    #[Route('/api/client-service-periods/{id}/comment', name: 'app_csp_comment', methods: ['PUT', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function updateComment(int $id, Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        /** @var User $user */
        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureServiceTrackerAccess($user);

        $row = $this->findOwnedRow($user, $id);
        if (!$row) {
            return new JsonResponse(['error' => 'Row not found'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $row->setComment(isset($data['comment']) ? (string) $data['comment'] : null);
        $this->entityManager->flush();

        return new JsonResponse($this->serializeRow($row), Response::HTTP_OK);
    }

    /**
     * Create missing rows (all services "todo") for every client of the tenant in a period.
     */
    #[Route('/api/client-service-periods/bulk', name: 'app_csp_bulk', methods: ['POST', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function bulkCreate(Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        /** @var User $user */
        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureServiceTrackerAccess($user);

        $data = json_decode($request->getContent(), true) ?? [];
        $period = $this->findOwnedPeriod($user, (int) ($data['periodId'] ?? 0));
        if (!$period) {
            return new JsonResponse(['error' => 'Period not found'], Response::HTTP_NOT_FOUND);
        }

        $created = 0;
        foreach ($this->clientRepository->findAllByTenantOrdered($user->getTenant()) as $client) {
            if (!$this->rowRepository->findByClientAndPeriod($client->getId(), $period)) {
                $row = new ClientServicePeriod();
                $row->setClient($client);
                $row->setPeriod($period);
                $this->entityManager->persist($row);
                $created++;
            }
        }
        $this->entityManager->flush();

        return new JsonResponse(['created' => $created], Response::HTTP_CREATED);
    }

    /**
     * Export the period as XLSX in the original RAPORTI_BIZNESEVE layout.
     */
    #[Route('/api/client-service-periods/export', name: 'app_csp_export', methods: ['GET', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function export(Request $request): StreamedResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new StreamedResponse(fn () => null, Response::HTTP_NO_CONTENT);
        }

        /** @var User $user */
        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureServiceTrackerAccess($user);

        $period = $this->findOwnedPeriod($user, (int) $request->query->get('periodId', 0));
        if (!$period) {
            return new StreamedResponse(fn () => null, Response::HTTP_NOT_FOUND);
        }

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $header = ['PERIUDHA', 'BURIMI', 'NR', 'EMRI', 'USERNAME', 'PASSWORD'];
        foreach (ClientServicePeriod::SERVICES as [$code, $label]) {
            $header[] = $code;
        }
        $header[] = 'KOMENTE TJERA';
        $sheet->fromArray([$header], null, 'A1');

        $cellFor = fn (string $status) => match ($status) {
            ClientServicePeriod::STATUS_DONE => '+',
            ClientServicePeriod::STATUS_ZERO => '0',
            ClientServicePeriod::STATUS_NOT_NEEDED => '–',
            default => '',
        };

        $rows = $this->rowRepository->findAllByPeriod($period);
        $nr = 1;
        foreach ($rows as $row) {
            $client = $row->getClient();
            $line = [
                $period->getLabel(),
                'Raporti kryesor',
                (string) $nr++,
                $client->getName(),
                $client->getUsername() ?? $client->getNipt(),
                $client->getPassword() ?? '',
            ];
            foreach (array_keys(ClientServicePeriod::SERVICES) as $field) {
                $line[] = $cellFor($row->getStatus($field));
            }
            $line[] = $row->getComment() ?? '';
            $sheet->fromArray([$line], null, 'A' . $nr);
        }

        $filename = sprintf('RAPORTI_BIZNESEVE_%s_%02d.xlsx', $period->getYear(), $period->getMonth());

        $writer = new Xlsx($spreadsheet);
        $response = new StreamedResponse(function () use ($writer) {
            $writer->save('php://output');
        });
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');

        return $response;
    }

    private function findOwnedPeriod(User $user, int $periodId): ?ServicePeriod
    {
        if ($periodId <= 0) {
            return null;
        }
        $period = $this->periodRepository->find($periodId);
        if (!$period || !$period->getTenant() || $period->getTenant()->getId() !== $user->getTenant()?->getId()) {
            return null;
        }

        return $period;
    }

    private function findOwnedRow(User $user, int $id): ?ClientServicePeriod
    {
        $row = $this->rowRepository->find($id);
        if (!$row || !$row->getPeriod() || $row->getPeriod()->getTenant()->getId() !== $user->getTenant()?->getId()) {
            return null;
        }

        return $row;
    }

    private function serializeRow(ClientServicePeriod $row): array
    {
        return [
            'id' => $row->getId(),
            'client_id' => $row->getClient()?->getId(),
            'period_id' => $row->getPeriod()?->getId(),
            'statuses' => $row->getStatuses(),
            'comment' => $row->getComment(),
            'updated_at' => $row->getUpdatedAt()?->format('c'),
        ];
    }
}
