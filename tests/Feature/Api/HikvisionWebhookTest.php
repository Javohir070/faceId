<?php

namespace Tests\Feature\Api;

use App\Models\AccessControllerEvent;
use App\Models\Category;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HikvisionWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'hikvision.webhook_secret' => 'test-webhook-secret',
        ]);
    }

    public function test_webhook_rejects_missing_secret(): void
    {
        $this->postJson('/api/webhooks/hikvision/events', [
            'event_log' => json_encode($this->sampleEvent()),
        ])->assertUnauthorized();

        $this->assertDatabaseCount('access_controller_events', 0);
    }

    public function test_webhook_rejects_invalid_secret(): void
    {
        $this->postJson('/api/webhooks/hikvision/events', [
            'event_log' => json_encode($this->sampleEvent()),
        ], [
            'X-Webhook-Secret' => 'wrong-secret',
        ])->assertUnauthorized();
    }

    public function test_webhook_accepts_trusted_device_ip_without_secret_when_secret_not_configured(): void
    {
        config([
            'hikvision.webhook_secret' => '',
            'hikvision.webhook_trust_device_ip' => true,
        ]);
        $this->registerTrustedDevice('192.168.100.115');

        $this->withServerVariables(['REMOTE_ADDR' => '192.168.100.115'])
            ->postJson('/api/webhooks/hikvision/events', [
                'event_log' => json_encode($this->sampleEvent()),
            ])
            ->assertOk()
            ->assertJson(['status' => 'success']);
    }

    public function test_webhook_requires_configured_secret_for_untrusted_ip(): void
    {
        config(['hikvision.webhook_secret' => '']);

        $this->postJson('/api/webhooks/hikvision/events', [
            'event_log' => json_encode($this->sampleEvent()),
        ], [
            'X-Webhook-Secret' => 'anything',
        ])->assertStatus(503);
    }

    public function test_webhook_rejects_invalid_json_payload(): void
    {
        $this->postJson('/api/webhooks/hikvision/events', [
            'event_log' => '{not-json',
        ], [
            'X-Webhook-Secret' => 'test-webhook-secret',
        ])->assertStatus(422);

        $this->assertDatabaseCount('access_controller_events', 0);
    }

    public function test_webhook_stores_valid_event(): void
    {
        $payload = $this->sampleEvent();

        $this->postJson('/api/webhooks/hikvision/events', [
            'event_log' => json_encode($payload),
        ], [
            'X-Webhook-Secret' => 'test-webhook-secret',
        ])
            ->assertOk()
            ->assertJson(['status' => 'success']);

        $this->assertDatabaseHas('access_controller_events', [
            'employee_no' => '1001',
            'card_no' => '998877',
            'full_name' => 'Ali Valiyev',
            'device_ip' => '10.0.0.8',
        ]);
    }

    public function test_webhook_accepts_secret_via_query_string(): void
    {
        $this->postJson('/api/webhooks/hikvision/events?secret=test-webhook-secret', [
            'event_log' => json_encode($this->sampleEvent()),
        ])
            ->assertOk()
            ->assertJson(['status' => 'success']);
    }

    public function test_webhook_accepts_secret_via_url_path(): void
    {
        $this->postJson('/api/webhooks/hikvision/events/test-webhook-secret', [
            'event_log' => json_encode($this->sampleEvent()),
        ])
            ->assertOk()
            ->assertJson(['status' => 'success']);
    }

    public function test_webhook_accepts_trusted_device_ip_without_secret(): void
    {
        config(['hikvision.webhook_trust_device_ip' => true]);
        $this->registerTrustedDevice('192.168.100.115');

        $this->withServerVariables(['REMOTE_ADDR' => '192.168.100.115'])
            ->postJson('/api/webhooks/hikvision/events', [
                'event_log' => json_encode($this->sampleEvent()),
            ])
            ->assertOk()
            ->assertJson(['status' => 'success']);
    }

    public function test_webhook_accepts_access_controller_event_field_from_device(): void
    {
        config(['hikvision.webhook_trust_device_ip' => true]);
        $this->registerTrustedDevice('192.168.100.115');

        $this->withServerVariables(['REMOTE_ADDR' => '192.168.100.115'])
            ->post('/api/webhooks/hikvision/events', [
                'AccessControllerEvent' => json_encode($this->sampleEvent()),
            ], [
                'Accept' => 'application/json',
            ])
            ->assertOk()
            ->assertJson(['status' => 'success']);

        $this->assertDatabaseHas('access_controller_events', [
            'employee_no' => '1001',
            'device_ip' => '10.0.0.8',
        ]);
    }

    public function test_webhook_accepts_inner_access_controller_event_object(): void
    {
        config(['hikvision.webhook_trust_device_ip' => true]);
        $this->registerTrustedDevice('192.168.100.115');

        $this->withServerVariables(['REMOTE_ADDR' => '192.168.100.115'])
            ->post('/api/webhooks/hikvision/events', [
                'AccessControllerEvent' => json_encode([
                    'employeeNoString' => '2002',
                    'cardNo' => '445566',
                    'name' => 'Device Payload',
                    'majorEventType' => 5,
                    'subEventType' => 75,
                ]),
            ], [
                'Accept' => 'application/json',
            ])
            ->assertOk();

        $this->assertDatabaseHas('access_controller_events', [
            'employee_no' => '2002',
            'full_name' => 'Device Payload',
            'device_ip' => '192.168.100.115',
        ]);
    }

    public function test_webhook_does_not_trust_spoofed_forwarded_for_from_remote_client(): void
    {
        config(['hikvision.webhook_trust_device_ip' => true]);
        $this->registerTrustedDevice('192.168.100.115');

        // Tashqi mijoz X-Forwarded-For ga qurilma IP sini yozib, secret’siz kira olmasligi kerak.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])
            ->postJson('/api/webhooks/hikvision/events', [
                'event_log' => json_encode($this->sampleEvent()),
            ], [
                'X-Forwarded-For' => '192.168.100.115',
            ])
            ->assertUnauthorized();

        $this->assertDatabaseCount('access_controller_events', 0);
    }

    public function test_webhook_resolves_device_from_connection_address_not_spoofed_forwarded_for(): void
    {
        $this->registerTrustedDevice('192.168.100.115');

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])
            ->post('/api/webhooks/hikvision/events', [
                'AccessControllerEvent' => json_encode($this->innerAccessControllerEvent()),
            ], [
                'Accept' => 'application/json',
                'X-Webhook-Secret' => 'test-webhook-secret',
                'X-Forwarded-For' => '192.168.100.115',
            ])
            ->assertOk();

        $this->assertDatabaseHas('access_controller_events', [
            'employee_no' => '2002',
            'device_ip' => '203.0.113.50',
        ]);
        $this->assertDatabaseMissing('access_controller_events', [
            'device_ip' => '192.168.100.115',
        ]);
    }

    public function test_webhook_trusts_forwarded_for_from_local_reverse_proxy(): void
    {
        config(['hikvision.webhook_trust_device_ip' => true]);
        $this->registerTrustedDevice('192.168.100.115');

        // Shu serverdagi proksi (loopback) orqali kelgan so‘rovda X-Forwarded-For haqiqiy manzil.
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->post('/api/webhooks/hikvision/events', [
                'AccessControllerEvent' => json_encode($this->innerAccessControllerEvent()),
            ], [
                'Accept' => 'application/json',
                'X-Forwarded-For' => '192.168.100.115',
            ])
            ->assertOk();

        $this->assertDatabaseHas('access_controller_events', [
            'employee_no' => '2002',
            'device_ip' => '192.168.100.115',
        ]);
    }

    public function test_webhook_ignores_the_picture_and_does_not_keep_the_raw_payload(): void
    {
        Storage::fake('public');

        $this->post('/api/webhooks/hikvision/events', [
            'event_log' => json_encode($this->sampleEvent()),
            'Picture' => UploadedFile::fake()->image('face.jpg', 320, 240),
        ], [
            'X-Webhook-Secret' => 'test-webhook-secret',
            'Accept' => 'application/json',
        ])->assertOk();

        $event = AccessControllerEvent::query()->first();
        $this->assertNotNull($event);
        $this->assertNull($event->picture);
        $this->assertNull($event->getRawOriginal('payload'));
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_webhook_event_is_not_lost_because_of_a_bad_picture(): void
    {
        Storage::fake('public');

        $this->post('/api/webhooks/hikvision/events', [
            'event_log' => json_encode($this->sampleEvent([
                'AccessControllerEvent' => [
                    'employeeNoString' => '1002',
                    'cardNo' => '112233',
                    'name' => 'Second User',
                ],
            ])),
            'Picture' => UploadedFile::fake()->create('payload.exe', 100, 'application/octet-stream'),
        ], [
            'X-Webhook-Secret' => 'test-webhook-secret',
            'Accept' => 'application/json',
        ])->assertOk();

        $this->assertDatabaseHas('access_controller_events', ['employee_no' => '1002', 'picture' => null]);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function sampleEvent(array $overrides = []): array
    {
        return array_replace_recursive([
            'ipAddress' => '10.0.0.8',
            'dateTime' => '2026-07-17T10:00:00+05:00',
            'AccessControllerEvent' => [
                'employeeNoString' => '1001',
                'cardNo' => '998877',
                'name' => 'Ali Valiyev',
                'majorEventType' => 5,
                'subEventType' => 75,
                'currentVerifyMode' => 'face',
                'userType' => 'normal',
                'attendanceStatus' => 'checkIn',
            ],
        ], $overrides);
    }

    /**
     * Qurilma o‘zi yuboradigan ichki obyekt: ipAddress yo‘q, qurilma IP si so‘rov manzilidan olinadi.
     *
     * @return array<string, mixed>
     */
    private function innerAccessControllerEvent(): array
    {
        return [
            'employeeNoString' => '2002',
            'cardNo' => '445566',
            'name' => 'Device Payload',
            'majorEventType' => 5,
            'subEventType' => 75,
        ];
    }

    private function registerTrustedDevice(string $ipAddress): Device
    {
        $owner = User::factory()->create();
        $category = Category::factory()->create();

        return Device::factory()->create([
            'user_id' => $owner->id,
            'category_id' => $category->id,
            'ip_address' => $ipAddress,
            'port' => 8000,
            'user' => 'admin',
            'password' => 'secret',
        ]);
    }
}
