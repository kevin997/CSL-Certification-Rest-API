<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\SalesFormSubmission;
use App\Models\Transaction;
use App\Services\MetaConversionsService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileMetaPurchases extends Command
{
    protected $signature = 'meta:reconcile-purchases {--limit=50 : Maximum orders per run}';

    protected $description = 'Retry pending Meta purchases and recover confirmed payments missed since rollout';

    public function handle(MetaConversionsService $meta): int
    {
        $pixels = $meta->pixelIds();
        if ($pixels === [] || ! config('services.meta_conversions.access_token')) {
            $this->warn('Meta Purchase reporting is not configured.');

            return self::FAILURE;
        }
        $formPixels = $meta->attributionPixelIds();
        $partnerPixel = $meta->bootcampsPartnerPixel();
        $recovery = DB::table('meta_purchase_recovery_state')->where('id', 1)->first();
        $cutover = $recovery?->started_at;
        $subscribeStartedAt = $recovery?->subscribe_started_at ?? null;
        $since = max((string) $cutover, now()->subHours(47)->toDateTimeString());
        $orders = Order::withoutGlobalScopes()->where('total_amount', '>', 0)
            ->whereHas('transactions', fn ($query) => $query->withoutGlobalScopes()
                ->where('status', Transaction::STATUS_COMPLETED)->where('total_amount', '>', 0)
                ->where('paid_at', '>=', now()->subHours(47)))
            ->where(function ($query) use ($since, $subscribeStartedAt) {
                $query->whereHas('transactions', fn ($paid) => $paid->withoutGlobalScopes()
                    ->where('status', Transaction::STATUS_COMPLETED)->where('total_amount', '>', 0)
                    ->where('paid_at', '>=', $since))
                    ->orWhereExists(fn ($pending) => $pending->selectRaw('1')->from('meta_purchase_deliveries')
                        ->whereColumn('order_id', 'orders.id')->whereNull('delivered_at'));
                if ($subscribeStartedAt) {
                    $query->orWhereExists(fn ($pending) => $pending->selectRaw('1')->from('meta_subscribe_deliveries')
                        ->whereColumn('order_id', 'orders.id')->whereNull('delivered_at'));
                }
            })
            ->where(function ($destinations) use ($pixels, $formPixels, $meta, $partnerPixel, $subscribeStartedAt) {
                $destinations->where(function ($legacy) use ($pixels) {
                    $legacy->whereNull('sales_form_submission_id')->where('type', '!=', Order::TYPE_SALES_FORM);
                    $this->whereUndelivered($legacy, $pixels);
                });

                // Retry an already claimed partner event even when both existing
                // destinations succeeded. This is not a historical import.
                if ($partnerPixel !== null) {
                    $destinations->orWhere(function ($partner) use ($partnerPixel) {
                        $partner->whereNotNull('sales_form_submission_id')
                            ->whereExists(fn ($pending) => $pending->selectRaw('1')->from('meta_purchase_deliveries')
                                ->whereColumn('order_id', 'orders.id')->where('pixel_id', $partnerPixel)
                                ->whereNull('delivered_at')->where('available_at', '<=', now())
                                ->where('attempts', '<', 20));
                    });
                }

                if ($partnerPixel !== null && $subscribeStartedAt) {
                    $destinations->orWhere(function ($partner) use ($partnerPixel) {
                        $partner->whereNotNull('sales_form_submission_id')
                            ->whereExists(fn ($pending) => $pending->selectRaw('1')->from('meta_subscribe_deliveries')
                                ->whereColumn('order_id', 'orders.id')->where('pixel_id', $partnerPixel)
                                ->whereNull('delivered_at')->where('available_at', '<=', now())
                                ->where('attempts', '<', 20));
                    });
                }

                if ($formPixels !== []) {
                    $destinations->orWhere(function ($forms) use ($formPixels, $meta, $partnerPixel) {
                        $forms->whereNotNull('sales_form_submission_id')
                            ->whereHas('salesFormSubmission', function ($submission) use ($meta) {
                                $submission->withoutGlobalScopes()
                                    ->whereColumn('sales_form_submissions.environment_id', 'orders.environment_id')
                                    ->whereColumn('sales_form_submissions.user_id', 'orders.user_id')
                                    ->where('sales_form_submissions.status', '!=', SalesFormSubmission::STATUS_CANCELLED)
                                    ->whereHas('environment', fn ($environment) => $environment
                                        ->whereNotNull('domain_verified_at')->whereIn('primary_domain', $meta->attributionHosts()));
                            })->whereHas('transactions', fn ($payment) => $payment->withoutGlobalScopes()
                            ->whereColumn('transactions.environment_id', 'orders.environment_id')
                            ->where('status', Transaction::STATUS_COMPLETED)->where('total_amount', '>', 0)
                            ->where('paid_at', '>=', now()->subHours(47))->whereNotNull('verified_at')
                            ->whereColumn('transactions.currency', 'orders.currency')
                            ->whereColumn('transactions.amount', 'orders.total_amount'));
                        $this->whereUndelivered($forms, $formPixels, $partnerPixel);
                    });
                }
            })
            ->orderBy('id')->limit(max(1, min(200, (int) $this->option('limit'))))->get();

        $started = microtime(true);
        $processed = 0;
        foreach ($orders as $order) {
            if (microtime(true) - $started > 45) {
                break;
            }
            try {
                $meta->purchase($order);
            } catch (\Throwable) {
                // The delivery ledger records a safe status and schedules retry.
            }
            $processed++;
        }
        $this->info("Reconciled {$processed} confirmed paid orders.");

        return self::SUCCESS;
    }

    private function whereUndelivered($orders, array $pixels, ?string $subscribePartner = null): void
    {
        $orders->where(function ($query) use ($pixels, $subscribePartner) {
            $subscribeStartedAt = (DB::table('meta_purchase_recovery_state')->where('id', 1)->first()?->subscribe_started_at ?? null);
            foreach (['Purchase', 'Subscribe'] as $eventName) {
                foreach ($eventName === 'Subscribe' && $subscribePartner ? [...$pixels, $subscribePartner] : $pixels as $pixel) {
                    if ($eventName === 'Subscribe' && ! $subscribeStartedAt) {
                        continue;
                    }
                    $query->orWhere(function ($event) use ($pixel, $eventName, $subscribeStartedAt, $subscribePartner) {
                        if ($eventName === 'Subscribe') {
                            $event->whereHas('transactions', fn ($payment) => $payment->withoutGlobalScopes()
                                ->where('status', Transaction::STATUS_COMPLETED)->where('total_amount', '>', 0)
                                ->where('paid_at', '>=', $subscribeStartedAt));
                        }
                        if ($pixel === $subscribePartner) {
                            $partnerStart = Carbon::parse(config('services.meta_conversions.bootcamps_partner_start_at'));
                            $event->where('orders.environment_id', config('services.meta_conversions.bootcamps_partner_environment_id', 15))
                                ->whereHas('salesFormSubmission', fn ($submission) => $submission->withoutGlobalScopes()
                                    ->where('created_at', '>=', $partnerStart)
                                    ->whereHas('environment', fn ($environment) => $environment
                                        ->whereNotNull('domain_verified_at')->where('primary_domain', 'bootcamps.csl-brands.com')))
                                ->whereHas('transactions', fn ($payment) => $payment->withoutGlobalScopes()
                                    ->where('status', Transaction::STATUS_COMPLETED)->where('total_amount', '>', 0)
                                    ->where('paid_at', '>=', $partnerStart));
                        }
                        $table = $eventName === 'Subscribe' ? 'meta_subscribe_deliveries' : 'meta_purchase_deliveries';
                        $event->whereNotExists(fn ($delivered) => $delivered->selectRaw('1')->from($table)
                            ->whereColumn('order_id', 'orders.id')->where('pixel_id', $pixel)
                            ->where(fn ($settled) => $settled->whereNotNull('delivered_at')
                                ->orWhere('available_at', '>', now())->orWhere('attempts', '>=', 20)));
                    });
                }
            }
        });
    }
}
