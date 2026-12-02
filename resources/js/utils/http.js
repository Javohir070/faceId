function getXsrfToken() {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/** Uzoq jarayonning bitta qadami uchun JSON so‘rov (Inertia sahifani almashtirmaydi). */
export function postJson(url, body) {
    return fetch(url, {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': getXsrfToken(),
        },
        credentials: 'same-origin',
        body: JSON.stringify(body),
    });
}

/** Laravelning 401/419 matni inglizcha, shuning uchun faqat 422 (o‘zbekcha) xabari ko‘rsatiladi. */
export function httpError(status, result) {
    if (status === 401 || status === 419) {
        return 'Sessiya tugagan — sahifani yangilab, qayta kiring.';
    }

    return (status === 422 && result?.message) || `Server xatosi: HTTP ${status}`;
}
