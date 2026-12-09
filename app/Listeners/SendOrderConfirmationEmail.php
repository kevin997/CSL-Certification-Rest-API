<?php

namespace App\Listeners;

use App\Events\OrderCompleted;
use App\Mail\OrderConfirmation;
use App\Services\Mail\ForwardTransactionalMail;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendOrderConfirmationEmail implements ShouldQueue
{
    use InteractsWithQueue;

    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */
    public $tries = 3;

    /**
     * Create the event listener.
     */
    public function __construct()
    {
        //
    }

    /**
     * Handle the event.
     */
    public function handle(OrderCompleted $event): void
    {
        try {
            // Load the order with its items and product relationships to prevent null reference errors
            $order = $event->order->load(['items.product']);
            
            $forward = app(ForwardTransactionalMail::class);
            if ($forward->routesOrder($order)) {
                $forward->stageOrder($order);

                return;
            }

            Mail::to($order->billing_email)->send(new OrderConfirmation($order));
            Log::info('Order confirmation email queued', ['order_id' => $order->id]);
        } catch (\Exception $e) {
            Log::error('Order confirmation email staging failed', ['order_id' => $event->order->id, 'type' => $e::class]);
            
            // Rethrow the exception to trigger a retry if needed
            throw new \RuntimeException('Order confirmation email staging failed.');
        }
    }

    /**
     * Handle a job failure.
     */
    public function failed(OrderCompleted $event, \Throwable $exception): void
    {
        Log::error('Order confirmation email staging exhausted retries', ['order_id' => $event->order->id, 'type' => $exception::class]);
    }
}
