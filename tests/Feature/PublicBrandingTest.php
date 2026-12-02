<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branding;
use App\Models\Environment;
use App\Models\SocialAuthProvider;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicBrandingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The application self-heals duplicates on save, but that is a convention
     * a future code path could bypass. These two assert the database itself
     * refuses, which is what actually made the KURSA-green bug possible.
     */
    public function test_the_database_rejects_a_second_active_branding_row(): void
    {
        $owner = User::factory()->create();
        $environment = Environment::factory()->create(['owner_id' => $owner->id]);

        Branding::factory()->create([
            'user_id' => $owner->id,
            'environment_id' => $environment->id,
            'company_name' => 'First',
        ]);

        $this->expectException(QueryException::class);

        Branding::factory()->create([
            'user_id' => $owner->id,
            'environment_id' => $environment->id,
            'company_name' => 'Second',
        ]);
    }

    public function test_a_soft_deleted_row_does_not_block_a_new_active_one(): void
    {
        $owner = User::factory()->create();
        $environment = Environment::factory()->create(['owner_id' => $owner->id]);

        $superseded = Branding::factory()->create([
            'user_id' => $owner->id,
            'environment_id' => $environment->id,
            'company_name' => 'Old',
        ]);
        $superseded->delete();

        $fresh = Branding::factory()->create([
            'user_id' => $owner->id,
            'environment_id' => $environment->id,
            'company_name' => 'New',
        ]);

        $this->assertSoftDeleted($superseded);
        $this->assertDatabaseHas('brandings', ['id' => $fresh->id, 'deleted_at' => null]);
    }

    public function test_anonymous_read_returns_environment_branding_by_domain(): void
    {
        $owner = User::factory()->create();
        $environment = Environment::factory()->create([
            'owner_id' => $owner->id,
            'primary_domain' => 'academy.example.com',
            'is_active' => true,
        ]);

        Branding::factory()->create([
            'user_id' => $owner->id,
            'environment_id' => $environment->id,
            'company_name' => 'My Academy',
            'landing_page_enabled' => false,
            'seo_title' => 'Learn with My Academy',
            'seo_description' => 'Official courses and certificates.',
            'primary_color' => '#e41b1c',
            'is_active' => true,
        ]);

        $response = $this->getJson('/api/branding/public?domain=academy.example.com');

        $response->assertOk()
            ->assertJsonPath('data.company_name', 'My Academy')
            ->assertJsonPath('data.seo_title', 'Learn with My Academy')
            ->assertJsonPath('data.seo_description', 'Official courses and certificates.')
            ->assertJsonPath('data.primary_color', '#e41b1c')
            ->assertJsonPath('data.environment_id', $environment->id)
            ->assertJsonPath('environment.id', $environment->id);
    }

    public function test_public_branding_exposes_signup_and_enabled_social_providers_without_credentials(): void
    {
        $owner = User::factory()->create();
        $environment = Environment::factory()->create([
            'owner_id' => $owner->id,
            'primary_domain' => 'social.example.com',
            'allow_public_signup' => true,
        ]);
        Branding::factory()->create([
            'user_id' => $owner->id,
            'environment_id' => $environment->id,
            'is_active' => true,
        ]);
        SocialAuthProvider::create([
            'environment_id' => $environment->id,
            'provider' => 'google',
            'client_id' => 'public-client-id',
            'client_secret' => 'private-client-secret',
            'enabled' => true,
        ]);
        SocialAuthProvider::create([
            'environment_id' => $environment->id,
            'provider' => 'facebook',
            'client_id' => 'disabled-client-id',
            'client_secret' => 'disabled-client-secret',
            'enabled' => false,
        ]);

        $response = $this->getJson('/api/branding/public?domain=social.example.com');

        $response->assertOk()
            ->assertJsonPath('data.allow_public_signup', true);
        $this->assertSame(['google'], $response->json('data.social_auth_providers'));
        $this->assertStringNotContainsString('private-client-secret', $response->getContent());
        $this->assertStringNotContainsString('public-client-id', $response->getContent());
    }

    public function test_anonymous_read_ignores_superseded_rows_and_returns_the_live_one(): void
    {
        $owner = User::factory()->create();
        $environment = Environment::factory()->create([
            'owner_id' => $owner->id,
            'primary_domain' => 'dupes.example.com',
            'is_active' => true,
        ]);

        // The stale default-valued row that used to win the unordered read.
        // A second ACTIVE row is now refused by the database, so this models
        // the only shape that can still exist: superseded, i.e. soft-deleted.
        $stale = Branding::factory()->create([
            'user_id' => $owner->id,
            'environment_id' => $environment->id,
            'company_name' => 'CSL',
            'primary_color' => '#0db002',
            'is_active' => true,
        ]);
        $stale->forceFill([
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ])->saveQuietly();
        $stale->delete();

        // The row the owner actually saved most recently.
        Branding::factory()->create([
            'user_id' => $owner->id,
            'environment_id' => $environment->id,
            'company_name' => 'Real Academy',
            'primary_color' => '#e41b1c',
            'is_active' => true,
        ]);

        $response = $this->getJson('/api/branding/public?domain=dupes.example.com');

        $response->assertOk()
            ->assertJsonPath('data.company_name', 'Real Academy')
            ->assertJsonPath('data.primary_color', '#e41b1c');
    }

    public function test_unknown_domain_returns_default_branding_not_error(): void
    {
        $response = $this->getJson('/api/branding/public?domain=nobody.example.com');

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.company_name', 'CSL')
            ->assertJsonPath('data.primary_color', '#0db002')
            ->assertJsonPath('data.environment_id', null);
    }

    public function test_owner_can_upsert_environment_branding(): void
    {
        $owner = User::factory()->create(['role' => UserRole::INDIVIDUAL_TEACHER]);
        $environment = Environment::factory()->create([
            'owner_id' => $owner->id,
            'primary_domain' => 'owned.example.com',
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)->putJson("/api/environments/{$environment->id}/branding", [
            'company_name' => 'Owned Academy',
            'primary_color' => '#123abc',
        ]);

        $response->assertOk()->assertJsonPath('data.company_name', 'Owned Academy');

        $this->assertDatabaseHas('brandings', [
            'environment_id' => $environment->id,
            'company_name' => 'Owned Academy',
            'primary_color' => '#123abc',
        ]);
    }

    public function test_non_owner_teacher_cannot_upsert_another_environments_branding(): void
    {
        $owner = User::factory()->create(['role' => UserRole::INDIVIDUAL_TEACHER]);
        $environment = Environment::factory()->create([
            'owner_id' => $owner->id,
            'primary_domain' => 'victim.example.com',
            'is_active' => true,
        ]);

        $intruder = User::factory()->create(['role' => UserRole::INDIVIDUAL_TEACHER]);

        $response = $this->actingAs($intruder)->putJson("/api/environments/{$environment->id}/branding", [
            'company_name' => 'Hijacked',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('brandings', [
            'environment_id' => $environment->id,
            'company_name' => 'Hijacked',
        ]);
    }

    public function test_upsert_updates_the_existing_row_in_place(): void
    {
        $owner = User::factory()->create(['role' => UserRole::INDIVIDUAL_TEACHER]);
        $environment = Environment::factory()->create([
            'owner_id' => $owner->id,
            'primary_domain' => 'healed.example.com',
            'is_active' => true,
        ]);

        // Only one active row can exist now that the database enforces it, so
        // this asserts the guarantee that still matters: upsert updates in
        // place and never adds a second row.
        $existing = Branding::factory()->create([
            'user_id' => $owner->id,
            'environment_id' => $environment->id,
            'company_name' => 'Current',
        ]);

        $response = $this->actingAs($owner)->putJson("/api/environments/{$environment->id}/branding", [
            'company_name' => 'Updated Academy',
        ]);

        $response->assertOk();

        // Updated in place, no new row created.
        $this->assertSame('Updated Academy', $existing->fresh()->company_name);

        // Exactly one live row remains for the environment.
        $this->assertSame(1, Branding::withoutGlobalScopes()
            ->where('environment_id', $environment->id)
            ->whereNull('deleted_at')
            ->count());

        // And the public read now serves the updated branding.
        $this->getJson('/api/branding/public?domain=healed.example.com')
            ->assertOk()
            ->assertJsonPath('data.company_name', 'Updated Academy');
    }

    public function test_upsert_rejects_invalid_colors_and_urls(): void
    {
        $owner = User::factory()->create(['role' => UserRole::INDIVIDUAL_TEACHER]);
        $environment = Environment::factory()->create([
            'owner_id' => $owner->id,
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)->putJson("/api/environments/{$environment->id}/branding", [
            'company_name' => 'Bad Input Academy',
            'primary_color' => 'nothex1',
            'logo_url' => 'not-a-url',
        ]);

        $response->assertUnprocessable()
            ->assertJsonStructure(['errors' => ['primary_color', 'logo_url']]);
    }
    public function test_homepage_choice_is_owner_scoped_and_preserves_branding_and_landing(): void
    {
        $owner = User::factory()->create(['role' => UserRole::INDIVIDUAL_TEACHER]);
        $intruder = User::factory()->create(['role' => UserRole::INDIVIDUAL_TEACHER]);
        $space = Environment::factory()->create([
            'owner_id' => $owner->id,
            'primary_domain' => 'homepage-choice.example.com',
            'is_active' => true,
        ]);
        $branding = Branding::factory()->create([
            'environment_id' => $space->id,
            'user_id' => $owner->id,
            'company_name' => 'Neon fixture',
            'primary_color' => '#ffcc00',
            'landing_page_enabled' => false,
            'is_active' => true,
        ]);
        $url = "/api/environments/{$space->id}/branding";
        $this->actingAs($intruder)->putJson($url, ['homepage_mode' => 'classic'])->assertForbidden();
        $this->actingAs($owner)->putJson($url, ['homepage_mode' => 'unknown'])->assertUnprocessable();
        $this->putJson($url, ['homepage_mode' => 'landing'])->assertUnprocessable();
        $this->assertNull($branding->fresh()->homepage_mode);

        $branding->update(['landing_page_enabled' => true]);
        foreach (['classic', 'neon', 'landing'] as $mode) {
            $this->putJson($url, ['homepage_mode' => $mode])->assertOk()
                ->assertJsonPath('data.homepage_mode', $mode)
                ->assertJsonPath('data.company_name', 'Neon fixture')
                ->assertJsonPath('data.primary_color', '#ffcc00')
                ->assertJsonPath('data.landing_page_enabled', true);
        }
        $this->getJson('/api/branding/public?domain=homepage-choice.example.com')
            ->assertOk()
            ->assertJsonPath('data.homepage_mode', 'landing')
            ->assertJsonPath('data.landing_page_published', true);
    }
}
