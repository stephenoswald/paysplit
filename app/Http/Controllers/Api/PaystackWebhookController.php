<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Payments\PaymentGateway;
use App\Http\Controllers\Controller;
use App\Models\OutboxMessage;
use App\Models\ProviderWebhookEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use JsonException;

class PaystackWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $rawBody = $request->getContent();
        $headers = [
            'paystack-signature' => $request->header('Paystack-Signature'),
            'x-paystack-signature' => $request->header('X-Paystack-Signature'),
        ];

        if (! app(PaymentGateway::class)->verifyWebhookSignature($rawBody, $headers)) {
            return response()->json(['message' => 'Invalid webhook signature.'], 401);
        }

        try {
            $payload = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return response()->json(['message' => 'Invalid JSON payload.'], 400);
        }

        if (! is_array($payload) || ! is_string($payload['event'] ?? null)) {
            return response()->json(['message' => 'Malformed webhook payload.'], 400);
        }

        if ($payload['event'] === 'ping') {
            return response()->json(['received' => true, 'event' => 'ping']);
        }

        if (! is_array($payload['data'] ?? null)) {
            return response()->json(['message' => 'Malformed webhook payload.'], 400);
        }

        $data = $payload['data'];
        $eventType = $payload['event'];
        $resourceId = isset($data['id']) ? (string) $data['id'] : null;
        $reference = isset($data['reference']) && is_string($data['reference']) ? $data['reference'] : null;
        $eventKey = $resourceId !== null
            ? hash('sha256', implode('|', ['paystack', $eventType, $resourceId, $reference ?? '']))
            : hash('sha256', $rawBody);

        [$event, $inserted] = DB::transaction(function () use ($eventKey, $eventType, $reference, $resourceId, $rawBody, $data): array {
            $now = now();
            $inserted = DB::table('provider_webhook_events')->insertOrIgnore([
                'provider' => 'paystack',
                'event_key' => $eventKey,
                'event_type' => $eventType,
                'resource_reference' => $reference,
                'resource_id' => $resourceId,
                'payload_hash' => hash('sha256', $rawBody),
                'processing_status' => 'received',
                'received_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $event = ProviderWebhookEvent::query()->where('event_key', $eventKey)->lockForUpdate()->firstOrFail();

            if (! is_array($event->payload)) {
                $event->payload = $this->safePayload($data);
                $event->save();
            }

            if ($inserted === 1 || in_array($event->processing_status, ['received', 'failed'], true)) {
                OutboxMessage::query()->firstOrCreate(
                    ['deduplication_key' => 'paystack-webhook:'.$event->id],
                    [
                        'message_type' => 'paystack_webhook.process',
                        'payload' => ['event_id' => $event->id],
                        'available_at' => $now,
                    ],
                );
            }

            return [$event, $inserted];
        });

        return response()->json([
            'received' => true,
            'duplicate' => $inserted === 0,
            'processing_status' => $event->processing_status,
        ]);
    }

    /**
     * Persist only fields needed for reconciliation and processing.
     * The model encrypts this array at rest. Sender names and payer account
     * numbers are deliberately excluded.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function safePayload(array $data): array
    {
        $safe = array_intersect_key($data, array_flip([
            'id',
            'reference',
            'amount',
            'currency',
            'status',
            'domain',
            'transfer_code',
            'paid_at',
            'created_at',
            'customer_id',
            'customer_code',
            'account_number',
            'account_name',
            'assigned',
            'active',
            'reason',
        ]));

        if (is_array($data['customer'] ?? null)) {
            $safe['customer'] = array_intersect_key(
                $data['customer'],
                array_flip(['id', 'customer_code']),
            );
        }

        if (is_array($data['dedicated_account'] ?? null)) {
            $account = $data['dedicated_account'];
            $safe['dedicated_account'] = array_intersect_key($account, array_flip([
                'id',
                'account_number',
                'account_name',
                'currency',
                'assigned',
                'active',
                'assigned_at',
            ]));

            if (is_array($account['bank'] ?? null)) {
                $safe['dedicated_account']['bank'] = array_intersect_key(
                    $account['bank'],
                    array_flip(['name', 'slug']),
                );
            }

            if (is_array($account['assignment'] ?? null)) {
                $safe['dedicated_account']['assignment'] = array_intersect_key(
                    $account['assignment'],
                    array_flip(['assigned_at']),
                );
            }
        }

        if (is_array($data['bank'] ?? null)) {
            $safe['bank'] = array_intersect_key($data['bank'], array_flip(['name', 'slug']));
        }

        if (is_array($data['assignment'] ?? null)) {
            $safe['assignment'] = array_intersect_key($data['assignment'], array_flip(['assigned_at']));
        }

        if (is_array($data['authorization'] ?? null)) {
            $safe['authorization'] = array_intersect_key(
                $data['authorization'],
                array_flip(['channel', 'receiver_bank_account_number']),
            );
        }

        return $safe;
    }
}
