<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CourseProductPlan extends Model
{
    protected $fillable = ['name', 'description', 'features', 'price', 'currency', 'interval', 'interval_count', 'active', 'recommended'];

    protected $hidden = ['created_at', 'updated_at', 'product_id'];

    protected $casts = ['features' => 'array', 'price' => 'decimal:2', 'interval_count' => 'integer', 'active' => 'boolean', 'recommended' => 'boolean'];

    /** A trusted quote is derived from persisted values, not browser-submitted totals. */
    public function termsSnapshot(): array
    {
        return ['version' => 1, 'product_id' => (int) $this->product_id, 'plan_id' => (int) $this->id, 'name' => $this->name,
            'price' => $this->price, 'currency' => $this->currency, 'interval' => $this->interval, 'interval_count' => $this->interval_count];
    }
}
