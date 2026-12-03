<?php

namespace App\Models;

use App\Support\TenantDomainRegistry;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;

/**
 * @OA\Schema(
 *     schema="Environment",
 *     title="Environment",
 *     description="Environment model",
 *
 *     @OA\Property(property="id", type="integer", format="int64", example=1),
 *     @OA\Property(property="name", type="string", example="Acme Corp Training"),
 *     @OA\Property(property="primary_domain", type="string", example="training.acmecorp.com"),
 *     @OA\Property(property="additional_domains", type="string", nullable=true, example="learn.acmecorp.com,edu.acmecorp.com"),
 *     @OA\Property(property="theme_color", type="string", example="#4F46E5"),
 *     @OA\Property(property="logo_url", type="string", nullable=true, example="https://acmecorp.com/logo.png"),
 *     @OA\Property(property="favicon_url", type="string", nullable=true, example="https://acmecorp.com/favicon.ico"),
 *     @OA\Property(property="is_active", type="boolean", example=true),
 *     @OA\Property(property="owner_id", type="integer", format="int64", example=1),
 *     @OA\Property(property="description", type="string", nullable=true, example="Corporate training environment for Acme Corp employees"),
 *     @OA\Property(property="created_at", type="string", format="date-time"),
 *     @OA\Property(property="updated_at", type="string", format="date-time"),
 *     @OA\Property(property="deleted_at", type="string", format="date-time", nullable=true)
 * )
 */
class Environment extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'primary_domain',
        'additional_domains',
        'theme_color',
        'logo_url',
        'favicon_url',
        'is_active',
        'domain_verified_at',
        'is_demo',
        'allow_public_signup',
        'is_centralized_payment_provider',
        'owner_id',
        'description',
        'country_code', // default CM
        'state_code', // default null
        'organization_type',
        'niche',
        'payment_settings',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'additional_domains' => 'array',
        'is_active' => 'boolean',
        'domain_verified_at' => 'datetime',
        'is_demo' => 'boolean',
        'allow_public_signup' => 'boolean',
        'is_centralized_payment_provider' => 'boolean',
        'payment_settings' => 'array',
    ];

    /** Cache TTL in seconds for domain → environment lookups. */
    private const DOMAIN_CACHE_TTL = 300;

    /**
     * Cache invalidation: clear every domain cache key this environment owns.
     */
    protected static function boot(): void
    {
        parent::boot();

        $clearDomainCaches = function (Environment $env): void {
            foreach ($env->getAllDomains() as $domain) {
                Cache::forget('env_by_domain:'.strtolower((string) $domain));
            }
        };

        static::saved(function (Environment $env) use ($clearDomainCaches): void {
            $clearDomainCaches($env);

            if ($env->wasRecentlyCreated || $env->wasChanged([
                'primary_domain', 'additional_domains', 'is_active', 'deleted_at',
            ])) {
                // A browser preflight uses a separate allowlist cache. Flush only
                // after commit so other workers cannot repopulate it with old rows.
                $env->getConnection()->afterCommit(TenantDomainRegistry::forgetAllowedHosts(...));
            }

            // Also clear any previously registered domains that may have changed.
            if ($env->isDirty('primary_domain') && $env->getOriginal('primary_domain')) {
                Cache::forget('env_by_domain:'.strtolower((string) $env->getOriginal('primary_domain')));
            }

            if ($env->isDirty('additional_domains')) {
                $old = $env->getOriginal('additional_domains') ?? [];
                if (is_string($old)) {
                    $old = json_decode($old, true) ?? [];
                }
                foreach ((array) $old as $domain) {
                    Cache::forget('env_by_domain:'.strtolower((string) $domain));
                }
            }
        });

        static::deleted(function (Environment $env) use ($clearDomainCaches): void {
            $clearDomainCaches($env);
            $env->getConnection()->afterCommit(TenantDomainRegistry::forgetAllowedHosts(...));
        });
    }

    /**
     * Resolve an active environment by any of its registered domains.
     *
     * The is_active predicate wraps the whole domain disjunction. The previous
     * query evaluated as (primary_domain = d) OR (additional ⊇ d AND active),
     * so an inactive environment still matched on its primary domain.
     */
    public static function findActiveByDomain(string $domain): ?self
    {
        $domain = strtolower(trim($domain));

        if ($domain === '') {
            return null;
        }

        return Cache::remember("env_by_domain:{$domain}", self::DOMAIN_CACHE_TTL, function () use ($domain): ?self {
            return static::where('is_active', true)
                ->where(function ($query) use ($domain) {
                    $query->whereRaw('LOWER(primary_domain) = ?', [$domain])
                        ->orWhereJsonContains('additional_domains', $domain);
                })
                ->first();
        });
    }

    /**
     * @deprecated Kept for existing callers; delegates to findActiveByDomain().
     */
    public static function findByDomain(string $domain): ?self
    {
        return static::findActiveByDomain($domain);
    }

    public static function findActive(int $id): ?self
    {
        return static::where('id', $id)->where('is_active', true)->first();
    }

    /**
     * Whether the environment's own domain has been confirmed reachable. Links
     * go to the shared host until then (see App\Support\Tenancy\TenantUrl).
     */
    public function isDomainLive(): bool
    {
        return $this->domain_verified_at !== null;
    }

    /**
     * Resolve an environment from the identifier the storefront carries in its
     * `{domain}` URL segment: a numeric id, a primary domain, or one of the
     * additional domains.
     *
     * Unlike findByDomain() this is not cached and does not filter on
     * is_active, because the storefront routes rely on it to resolve
     * environments that are still being set up.
     */
    public static function resolveByIdentifier(string $identifier): ?self
    {
        if (is_numeric($identifier)) {
            return static::find($identifier);
        }

        $domain = strtolower(trim($identifier));

        // No subdomain clause: environments has primary_domain and
        // additional_domains, and never had a subdomain column. The clause this
        // replaces raised SQLSTATE[42S22] on every non-numeric identifier, so
        // /api/storefront/{domain}/... has been returning 500 since at least
        // 2026-08-10 while numeric ids worked.
        return static::whereRaw('LOWER(primary_domain) = ?', [$domain])
            ->orWhere(function ($query) use ($domain) {
                $query->whereNotNull('additional_domains')
                    ->whereJsonContains('additional_domains', $domain);
            })
            ->first();
    }

    /**
     * Get the owner of the environment.
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * Get the users associated with this environment.
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->withPivot('role', 'permissions')
            ->withTimestamps();
    }

    /**
     * Get all domains (primary and additional) for this environment.
     *
     * @return array<string>
     */
    public function getAllDomains(): array
    {
        $domains = [$this->primary_domain];

        if (! empty($this->additional_domains)) {
            $domains = array_merge($domains, $this->additional_domains);
        }

        return $domains;
    }

    /**
     * Check if a domain belongs to this environment.
     */
    public function hasDomain(string $domain): bool
    {
        return in_array($domain, $this->getAllDomains());
    }

    /**
     * Get the templates in this environment.
     */
    public function templates(): HasMany
    {
        return $this->hasMany(Template::class);
    }

    /**
     * Get the courses in this environment.
     */
    public function courses(): HasMany
    {
        return $this->hasMany(Course::class);
    }

    /**
     * Get the products in this environment.
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * Get the teams in this environment.
     */
    public function teams(): HasMany
    {
        return $this->hasMany(Team::class);
    }

    /**
     * Get the orders in this environment.
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Get the issued certificates in this environment.
     */
    public function issuedCertificates(): HasMany
    {
        return $this->hasMany(IssuedCertificate::class);
    }

    /**
     * Get the brandings in this environment.
     */
    public function brandings(): HasMany
    {
        return $this->hasMany(Branding::class, 'environment_id');
    }

    /**
     * Get the active branding for this environment.
     */
    public function branding(): HasOne
    {
        return $this->hasOne(Branding::class, 'environment_id')->where('is_active', 1)->latest();
    }

    /**
     * Get the active subscription for this environment.
     */
    public function subscription(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * Get the current environment licence (KURSA licensing, doc §11).
     * Exactly one per environment; Free Forever is a valid licence (§4.1).
     */
    public function licence(): HasOne
    {
        return $this->hasOne(EnvironmentLicence::class);
    }

    /**
     * Check if the environment has an active subscription.
     */
    public function hasActiveSubscription(): bool
    {
        return $this->subscription()->where('status', 'active')
            ->where(function ($query) {
                $query->whereNull('ends_at')
                    ->orWhere('ends_at', '>', now());
            })->exists();
    }

    /**
     * Get the environment type based on the plan.
     */
    public function getEnvironmentType(): string
    {
        $activeSubscription = $this->subscription()
            ->where('status', 'active')
            ->whereHas('plan')
            ->first();

        if (! $activeSubscription) {
            return 'free';
        }

        return $activeSubscription->plan->type ?? 'free';
    }

    /**
     * Check if the environment is a demo environment.
     */
    public function isDemoEnvironment(): bool
    {
        return $this->is_demo === true;
    }

    /**
     * Get the payment configuration for this environment.
     */
    public function paymentConfig(): HasOne
    {
        return $this->hasOne(EnvironmentPaymentConfig::class);
    }

    /**
     * Get the instructor commissions for this environment.
     */
    public function instructorCommissions(): HasMany
    {
        return $this->hasMany(InstructorCommission::class);
    }

    /**
     * Get the withdrawal requests for this environment.
     */
    public function withdrawalRequests(): HasMany
    {
        return $this->hasMany(WithdrawalRequest::class);
    }

    /**
     * Get the live session settings for this environment.
     */
    public function liveSettings(): HasOne
    {
        return $this->hasOne(EnvironmentLiveSettings::class);
    }

    /**
     * Get the live sessions for this environment.
     */
    public function liveSessions(): HasMany
    {
        return $this->hasMany(LiveSession::class);
    }
}
