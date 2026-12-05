<?php

namespace App\Services\Learner;

use DateTimeInterface;

/** Decide access using only grants the caller has verified against the learner, course and tenant. */
final class SubscriptionCourseAccess
{
    public const ALLOWED = 'allowed';
    public const RENEWAL_REQUIRED = 'subscription_renewal_required';
    public const PAUSED = 'subscription_paused';
    public const NO_GRANT = 'no_grant';

    /**
     * Call only with server-verified periods for this learner, course and space.
     * A pending order is never a paid period. The independent grant must not
     * be inferred from a progress/enrollment record created by a subscription.
     *
     * @param iterable<array{starts: DateTimeInterface, ends: DateTimeInterface,
     *     paid: bool, status: string}> $periods
     */
    public function decide(bool $independentGrant, iterable $periods, DateTimeInterface $now): string
    {
        if ($independentGrant) {
            return self::ALLOWED;
        }

        $everPaid = false;
        $paused = false;
        foreach ($periods as $period) {
            if ($period['paid'] !== true || $period['starts'] >= $period['ends']) {
                continue;
            }
            $everPaid = true;
            if ($now < $period['starts'] || $now >= $period['ends']) {
                continue;
            }
            if (in_array($period['status'], ['active', 'cancel_pending'], true)) {
                return self::ALLOWED;
            }
            $paused = $paused || $period['status'] === 'paused';
        }

        return $paused ? self::PAUSED : ($everPaid ? self::RENEWAL_REQUIRED : self::NO_GRANT);
    }
}
