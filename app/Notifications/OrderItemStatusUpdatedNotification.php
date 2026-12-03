<?php

namespace App\Notifications;

use App\Models\OrderItem;

/**
 * Notice sent to the buyer when a seller updates the fulfillment status of one
 * of their order's line items: an in-app row and, by the person's preferences,
 * an e-mail (every EmallNotification is both, and queued; EA-4 corrected the
 * old "database only" comment).
 */
class OrderItemStatusUpdatedNotification extends EmallNotification
{
    public function __construct(public OrderItem $orderItem) {}

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        $productName = $this->orderItem->displayName();
        $status = $this->orderItem->status->value;

        return [
            'type' => 'order_item_status_updated',
            'title' => 'Order update',
            'message' => "\"{$productName}\" from your order {$this->orderItem->order->reference()} is now {$status}.",
            'order_id' => $this->orderItem->order_id,
            'order_item_id' => $this->orderItem->id,
            'status' => $status,
            'url' => route('orders.show', $this->orderItem->order_id),
        ];
    }
}
