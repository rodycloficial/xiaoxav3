<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MessageSentEvent implements ShouldBroadcastNow
{
    use Dispatchable, SerializesModels;

    public $userId;
    public $message;
    public $products;
    public $showProducts;
    public $purchaseContext;
    public $clearPurchaseContext;
    public $cartAction;

    public function __construct(
        $userId,
        $message,
        $products = [],
        $showProducts = false,
        $purchaseContext = null,
        $clearPurchaseContext = false,
        $cartAction = null
    ) {
        $this->userId = $userId;
        $this->message = $message;
        $this->products = $products;
        $this->showProducts = $showProducts;
        $this->purchaseContext = $purchaseContext;
        $this->clearPurchaseContext = $clearPurchaseContext;
        $this->cartAction = $cartAction;
    }

    public function broadcastOn()
    {
        return new PrivateChannel('chat.' . $this->userId);
    }

    public function broadcastAs()
    {
        return 'new-message';
    }

    public function broadcastWith()
    {
        return [
            'message' => $this->message,
            'products' => $this->products,
            'mostrar_productos' => $this->showProducts,
            'purchase_context' => $this->purchaseContext,
            'clear_purchase_context' => $this->clearPurchaseContext,
            'cart_action' => $this->cartAction,
            'timestamp' => now()->toDateTimeString(),
        ];
    }
}
