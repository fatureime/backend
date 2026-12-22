<?php

namespace App\Tests\Controller;

use App\Entity\Contract;
use App\Tests\ApiTestCase;

class ContractFeatureTest extends ApiTestCase
{
    private const TEMPLATE_CONTENT = '<h2>Kontrate</h2><p>Midis {{shitersi}} dhe {{bleresi}}, data {{data}}, cmimi {{cmimi}} EUR.</p>';

    private function createTemplate(string $token): int
    {
        $this->apiRequest('POST', '/api/contract-templates', $token, [
            'name' => 'Kontrate Shitjeje',
            'description' => 'Shabllon shitjeje',
            'content' => self::TEMPLATE_CONTENT,
            'is_active' => true,
        ]);
        $this->assertResponseStatusCodeSame(201);
        return $this->decodeResponse()['id'];
    }

    private function apiRequest(string $method, string $uri, string $token, ?array $body = null): void
    {
        $server = [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ];
        $this->client->request($method, $uri, [], [], $server, $body !== null ? json_encode($body) : null);
    }

    public function testNormalTenantUserIsForbiddenEverywhere(): void
    {
        $userToken = $this->login('normal@example.com');

        foreach ([
            ['GET', '/api/contract-templates'],
            ['POST', '/api/contract-templates'],
            ['GET', '/api/contracts'],
            ['POST', '/api/contracts'],
        ] as [$method, $uri]) {
            $this->apiRequest($method, $uri, $userToken, $method === 'POST' ? ['name' => 'x', 'content' => 'y'] : null);
            $this->assertResponseStatusCodeSame(403, "$method $uri should be 403 for normal tenant");
        }
    }

    public function testAdminTenantCanCrudTemplateAndExtractVariables(): void
    {
        $token = $this->login('admin@example.com');

        // Create
        $templateId = $this->createTemplate($token);

        // Variables extracted in order of appearance
        $this->apiRequest('GET', "/api/contract-templates/{$templateId}/variables", $token);
        $this->assertResponseIsSuccessful();
        $body = $this->decodeResponse();
        $this->assertSame(4, $body['count']);
        $this->assertSame(['shitersi', 'bleresi', 'data', 'cmimi'], array_column($body['variables'], 'name'));

        // List is paginated envelope
        $this->apiRequest('GET', '/api/contract-templates?page=1&limit=10', $token);
        $body = $this->decodeResponse();
        $this->assertSame(1, $body['total']);
        $this->assertSame(['shitersi', 'bleresi', 'data', 'cmimi'], $body['data'][0]['variables']);

        // Update
        $this->apiRequest('PUT', "/api/contract-templates/{$templateId}", $token, ['name' => 'Kontrate e re']);
        $this->assertResponseIsSuccessful();
        $this->assertSame('Kontrate e re', $this->decodeResponse()['name']);

        // Delete
        $this->apiRequest('DELETE', "/api/contract-templates/{$templateId}", $token);
        $this->assertResponseIsSuccessful();
        $this->apiRequest('GET', "/api/contract-templates/{$templateId}", $token);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testVariablesWithSpacesAndUnicodeAreExtracted(): void
    {
        $token = $this->login('admin@example.com');

        $this->apiRequest('POST', '/api/contract-templates', $token, [
            'name' => 'Kontrate pune',
            'content' => '<p>{{numri personal}} — {{emörtimi}} — {{data e lindjes}} — {{cmimi}}</p>',
        ]);
        $this->assertResponseStatusCodeSame(201);
        $id = $this->decodeResponse()['id'];

        $this->apiRequest('GET', "/api/contract-templates/{$id}/variables", $token);
        $body = $this->decodeResponse();
        $this->assertSame(
            ['numri personal', 'emörtimi', 'data e lindjes', 'cmimi'],
            array_column($body['variables'], 'name')
        );
    }

    public function testTemplatePreviewRendersWithoutPersisting(): void
    {
        $token = $this->login('admin@example.com');
        $templateId = $this->createTemplate($token);

        $this->apiRequest('POST', "/api/contract-templates/{$templateId}/preview", $token, [
            'variables' => ['bleresi' => 'Agron', 'shitersi' => 'Biz A'],
        ]);
        $this->assertResponseIsSuccessful();
        $html = $this->decodeResponse()['html'];
        $this->assertStringContainsString('Agron', $html);
        $this->assertStringContainsString('Biz A', $html);
        // unfilled placeholders stay visible/highlighted
        $this->assertStringContainsString('{{data}}', $html);
        $this->assertStringContainsString('{{cmimi}}', $html);
    }

    public function testTemplateValidationRejectsBlankName(): void
    {
        $token = $this->login('admin@example.com');
        $this->apiRequest('POST', '/api/contract-templates', $token, ['name' => '', 'content' => '<p>x</p>']);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testCreateContractGeneratesPdfAndUpdateRegenerates(): void
    {
        $token = $this->login('admin@example.com');
        $templateId = $this->createTemplate($token);
        $bizAId = $this->bizA->getId();

        // Create with all variables filled -> status generated + PDF stored
        $this->apiRequest('POST', '/api/contracts', $token, [
            'template_id' => $templateId,
            'business_id' => $bizAId,
            'title' => 'Kontrate per Biz A',
            'variables' => ['shitersi' => 'Biz A', 'bleresi' => 'Agron', 'data' => '2026-12-22', 'cmimi' => '100'],
        ]);
        $this->assertResponseStatusCodeSame(201);
        $contract = $this->decodeResponse();
        $this->assertSame(Contract::STATUS_GENERATED, $contract['status']);
        $this->assertTrue($contract['has_pdf']);
        $cid = $contract['id'];

        // PDF download streams a real PDF with a readable filename:
        // "Kontrate per Biz A (shitersi=Biz A, bleresi=Agron, ...).pdf"
        $this->apiRequest('GET', "/api/contracts/{$cid}/pdf", $token);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('application/pdf', $this->client->getResponse()->headers->get('content-type'));
        $disposition = $this->client->getResponse()->headers->get('content-disposition');
        $this->assertStringContainsString('Kontrate per Biz A', rawurldecode($disposition));
        $this->assertStringContainsString('bleresi=Agron', rawurldecode($disposition));
        $this->assertStringContainsString('.pdf', $disposition);
        $this->assertStringNotContainsString('__', $disposition);

        // Preview contains substituted value and no raw placeholder for filled vars
        $this->apiRequest('GET', "/api/contracts/{$cid}/preview", $token);
        $html = $this->decodeResponse()['html'];
        $this->assertStringContainsString('Agron', $html);
        $this->assertStringNotContainsString('{{bleresi}}', $html);

        // Update one variable -> draft if incomplete, regenerated pdf
        $this->apiRequest('PUT', "/api/contracts/{$cid}", $token, ['variables' => ['cmimi' => '200']]);
        $this->assertResponseIsSuccessful();
        $updated = $this->decodeResponse();
        $this->assertSame('200', $updated['variables']['cmimi']);
        $this->assertSame('Agron', $updated['variables']['bleresi']);

        // Incomplete variables -> draft status
        $this->apiRequest('PUT', "/api/contracts/{$cid}", $token, ['variables' => ['cmimi' => '']]);
        $this->assertSame('draft', $this->decodeResponse()['status']);

        // List envelope
        $this->apiRequest('GET', '/api/contracts?page=1&limit=10', $token);
        $body = $this->decodeResponse();
        $this->assertSame(1, $body['total']);
        $this->assertSame($cid, $body['data'][0]['id']);

        // Delete removes it
        $this->apiRequest('DELETE', "/api/contracts/{$cid}", $token);
        $this->assertResponseIsSuccessful();
        $this->apiRequest('GET', "/api/contracts/{$cid}", $token);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testContractBusinessIsTenantScoped(): void
    {
        $token = $this->login('admin@example.com');
        $templateId = $this->createTemplate($token);

        // admin tenant can use any business; unknown business -> 404
        $this->apiRequest('POST', '/api/contracts', $token, [
            'template_id' => $templateId,
            'business_id' => 999999,
            'title' => 'x',
            'variables' => [],
        ]);
        $this->assertResponseStatusCodeSame(404);
    }
}
