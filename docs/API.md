# ربط أنظمة الكاشير

أنشئ الاتصال من لوحة المنشأة ← «أنظمة الكاشير». المفتاح أو السر **يظهر مرة واحدة**. الربط متاح في الباقات التي تتضمنه.

## Custom POS API
العنوان: `https://<نطاقك>/api/v1/pos` — الترويسات: `Authorization: Bearer hc_...`، ‏`Content-Type` و`Accept: application/json`.

| الطلب | الوظيفة |
|---|---|
| `GET /ping` | اختبار المفتاح |
| `POST /orders` | إنشاء طلب (201)، وتكرار `external_id` لا ينشئ غيره (200) |
| `GET /orders/{external_id}` | حالة الطلب |
| `POST /orders/{external_id}/status` | `preparing` \| `ready` \| `delivered` \| `cancelled` |

```bash
curl -X POST https://call.example.com/api/v1/pos/orders \
  -H "Authorization: Bearer hc_XXXX" -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"external_id":"A-1001","number":"57","customer":{"phone":"05XXXXXXXX"},"items":[{"name":"قهوة","qty":2}]}'
# {"external_id":"A-1001","number":"57","status":"received","tracking_url":"https://.../t/..."}
```
`external_id` إلزامي (100 حرف). اختياري: `number`, `status` (`received`/`preparing`/`ready`), `customer.phone`, `customer.name`, `items`. الحالة تتقدم ولا ترجع.

الأخطاء: `401` مفتاح خاطئ · `402` اشتراك منتهٍ · `403` اتصال معطل · `422` بيانات ناقصة · `429` أكثر من 300 طلب بالدقيقة.

## Webhook موقّع
أرسل `POST` إلى العنوان الظاهر في اللوحة (`/webhooks/pos/{id}`) مع:
- `X-Hader-Timestamp`: وقت يونكس بالثواني (يُقبل ±5 دقائق)
- `X-Hader-Signature`: ‏`sha256=` + HMAC-SHA256(السر, `timestamp + "." + body`)

```php
$body = json_encode(['id' => '1001', 'number' => '57', 'status' => 'ready']);
$ts = time();
$sig = 'sha256='.hash_hmac('sha256', $ts.'.'.$body, $secret);
```
الرد `202`. الحقول الافتراضية `id`, `number`, `status`, `phone`، ويمكن تغيير مساراتها من اللوحة (مثل `order.ref`). الحمولة المتطابقة تُعالج مرة واحدة. خيار «النداء التلقائي» ينادي عند وصول `ready`.
