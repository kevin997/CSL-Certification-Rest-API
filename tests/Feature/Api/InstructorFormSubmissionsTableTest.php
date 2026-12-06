<?php

namespace Tests\Feature\Api;

use App\Models\Environment;
use App\Models\SalesForm;
use App\Models\SalesFormSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InstructorFormSubmissionsTableTest extends TestCase
{
    use RefreshDatabase;

    public function test_filters_are_applied_before_pagination_and_keep_the_form_scope(): void
    {
        $owner = User::factory()->create();
        $space = Environment::factory()->create(['owner_id' => $owner->id]);
        $formData = ['title' => 'Form', 'environment_id' => $space->id, 'created_by' => $owner->id];
        $form = SalesForm::withoutGlobalScopes()->create($formData + ['slug' => 'table-fixture']);
        $other = SalesForm::withoutGlobalScopes()->create($formData + ['slug' => 'other-fixture']);
        $insert = function (SalesForm $target, string $code, string $name, string $email, string $status) use ($space): SalesFormSubmission {
            return SalesFormSubmission::withoutGlobalScopes()->forceCreate([
                'sales_form_id' => $target->id, 'environment_id' => $space->id, 'access_code' => $code,
                'answers' => [], 'name' => $name, 'email' => $email, 'status' => $status,
                'created_at' => '2026-11-05 12:00:00',
            ]);
        };
        $first = $insert($form, 'CODE0001', 'Fixture %_ Name', 'a@example.test', 'completed');
        $second = $insert($form, 'CODE0002', 'Another', 'fixture@example.test', 'completed');
        $insert($form, 'CODE0003', 'Fixture Pending', 'b@example.test', 'pending');
        $insert($other, 'CODE0004', 'Fixture Elsewhere', 'c@example.test', 'completed');

        Sanctum::actingAs($owner);
        $headers = ['X-Frontend-Domain' => $space->primary_domain];
        $url = "/api/sales-forms/{$form->id}/submissions";
        $this->getJson($url.'?search=fixture&status=completed&per_page=1&page=1', $headers)
            ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $second->id);
        $this->getJson($url.'?search=fixture&status=completed&per_page=1&page=2', $headers)
            ->assertOk()->assertJsonPath('meta.current_page', 2)->assertJsonPath('data.0.id', $first->id);
        $this->getJson($url.'?search='.rawurlencode('%_'), $headers)
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $first->id);
        $this->getJson($url.'?per_page=101', $headers)->assertUnprocessable();
    }
}
