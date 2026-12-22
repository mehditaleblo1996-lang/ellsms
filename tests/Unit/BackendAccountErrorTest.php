<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** The API base URL setting and what a person reads when the backend answers with an error page. */
final class BackendAccountErrorTest extends TestCase
{
    public function testAPastedEndpointIsRemovedFromTheBaseUrl(): void
    {
        foreach (['https://rest.example.com', 'https://rest.example.com/', ' https://rest.example.com/api/messages/send ', 'https://rest.example.com/api/users/'] as $saved) {
            $this->assertSame('https://rest.example.com', backend_api_normalize_base_url($saved));
        }
        $this->assertSame('', backend_api_normalize_base_url(''));
    }

    public function testAnyOtherPathPrefixIsKept(): void
    {
        $this->assertSame('https://example.com/api', backend_api_normalize_base_url('https://example.com/api/'));
        $this->assertSame('https://example.com/sms', backend_api_normalize_base_url('https://example.com/sms/api/users'));
    }

    public function testAnHtmlErrorPageIsNotShown(): void
    {
        $message = describe_api_error(502, "<!DOCTYPE HTML PUBLIC \"-//W3C//DTD HTML 4.01//EN\">\n<html><h1>Bad Gateway</h1></html>");
        $this->assertSame('API پاسخ HTTP 502 را برگرداند.', $message);
        $this->assertStringContainsString('plain reason', describe_api_error(400, 'plain reason'));
    }
}
