<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * /docs/api: panel foydalanuvchisi bilan kiriladigan API larda (parking, integratsiya) token yoki email + parol
 * kiritish maydoni chiqishi kerak (docs/api-auth.md). Boshqa API lar (legacy — IP, ma'lumotnoma — o'z Basic’i,
 * webhook’lar) o'zgarmaydi.
 */
class ApiAuthDocumentationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // /docs/api faqat local muhitda yoki viewApiDocs ruxsati bilan ochiladi.
        Gate::define('viewApiDocs', fn ($user = null): bool => true);
    }

    public function test_bearer_va_basic_sxemalari_bor(): void
    {
        $sxemalar = $this->hujjat()['components']['securitySchemes'] ?? [];

        $this->assertSame('http', $sxemalar['bearerAuth']['type'] ?? null);
        $this->assertSame('bearer', $sxemalar['bearerAuth']['scheme'] ?? null);
        $this->assertSame('http', $sxemalar['basicAuth']['type'] ?? null);
        $this->assertSame('basic', $sxemalar['basicAuth']['scheme'] ?? null);
        $this->assertStringContainsString('/api/auth/token', $sxemalar['bearerAuth']['description'] ?? '');
    }

    public function test_parking_va_integratsiya_token_yoki_parol_soraydi(): void
    {
        $yollar = $this->hujjat()['paths'];
        $kutilgan = [['bearerAuth' => []], ['basicAuth' => []]];

        $this->assertSame($kutilgan, $yollar['/parking/employees']['get']['security'] ?? null);

        foreach (['get', 'post'] as $metod) {
            $this->assertSame($kutilgan, $yollar['/integration/employees'][$metod]['security'] ?? null, $metod);
        }

        foreach (['get', 'put', 'delete'] as $metod) {
            $this->assertSame($kutilgan, $yollar['/integration/employees/{jshshir}'][$metod]['security'] ?? null, $metod);
        }

        $this->assertSame($kutilgan, $yollar['/integration/employees/{jshshir}/extend']['post']['security'] ?? null, 'extend');
        $this->assertSame($kutilgan, $yollar['/departments']['get']['security'] ?? null, 'departments');
        $this->assertSame($kutilgan, $yollar['/devices']['get']['security'] ?? null, 'devices');
        $this->assertSame($kutilgan, $yollar['/devices/{id}']['get']['security'] ?? null, 'devices/{id}');
        $this->assertSame($kutilgan, $yollar['/departments/{id}']['get']['security'] ?? null, 'departments/{id}');
        $this->assertSame($kutilgan, $yollar['/groups']['get']['security'] ?? null, 'groups');
        $this->assertSame($kutilgan, $yollar['/groups/{id}']['get']['security'] ?? null, 'groups/{id}');
    }

    /** Qurilmalarni boshqarish va sinxronlash yo'llari: kirish maydoni va so'rov maydonlari sahifada ko'rinadi. */
    public function test_qurilma_va_sinxronlash_yollari_hujjatda(): void
    {
        $hujjat = $this->hujjat();
        $kutilgan = [['bearerAuth' => []], ['basicAuth' => []]];

        foreach ([
            '/categories' => ['get'],
            '/devices' => ['post'],
            '/devices/{id}' => ['patch', 'delete'],
            '/devices/{id}/connect' => ['post'],
            '/devices/{id}/sync' => ['post'],
            '/integration/employees/{jshshir}/sync' => ['post'],
        ] as $yol => $metodlar) {
            foreach ($metodlar as $metod) {
                $this->assertSame($kutilgan, $hujjat['paths'][$yol][$metod]['security'] ?? null, "{$metod} {$yol}");
            }
        }

        $maydonlar = ['name', 'category_id', 'ip', 'port', 'use_https', 'login', 'password', 'type'];
        $qoshish = $this->tana($hujjat, '/devices', 'post');
        $tahrirlash = $this->tana($hujjat, '/devices/{id}', 'patch');

        $this->assertEqualsCanonicalizing($maydonlar, array_keys($qoshish['properties']));
        $this->assertEqualsCanonicalizing(['name', 'category_id', 'ip', 'login', 'password', 'type'], $qoshish['required']);
        $this->assertSame(['entry', 'exit', 'both'], $qoshish['properties']['type']['enum']);
        // Tahrirlashda hamma maydon ixtiyoriy.
        $this->assertEqualsCanonicalizing($maydonlar, array_keys($tahrirlash['properties'] ?? []));
        $this->assertSame([], $tahrirlash['required'] ?? []);
        $this->assertArrayHasKey('after', $this->tana($hujjat, '/devices/{id}/sync', 'post')['properties']);
        $this->assertContains('remove_employees', array_column($hujjat['paths']['/devices/{id}']['delete']['parameters'], 'name'));
    }

    /** Integratsiya ro'yxatida `status` filtri — to'rtala muddat holati bilan. */
    public function test_royxatda_holat_parametri(): void
    {
        $parametr = collect($this->hujjat()['paths']['/integration/employees']['get']['parameters'] ?? [])
            ->firstWhere('name', 'status');

        $this->assertNotNull($parametr);
        $this->assertSame('query', $parametr['in']);
        // Ixtiyoriy parametr bo'lgani uchun Scramble ro'yxatga `null` ni ham qo'shadi.
        $holatlar = array_values(array_filter($parametr['schema']['enum'] ?? [], fn ($qiymat): bool => $qiymat !== null));
        $this->assertEqualsCanonicalizing(['active', 'expiring', 'expired', 'upcoming'], $holatlar);
    }

    /** Token olish ochiq; bekor qilish faqat token bilan. */
    public function test_token_endpointlari(): void
    {
        $token = $this->hujjat()['paths']['/auth/token'];

        $this->assertArrayNotHasKey('security', $token['post']);
        $this->assertSame([['bearerAuth' => []]], $token['delete']['security'] ?? null);
    }

    public function test_boshqa_api_larga_tegilmaydi(): void
    {
        $yollar = $this->hujjat()['paths'];

        $this->assertArrayNotHasKey('security', $yollar['/legacy']['post']);
        $this->assertArrayNotHasKey('security', $yollar['/v1/employees']['get']);
    }

    /**
     * So'rov tanasining sxemasi (`$ref` bo'lsa ochib).
     *
     * @param  array<string, mixed>  $hujjat
     * @return array<string, mixed>
     */
    private function tana(array $hujjat, string $yol, string $metod): array
    {
        $sxema = $hujjat['paths'][$yol][$metod]['requestBody']['content']['application/json']['schema'] ?? [];

        return isset($sxema['$ref'])
            ? $hujjat['components']['schemas'][basename($sxema['$ref'])]
            : $sxema;
    }

    /**
     * @return array<string, mixed>
     */
    private function hujjat(): array
    {
        return $this->getJson('/docs/api.json')->assertOk()->json();
    }
}
