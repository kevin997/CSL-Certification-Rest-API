<?php

namespace Tests\Feature\Api;

use App\Models\Environment;
use App\Models\EnvironmentUser;
use App\Models\SalesForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SalesFormCompletionAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private function form(string $slug, User $owner): SalesForm
    {
        $space = Environment::factory()->create([
            'primary_domain' => $slug.'.example.test',
            'domain_verified_at' => now(),
            'owner_id' => $owner->id,
        ]);

        return SalesForm::withoutGlobalScopes()->create([
            'environment_id' => $space->id, 'created_by' => $owner->id,
            'title' => 'A sales form', 'slug' => $slug,
        ]);
    }

    private function report(SalesForm $form, SalesForm $host, string $query = 'from=2026-12-01&through=2026-12-02')
    {
        return $this->getJson("/api/sales-forms/{$form->id}/analytics/completion?{$query}", [
            'X-Frontend-Domain' => $host->slug.'.example.test',
        ]);
    }

    private function submission(SalesForm $form, string $date, string $status, ?int $environmentId = null): void
    {
        DB::table('sales_form_submissions')->insert([
            'sales_form_id' => $form->id,
            'environment_id' => $environmentId ?? $form->environment_id,
            'access_code' => fake()->unique()->bothify('????????'),
            'answers' => '{}',
            'email' => 'private@example.test',
            'status' => $status,
            'created_at' => $date,
            'updated_at' => $date,
        ]);
    }

    public function test_date_counts_cover_both_days_without_exposing_submissions(): void
    {
        $owner = User::factory()->create();
        $form = $this->form('paid-training', $owner);
        $foreign = $this->form('free-training', User::factory()->create());
        $this->submission($form, '2026-11-30 23:59:59', 'pending');
        $this->submission($form, '2026-12-01 00:00:00', 'pending');
        $this->submission($form, '2026-12-02 15:00:00', 'completed');
        $this->submission($form, '2026-12-02 23:59:59', 'cancelled');
        $this->submission($form, '2026-12-03 00:00:00', 'completed');
        $this->submission($form, '2026-12-02 15:00:00', 'pending', $foreign->environment_id);
        $this->submission($foreign, '2026-12-01 15:00:00', 'completed');

        Sanctum::actingAs($owner);
        $report = $this->report($form, $form)->assertOk()->assertDontSee('private@example.test');
        $this->assertSame([
            'from' => '2026-12-01', 'through' => '2026-12-02', 'accepted_submissions' => 3,
        ], $report->json('data'));
        $this->report($form, $form, 'from=2026-12-06&through=2026-12-06')
            ->assertOk()->assertJsonPath('data.accepted_submissions', 0);
    }

    public function test_reports_refuse_learner_access_and_scope_even_when_owner_of_both_spaces(): void
    {
        $owner = User::factory()->create();
        $one = $this->form('training-one', $owner);
        $two = $this->form('training-two', $owner);
        $learner = User::factory()->create(['role' => 'learner']);
        EnvironmentUser::create([
            'user_id' => $learner->id, 'environment_id' => $one->environment_id, 'role' => 'learner',
        ]);

        $this->report($one, $one)->assertUnauthorized();
        Sanctum::actingAs($learner);
        $this->report($one, $one)->assertForbidden();
        Sanctum::actingAs($owner);
        $this->report($two, $one, 'from=2026-12-01&through=2026-12-02&environment_id='.$two->environment_id)
            ->assertNotFound();
    }

    public function test_invalid_or_excessive_period_is_rejected(): void
    {
        $owner = User::factory()->create();
        $form = $this->form('another-training', $owner);
        Sanctum::actingAs($owner);
        $this->report($form, $form, 'from=2026-02-30&through=2026-03-05')->assertUnprocessable();
        $this->report($form, $form, 'from=2026-12-02&through=2026-12-01')->assertUnprocessable();
        $this->report($form, $form, 'from=2025-12-01&through=2026-12-03')->assertUnprocessable();
    }
}
