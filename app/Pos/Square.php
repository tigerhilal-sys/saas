<?php

namespace App\Pos;

use App\Models\PosConnection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Square بطريقتين: OAuth (تطبيق المنصة المركزي، ومزامنة دورية من Orders API)،
 * أو Access Token يدوي مع Webhooks order.created/updated.
 * المسارات وأسماء الحقول وخوارزمية التوقيع مطابقة لحزمة square الرسمية. لم يُختبر بحساب Square فعلي.
 */
class Square extends Connector implements OAuthConnector
{
    private const SCOPES = 'MERCHANT_PROFILE_READ ORDERS_READ';

    public static function label(): string
    {
        return 'Square';
    }

    public static function notes(): string
    {
        return 'الربط عبر OAuth بعد أن تضبط المنصة تطبيقها لدى Square، أو بمفاتيح حسابك يدويًا مع Webhook. منفَّذ ولم يُختبر على حساب فعلي. توفّر Square في السعودية يحتاج تأكيدًا.';
    }

    public static function auth(): string
    {
        return 'OAuth، أو Access Token من حسابك';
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

    public static function appFields(): array
    {
        return ['client_id' => 'Application ID', 'client_secret' => 'Application Secret'];
    }

    private static function host(bool $sandbox): string
    {
        return $sandbox ? 'https://connect.squareupsandbox.com' : 'https://connect.squareup.com';
    }

    private static function isOAuth(PosConnection $c): bool
    {
        return ($c->settings['auth'] ?? '') === 'oauth';
    }

    public function polls(PosConnection $c): bool
    {
        return self::isOAuth($c);
    }

    private function http(PosConnection $c): PendingRequest
    {
        if (self::isOAuth($c)) {
            $this->refresh($c);
        }
        $token = $c->credentials['access_token'] ?? '';

        return Http::baseUrl(self::host(($c->settings['sandbox'] ?? '') === '1').'/v2')->withToken($token)->acceptJson()->timeout(15);
    }

    public function authorizeUrl(string $state, string $redirectUri): string
    {
        $app = Providers::app('square');

        return self::host($app['mode'] === 'sandbox').'/oauth2/authorize?'.http_build_query([
            'client_id' => $app['client_id'], 'scope' => self::SCOPES, 'session' => 'false',
            'state' => $state, 'redirect_uri' => $redirectUri,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    private function token(bool $sandbox, array $body): array
    {
        $app = Providers::app('square');
        $r = Http::acceptJson()->timeout(15)->post(self::host($sandbox).'/oauth2/token', $body + [
            'client_id' => $app['client_id'] ?? '', 'client_secret' => $app['client_secret'] ?? '',
        ])->throw()->json();
        if (empty($r['access_token'])) {
            throw new PosError('لم يُصدر Square رمز دخول.');
        }

        return $r;
    }

    public function exchange(string $code, string $redirectUri): array
    {
        $sandbox = Providers::app('square')['mode'] === 'sandbox';
        $r = $this->token($sandbox, ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUri]);

        return [
            'credentials' => [
                'access_token' => $r['access_token'], 'refresh_token' => $r['refresh_token'] ?? '',
                'expires_at' => $r['expires_at'] ?? null, 'merchant_id' => $r['merchant_id'] ?? '',
            ],
            'settings' => ['auth' => 'oauth', 'sandbox' => $sandbox ? '1' : ''],
        ];
    }

    /** رمز OAuth ينتهي بعد 30 يومًا؛ يُجدَّد قبل أسبوع من انتهائه. */
    private function refresh(PosConnection $c): void
    {
        $cred = $c->credentials;
        if (empty($cred['refresh_token']) || empty($cred['expires_at']) || Carbon::parse($cred['expires_at'])->gt(now()->addDays(7))) {
            return;
        }
        $r = $this->token(($c->settings['sandbox'] ?? '') === '1', ['grant_type' => 'refresh_token', 'refresh_token' => $cred['refresh_token']]);
        $c->update(['credentials' => array_merge($cred, [
            'access_token' => $r['access_token'], 'refresh_token' => $r['refresh_token'] ?? $cred['refresh_token'],
            'expires_at' => $r['expires_at'] ?? null,
        ])]);
    }

    public function revoke(PosConnection $c): void
    {
        $app = Providers::app('square');
        if (! self::isOAuth($c) || empty($app['client_secret']) || empty($c->credentials['access_token'])) {
            return;
        }
        Http::acceptJson()->timeout(15)->withHeaders(['Authorization' => 'Client '.$app['client_secret']])
            ->post(self::host(($c->settings['sandbox'] ?? '') === '1').'/oauth2/revoke', [
                'client_id' => $app['client_id'], 'access_token' => $c->credentials['access_token'],
            ])->throw();
    }

    public function locations(PosConnection $c): array
    {
        $rows = $this->http($c)->get('/locations')->throw()->json('locations') ?? [];

        return collect($rows)->pluck('name', 'id')->all();
    }

    public function testConnection(PosConnection $c): string
    {
        if (empty($c->settings['location_id'])) {
            throw new PosError('اختر موقع Square المقابل لهذا الفرع أولًا.');
        }
        $r = $this->http($c)->get('/locations/'.rawurlencode($c->settings['location_id']))->throw()->json('location');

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

        return [$this->normalize($this->http($c)->get('/orders/'.rawurlencode($ref['order_id']))->throw()->json('order'))];
    }

    public function poll(PosConnection $c): array
    {
        if (empty($c->settings['location_id'])) {
            throw new PosError('اختر موقع Square المقابل لهذا الفرع أولًا.');
        }
        $since = $c->cursor ?: now('UTC')->subMinutes(10)->format('Y-m-d\TH:i:s\Z');
        $rows = $this->http($c)->post('/orders/search', [
            'location_ids' => [$c->settings['location_id']],
            'limit' => 100,
            'query' => [
                'filter' => ['date_time_filter' => ['updated_at' => ['start_at' => $since]]],
                'sort' => ['sort_field' => 'UPDATED_AT', 'sort_order' => 'ASC'],
            ],
        ])->throw()->json('orders') ?? [];
        $cursor = $since;
        foreach ($rows as $o) {
            $cursor = max($cursor, (string) ($o['updated_at'] ?? $cursor));
        }

        return ['orders' => array_map($this->normalize(...), $rows), 'cursor' => $cursor];
    }

    private function normalize(array $o): NormalizedOrder
    {
        $fulfillment = $o['fulfillments'][0]['state'] ?? null;
        $status = match (true) {
            ($o['state'] ?? '') === 'CANCELED' => 'cancelled',
            $fulfillment === 'PREPARED' => 'ready',
            $fulfillment === 'COMPLETED' => 'delivered',
            $fulfillment === 'RESERVED' => 'preparing',
            default => 'received',
        };

        return new NormalizedOrder(
            externalId: $o['id'],
            number: $o['ticket_name'] ?? $o['reference_id'] ?? null,
            status: $status,
            phone: $o['fulfillments'][0]['pickup_details']['recipient']['phone_number'] ?? null,
        );
    }
}
