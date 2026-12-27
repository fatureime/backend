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

    public function testTypedPlaceholdersAreParsedAndRendered(): void
    {
        $token = $this->login('admin@example.com');

        $this->apiRequest('POST', '/api/contract-templates', $token, [
            'name' => 'Me tipe',
            'content' => '<p>{{emri}} paguan {{cmimi:currency}} EUR më {{data:date}}. {{shuma:unknown}} mbetet text.</p>',
        ]);
        $this->assertResponseStatusCodeSame(201);
        $tpl = $this->decodeResponse();
        $id = $tpl['id'];

        // names without :type, types in variable_types
        $this->assertSame(['emri', 'cmimi', 'data', 'shuma'], $tpl['variables']);
        $this->assertSame('text', $tpl['variable_types']['emri']);
        $this->assertSame('currency', $tpl['variable_types']['cmimi']);
        $this->assertSame('date', $tpl['variable_types']['data']);
        $this->assertSame('text', $tpl['variable_types']['shuma']); // unknown type falls back to text

        $this->apiRequest('GET', "/api/contract-templates/{$id}/variables", $token);
        $vars = $this->decodeResponse()['variables'];
        $this->assertSame('currency', $vars[1]['type']);
        $this->assertSame('date', $vars[2]['type']);

        // preview substitutes the full {{name:type}} placeholder
        $this->apiRequest('POST', "/api/contract-templates/{$id}/preview", $token, [
            'variables' => ['cmimi' => '1250.50', 'data' => '2026-12-22'],
        ]);
        $html = $this->decodeResponse()['html'];
        $this->assertStringContainsString('1250.50', $html);
        $this->assertStringContainsString('2026-12-22', $html);
        $this->assertStringNotContainsString('{{cmimi:currency}}', $html);
        $this->assertStringContainsString('{{emri}}', $html); // unfilled stays visible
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

    /**
     * Templates live in the admin area (ROLE_ADMIN manages them), while
     * contracts are usable by any user of the admin tenant.
     */
    public function testAdminTenantUserCanUseContractsButNotManageTemplates(): void
    {
        $adminToken = $this->login('admin@example.com');
        $templateId = $this->createTemplate($adminToken);

        $userToken = $this->login('admin-user@example.com'); // admin tenant, ROLE_USER only

        // Read endpoints stay open: users need templates to create contracts
        $this->apiRequest('GET', '/api/contract-templates', $userToken);
        $this->assertResponseIsSuccessful();
        $this->apiRequest('GET', "/api/contract-templates/{$templateId}", $userToken);
        $this->assertResponseIsSuccessful();
        $this->apiRequest('GET', "/api/contract-templates/{$templateId}/variables", $userToken);
        $this->assertResponseIsSuccessful();
        $this->apiRequest('POST', "/api/contract-templates/{$templateId}/preview", $userToken, ['variables' => ['bleresi' => 'Agron']]);
        $this->assertResponseIsSuccessful();

        // Template management is admin-only
        $this->apiRequest('POST', '/api/contract-templates', $userToken, ['name' => 'X', 'content' => '<p>y</p>']);
        $this->assertResponseStatusCodeSame(403);
        $this->apiRequest('PUT', "/api/contract-templates/{$templateId}", $userToken, ['name' => 'X']);
        $this->assertResponseStatusCodeSame(403);
        $this->apiRequest('DELETE', "/api/contract-templates/{$templateId}", $userToken);
        $this->assertResponseStatusCodeSame(403);

        // Contracts are usable by any admin-tenant user
        $this->apiRequest('GET', '/api/contracts', $userToken);
        $this->assertResponseIsSuccessful();
        $this->apiRequest('POST', '/api/contracts', $userToken, [
            'template_id' => $templateId,
            'business_id' => $this->bizA->getId(),
            'title' => 'Kontrate per Biz A',
            'variables' => ['shitersi' => 'Biz A', 'bleresi' => 'Agron', 'data' => '2026-12-22', 'cmimi' => '100'],
        ]);
        $this->assertResponseStatusCodeSame(201);
        $contract = $this->decodeResponse();
        $this->assertSame(Contract::STATUS_GENERATED, $contract['status']);
        $cid = $contract['id'];

        $this->apiRequest('GET', "/api/contracts/{$cid}", $userToken);
        $this->assertResponseIsSuccessful();
        $this->apiRequest('GET', "/api/contracts/{$cid}/pdf", $userToken);
        $this->assertResponseIsSuccessful();
        $this->apiRequest('DELETE', "/api/contracts/{$cid}", $userToken);
        $this->assertResponseIsSuccessful();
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
        // still complete -> PDF regenerated
        $this->assertTrue($updated['has_pdf']);

        // Incomplete variables -> draft status, stale PDF removed
        $this->apiRequest('PUT', "/api/contracts/{$cid}", $token, ['variables' => ['cmimi' => '']]);
        $backToDraft = $this->decodeResponse();
        $this->assertSame('draft', $backToDraft['status']);
        $this->assertFalse($backToDraft['has_pdf']);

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

    public function testDraftIsCreatedOnceAndPdfOnlyWhenComplete(): void
    {
        $token = $this->login('admin@example.com');
        $templateId = $this->createTemplate($token);
        $bizAId = $this->bizA->getId();

        // First step: create draft, incomplete -> no PDF generated
        $this->apiRequest('POST', '/api/contracts', $token, [
            'template_id' => $templateId,
            'business_id' => $bizAId,
            'title' => 'Kontrate per Biz A',
            'variables' => ['bleresi' => 'Agron'],
        ]);
        $this->assertResponseStatusCodeSame(201);
        $draft = $this->decodeResponse();
        $this->assertSame(Contract::STATUS_DRAFT, $draft['status']);
        $this->assertFalse($draft['has_pdf']);
        $cid = $draft['id'];

        // Next steps: update the SAME row — still draft, still no PDF
        $this->apiRequest('PUT', "/api/contracts/{$cid}", $token, ['variables' => ['shitersi' => 'Biz A']]);
        $this->assertSame(Contract::STATUS_DRAFT, $this->decodeResponse()['status']);
        $this->apiRequest('PUT', "/api/contracts/{$cid}", $token, ['variables' => ['data' => '2026-12-22']]);
        $this->assertSame(Contract::STATUS_DRAFT, $this->decodeResponse()['status']);

        // Downloading a draft still works: the PDF is generated on demand
        $this->apiRequest('GET', "/api/contracts/{$cid}/pdf", $token);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('application/pdf', $this->client->getResponse()->headers->get('content-type'));
        // ... but it is not stored as the contract's PDF while incomplete
        $this->apiRequest('GET', "/api/contracts/{$cid}", $token);
        $this->assertFalse($this->decodeResponse()['has_pdf']);

        // Last step: all filled -> generated + PDF
        $this->apiRequest('PUT', "/api/contracts/{$cid}", $token, ['variables' => ['cmimi' => '100']]);
        $done = $this->decodeResponse();
        $this->assertSame(Contract::STATUS_GENERATED, $done['status']);
        $this->assertTrue($done['has_pdf']);

        // Still exactly one contract row — no per-step duplicates
        $this->apiRequest('GET', '/api/contracts?page=1&limit=50', $token);
        $list = $this->decodeResponse();
        $this->assertSame(1, $list['total']);
        $this->assertSame($cid, $list['data'][0]['id']);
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
