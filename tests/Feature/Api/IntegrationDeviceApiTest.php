<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Department;
use App\Models\Device;
use App\Models\Employee;
use App\Models\ErpDeviceSync;
use App\Models\Report;
use App\Models\User;
use App\Services\Hikvision\DeviceRemovalService;
use App\Services\Hikvision\HikvisionUserService;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Tashqi tizim qurilmani API orqali boshqaradi (docs/tashqi-tizim-integratsiyasi.md): qo'shish, tahrirlash, aloqani
 * tekshirish, o'chirish. Terminalga haqiqiy so'rov ketmaydi: hammasi `Http::fake()`.
 */
class IntegrationDeviceApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/devices';

    private const PAROL = 'integratsiya-parol';

    private const ODAMLARNI_OLIB = '?remove_employees=1';

    private const TERMINAL_PAROL = 'Terminal-Maxfiy-1';

    private const RUXSATLAR = ['Integratsiya API', 'Qurilmalar API'];

    private Department $bolim;

    private Category $toifa;

    /** @var list<Request> Terminalga ketgan so'rovlar (`Http::recorded` ulanish xatosi bo'lganini sanamaydi). */
    private array $sorovlar = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->bolim = Department::factory()->create();
        $this->toifa = Category::factory()->create(['name' => 'Asosiy bino']);
    }

    public function test_toifalar_royxati(): void
    {
        $hovli = Category::factory()->create(['name' => 'Hovli']);

        $this->getJson('/api/categories', $this->basic($this->apiUser(['Integratsiya API'])))
            ->assertOk()
            ->assertExactJson([
                'ok' => true,
                'count' => 2,
                'categories' => [
                    ['id' => $this->toifa->id, 'name' => 'Asosiy bino'],
                    ['id' => $hovli->id, 'name' => 'Hovli'],
                ],
            ]);

        $this->getJson('/api/categories')->assertUnauthorized();
    }

    /** Qurilma API foydalanuvchisiniki bo'ladi; terminalga faqat bitta o'qish so'rovi ketadi, event manzili yozilmaydi. */
    public function test_qurilma_qoshiladi_va_tekshiriladi(): void
    {
        $user = $this->apiUser();
        $this->terminal(200);

        $javob = $this->qosh($user)->assertCreated();
        $qurilma = Device::query()->withoutGlobalScopes()->sole();

        $this->assertSame([
            'ok' => true,
            'device' => [
                'id' => $qurilma->id,
                'name' => 'Kirish 1',
                'type' => 'entry',
                'type_label' => 'Kirish',
                'category' => ['id' => $this->toifa->id, 'name' => 'Asosiy bino'],
                'ip' => '192.168.10.21',
                'is_online' => true,
                'last_ping_at' => $qurilma->last_ping_at->format('Y-m-d H:i:s'),
            ],
            'connection' => ['status' => 'success', 'code' => null, 'message' => 'Terminal javob berdi'],
        ], $javob->json());

        $this->assertSame($user->id, $qurilma->user_id);
        $this->assertSame(80, $qurilma->port);
        $this->assertFalse($qurilma->use_https);
        $this->assertFalse($qurilma->autoconnect);
        $this->assertSame('admin', $qurilma->user);
        $this->assertSame(self::TERMINAL_PAROL, $qurilma->password);
        $this->assertNotSame(self::TERMINAL_PAROL, DB::table('devices')->value('password'));

        $this->assertCount(1, $this->sorovlar);
        $this->assertSame('GET', $this->sorovlar[0]->method());
        $this->assertStringStartsWith('http://192.168.10.21/ISAPI/System/deviceInfo', $this->sorovlar[0]->url());

        // Xodimlar ro'yxatdagi qurilmani ham ko'radi, ERP ham xabar oladi.
        $this->getJson(self::URL, $this->basic($user))->assertJsonPath('count', 1);
        $this->assertTrue(ErpDeviceSync::query()->where('external_id', '192.168.10.21')->exists());
    }

    public function test_parol_javobda_ham_jurnalda_ham_chiqmaydi(): void
    {
        $yozuvlar = [];
        Log::listen(function ($yozuv) use (&$yozuvlar): void {
            $yozuvlar[] = $yozuv->message.' '.json_encode($yozuv->context, JSON_UNESCAPED_UNICODE);
        });
        $this->terminal(401);

        $javob = $this->qosh($this->apiUser())->assertCreated();

        $this->assertStringNotContainsString(self::TERMINAL_PAROL, $javob->getContent());
        $this->assertStringNotContainsString('"port"', $javob->getContent());
        $this->assertNotEmpty($yozuvlar);
        $this->assertStringNotContainsString(self::TERMINAL_PAROL, implode("\n", $yozuvlar));
    }

    /** Terminal javob bermasa ham qurilma saqlanadi, sababi aniq aytiladi, manzil matnga chiqmaydi. */
    #[DataProvider('ulanmaganHolatlar')]
    public function test_ulanmagan_terminal_ham_saqlanadi(int|string $holat, string $kod, string $xabar): void
    {
        $this->terminal($holat);

        $this->qosh($this->apiUser())
            ->assertCreated()
            ->assertJsonPath('device.is_online', false)
            ->assertJsonPath('connection', ['status' => 'failed', 'code' => $kod, 'message' => $xabar]);

        $this->assertSame(1, Device::query()->withoutGlobalScopes()->count());
        // Parol noto'g'ri bo'lsa ham bitta urinish: boshqa portlar sinalmaydi, terminal hisobi bloklanmaydi.
        $this->assertCount(1, $this->sorovlar);
    }

    /**
     * @return array<string, array{0: int|string, 1: string, 2: string}>
     */
    public static function ulanmaganHolatlar(): array
    {
        return [
            'oflayn' => ['oflayn', 'TERMINAL_OFFLINE', 'Terminal javob bermadi. IP, port, HTTPS va tarmoqni tekshiring.'],
            'parol' => [401, 'TERMINAL_UNAUTHORIZED', 'Terminal login yoki parolni qabul qilmadi.'],
            'boshqa' => [404, 'TERMINAL_ERROR', 'Terminal kutilmagan javob berdi (HTTP 404). Port va HTTPS ni tekshiring.'],
        ];
    }

    /** Takror so'rov (timeout'dan keyin) ikkinchi qurilmani yaratmaydi; begona foydalanuvchiniki ham hisobga olinadi. */
    public function test_bir_xil_ip_va_port_ikki_marta_qoshilmaydi(): void
    {
        $user = $this->apiUser();
        $this->terminal(200);
        $this->qosh($user)->assertCreated();
        Device::factory()->create(['ip_address' => '192.168.10.50', 'port' => 8443]);

        foreach ([[], ['ip' => '192.168.10.50', 'port' => 8443]] as $maydonlar) {
            $this->qosh($user, $maydonlar)
                ->assertUnprocessable()
                ->assertJsonPath('errors.ip.0', 'Bu IP va portdagi qurilma tizimda allaqachon bor.');
        }

        // NAT ortida bir IP'da bir nechta terminal bo'lishi mumkin.
        $this->qosh($user, ['port' => 8081])->assertCreated();
        $this->assertSame(3, Device::query()->withoutGlobalScopes()->count());
    }

    #[DataProvider('yaroqsizIplar')]
    public function test_yaroqsiz_ip_rad_etiladi(string $ip): void
    {
        $this->qosh($this->apiUser(), ['ip' => $ip])->assertUnprocessable()->assertJsonValidationErrors('ip');

        $this->assertSame([], $this->sorovlar);
        $this->assertSame(0, Device::query()->withoutGlobalScopes()->count());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function yaroqsizIplar(): array
    {
        return [
            'server ozi' => ['127.0.0.1'],
            'bosh' => ['0.0.0.0'],
            'link-local' => ['169.254.169.254'],
            'multicast' => ['224.0.0.1'],
            'broadcast' => ['255.255.255.255'],
            'ipv6' => ['::1'],
            'nom' => ['terminal.local'],
        ];
    }

    public function test_majburiy_maydonlar_ozbekcha(): void
    {
        $javob = $this->postJson(self::URL, [], $this->basic($this->apiUser()))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'category_id', 'ip', 'login', 'password', 'type']);

        $this->assertSame('IP manzil maydoni to‘ldirilishi shart.', $javob->json('errors.ip.0'));
        $this->assertSame('Login maydoni to‘ldirilishi shart.', $javob->json('errors.login.0'));

        $this->qosh($this->apiUser(), ['type' => 'eshik', 'category_id' => 999999, 'port' => 70000])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['type', 'category_id', 'port']);
    }

    /** Yozish uchun “Integratsiya API” yetmaydi; super-admin va bo'limsiz foydalanuvchi ham yoza olmaydi. */
    public function test_yozish_huquqi(): void
    {
        $faqatIntegratsiya = $this->apiUser(['Integratsiya API']);
        $qurilma = $this->qurilma($faqatIntegratsiya);

        $this->postJson(self::URL, [])->assertUnauthorized();
        $this->qosh($faqatIntegratsiya)->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
        $this->tahrirla($faqatIntegratsiya, $qurilma, ['name' => 'X'])->assertForbidden();
        $this->ula($faqatIntegratsiya, $qurilma)->assertForbidden();
        $this->ochir($faqatIntegratsiya, $qurilma)->assertForbidden();

        $this->qosh($this->apiUser(bolimId: null))->assertForbidden()->assertJsonPath('error.code', 'NO_DEPARTMENT');

        $admin = $this->apiUser();
        $admin->assignRole(Role::findOrCreate('super-admin', 'web'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->qosh($admin->fresh())->assertForbidden()->assertJsonPath('error.code', 'SUPER_ADMIN');
        $this->ochir($admin->fresh(), $qurilma)->assertForbidden();

        $this->assertSame(1, Device::query()->withoutGlobalScopes()->count());
        $this->assertSame([], $this->sorovlar);
    }

    /** Ulanish maydoni o'zgarsa eski holat bekor bo'ladi va aloqa qayta tekshiriladi. */
    public function test_ip_ozgarsa_qayta_tekshiriladi(): void
    {
        $user = $this->apiUser();
        $qurilma = $this->qurilma($user, ['is_online' => true]);
        $this->terminal('oflayn');

        $this->tahrirla($user, $qurilma, ['ip' => '192.168.10.99', 'port' => 8080])
            ->assertOk()
            ->assertJsonPath('device.ip', '192.168.10.99')
            ->assertJsonPath('device.is_online', false)
            ->assertJsonPath('connection.code', 'TERMINAL_OFFLINE');

        $this->assertStringStartsWith('http://192.168.10.99:8080/', $this->sorovlar[0]->url());
        $this->assertSame(self::TERMINAL_PAROL, $qurilma->fresh()->password);
    }

    public function test_parol_ozgarsa_yangisi_saqlanadi(): void
    {
        $user = $this->apiUser();
        $qurilma = $this->qurilma($user);
        $this->terminal(200);

        $this->tahrirla($user, $qurilma, ['password' => 'Yangi-Parol-2'])
            ->assertOk()
            ->assertJsonPath('connection.status', 'success');
        $this->assertSame('Yangi-Parol-2', $qurilma->fresh()->password);

        $this->tahrirla($user, $qurilma, ['password' => ''])->assertUnprocessable()->assertJsonValidationErrors('password');
    }

    public function test_nom_ozgarsa_terminalga_murojaat_yoq(): void
    {
        $user = $this->apiUser();
        $qurilma = $this->qurilma($user, ['is_online' => true]);

        $this->tahrirla($user, $qurilma, ['name' => 'Chiqish 1', 'type' => 'exit', 'ip' => $qurilma->ip_address])
            ->assertOk()
            ->assertJsonPath('device.name', 'Chiqish 1')
            ->assertJsonPath('device.type', 'exit')
            ->assertJsonPath('device.is_online', true)
            ->assertJsonPath('connection', null);

        $this->assertSame([], $this->sorovlar);
    }

    public function test_tahrirlashda_ham_ip_va_port_takrorlanmaydi(): void
    {
        $user = $this->apiUser();
        $qurilma = $this->qurilma($user);
        Device::factory()->create(['ip_address' => '192.168.10.50', 'port' => 80]);

        $this->tahrirla($user, $qurilma, ['ip' => '192.168.10.50'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ip');

        $this->assertSame('192.168.10.21', $qurilma->fresh()->ip_address);
        $this->assertSame([], $this->sorovlar);
    }

    /** Ko'rinmaydigan qurilma — 404; biriktirilgan, lekin o'zi qo'shmagani — tekshirish mumkin, o'zgartirish 403. */
    public function test_faqat_ozi_qoshgan_qurilmani_ozgartiradi(): void
    {
        $user = $this->apiUser();
        $begona = Device::factory()->create();
        $biriktirilgan = Device::factory()->create();
        $user->assignedDevices()->attach($biriktirilgan->id);
        $this->terminal(200);

        foreach (['tahrirla', 'ochir', 'ula'] as $amal) {
            $this->{$amal}($user, $begona)->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
        }

        $this->tahrirla($user, $biriktirilgan, ['name' => 'X'])->assertForbidden()->assertJsonPath('error.code', 'NOT_OWNER');
        $this->ochir($user, $biriktirilgan)->assertForbidden()->assertJsonPath('error.code', 'NOT_OWNER');
        $this->ula($user, $biriktirilgan)->assertOk();

        $this->assertSame(2, Device::query()->withoutGlobalScopes()->count());
    }

    public function test_ulash_faqat_tekshiradi(): void
    {
        $user = $this->apiUser();
        $qurilma = $this->qurilma($user, ['is_online' => false]);
        $this->terminal(200);

        $this->ula($user, $qurilma)
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('device.is_online', true)
            ->assertJsonPath('connection', ['status' => 'success', 'code' => null, 'message' => 'Terminal javob berdi']);

        $this->assertCount(1, $this->sorovlar);
        $this->assertSame('GET', $this->sorovlar[0]->method());
        $this->assertFalse((bool) $qurilma->fresh()->webhook_configured);
    }

    public function test_ulanmasa_502(): void
    {
        $user = $this->apiUser();
        $qurilma = $this->qurilma($user);
        $this->terminal('oflayn');

        $javob = $this->ula($user, $qurilma)->assertStatus(502);

        $this->assertSame([
            'ok' => false,
            'error' => [
                'code' => 'TERMINAL_OFFLINE',
                'message' => 'Terminal javob bermadi. IP, port, HTTPS va tarmoqni tekshiring.',
            ],
        ], $javob->json());
    }

    /** Tizimga bog'langan hamma (boshqa bo'limniki va o'chirilishi kutilayotgani ham) terminaldan olinadi, keyin qurilma o'chadi. */
    /**
     * Tanlov berilmasa terminalga murojaat yo'q: undan boshqa tizim ham foydalanayotgan bo'lishi mumkin. Odamlar
     * terminalda qoladi, soni aytiladi.
     */
    public function test_ochirishda_odamlar_terminalda_qoladi(): void
    {
        $user = $this->apiUser();

        foreach (['', '?remove_employees=0'] as $n => $query) {
            $qurilma = $this->qurilma($user);
            $xodim = $this->bogla($qurilma, '1000000000000'.$n);
            $this->bogla($qurilma, '2000000000000'.$n, Department::factory()->create());

            $this->ochir($user, $qurilma, $query)
                ->assertOk()
                ->assertExactJson(['ok' => true, 'done' => true, 'removed' => 0, 'remaining' => 2]);

            $this->assertNull(Device::query()->withoutGlobalScopes()->find($qurilma->id));
            $this->assertNotNull($xodim->fresh());
        }

        $this->assertSame([], $this->sorovlar);
        $this->assertTrue(ErpDeviceSync::query()->where('external_id', '192.168.10.21')->exists());

        $qurilma = $this->qurilma($user);
        $this->ochir($user, $qurilma, '?remove_employees=ha')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['remove_employees' => 'Xodimlarni terminaldan olib tashlash']);
        $this->assertNotNull(Device::query()->withoutGlobalScopes()->find($qurilma->id));
    }

    public function test_tanlansa_avval_odamlar_terminaldan_olinadi(): void
    {
        $user = $this->apiUser();
        $qurilma = $this->qurilma($user);
        $ozi = $this->bogla($qurilma, '10000000000001');
        $boshqaBolim = $this->bogla($qurilma, '10000000000002', Department::factory()->create());
        $hisobot = Report::factory()->create(['employee_id' => $ozi->id, 'device_id' => $qurilma->id]);
        app(DeviceRemovalService::class)->recordFor(
            Employee::factory()->make(['card' => '10000000000003', 'name' => 'Ketgan Xodim', 'department_id' => $this->bolim->id]),
            [$qurilma->id],
        );
        $ochirilgan = $this->terminaldanOchirish(fn (): bool => true);

        $this->ochir($user, $qurilma, self::ODAMLARNI_OLIB)
            ->assertOk()
            ->assertExactJson(['ok' => true, 'done' => true, 'removed' => 3, 'remaining' => 0]);

        $this->assertEqualsCanonicalizing(['10000000000001', '10000000000002', '10000000000003'], $ochirilgan->jshshirlar);
        $this->assertNull(Device::query()->withoutGlobalScopes()->find($qurilma->id));
        $this->assertSame(0, DB::table('device_employee')->count());
        // Xodimlar va oldingi hisobotlar tizimda qoladi, ERP'ga IP o'chgani belgilanadi.
        $this->assertNotNull($ozi->fresh());
        $this->assertNotNull($boshqaBolim->fresh());
        $this->assertNull($hisobot->fresh()->device_id);
        $this->assertTrue(ErpDeviceSync::query()->where('external_id', '192.168.10.21')->exists());
    }

    public function test_odamsiz_qurilma_terminalga_murojaatsiz_ochadi(): void
    {
        $user = $this->apiUser();
        $qurilma = $this->qurilma($user);

        $this->ochir($user, $qurilma, self::ODAMLARNI_OLIB)->assertOk()->assertJsonPath('done', true)->assertJsonPath('removed', 0);

        $this->assertSame([], $this->sorovlar);
        $this->assertNull(Device::query()->withoutGlobalScopes()->find($qurilma->id));
    }

    /** Terminal o'chiq bo'lsa har bir odam uchun timeout kutilmaydi: bitta urinishdan keyin to'xtaydi. */
    public function test_oflayn_terminalda_qurilma_qoladi(): void
    {
        $user = $this->apiUser();
        $qurilma = $this->qurilma($user);
        $this->bogla($qurilma, '10000000000001');
        $this->bogla($qurilma, '10000000000002');
        $this->terminal('oflayn');

        $javob = $this->ochir($user, $qurilma, self::ODAMLARNI_OLIB)->assertStatus(502);

        $this->assertSame([
            'ok' => false,
            'error' => [
                'code' => 'TERMINAL_OFFLINE',
                'message' => 'Terminal javob bermadi. IP, port, HTTPS va tarmoqni tekshiring.',
            ],
            'done' => false,
            'removed' => 0,
            'remaining' => 2,
        ], $javob->json());
        $this->assertCount(1, $this->sorovlar);
        $this->assertNotNull(Device::query()->withoutGlobalScopes()->find($qurilma->id));
    }

    public function test_ochirishda_parol_notogri_bolsa_aniq_aytiladi(): void
    {
        $user = $this->apiUser();
        $qurilma = $this->qurilma($user);
        $this->bogla($qurilma, '10000000000001');
        $this->terminal(401);

        $this->ochir($user, $qurilma, self::ODAMLARNI_OLIB)
            ->assertStatus(502)
            ->assertJsonPath('error.code', 'TERMINAL_UNAUTHORIZED')
            ->assertJsonPath('remaining', 1);
    }

    /** Bittasini rad etsa ham qolganlari olinadi; qayta so'rovda faqat qolgani sinaladi. */
    public function test_terminal_rad_etsa_qurilma_qoladi_va_davom_ettiriladi(): void
    {
        $user = $this->apiUser();
        $qurilma = $this->qurilma($user);
        $this->bogla($qurilma, '10000000000001');
        $this->bogla($qurilma, '10000000000002');
        $radEtadi = true;
        $ochirilgan = $this->terminaldanOchirish(function (string $jshshir) use (&$radEtadi): bool {
            return ! ($radEtadi && $jshshir === '10000000000001');
        });

        $this->ochir($user, $qurilma, self::ODAMLARNI_OLIB)
            ->assertStatus(502)
            ->assertJsonPath('error.code', 'TERMINAL_ERROR')
            ->assertJsonPath('removed', 1)
            ->assertJsonPath('remaining', 1);
        $this->assertNotNull(Device::query()->withoutGlobalScopes()->find($qurilma->id));

        $radEtadi = false;
        $ochirilgan->jshshirlar = [];
        $this->ochir($user, $qurilma, self::ODAMLARNI_OLIB)->assertOk()->assertJsonPath('done', true);
        $this->assertSame(['10000000000001'], $ochirilgan->jshshirlar);
    }

    public function test_kop_odam_20_soniyalik_bolaklarda_olinadi(): void
    {
        $user = $this->apiUser();
        $qurilma = $this->qurilma($user);
        foreach (range(1, 3) as $n) {
            $this->bogla($qurilma, '1000000000000'.$n);
        }
        $this->freezeTime();
        $this->terminaldanOchirish(function (): bool {
            $this->travel(11)->seconds();

            return true;
        });

        $this->ochir($user, $qurilma, self::ODAMLARNI_OLIB)
            ->assertStatus(202)
            ->assertExactJson(['ok' => true, 'done' => false, 'removed' => 2, 'remaining' => 1]);
        $this->assertNotNull(Device::query()->withoutGlobalScopes()->find($qurilma->id));

        $this->ochir($user, $qurilma, self::ODAMLARNI_OLIB)
            ->assertOk()
            ->assertExactJson(['ok' => true, 'done' => true, 'removed' => 1, 'remaining' => 0]);
    }

    /** Parol shifrlangan holda varchar(255) da turadi: 32 baytdan uzuni MySQL'da sig'masdi (500). */
    public function test_terminal_paroli_uzunligi(): void
    {
        $user = $this->apiUser();
        $this->terminal(200);

        $this->qosh($user, ['password' => str_repeat('a', 32)])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->qosh($user, ['password' => 'парол-1234'])->assertUnprocessable()->assertJsonValidationErrors('password');
        $id = $this->qosh($user, ['password' => str_repeat('a', 31)])->assertCreated()->json('device.id');

        $this->assertLessThanOrEqual(255, strlen((string) DB::table('devices')->where('id', $id)->value('password')));
    }

    /** Terminal o'rniga qo'yilgan server so'rovni boshqa manzilga (masalan serverning o'ziga) burib yubora olmaydi. */
    public function test_boshqa_manzilga_yonaltirish_rad_etiladi(): void
    {
        $user = $this->apiUser();
        $manzil = 'https://192.168.10.21/ISAPI/System/deviceInfo';
        Http::fake(function (Request $sorov, array $options) use (&$manzil) {
            $options['allow_redirects']['on_redirect'](
                $sorov->toPsrRequest(),
                new Psr7Response(302),
                new Uri($manzil),
            );

            return Http::response(['DeviceInfo' => []]);
        });
        $qurilma = $this->qurilma($user);

        // HTTP → HTTPS, o'sha terminal.
        $this->ula($user, $qurilma)->assertOk();

        $manzil = 'http://127.0.0.1:6379/';
        $this->ula($user, $qurilma)->assertStatus(502)->assertJsonPath('error.code', 'TERMINAL_ERROR');
    }

    /** Odamlarni olishdagi aloqa xatosi jurnalga manzil va portsiz yoziladi. */
    public function test_odamlarni_olishdagi_xato_manzilsiz_yoziladi(): void
    {
        $user = $this->apiUser();
        $qurilma = $this->qurilma($user);
        $xodim = $this->bogla($qurilma, '10000000000001');
        $this->terminal('oflayn');
        $yozuvlar = [];
        Log::listen(function ($yozuv) use (&$yozuvlar): void {
            $yozuvlar[] = $yozuv->message.' '.json_encode($yozuv->context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });

        $this->ochir($user, $qurilma, self::ODAMLARNI_OLIB)->assertStatus(502);

        $matn = implode("\n", $yozuvlar);
        $this->assertStringContainsString('bo‘shatilmadi', $matn);
        $this->assertStringNotContainsString('192.168.10.21', $matn);
        $this->assertStringNotContainsString($xodim->card, $matn);
    }

    public function test_migratsiya_ruxsatni_faqat_super_adminga_beradi(): void
    {
        $migratsiya = require database_path('migrations/2026_12_22_100000_add_devices_api_permission.php');
        $admin = Role::findOrCreate('super-admin', 'web');
        $oddiy = Role::findOrCreate('user', 'web');

        $migratsiya->up();

        $this->assertTrue(Permission::query()->where('name', 'Qurilmalar API')->exists());
        $this->assertTrue($admin->fresh()->hasPermissionTo('Qurilmalar API'));
        $this->assertFalse($oddiy->fresh()->hasPermissionTo('Qurilmalar API'));
        $this->assertSame('Qurilmalar API', config('menu_permissions.api.devices'));

        $migratsiya->down();
        $this->assertFalse(Permission::query()->where('name', 'Qurilmalar API')->exists());
    }

    /** Hamma terminal so'rovlariga bir xil javob: HTTP holati yoki `oflayn` (ulanish xatosi). */
    private function terminal(int|string $holat): void
    {
        Http::fake(function (Request $sorov) use ($holat) {
            $this->sorovlar[] = $sorov;

            return $holat === 'oflayn'
                ? throw new ConnectionException('cURL error 28: Connection timed out for http://192.168.10.21/ISAPI')
                : Http::response(['DeviceInfo' => ['deviceName' => 'Face ID']], (int) $holat);
        });
    }

    /** Xodim shu terminalga yozilgan deb belgilanadi. */
    private function bogla(Device $qurilma, string $jshshir, ?Department $bolim = null): Employee
    {
        $xodim = Employee::factory()->create(['card' => $jshshir, 'department_id' => ($bolim ?? $this->bolim)->id]);
        $xodim->devices()->attach($qurilma->id, ['synced_at' => now()]);

        return $xodim;
    }

    /** Terminaldagi o'chirish soxtalanadi; kimlar uchun chaqirilgani `jshshirlar` da yig'iladi. */
    private function terminaldanOchirish(\Closure $natija): object
    {
        $ochirilgan = new class
        {
            /** @var list<string> */
            public array $jshshirlar = [];
        };

        $this->partialMock(HikvisionUserService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('removeUser')
            ->andReturnUsing(function (Device $device, string $jshshir) use ($ochirilgan, $natija): bool {
                $ochirilgan->jshshirlar[] = $jshshir;

                return $natija($jshshir);
            }));

        return $ochirilgan;
    }

    /**
     * @param  array<string, mixed>  $maydonlar
     */
    private function qurilma(User $egasi, array $maydonlar = []): Device
    {
        return Device::factory()->create([
            'user_id' => $egasi->id,
            'category_id' => $this->toifa->id,
            'name' => 'Kirish 1',
            'ip_address' => '192.168.10.21',
            'port' => 80,
            'password' => self::TERMINAL_PAROL,
            'type' => Device::TYPE_ENTRY,
            ...$maydonlar,
        ]);
    }

    /**
     * @param  array<string, mixed>  $maydonlar
     */
    private function qosh(User $user, array $maydonlar = []): TestResponse
    {
        return $this->postJson(self::URL, [
            'name' => 'Kirish 1',
            'category_id' => $this->toifa->id,
            'ip' => '192.168.10.21',
            'login' => 'admin',
            'password' => self::TERMINAL_PAROL,
            'type' => 'entry',
            ...$maydonlar,
        ], $this->basic($user));
    }

    /**
     * @param  array<string, mixed>  $maydonlar
     */
    private function tahrirla(User $user, Device $qurilma, array $maydonlar = []): TestResponse
    {
        return $this->patchJson(self::URL.'/'.$qurilma->id, $maydonlar, $this->basic($user));
    }

    private function ula(User $user, Device $qurilma): TestResponse
    {
        return $this->postJson(self::URL.'/'.$qurilma->id.'/connect', [], $this->basic($user));
    }

    private function ochir(User $user, Device $qurilma, string $query = ''): TestResponse
    {
        return $this->deleteJson(self::URL.'/'.$qurilma->id.$query, [], $this->basic($user));
    }

    /**
     * @param  list<string>  $ruxsatlar
     */
    private function apiUser(array $ruxsatlar = self::RUXSATLAR, ?int $bolimId = -1): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::RUXSATLAR as $ruxsat) {
            Permission::findOrCreate($ruxsat, 'web');
        }

        $user = User::factory()->create([
            'department_id' => $bolimId === -1 ? $this->bolim->id : $bolimId,
            'password' => self::PAROL,
        ]);
        $user->assignRole(Role::findOrCreate('user', 'web'));
        $user->givePermissionTo($ruxsatlar);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->fresh();
    }

    /**
     * @return array<string, string>
     */
    private function basic(User $user): array
    {
        return ['Authorization' => 'Basic '.base64_encode($user->email.':'.self::PAROL)];
    }
}
