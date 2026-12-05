<?php

namespace App\Models;

use App\Support\Tenancy\TenantUrl;
use App\Traits\BelongsToEnvironment;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Order extends Model
{
    use BelongsToEnvironment, HasFactory, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'user_id',
        'environment_id',
        'order_number',
        'status', // pending, processing, completed, failed, cancelled, refunded
        'type',
        'total_amount',
        'currency',
        'payment_method',
        'payment_id',
        'billing_name',
        'billing_email',
        'billing_address',
        'billing_city',
        'billing_state',
        'billing_zip',
        'billing_country',
        'notes',
        'referral_id',
        'sales_form_submission_id',
    ];

    /**
     * Order statuses
     */
    const STATUS_PENDING = 'pending';

    const STATUS_PROCESSING = 'processing';

    const STATUS_COMPLETED = 'completed';

    const STATUS_FAILED = 'failed';

    /** Another attempt for the same cart was paid; this attempt was voided. */
    const STATUS_CANCELLED = 'cancelled';

    const STATUS_REFUNDED = 'refunded';

    const STATUS_PARTIALLY_REFUNDED = 'partially_refunded';

    const TYPE_STOREFRONT = 'storefront';

    const TYPE_SUBSCRIPTION_PRODUCT = 'subscription_product';

    const TYPE_ENROLLMENT_CODE = 'enrollment_code';

    const TYPE_SALES_FORM = 'sales_form';

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_amount' => 'float',
        ];
    }

    /**
     * Get the user who placed the order.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Get the items in this order.
     */
    public function hasSubscriptionTier(): bool
    {
        return $this->type === self::TYPE_SUBSCRIPTION_PRODUCT
            && $this->items()->whereNotNull('course_product_plan_id')->exists();
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * Alias for items() to maintain compatibility with existing code.
     */
    public function orderItems(): HasMany
    {
        return $this->items();
    }

    /**
     * Get the referral associated with this order.
     */
    public function referral(): BelongsTo
    {
        return $this->belongsTo(Referral::class);
    }

    /**
     * Get the sales form submission that generated this order (if any).
     */
    public function salesFormSubmission(): BelongsTo
    {
        return $this->belongsTo(SalesFormSubmission::class);
    }

    /**
     * Get the continue payment URL for the order.
     */
    public function getContinuePaymentUrlAttribute()
    {
        if ($this->status === 'pending' && $this->environment) {
            return TenantUrl::to($this->environment, '/checkout/continue-payment/'.$this->id);
        }

        return null;
    }

    /**
     * Get the transaction associated with this order
     */
    public function transaction(): HasOne
    {
        return $this->hasOne(Transaction::class);
    }

    /**
     * Get all transactions associated with this order
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * Get the instructor commission associated with this order.
     */
    public function instructorCommission(): HasOne
    {
        return $this->hasOne(InstructorCommission::class);
    }
}
