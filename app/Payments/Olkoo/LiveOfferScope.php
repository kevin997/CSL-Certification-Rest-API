<?php

namespace App\Payments\Olkoo;

use App\Models\Order;
use Illuminate\Support\Facades\DB;

/** An approved receiving account does not by itself authorize collecting for an offer. */
final class LiveOfferScope
{
    public static function allows(Order $order, string $business, string $application): bool
    {
        $approved = array_map('trim', explode(',', (string) config('olkoo-pay-live.approved_offers')));
        if ($approved === ['']) {
            return false;
        }

        $environment = (int) $order->environment_id;
        $source = 'storefront';
        if ($order->type === Order::TYPE_SALES_FORM) {
            $form = DB::table('sales_form_submissions as s')
                ->join('sales_forms as f', 'f.id', '=', 's.sales_form_id')
                ->where('s.id', $order->sales_form_submission_id)
                ->where('s.environment_id', $environment)->where('f.environment_id', $environment)->where('f.status', 'published')
                ->whereNull('f.deleted_at')->value('f.id');
            if ($form === null) {
                return false;
            }
            $source = 'form-'.(int) $form;
        } elseif ($order->type !== Order::TYPE_STOREFRONT) {
            return false;
        }

        // The first-party pilot accepts single-product orders only. Mixed baskets
        // need per-item seller attribution and are not eligible for this rail.
        $items = DB::table('order_items as i')->leftJoin('products as p', 'p.id', '=', 'i.product_id')
            ->where('i.order_id', $order->id)->whereNull('i.deleted_at')->limit(2)
            ->get(['p.id', 'p.environment_id', 'p.status', 'p.deleted_at']);
        if ($items->count() !== 1) {
            return false;
        }
        $item = $items->first();
        if ($item->id === null || (int) $item->environment_id !== $environment
            || $item->status !== 'active' || $item->deleted_at !== null) {
            return false;
        }

        return in_array(implode(':', [$environment, $business, $application, $item->id, $source]), $approved, true);
    }
}
