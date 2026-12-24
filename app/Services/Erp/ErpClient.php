<?php

namespace App\Services\Erp;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * ERP davomat API'siga (INT-12) so'rov: {ERP_ATT_URL}/ext/att/v1/..., Authorization: Bearer {ERP_ATT_KEY}.
 *
 * Kalit faqat sarlavhaga yoziladi. Chaqiruvchilar logga faqat status va xato kodini yozadi: kalit ham, javob tanasi
 * ham (unda PINFL bo'lishi mumkin) logga chiqmaydi.
 */
class ErpClient
{
    public function isConfigured(): bool
    {
        return (bool) config('services.erp_att.enabled')
            && filled(config('services.erp_att.url'))
            && filled(config('services.erp_att.key'));
    }

    /**
     * Davomati ERP'ga boradigan bo'lim (ERP_ATT_DEPARTMENT_ID). Shlyuz kaliti ERP'da bitta tashkilotniki, terminallar
     * esa umumiy: bo'lim belgilanmasa, boshqa tashkilotlar xodimlarining o'tishi ham shu tashkilotga ketib qolardi.
     */
    public function attendanceDepartmentId(): ?int
    {
        $id = (int) config('services.erp_att.attendance_department_id');

        return $id > 0 ? $id : null;
    }

    /**
     * @param  array<string, mixed>  $query
     *
     * @throws ConnectionException
     */
    public function get(string $path, array $query = []): Response
    {
        return $this->request()->get($this->url($path), $query);
    }

    /**
     * @param  array<string, mixed>  $body
     *
     * @throws ConnectionException
     */
    public function post(string $path, array $body): Response
    {
        return $this->request()->post($this->url($path), $body);
    }

    /**
     * @param  array<string, mixed>  $body
     *
     * @throws ConnectionException
     */
    public function put(string $path, array $body): Response
    {
        return $this->request()->put($this->url($path), $body);
    }

    /** ERP xato kodi (Envelope ichida yoki tepada); faqat shu logga yoziladi. */
    public static function errorCode(Response $response): ?string
    {
        $code = $response->json('error.code') ?? $response->json('code');

        return is_scalar($code) ? (string) $code : null;
    }

    /** 429 javobidagi kutish vaqti, soniyada (RateLimit-Reset yoki Retry-After). */
    public static function retryAfterSeconds(Response $response): ?int
    {
        foreach (['Retry-After', 'RateLimit-Reset'] as $header) {
            $value = $response->header($header);

            if (is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        return null;
    }

    private function request(): PendingRequest
    {
        $timeout = max(1, (int) config('services.erp_att.timeout', 15));

        return Http::withToken((string) config('services.erp_att.key'))
            ->acceptJson()
            ->withHeaders(['X-Request-ID' => (string) Str::uuid()])
            ->connectTimeout(min(10, $timeout))
            ->timeout($timeout);
    }

    private function url(string $path): string
    {
        return rtrim((string) config('services.erp_att.url'), '/').'/ext/att/v1/'.ltrim($path, '/');
    }
}
