<?php

namespace App\Tests;

use App\Entity\Article;
use App\Entity\Business;
use App\Entity\Invoice;
use App\Entity\InvoiceStatus;
use App\Entity\Tenant;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

abstract class ApiTestCase extends WebTestCase
{
    protected const PASSWORD = 'password123';

    protected KernelBrowser $client;
    protected EntityManagerInterface $em;

    protected Tenant $adminTenant;
    protected Tenant $normalTenant;
    protected Tenant $otherTenant;
    protected User $adminUser;   // admin tenant, ROLE_ADMIN
    protected User $adminTenantUser; // admin tenant, ROLE_USER only
    protected User $normalAdmin; // normal tenant, ROLE_ADMIN
    protected User $normalUser;  // normal tenant, ROLE_USER
    protected Business $bizA;     // belongs to normalTenant
    protected Business $bizB;     // belongs to otherTenant
    protected InvoiceStatus $status;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();

        $this->purgeDatabase();
        $this->seedFixtures();
    }

    protected function tearDown(): void
    {
        $this->em->close();
        parent::tearDown();
    }

    private function purgeDatabase(): void
    {
        $this->em->getConnection()->executeStatement(
            'TRUNCATE invoice_item, invoice, article, bank_account, tax, business, "user", tenant, invoice_status RESTART IDENTITY CASCADE'
        );
    }

    private function seedFixtures(): void
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $this->status = (new InvoiceStatus())->setCode('draft');

        $this->adminTenant = (new Tenant())->setName('Admin Tenant')->setHasPaid(true)->setIsAdmin(true);
        $this->normalTenant = (new Tenant())->setName('Normal Tenant')->setHasPaid(false)->setIsAdmin(false);
        $this->otherTenant = (new Tenant())->setName('Other Tenant')->setHasPaid(false)->setIsAdmin(false);

        $makeUser = function (string $email, array $roles, Tenant $tenant) use ($hasher): User {
            $user = (new User())
                ->setEmail($email)
                ->setRoles($roles)
                ->setEmailVerified(true)
                ->setIsActive(true)
                ->setTenant($tenant);
            $user->setPassword($hasher->hashPassword($user, self::PASSWORD));
            return $user;
        };

        $this->adminUser = $makeUser('admin@example.com', ['ROLE_USER', 'ROLE_ADMIN'], $this->adminTenant);
        $this->adminTenantUser = $makeUser('admin-user@example.com', ['ROLE_USER'], $this->adminTenant);
        $this->normalAdmin = $makeUser('normal-admin@example.com', ['ROLE_USER', 'ROLE_ADMIN'], $this->normalTenant);
        $this->normalUser = $makeUser('normal@example.com', ['ROLE_USER'], $this->normalTenant);

        $this->bizA = (new Business())
            ->setBusinessName('Biz A')
            ->setTenant($this->normalTenant)
            ->setCreatedBy($this->normalUser);
        $this->bizB = (new Business())
            ->setBusinessName('Biz B')
            ->setTenant($this->otherTenant)
            ->setCreatedBy($this->adminUser);
        $this->normalTenant->setIssuerBusiness($this->bizA);

        $this->em->persist($this->status);
        $this->em->persist($this->adminTenant);
        $this->em->persist($this->normalTenant);
        $this->em->persist($this->otherTenant);
        $this->em->persist($this->adminUser);
        $this->em->persist($this->adminTenantUser);
        $this->em->persist($this->normalAdmin);
        $this->em->persist($this->normalUser);
        $this->em->persist($this->bizA);
        $this->em->persist($this->bizB);

        // 5 invoices issued by Biz A, 3 issued by Biz B (8 total)
        for ($i = 1; $i <= 5; $i++) {
            $this->em->persist($this->makeInvoice("INV-A{$i}", $this->bizA, $this->bizB));
        }
        for ($i = 1; $i <= 3; $i++) {
            $this->em->persist($this->makeInvoice("INV-B{$i}", $this->bizB, $this->bizA));
        }

        // 5 articles for Biz A
        for ($i = 1; $i <= 5; $i++) {
            $article = (new Article())
                ->setBusiness($this->bizA)
                ->setName("Article {$i}")
                ->setUnitPrice('10.00');
            $this->em->persist($article);
        }

        $this->em->flush();
    }

    private function makeInvoice(string $number, Business $issuer, Business $receiver): Invoice
    {
        return (new Invoice())
            ->setIssuer($issuer)
            ->setReceiver($receiver)
            ->setInvoiceNumber($number)
            ->setInvoiceDate(new \DateTimeImmutable('2026-01-10'))
            ->setDueDate(new \DateTimeImmutable('2026-02-10'))
            ->setStatus($this->status)
            ->setTotal('100.00');
    }

    protected function login(string $email): string
    {
        $this->client->request(
            'POST',
            '/api/login',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['email' => $email, 'password' => self::PASSWORD])
        );
        $this->assertResponseIsSuccessful();
        $body = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertArrayHasKey('token', $body);

        return $body['token'];
    }

    protected function apiGet(string $uri, string $token): void
    {
        $this->client->request(
            'GET',
            $uri,
            [],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ]
        );
    }

    protected function decodeResponse(): array
    {
        return json_decode($this->client->getResponse()->getContent(), true);
    }
}
