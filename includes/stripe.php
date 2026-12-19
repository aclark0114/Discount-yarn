<?php
// Minimal Stripe API client over curl, so the store needs no Composer install
// on cPanel. Card data never touches this server: shoppers pay in Stripe's
// Embedded Checkout form on our checkout page (or Stripe's hosted page).

declare(strict_types=1);

// Keys from config with stray spaces, line breaks or quotes from copy and paste removed.
function stripe_key(string $name): string
{
    return trim((string)config('stripe.' . $name, ''), " \t\n\r\0\x0B\"'");
}

// The Stripe Tax Rate id (txr_...) for Connecticut sales tax, or '' when it
// is not configured or Stripe Tax (automatic_tax) is on, which overrides it.
function ct_tax_rate_id(): string
{
    if (config('stripe.automatic_tax')) {
        return '';
    }
    $id = stripe_key('ct_tax_rate');
    return str_starts_with($id, 'txr_') && !str_contains($id, 'CHANGE_ME') ? $id : '';
}

// True when checkout charges sales tax, either way.
function sales_tax_on(): bool
{
    return (bool)config('stripe.automatic_tax') || ct_tax_rate_id() !== '';
}

// Thrown by stripe_request(). httpStatus is 0 when no answer came back (the
// outcome is unknown); stripeCode and stripeType are Stripe's error code and type.
class StripeApiException extends RuntimeException
{
    public int $httpStatus = 0;
    public string $stripeCode = '';
    public string $stripeType = '';
    public string $stripeMessage = '';
}

// $idempotencyKey: a caller's own key (refunds use one saved before the call,
// so a retry or replay can never refund twice). Without it, POSTs get a key
// made from the path and body.
function stripe_request(string $method, string $path, array $params = [], ?string $idempotencyKey = null): array
{
    // Local tests point this at a mock server. Never set on the live site.
    $base = rtrim(getenv('STRIPE_TEST_BASE') ?: 'https://api.stripe.com', '/') . '/v1/';
    $ch = curl_init($base . ltrim($path, '/'));
    $headers = ['Stripe-Version: 2024-06-20'];
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params, '', '&'));
        // Retries of the same request body are safe.
        $headers[] = 'Idempotency-Key: ' . ($idempotencyKey ?? hash('sha256', $path . serialize($params)));
    } elseif ($params) {
        curl_setopt($ch, CURLOPT_URL, $base . ltrim($path, '/') . '?' . http_build_query($params));
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD        => stripe_key('secret_key') . ':',
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        $ex = new StripeApiException('Stripe request failed: ' . $error);
        $ex->stripeMessage = 'No answer from Stripe (' . $error . ').';
        throw $ex;
    }
    $data = json_decode((string)$body, true);
    if ($status >= 400 || !is_array($data)) {
        $msg = $data['error']['message'] ?? ('HTTP ' . $status);
        $param = $data['error']['param'] ?? '';
        $ex = new StripeApiException('Stripe error: ' . stripe_redact_keys((string)$msg) . ($param !== '' ? ' (field: ' . $param . ')' : ''));
        $ex->httpStatus = $status ?: 500;
        $ex->stripeCode = (string)($data['error']['code'] ?? '');
        $ex->stripeType = (string)($data['error']['type'] ?? '');
        $ex->stripeMessage = stripe_redact_keys((string)$msg);
        throw $ex;
    }
    return $data;
}

// Stripe's permission errors quote the (masked) key; keep even that out of
// the page and the database.
function stripe_redact_keys(string $text): string
{
    return (string)preg_replace('/\b(sk|rk|pk)_(live|test)_[A-Za-z0-9*]+/', '[API key]', $text);
}

// True when Stripe refused because a restricted key lacks a permission.
function stripe_is_permission_error(Throwable $ex): bool
{
    if ($ex instanceof StripeApiException && $ex->httpStatus === 403) {
        return true;
    }
    return stripos($ex->getMessage(), 'does not have the required permission') !== false;
}

// Checks the Stripe-Signature header and returns the decoded event, or null.
function stripe_verify_webhook(string $payload, string $sigHeader, string $secret, int $tolerance = 300): ?array
{
    $timestamp = null;
    $signatures = [];
    foreach (explode(',', $sigHeader) as $part) {
        [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
        if ($k === 't') {
            $timestamp = (int)$v;
        } elseif ($k === 'v1') {
            $signatures[] = $v;
        }
    }
    if (!$timestamp || !$signatures || abs(time() - $timestamp) > $tolerance) {
        return null;
    }
    $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
    foreach ($signatures as $sig) {
        if (hash_equals($expected, $sig)) {
            $event = json_decode($payload, true);
            return is_array($event) ? $event : null;
        }
    }
    return null;
}
