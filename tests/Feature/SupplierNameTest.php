<?php

namespace Tests\Feature;

use App\Support\SupplierName;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

class SupplierNameTest extends TestCase
{
    public function test_public_page_source_does_not_list_the_supplier_webhooks(): void
    {
        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('"login"', $html);
        $this->assertDoesNotMatchRegularExpression('/zijia/i', $html);
    }

    public function test_the_webhook_routes_still_exist(): void
    {
        $this->assertTrue(\Illuminate\Support\Facades\Route::has('smart-freezer.zijia.sku.notify'));
        $this->assertTrue(\Illuminate\Support\Facades\Route::has('smart-freezer.zijia.algorithm.notify'));
    }

    public function test_stored_text_and_event_detail_are_cleaned(): void
    {
        $this->assertSame('service provider host: 18 lines', SupplierName::hide('Zijia host: 18 lines'));
        $this->assertSame('无服务商', str_replace('service provider', '服务商', SupplierName::hide('无智佳')));
        $this->assertSame('cURL error 28 for https://service-provider/a?token=***', SupplierName::hide('cURL error 28 for https://vms4.zjoyvd.cn/a?token=abc123'));
        $this->assertSame('bind service-provider failed', SupplierName::hide('bind com.jishi.box failed'));
        $this->assertSame('https://service-provider/boxapp/1.mp4', SupplierName::hide('https://jishi1.oss-cn-hangzhou.aliyuncs.com/boxapp/1.mp4'));
        $this->assertNull(SupplierName::hide(null));

        $json = json_encode(SupplierName::hideDetail([
            'method' => 'm', 'envelope' => ['sign' => 'S', 'appId' => 'A'],
            'sku' => ['callbackUrl' => 'https://x/api/smart-freezer/zijia/sku/notify?token=T0K', 'productCode' => '123'],
            'payload' => ['note' => 'https://x/zijia?token=T0K'],
        ]));
        $this->assertDoesNotMatchRegularExpression('/zijia|T0K|sign|appId/i', $json);
        $this->assertStringContainsString('123', $json);
    }

    /** No quoted text in a page, and no translation, names the supplier. */
    public function test_no_page_text_or_translation_names_the_supplier(): void
    {
        $found = [];
        foreach (Finder::create()->files()->in(resource_path('js'))->name(['*.vue', '*.js']) as $file) {
            if (preg_match_all('/\b(?:\$t|t|tk)\(\s*\'(?:\\\\.|[^\'\\\\])*(?:zijia|智佳)/iu', $file->getContents(), $m)) {
                $found[$file->getRelativePathname()] = $m[0];
            }
        }
        foreach (['id', 'zh_CN'] as $lang) {
            if (preg_match('/zijia|智佳/iu', file_get_contents(base_path("lang/{$lang}.json")))) {
                $found[] = "lang/{$lang}.json";
            }
        }
        $this->assertSame([], $found);
    }
}
