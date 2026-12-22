<?php

namespace App\Tests\Controller;

use App\Tests\ApiTestCase;

class InvoiceExportTest extends ApiTestCase
{
    public function testNormalUserCannotExportAllInvoices(): void
    {
        $token = $this->login('normal@example.com');

        $this->apiGet('/api/invoices/export/excel', $token);
        $this->assertResponseStatusCodeSame(403);
        $this->assertStringContainsString('admin', $this->decodeResponse()['error']);
    }

    public function testNormalUserCanExportOwnBusinessInvoices(): void
    {
        $token = $this->login('normal@example.com');
        $bizAId = $this->bizA->getId();

        $this->apiGet("/api/businesses/{$bizAId}/invoices/export/excel", $token);
        $this->assertResponseIsSuccessful();
        $this->assertExcelDownload();
    }

    public function testNormalUserCannotExportOtherTenantsBusiness(): void
    {
        $token = $this->login('normal@example.com');
        $bizBId = $this->bizB->getId();

        $this->apiGet("/api/businesses/{$bizBId}/invoices/export/excel", $token);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testAdminTenantCanExportAllInvoices(): void
    {
        $token = $this->login('admin@example.com');

        $this->apiGet('/api/invoices/export/excel', $token);
        $this->assertResponseIsSuccessful();
        $this->assertExcelDownload();
    }

    private function assertExcelDownload(): void
    {
        $response = $this->client->getResponse();
        $this->assertStringContainsString(
            'spreadsheetml',
            $response->headers->get('content-type')
        );
        $this->assertStringContainsString(
            'attachment',
            $response->headers->get('content-disposition')
        );
    }
}
