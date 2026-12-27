<?php

namespace App\Controller;

use App\Entity\ContractTemplate;
use App\Entity\User;
use App\Repository\ContractTemplateRepository;
use App\Service\ContractVariableService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[Route('/api/contract-templates')]
#[IsGranted('MODULE_CONTRACTS')]
class ContractTemplateController extends AbstractController
{
    public function __construct(
        private ContractTemplateRepository $templateRepository,
        private ContractVariableService $variableService,
        private EntityManagerInterface $entityManager,
        private ValidatorInterface $validator,
    ) {
    }

    /**
     * List contract templates of the admin tenant (paginated)
     */
    #[Route('', name: 'app_contract_templates_list', methods: ['GET', 'OPTIONS'])]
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

        $qb = $this->templateRepository->createQueryBuilder('t')
            ->andWhere('t.tenant = :tenant')
            ->setParameter('tenant', $user->getTenant());

        $total = (int) (clone $qb)->select('COUNT(t.id)')->getQuery()->getSingleScalarResult();

        $templates = $qb->orderBy('t.createdAt', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return new JsonResponse([
            'data' => array_map(fn (ContractTemplate $t) => $this->serialize($t), $templates),
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'hasMore' => ($offset + $limit) < $total,
        ]);
    }

    /**
     * Get a single template
     */
    #[Route('/{id}', name: 'app_contract_template_get', methods: ['GET', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function get(int $id, Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureAdminTenant($user);

        $template = $this->templateRepository->findOneByIdAndTenant($id, $user->getTenant());
        if (!$template) {
            return new JsonResponse(['error' => 'Template not found'], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse($this->serialize($template));
    }

    /**
     * Extracted {{variables}} of a template, in order of appearance
     */
    #[Route('/{id}/variables', name: 'app_contract_template_variables', methods: ['GET', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function variables(int $id, Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureAdminTenant($user);

        $template = $this->templateRepository->findOneByIdAndTenant($id, $user->getTenant());
        if (!$template) {
            return new JsonResponse(['error' => 'Template not found'], Response::HTTP_NOT_FOUND);
        }

        $withTypes = $this->variableService->extractVariablesWithTypes($template->getContent());

        return new JsonResponse([
            'variables' => array_map(
                fn (string $name, string $type) => ['name' => $name, 'type' => $type],
                array_keys($withTypes),
                $withTypes
            ),
            'count' => count($withTypes),
        ]);
    }

    /**
     * Render a template preview with given variables (no persistence).
     * Unfilled placeholders stay highlighted.
     */
    #[Route('/{id}/preview', name: 'app_contract_template_preview', methods: ['POST', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function preview(int $id, Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureAdminTenant($user);

        $template = $this->templateRepository->findOneByIdAndTenant($id, $user->getTenant());
        if (!$template) {
            return new JsonResponse(['error' => 'Template not found'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true) ?: [];
        $variables = [];
        foreach (($data['variables'] ?? []) as $key => $value) {
            if (is_string($key)) {
                $variables[$key] = is_scalar($value) ? (string) $value : '';
            }
        }

        return new JsonResponse([
            'html' => $this->variableService->renderPreview($template->getContent(), $variables),
        ]);
    }

    /**
     * Create a template (WYSIWYG HTML content with {{placeholders}})
     */
    #[Route('', name: 'app_contract_template_create', methods: ['POST', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function create(Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureAdminTenant($user);
        $this->ensureAdmin($user);

        $data = json_decode($request->getContent(), true) ?: [];

        $template = new ContractTemplate();
        $template->setTenant($user->getTenant());
        $template->setCreatedBy($user);
        $template->setName((string) ($data['name'] ?? ''));
        $template->setDescription(isset($data['description']) ? (string) $data['description'] : null);
        $template->setContent((string) ($data['content'] ?? ''));
        $template->setIsActive((bool) ($data['is_active'] ?? true));

        $errors = $this->validator->validate($template);
        if (count($errors) > 0) {
            return new JsonResponse(['error' => (string) $errors[0]->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $this->entityManager->persist($template);
        $this->entityManager->flush();

        return new JsonResponse($this->serialize($template), Response::HTTP_CREATED);
    }

    /**
     * Update a template
     */
    #[Route('/{id}', name: 'app_contract_template_update', methods: ['PUT', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function update(int $id, Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureAdminTenant($user);
        $this->ensureAdmin($user);

        $template = $this->templateRepository->findOneByIdAndTenant($id, $user->getTenant());
        if (!$template) {
            return new JsonResponse(['error' => 'Template not found'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true) ?: [];

        if (array_key_exists('name', $data)) {
            $template->setName((string) $data['name']);
        }
        if (array_key_exists('description', $data)) {
            $template->setDescription($data['description'] !== null ? (string) $data['description'] : null);
        }
        if (array_key_exists('content', $data)) {
            $template->setContent((string) $data['content']);
        }
        if (array_key_exists('is_active', $data)) {
            $template->setIsActive((bool) $data['is_active']);
        }

        $errors = $this->validator->validate($template);
        if (count($errors) > 0) {
            return new JsonResponse(['error' => (string) $errors[0]->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $this->entityManager->flush();

        return new JsonResponse($this->serialize($template));
    }

    /**
     * Delete a template
     */
    #[Route('/{id}', name: 'app_contract_template_delete', methods: ['DELETE', 'OPTIONS'])]
    #[IsGranted('ROLE_USER')]
    public function delete(int $id, Request $request): JsonResponse
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        $user = $this->getUser();
        $this->ensureUserIsActive($user);
        $this->ensureAdminTenant($user);
        $this->ensureAdmin($user);

        $template = $this->templateRepository->findOneByIdAndTenant($id, $user->getTenant());
        if (!$template) {
            return new JsonResponse(['error' => 'Template not found'], Response::HTTP_NOT_FOUND);
        }

        $this->entityManager->remove($template);
        $this->entityManager->flush();

        return new JsonResponse(['message' => 'Template deleted']);
    }

    private function serialize(ContractTemplate $t): array
    {
        return [
            'id' => $t->getId(),
            'name' => $t->getName(),
            'description' => $t->getDescription(),
            'content' => $t->getContent(),
            'is_active' => $t->isActive(),
            'variables' => $this->variableService->extractVariables($t->getContent()),
            'variable_types' => $this->variableService->extractVariablesWithTypes($t->getContent()),
            'created_by' => $t->getCreatedBy() ? ['id' => $t->getCreatedBy()->getId(), 'email' => $t->getCreatedBy()->getEmail()] : null,
            'created_at' => $t->getCreatedAt()?->format('c'),
            'updated_at' => $t->getUpdatedAt()?->format('c'),
        ];
    }

    private function ensureUserIsActive(User $user): void
    {
        if (!$user->isActive()) {
            throw $this->createAccessDeniedException('User account is not active');
        }
    }

    /**
     * Only admin-tenant users may read templates (to generate contracts).
     */
    private function ensureAdminTenant(User $user): void
    {
        if (!$user->getTenant() || !$user->getTenant()->isAdminTenant()) {
            throw $this->createAccessDeniedException('Only admin tenant users can manage contract templates');
        }
    }

    /**
     * Templates live in the admin area: only ROLE_ADMIN users may create,
     * update or delete them. Read endpoints stay open to all admin-tenant
     * users so they can pick a template when creating a contract.
     */
    private function ensureAdmin(User $user): void
    {
        if (!in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            throw $this->createAccessDeniedException('Only admins can manage contract templates');
        }
    }
}
