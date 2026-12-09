<?php
function paymongoPaidPayment(array $response, string $checkoutId, int $expectedCents): array {
    $data = $response['data'] ?? [];
    if (($data['id'] ?? '') !== $checkoutId || ($data['type'] ?? '') !== 'checkout_session') {
        throw new RuntimeException('Payment verification is unavailable. Please retry shortly.');
    }
    foreach ($data['attributes']['payments'] ?? [] as $payment) {
        $a = $payment['attributes'] ?? [];
        if (($a['status'] ?? '') === 'paid' && ($a['currency'] ?? '') === 'PHP'
            && (int)($a['amount'] ?? 0) === $expectedCents && $expectedCents > 0
            && !empty($payment['id']) && empty($a['refunds']) && empty($a['disputed'])) {
            return ['id' => $payment['id'], 'method' => 'PayMongo (' . substr($a['source']['type'] ?? 'online', 0, 25) . ')'];
        }
    }
    throw new RuntimeException('PayMongo has not confirmed the expected payment yet. Please retry shortly or contact the front desk.');
}

function paymongoHostedUrl(string $url): string {
    $parts = parse_url($url);
    $host = strtolower($parts['host'] ?? '');
    if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
        || ($host !== 'paymongo.com' && !str_ends_with($host, '.paymongo.com'))) {
        throw new RuntimeException('Secure checkout is unavailable. Please contact the hotel.');
    }
    return $url;
}

function paymongoApiRequest(string $method, string $path, ?array $payload = null): array {
    $ch = curl_init('https://api.paymongo.com/v1/checkout_sessions' . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Basic ' . base64_encode(PAYMONGO_SECRET_KEY . ':')]
    ]);
    if ($method === 'POST') curl_setopt_array($ch, [CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>json_encode($payload, JSON_THROW_ON_ERROR)]);
    $raw = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $response = is_string($raw) ? json_decode($raw, true) : null;
    if (!in_array($status, [200,201], true) || !is_array($response)) throw new RuntimeException('PayMongo checkout is temporarily unavailable. Please contact the hotel if you have already paid; do not pay again.');
    return $response;
}

function paymongoCreateCheckout(array $payload, ?callable $request = null): array {
    $response = ($request ?? 'paymongoApiRequest')('POST', '', $payload);
    if (!preg_match('/^cs_[A-Za-z0-9]+$/', $response['data']['id'] ?? '') || ($response['data']['type'] ?? '') !== 'checkout_session') throw new RuntimeException('PayMongo did not return a valid checkout. Please contact the hotel.');
    paymongoHostedUrl($response['data']['attributes']['checkout_url'] ?? '');
    return $response;
}

function paymongoFetchCheckout(string $checkoutId, ?callable $request = null): array {
    if (!preg_match('/^cs_[A-Za-z0-9]+$/', $checkoutId)) throw new RuntimeException('Payment session not found. Contact the front desk.');
    $response = ($request ?? 'paymongoApiRequest')('GET', '/' . rawurlencode($checkoutId), null);
    if (($response['data']['id'] ?? '') !== $checkoutId || ($response['data']['type'] ?? '') !== 'checkout_session') throw new RuntimeException('Payment session did not match this booking. Contact the hotel.');
    return $response;
}

function paymongoRetrievePaidCheckout(string $checkoutId, int $expectedCents): array {
    $response = paymongoFetchCheckout($checkoutId);
    return paymongoPaidPayment($response, $checkoutId, $expectedCents);
}

function paymongoCheckoutContinuation(array $response, string $checkoutId): ?string {
    $data = $response['data'] ?? [];
    if (($data['id'] ?? '') !== $checkoutId || ($data['type'] ?? '') !== 'checkout_session') throw new RuntimeException('Payment session did not match this booking.');
    $attributes = $data['attributes'] ?? [];
    foreach ($attributes['payments'] ?? [] as $payment) {
        if (($payment['attributes']['status'] ?? '') === 'paid') return null; // Reconcile, never charge twice.
    }
    if (in_array($attributes['payment_intent']['attributes']['status'] ?? '', ['processing','succeeded'], true)) return null;
    if (in_array($attributes['status'] ?? '', ['expired','cancelled','canceled'], true)) throw new RuntimeException('This checkout has expired. Please contact the hotel before paying again.');
    return paymongoHostedUrl($attributes['checkout_url'] ?? '');
}
