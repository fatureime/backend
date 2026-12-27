<?php

namespace App\Controller;

use App\Entity\Business;
use App\Entity\Contract;
use App\Entity\User;
use App\Repository\BusinessRepository;
use App\Repository\ContractRepository;
use App\Repository\ContractTemplateRepository;
use App\Service\ContractPdfService;
use App\Service\ContractVariableService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/contracts')]
#[IsGranted('MODULE_CONTRACTS')]
class ContractController extends AbstractController
{
    public function __construct(
        private ContractRepository $contractRepository,
        private ContractTemplateRepository $templateRepository,
        private BusinessRepository $businessRepository,
        private ContractVariableService $variableService,
        private ContractPdfService $pdfService,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * List contracts of the admin tenant (paginated)
     */
    #[Route('', name: 'app_contracts_list', methods: ['GET', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function list(Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureAdminTenant($user);

        $page = max(1, (int) $request->query->get('page', 1));
        $limit = max(1, min(100, (int) $request->query->get('limit', 25)));
        $offset = ($page - 1) * $limit;

        $qb = $this->contractRepository->createQueryBuilder('c')
            ->andWhere('c.tenant = :tenant')
            ->setParameter('tenant', $user->getTenant());

        $total = (int) (clone $qb)->select('COUNT(c.id)')->getQuery()->getSingleScalarResult();

        $contracts = $qb->orderBy('c.createdAt', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return new JsonResponse([
            'data' => array_map(fn (Contract $c) => $this->serialize($c), $contracts),
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'hasMore' => ($offset + $limit) < $total,
        ]);
    }

    /**
     * Create a contract from a template + business + filled variables.
     * Renders and stores the PDF immediately.
     */
    #[Route('', name: 'app_contract_create', methods: ['POST', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function create(Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureAdminTenant($user);

        $data = json_decode($request->getContent(), true) ?: [];

        $template = isset($data['template_id']) ? $this->templateRepository->findOneByIdAndTenant((int) $data['template_id'], $user->getTenant()) : null;
        if (!$template) {
            return new JsonResponse(['error' => 'Template not found'], Response::HTTP_NOT_FOUND);
        }

        $business = isset($data['business_id']) ? $this->businessRepository->find((int) $data['business_id']) : null;
        if (!$business) {
            return new JsonResponse(['error' => 'Business not found'], Response::HTTP_NOT_FOUND);
        }
        $this->ensureUserCanAccessBusiness($user, $business);

        $variables = [];
        foreach (($data['variables'] ?? []) as $key => $value) {
            if (is_string($key)) {
                $variables[$key] = is_scalar($value) ? (string) $value : '';
            }
        }

        $contract = new Contract();
        $contract->setTemplate($template);
        $contract->setBusiness($business);
        $contract->setTenant($user->getTenant());
        $contract->setCreatedBy($user);
        $contract->setTitle((string) ($data['title'] ?? $template->getName()));
        $contract->setVariables($variables);

        $required = $this->variableService->extractVariables($template->getContent());
        $contract->setStatus($this->variableService->isComplete($required, $variables) ? Contract::STATUS_GENERATED : Contract::STATUS_DRAFT);

        $this->entityManager->persist($contract);
        $this->entityManager->flush(); // need the ID for the PDF filename

        // Drafts get no PDF — it is rendered lazily on download once complete
        $this->syncPdf($contract);
        $this->entityManager->flush();

        return new JsonResponse($this->serialize($contract), Response::HTTP_CREATED);
    }

    /**
     * Get a single contract
     */
    #[Route('/{id}', name: 'app_contract_get', methods: ['GET', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function get(int $id, Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureAdminTenant($user);

        $contract = $this->contractRepository->findOneByIdAndTenant($id, $user->getTenant());
        if (!$contract) {
            return new JsonResponse(['error' => 'Contract not found'], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse($this->serialize($contract));
    }

    /**
     * Rendered HTML preview (unfilled placeholders highlighted)
     */
    #[Route('/{id}/preview', name: 'app_contract_preview', methods: ['GET', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function preview(int $id, Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureAdminTenant($user);

        $contract = $this->contractRepository->findOneByIdAndTenant($id, $user->getTenant());
        if (!$contract) {
            return new JsonResponse(['error' => 'Contract not found'], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['html' => $this->pdfService->renderHtml($contract, preview: true)]);
    }

    /**
     * Update title/variables and regenerate the PDF
     */
    #[Route('/{id}', name: 'app_contract_update', methods: ['PUT', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function update(int $id, Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureAdminTenant($user);

        $contract = $this->contractRepository->findOneByIdAndTenant($id, $user->getTenant());
        if (!$contract) {
            return new JsonResponse(['error' => 'Contract not found'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true) ?: [];

        if (array_key_exists('title', $data)) {
            $contract->setTitle((string) $data['title']);
        }
        if (array_key_exists('variables', $data) && is_array($data['variables'])) {
            $variables = $contract->getVariables();
            foreach ($data['variables'] as $key => $value) {
                if (is_string($key)) {
                    $variables[$key] = is_scalar($value) ? (string) $value : '';
                }
            }
            $contract->setVariables($variables);
        }

        $required = $this->variableService->extractVariables($contract->getTemplate()->getContent());
        $contract->setStatus($this->variableService->isComplete($required, $contract->getVariables()) ? Contract::STATUS_GENERATED : Contract::STATUS_DRAFT);

        $this->syncPdf($contract);

        $this->entityManager->flush();

        return new JsonResponse($this->serialize($contract));
    }

    /**
     * Delete a contract and its PDF
     */
    #[Route('/{id}', name: 'app_contract_delete', methods: ['DELETE', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function delete(int $id, Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureAdminTenant($user);

        $contract = $this->contractRepository->findOneByIdAndTenant($id, $user->getTenant());
        if (!$contract) {
            return new JsonResponse(['error' => 'Contract not found'], Response::HTTP_NOT_FOUND);
        }

        $this->pdfService->deletePdf($contract);
        $this->entityManager->remove($contract);
        $this->entityManager->flush();

        return new JsonResponse(['message' => 'Contract deleted']);
    }

    /**
     * Download the generated PDF
     */
    #[Route('/{id}/pdf', name: 'app_contract_pdf', methods: ['GET', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function downloadPdf(int $id, Request $request): Response
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureAdminTenant($user);

        $contract = $this->contractRepository->findOneByIdAndTenant($id, $user->getTenant());
        if (!$contract) {
            return new JsonResponse(['error' => 'Contract not found'], Response::HTTP_NOT_FOUND);
        }

        return $this->pdfService->createDownloadResponse($contract);
    }

    /**
     * Generate the PDF only when all variables are filled (status = generated).
     * While drafting, keep pdfPath null — the PDF is rendered on demand by
     * createDownloadResponse(). If a contract goes back to draft (a variable
     * was cleared), remove the stale PDF so it is never served outdated.
     */
    private function syncPdf(Contract $contract): void
    {
        if ($contract->getStatus() === Contract::STATUS_GENERATED) {
            $contract->setPdfPath($this->pdfService->generateAndStorePdf($contract));
        } elseif ($contract->getPdfPath() !== null) {
            $this->pdfService->deletePdf($contract);
            $contract->setPdfPath(null);
        }
    }

    private function serialize(Contract $c): array
    {
        return [
            'id' => $c->getId(),
            'title' => $c->getTitle(),
            'status' => $c->getStatus(),
            'variables' => $c->getVariables(),
            'template' => $c->getTemplate() ? [
                'id' => $c->getTemplate()->getId(),
                'name' => $c->getTemplate()->getName(),
                'variables' => $this->variableService->extractVariables($c->getTemplate()->getContent()),
                'variable_types' => $this->variableService->extractVariablesWithTypes($c->getTemplate()->getContent()),
            ] : null,
            'business' => $c->getBusiness() ? [
                'id' => $c->getBusiness()->getId(),
                'business_name' => $c->getBusiness()->getBusinessName(),
            ] : null,
            'has_pdf' => $c->getPdfPath() !== null && is_file($c->getPdfPath()),
            'created_by' => $c->getCreatedBy() ? ['id' => $c->getCreatedBy()->getId(), 'email' => $c->getCreatedBy()->getEmail()] : null,
            'created_at' => $c->getCreatedAt()?->format('c'),
            'updated_at' => $c->getUpdatedAt()?->format('c'),
        ];
    }

    private function ensureUserIsActive(User $user): void
    {
        if (!$user->isActive()) {
            throw $this->createAccessDeniedException('User account is not active');
        }
    }

    private function ensureAdminTenant(User $user): void
    {
        if (!$user->getTenant() || !$user->getTenant()->isAdminTenant()) {
            throw $this->createAccessDeniedException('Only admin tenant users can manage contracts');
        }
    }

    private function ensureUserCanAccessBusiness(User $user, Business $business): void
    {
        $this->ensureUserIsActive($user);

        if ($user->getTenant() && $user->getTenant()->isAdminTenant()) {
            return;
        }

        if ($user->getTenant() !== $business->getTenant()) {
            throw $this->createAccessDeniedException('You do not have access to this business');
        }
    }
}
