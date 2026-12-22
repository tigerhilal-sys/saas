<?php

namespace App\Pos;

use App\Models\PosConnection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Square: Webhooks order.created/updated ثم جلب الطلب من Orders API.
 * خوارزمية التوقيع مطابقة لحزمة square/square الرسمية (WebhooksHelper). لم يُختبر بحساب Square فعلي.
 */
class Square extends Connector
{
    public static function label(): string
    {
        return 'Square';
    }

    public static function notes(): string
    {
        return 'يحتاج حساب Square Developer: Access Token وSignature Key واشتراك Webhook. منفَّذ ولم يُختبر على حساب فعلي. توفّر Square في السعودية يحتاج تأكيدًا.';
    }

    public static function fields(): array
    {
        return [
            'access_token' => ['label' => 'Access Token', 'type' => 'password', 'required' => true],
            'signature_key' => ['label' => 'Webhook Signature Key', 'type' => 'password', 'required' => true],
            'location_id' => ['label' => 'Location ID (الفرع في Square)', 'required' => true],
            'sandbox' => ['label' => 'Sandbox (اكتب 1)'],
        ];
    }

    private function http(PosConnection $c): PendingRequest
    {
        $base = ($c->settings['sandbox'] ?? '') === '1' ? 'https://connect.squareupsandbox.com' : 'https://connect.squareup.com';

        return Http::baseUrl($base.'/v2')->withToken($c->credentials['access_token'] ?? '')->acceptJson()->timeout(15);
    }

    public function testConnection(PosConnection $c): string
    {
        $r = $this->http($c)->get('/locations/'.rawurlencode($c->settings['location_id'] ?? ''))->throw()->json('location');

        return 'متصل بموقع: '.($r['name'] ?? '');
    }

    public function verify(Request $request, PosConnection $c): bool
    {
        $key = $c->credentials['signature_key'] ?? '';
        $expected = base64_encode(hash_hmac('sha256', route('webhooks.pos', $c->public_id).$request->getContent(), $key, true));

        return $key !== '' && hash_equals($expected, (string) $request->header('x-square-hmacsha256-signature'));
    }

    public function dedupeKey(Request $request): string
    {
        return (string) ($request->input('event_id') ?: parent::dedupeKey($request));
    }

    public function parse(array $payload, PosConnection $c): array
    {
        $type = $payload['type'] ?? '';
        $ref = $payload['data']['object'][str_replace('.', '_', $type)] ?? null;
        if (! $ref || ($ref['location_id'] ?? null) !== ($c->settings['location_id'] ?? null)) {
            return [];
        }
        $o = $this->http($c)->get('/orders/'.rawurlencode($ref['order_id']))->throw()->json('order');
        $fulfillment = $o['fulfillments'][0]['state'] ?? null;
        $status = match (true) {
            ($o['state'] ?? '') === 'CANCELED' => 'cancelled',
            $fulfillment === 'PREPARED' => 'ready',
            $fulfillment === 'COMPLETED' => 'delivered',
            $fulfillment === 'RESERVED' => 'preparing',
            default => 'received',
        };

        return [new NormalizedOrder(
            externalId: $o['id'],
            number: $o['ticket_name'] ?? $o['reference_id'] ?? null,
            status: $status,
            phone: $o['fulfillments'][0]['pickup_details']['recipient']['phone_number'] ?? null,
        )];
    }
}
