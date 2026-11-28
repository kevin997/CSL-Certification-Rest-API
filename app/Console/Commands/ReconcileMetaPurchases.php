<?php

namespace App\Console\Commands;

use App\Models\MarketingConsent;
use App\Models\Order;
use App\Models\SalesFormSubmission;
use App\Models\Transaction;
use App\Services\MetaConversionsService;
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
        $cutover = DB::table('meta_purchase_recovery_state')->where('id', 1)->value('started_at');
        $since = max((string) $cutover, now()->subHours(47)->toDateTimeString());
        $orders = Order::withoutGlobalScopes()->where('total_amount', '>', 0)
            ->whereHas('transactions', fn ($query) => $query->withoutGlobalScopes()
                ->where('status', Transaction::STATUS_COMPLETED)->where('total_amount', '>', 0)
                ->where('paid_at', '>=', now()->subHours(47)))
            ->where(function ($query) use ($since) {
                $query->whereHas('transactions', fn ($paid) => $paid->withoutGlobalScopes()
                    ->where('status', Transaction::STATUS_COMPLETED)->where('total_amount', '>', 0)
                    ->where('paid_at', '>=', $since))
                    ->orWhereExists(fn ($pending) => $pending->selectRaw('1')->from('meta_purchase_deliveries')
                        ->whereColumn('order_id', 'orders.id')->whereNull('delivered_at'));
            })
            ->where(function ($destinations) use ($pixels, $formPixels, $meta) {
                $destinations->where(function ($legacy) use ($pixels) {
                    $legacy->whereNull('sales_form_submission_id')->where('type', '!=', Order::TYPE_SALES_FORM);
                    $this->whereUndelivered($legacy, $pixels);
                });

                if ($formPixels !== []) {
                    $destinations->orWhere(function ($forms) use ($formPixels, $meta) {
                        $forms->whereNotNull('sales_form_submission_id')
                            ->whereHas('salesFormSubmission', function ($submission) use ($meta) {
                                $submission->withoutGlobalScopes()
                                    ->whereColumn('sales_form_submissions.environment_id', 'orders.environment_id')
                                    ->whereColumn('sales_form_submissions.user_id', 'orders.user_id')
                                    ->where('sales_form_submissions.status', '!=', SalesFormSubmission::STATUS_CANCELLED)
                                    ->whereHas('environment', fn ($environment) => $environment
                                        ->whereNotNull('domain_verified_at')->whereIn('primary_domain', $meta->attributionHosts()))
                                    ->whereHas('marketingConsents', fn ($consent) => $consent->withoutGlobalScopes()
                                        ->where('marketing_consents.id', function ($latest) {
                                            $latest->from('marketing_consents as recent_consent')->select('recent_consent.id')
                                                ->whereColumn('recent_consent.sales_form_submission_id', 'sales_form_submissions.id')
                                                ->whereColumn('recent_consent.environment_id', 'sales_form_submissions.environment_id')
                                                ->where('recent_consent.channel', MetaConversionsService::ADS_CONSENT_CHANNEL)
                                                ->latest('recent_consent.created_at')->latest('recent_consent.id')->limit(1);
                                        })
                                        ->where('status', MarketingConsent::STATUS_GRANTED)->where('source', 'sales_form')
                                        ->where('terms_version', MetaConversionsService::ADS_CONSENT_VERSION));
                            })->whereHas('transactions', fn ($payment) => $payment->withoutGlobalScopes()
                            ->whereColumn('transactions.environment_id', 'orders.environment_id')
                            ->where('status', Transaction::STATUS_COMPLETED)->where('total_amount', '>', 0)
                            ->where('paid_at', '>=', now()->subHours(47))->whereNotNull('verified_at')
                            ->whereColumn('transactions.currency', 'orders.currency')
                            ->whereColumn('transactions.amount', 'orders.total_amount'));
                        $this->whereUndelivered($forms, $formPixels);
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

    private function whereUndelivered($orders, array $pixels): void
    {
        $orders->where(function ($query) use ($pixels) {
            foreach ($pixels as $pixel) {
                $query->orWhereNotExists(fn ($delivered) => $delivered->selectRaw('1')->from('meta_purchase_deliveries')
                    ->whereColumn('order_id', 'orders.id')->where('pixel_id', $pixel)
                    ->where(fn ($settled) => $settled->whereNotNull('delivered_at')
                        ->orWhere('available_at', '>', now())->orWhere('attempts', '>=', 20)));
            }
        });
    }
}
