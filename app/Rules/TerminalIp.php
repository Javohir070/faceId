<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Terminal turishi mumkin bo‘lmagan manzillar: serverning o‘zi (127.x), link-local (169.254.x), 0.x, multicast va zaxira
 * (224 dan yuqori). API orqali qurilma qo‘shish serverni shu manzillarga so‘rov yuborishga majburlamasin. Ichki tarmoq
 * (10.x, 172.16.x, 192.168.x) ruxsat etiladi: terminallar o‘sha yerda. Shakli (`ipv4`) alohida tekshiriladi.
 */
class TerminalIp implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return;
        }

        [$birinchi, $ikkinchi] = array_map('intval', explode('.', $value));

        if (in_array($birinchi, [0, 127], true) || $birinchi >= 224 || ($birinchi === 169 && $ikkinchi === 254)) {
            $fail('Bu IP manzil terminal uchun yaroqsiz.');
        }
    }
}
