<?php

namespace App\Controller;

use App\Controller\Concern\ServiceTrackerAccessTrait;
use App\Entity\Client;
use App\Entity\ClientServicePeriod;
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
use Symfony\Component\Validator\Validator\ValidatorInterface;

class ClientController extends AbstractController
{
    use ServiceTrackerAccessTrait;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClientRepository $clientRepository,
        private ServicePeriodRepository $servicePeriodRepository,
        private ValidatorInterface $validator
    ) {
    }

    #[Route('/api/clients', name: 'app_clients_list', methods: ['GET', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function listClients(Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        /** @var User $user */
        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureServiceTrackerAccess($user);

        $clients = $this->clientRepository->findAllByTenantOrdered($user->getTenant());

        return new JsonResponse(array_map(fn (Client $c) => $this->serializeClient($c), $clients), Response::HTTP_OK);
    }

    #[Route('/api/clients', name: 'app_client_create', methods: ['POST', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function createClient(Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        /** @var User $user */
        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureServiceTrackerAccess($user);

        $data = json_decode($request->getContent(), true) ?? [];
        $tenant = $user->getTenant();

        $client = new Client();
        $client->setTenant($tenant);
        $client->setName(trim((string) ($data['name'] ?? '')));
        $client->setNipt(trim((string) ($data['nipt'] ?? '')));
        $client->setUsername(isset($data['username']) ? trim((string) $data['username']) : null);
        $client->setPassword(isset($data['password']) ? (string) $data['password'] : null);

        $errors = $this->validator->validate($client);
        if (count($errors) > 0) {
            return new JsonResponse(['error' => (string) $errors[0]->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        if ($this->clientRepository->findByNipt($tenant, $client->getNipt())) {
            return new JsonResponse(['error' => 'A client with this NIPT already exists'], Response::HTTP_CONFLICT);
        }

        $this->entityManager->persist($client);

        // If there is an open period, create the matrix row (all services "todo")
        $openPeriod = $this->servicePeriodRepository->findLatest($tenant);
        if ($openPeriod && $openPeriod->getStatus() === \App\Entity\ServicePeriod::STATUS_OPEN) {
            $row = new ClientServicePeriod();
            $row->setClient($client);
            $row->setPeriod($openPeriod);
            $this->entityManager->persist($row);
        }

        $this->entityManager->flush();

        return new JsonResponse($this->serializeClient($client), Response::HTTP_CREATED);
    }

    #[Route('/api/clients/{id}', name: 'app_client_update', methods: ['PUT', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function updateClient(int $id, Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        /** @var User $user */
        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureServiceTrackerAccess($user);

        $client = $this->findOwnedClient($user, $id);
        if (!$client) {
            return new JsonResponse(['error' => 'Client not found'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true) ?? [];

        if (isset($data['name'])) {
            $client->setName(trim((string) $data['name']));
        }
        if (isset($data['nipt'])) {
            $nipt = trim((string) $data['nipt']);
            $existing = $this->clientRepository->findByNipt($user->getTenant(), $nipt);
            if ($existing && $existing->getId() !== $client->getId()) {
                return new JsonResponse(['error' => 'A client with this NIPT already exists'], Response::HTTP_CONFLICT);
            }
            $client->setNipt($nipt);
        }
        if (array_key_exists('username', $data)) {
            $client->setUsername($data['username'] !== null && $data['username'] !== '' ? (string) $data['username'] : null);
        }
        if (array_key_exists('password', $data)) {
            $client->setPassword($data['password'] !== null && $data['password'] !== '' ? (string) $data['password'] : null);
        }

        $errors = $this->validator->validate($client);
        if (count($errors) > 0) {
            return new JsonResponse(['error' => (string) $errors[0]->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $this->entityManager->flush();

        return new JsonResponse($this->serializeClient($client), Response::HTTP_OK);
    }

    #[Route('/api/clients/{id}', name: 'app_client_delete', methods: ['DELETE', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function deleteClient(int $id, Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        /** @var User $user */
        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureServiceTrackerAccess($user);

        $client = $this->findOwnedClient($user, $id);
        if (!$client) {
            return new JsonResponse(['error' => 'Client not found'], Response::HTTP_NOT_FOUND);
        }

        $this->entityManager->remove($client); // cascades to client_service_period rows
        $this->entityManager->flush();

        return new JsonResponse(['message' => 'Client deleted'], Response::HTTP_OK);
    }

    private function findOwnedClient(User $user, int $id): ?Client
    {
        $client = $this->clientRepository->find($id);
        if (!$client || !$client->getTenant() || $client->getTenant()->getId() !== $user->getTenant()?->getId()) {
            return null;
        }

        return $client;
    }

    private function serializeClient(Client $client): array
    {
        return [
            'id' => $client->getId(),
            'name' => $client->getName(),
            'nipt' => $client->getNipt(),
            'username' => $client->getUsername(),
            // password included: the /services page is behind the password gate + idle redirect
            'password' => $client->getPassword(),
            'tenant_id' => $client->getTenant()?->getId(),
            'created_at' => $client->getCreatedAt()?->format('c'),
            'updated_at' => $client->getUpdatedAt()?->format('c'),
        ];
    }
}
