<?php
declare(strict_types=1);
namespace App\Domain\Reservations;

use App\Models\Hotel;
use App\Services\Finance\GatewayReceiptPostingService;

final class LiveGatewayMerchant
{
    /** Deployment-only secrets. Never serialize this result to HTTP or logs. */
    public function forHotel(Hotel $hotel): array
    {
        $all = json_decode((string) config('online_payments.live_credentials', '{}'), true);
        abort_unless(is_array($all), 503, 'Merchant configuration unavailable.');
        $merchant = app(GatewayReceiptPostingService::class)->merchant($hotel);
        $entry = $all[(string) $hotel->id] ?? null;
        abort_unless($merchant !== null && is_array($entry) && ($entry['merchantId'] ?? null) === $merchant, 503, 'Merchant configuration unavailable.');
        $seen = [];
        foreach ($all as $config) {
            $secret = is_array($config) ? ($config['secretKey'] ?? null) : null;
            abort_unless(is_string($secret) && preg_match('/^sk_live_[A-Za-z0-9_-]+$/D', $secret), 503, 'Invalid live merchant credential configuration.');
            $fingerprint = hash('sha256', $secret);
            abort_if(isset($seen[$fingerprint]), 503, 'Live merchant credential cannot be shared across hotels.');
            $seen[$fingerprint] = true;
        }
        $url = $entry['returnUrl'] ?? null;
        $methods = $entry['methods'] ?? null;
        abort_unless(is_string($url) && filter_var($url, FILTER_VALIDATE_URL) && parse_url($url, PHP_URL_SCHEME) === 'https'
            && parse_url($url, PHP_URL_USER) === null && parse_url($url, PHP_URL_PASS) === null
            && is_array($methods) && array_is_list($methods) && count($methods) > 0
            && count($methods) <= 4 && array_filter($methods, fn ($method) => !is_string($method) || !in_array($method, ['card','gcash','paymaya','qrph'], true)) === [],
            503, 'Invalid merchant checkout configuration.');
        return ['merchantId' => $merchant, 'secretKey' => $entry['secretKey'],
            'fingerprint' => hash('sha256', $entry['secretKey']), 'returnUrl' => $url, 'methods' => array_values(array_unique($methods))];
    }
}
