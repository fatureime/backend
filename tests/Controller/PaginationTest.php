<?php

namespace App\Tests\Controller;

use App\Tests\ApiTestCase;

class PaginationTest extends ApiTestCase
{
    public function testTenantsListReturnsPaginatedEnvelopeForAdminTenant(): void
    {
        $token = $this->login('admin@example.com');

        $this->apiGet('/api/tenants?page=1&limit=2', $token);
        $this->assertResponseIsSuccessful();
        $body = $this->decodeResponse();
        $this->assertSame(3, $body['total']);
        $this->assertCount(2, $body['data']);
        $this->assertSame(1, $body['page']);
        $this->assertSame(2, $body['limit']);
        $this->assertTrue($body['hasMore']);

        $this->apiGet('/api/tenants?page=2&limit=2', $token);
        $body = $this->decodeResponse();
        $this->assertCount(1, $body['data']);
        $this->assertFalse($body['hasMore']);
    }

    public function testLimitIsCappedAt100(): void
    {
        $token = $this->login('admin@example.com');

        $this->apiGet('/api/tenants?limit=500', $token);
        $this->assertResponseIsSuccessful();
        $this->assertSame(100, $this->decodeResponse()['limit']);
    }

    public function testInvoicesPaginationAsAdminTenantSeesAll(): void
    {
        $token = $this->login('admin@example.com');

        $this->apiGet('/api/invoices?page=1&limit=3', $token);
        $this->assertResponseIsSuccessful();
        $body = $this->decodeResponse();
        $this->assertSame(8, $body['total']);
        $this->assertCount(3, $body['data']);
        $this->assertTrue($body['hasMore']);

        $this->apiGet('/api/invoices?page=3&limit=3', $token);
        $body = $this->decodeResponse();
        $this->assertCount(2, $body['data']);
        $this->assertFalse($body['hasMore']);
    }

    public function testNormalTenantSeesOnlyOwnInvoices(): void
    {
        $token = $this->login('normal@example.com');

        $this->apiGet('/api/invoices?page=1&limit=25', $token);
        $this->assertResponseIsSuccessful();
        $body = $this->decodeResponse();
        $this->assertSame(5, $body['total']);
        $this->assertCount(5, $body['data']);
        $this->assertFalse($body['hasMore']);
    }

    public function testArticlesPaginationPerBusiness(): void
    {
        $token = $this->login('normal@example.com');
        $bizAId = $this->bizA->getId();

        $this->apiGet("/api/businesses/{$bizAId}/articles?page=2&limit=2", $token);
        $this->assertResponseIsSuccessful();
        $body = $this->decodeResponse();
        $this->assertSame(5, $body['total']);
        $this->assertCount(2, $body['data']);
        $this->assertSame(2, $body['page']);
        $this->assertTrue($body['hasMore']);

        $this->apiGet("/api/businesses/{$bizAId}/articles?page=3&limit=2", $token);
        $body = $this->decodeResponse();
        $this->assertCount(1, $body['data']);
        $this->assertFalse($body['hasMore']);
    }

    public function testUsersListScopingAndPagination(): void
    {
        // Plain ROLE_USER is rejected
        $userToken = $this->login('normal@example.com');
        $this->apiGet('/api/users', $userToken);
        $this->assertResponseStatusCodeSame(403);

        // ROLE_ADMIN in a normal tenant sees only their tenant's users (2)
        $adminToken = $this->login('normal-admin@example.com');
        $this->apiGet('/api/users?page=1&limit=1', $adminToken);
        $this->assertResponseIsSuccessful();
        $body = $this->decodeResponse();
        $this->assertSame(2, $body['total']);
        $this->assertCount(1, $body['data']);
        $this->assertTrue($body['hasMore']);

        // Admin tenant sees all users (4: 2 admin-tenant + 2 normal-tenant)
        $rootToken = $this->login('admin@example.com');
        $this->apiGet('/api/users?page=1&limit=2', $rootToken);
        $body = $this->decodeResponse();
        $this->assertSame(4, $body['total']);
        $this->assertCount(2, $body['data']);
        $this->assertTrue($body['hasMore']);
    }

    public function testUnauthenticatedRequestIsRejected(): void
    {
        $this->client->request('GET', '/api/tenants', [], [], ['HTTP_ACCEPT' => 'application/json']);
        $this->assertResponseStatusCodeSame(401);
    }
}
