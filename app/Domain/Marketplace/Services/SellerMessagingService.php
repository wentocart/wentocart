<?php

namespace App\Domain\Marketplace\Services;

use App\Domain\Marketplace\Models\SellerMessageThread;
use App\Domain\Marketplace\Models\SellerThreadMessage;
use App\Support\Hooks\HookManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SellerMessagingService
{
    /**
     * @param  list<string>  $attachments
     */
    public function startThread(
        int $sellerId,
        ?int $customerId,
        string $subject,
        string $body,
        string $senderType = 'customer',
        ?int $senderId = null,
        ?int $orderId = null,
        ?int $sellerOrderId = null,
        array $attachments = [],
    ): SellerMessageThread {
        return DB::transaction(function () use (
            $sellerId, $customerId, $subject, $body, $senderType, $senderId, $orderId, $sellerOrderId, $attachments
        ) {
            $thread = SellerMessageThread::query()->create([
                'seller_id' => $sellerId,
                'customer_id' => $customerId,
                'order_id' => $orderId,
                'seller_order_id' => $sellerOrderId,
                'subject' => trim($subject),
                'status' => SellerMessageThread::STATUS_OPEN,
                'last_message_at' => now(),
            ]);

            $msg = SellerThreadMessage::query()->create([
                'thread_id' => $thread->id,
                'sender_type' => $senderType,
                'sender_id' => $senderId ?? $customerId,
                'body' => trim($body),
                'attachments' => $attachments !== [] ? $attachments : null,
                'is_read' => false,
            ]);

            HookManager::fire('marketplace.seller.message_sent', [
                'thread' => $thread->toArray(),
                'message' => $msg->toArray(),
            ]);

            return $thread->fresh(['messages']);
        });
    }

    /**
     * @param  list<string>  $attachments
     */
    public function reply(
        SellerMessageThread $thread,
        string $senderType,
        ?int $senderId,
        string $body,
        array $attachments = [],
    ): SellerThreadMessage {
        if ($thread->status === SellerMessageThread::STATUS_CLOSED) {
            throw ValidationException::withMessages(['thread' => 'This conversation is closed.']);
        }

        return DB::transaction(function () use ($thread, $senderType, $senderId, $body, $attachments) {
            $msg = SellerThreadMessage::query()->create([
                'thread_id' => $thread->id,
                'sender_type' => $senderType,
                'sender_id' => $senderId,
                'body' => trim($body),
                'attachments' => $attachments !== [] ? $attachments : null,
                'is_read' => false,
            ]);

            $thread->forceFill(['last_message_at' => now()])->save();

            HookManager::fire('marketplace.seller.message_sent', [
                'thread' => $thread->toArray(),
                'message' => $msg->toArray(),
            ]);

            return $msg;
        });
    }

    public function escalateDispute(SellerMessageThread $thread, string $reason): SellerMessageThread
    {
        $thread->forceFill([
            'status' => SellerMessageThread::STATUS_DISPUTED,
            'dispute_reason' => trim($reason),
        ])->save();

        HookManager::fire('marketplace.seller.dispute_escalated', [
            'thread' => $thread->toArray(),
        ]);

        return $thread->fresh(['messages']);
    }

    public function closeThread(SellerMessageThread $thread): SellerMessageThread
    {
        $thread->forceFill(['status' => SellerMessageThread::STATUS_CLOSED])->save();

        return $thread->fresh(['messages']);
    }
}
