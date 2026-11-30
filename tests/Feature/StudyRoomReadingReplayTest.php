<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Activity;
use App\Models\ActivityCompletion;
use App\Models\Block;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Environment;
use App\Models\EnvironmentUser;
use App\Models\Template;
use App\Models\TextContent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class StudyRoomReadingReplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_reading_event_cannot_be_counted_twice_or_undo_an_intentional_reset(): void
    {
        config(['devices.enforced' => false]);
        $teacher = User::factory()->create(['role' => UserRole::INDIVIDUAL_TEACHER->value]);
        $learner = User::factory()->create(['role' => UserRole::LEARNER->value]);
        $other = User::factory()->create(['role' => UserRole::LEARNER->value]);
        $domain = 'reading-replay.test';
        $academy = Environment::factory()->create([
            'id' => 15,
            'owner_id' => $teacher->id, 'primary_domain' => $domain, 'domain_verified_at' => now(),
        ]);
        foreach ([$learner, $other] as $user) {
            EnvironmentUser::create([
                'environment_id' => $academy->id, 'user_id' => $user->id,
                'role' => UserRole::LEARNER->value, 'is_account_setup' => true,
            ]);
        }
        config(['services.study_room_replay.environment_ids' => (string) $academy->id]);

        $template = Template::withoutGlobalScopes()->create([
            'title' => 'Replay fixture', 'description' => 'Synthetic learning content',
            'status' => 'draft', 'is_public' => false, 'created_by' => $teacher->id,
            'environment_id' => $academy->id,
        ]);
        $block = Block::withoutGlobalScopes()->create([
            'title' => 'Week 1', 'template_id' => $template->id, 'order' => 1,
            'status' => 'active', 'created_by' => $teacher->id,
        ]);
        $course = Course::withoutGlobalScopes()->create([
            'title' => 'Replay course', 'slug' => 'replay-course', 'description' => 'Synthetic',
            'status' => 'published', 'created_by' => $teacher->id,
            'environment_id' => $academy->id, 'template_id' => $template->id,
        ]);
        $enrollment = Enrollment::withoutGlobalScopes()->create([
            'course_id' => $course->id, 'user_id' => $learner->id,
            'environment_id' => $academy->id, 'status' => Enrollment::STATUS_ENROLLED, 'enrolled_at' => now(),
        ]);
        $activity = Activity::withoutGlobalScopes()->create([
            'title' => 'Reading', 'type' => 'text', 'block_id' => $block->id,
            'order' => 1, 'status' => 'active', 'created_by' => $teacher->id,
        ]);
        TextContent::create([
            'activity_id' => $activity->id, 'title' => 'Reading', 'content' => 'Example',
            'format' => 'markdown', 'created_by' => $teacher->id,
        ]);
        $quiz = Activity::withoutGlobalScopes()->create([
            'title' => 'Quiz', 'type' => 'quiz', 'block_id' => $block->id,
            'order' => 2, 'status' => 'active', 'created_by' => $teacher->id,
        ]);

        $url = '/api/learner/activity-completions/replay-reading';
        $payload = ['enrollment_id' => $enrollment->id, 'activity_id' => $activity->id, 'event_id' => (string) Str::uuid()];
        $this->withHeaders(['Host' => $domain, 'X-Frontend-Domain' => $domain]);
        $this->actingAs($other, 'sanctum')->postJson($url, $payload)->assertNotFound();
        $this->actingAs($learner, 'sanctum')->postJson($url, array_replace($payload, ['activity_id' => $quiz->id]))
            ->assertUnprocessable();
        $this->postJson($url, $payload)
            ->assertOk()->assertJsonPath('event_id', $payload['event_id'])->assertJsonPath('data.status', 'completed');
        $first = ActivityCompletion::where('enrollment_id', $enrollment->id)->firstOrFail();
        $this->travel(10)->minutes();
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.id', $first->id);
        $this->assertEquals($first->completed_at, $first->fresh()->completed_at);
        $this->assertDatabaseCount('study_room_completion_receipts', 1);
        $this->assertDatabaseCount('activity_completions', 1);

        $first->update(['status' => 'in-progress', 'completed_at' => null, 'progress_percentage' => 0]);
        $this->postJson($url, $payload)->assertConflict();
        $this->assertNull($first->fresh()->completed_at);

        config(['services.study_room_replay.environment_ids' => '']);
        $this->postJson($url, $payload)->assertNotFound();
    }
    public function test_a_different_space_cannot_enable_the_bootcamps_pilot(): void
    {
        config(['devices.enforced' => false, 'services.study_room_replay.environment_ids' => '15,37']);
        $learner = User::factory()->create(['role' => UserRole::LEARNER->value]);
        $domain = 'other-reliability-fixture.test';
        $space = Environment::factory()->create([
            'id' => 37, 'primary_domain' => $domain, 'domain_verified_at' => now(),
        ]);
        EnvironmentUser::create([
            'environment_id' => $space->id, 'user_id' => $learner->id,
            'role' => UserRole::LEARNER->value, 'is_account_setup' => true,
        ]);

        // Give this learner a real record in the other space: a test with a
        // nonexistent enrollment would pass even if the pilot gate were removed.
        $template = Template::withoutGlobalScopes()->create([
            'title' => 'Other fixture', 'status' => 'draft', 'is_public' => false,
            'created_by' => $learner->id, 'environment_id' => $space->id,
        ]);
        $block = Block::withoutGlobalScopes()->create([
            'title' => 'Block', 'template_id' => $template->id, 'order' => 1,
            'status' => 'active', 'created_by' => $learner->id,
        ]);
        $course = Course::withoutGlobalScopes()->create([
            'title' => 'Other course', 'slug' => 'other-course', 'description' => 'Synthetic',
            'status' => 'published', 'created_by' => $learner->id,
            'environment_id' => $space->id, 'template_id' => $template->id,
        ]);
        $enrollment = Enrollment::withoutGlobalScopes()->create([
            'course_id' => $course->id, 'user_id' => $learner->id,
            'environment_id' => $space->id, 'status' => Enrollment::STATUS_ENROLLED, 'enrolled_at' => now(),
        ]);
        $quiz = Activity::withoutGlobalScopes()->create([
            'title' => 'Quiz', 'type' => 'quiz', 'block_id' => $block->id,
            'order' => 1, 'status' => 'active', 'created_by' => $learner->id,
        ]);

        $this->withHeaders(['Host' => $domain, 'X-Frontend-Domain' => $domain])
            ->actingAs($learner, 'sanctum')
            ->postJson('/api/learner/activity-completions/replay-reading', [
                'enrollment_id' => $enrollment->id, 'activity_id' => $quiz->id, 'event_id' => (string) Str::uuid(),
            ])
            ->assertNotFound();
        $this->assertDatabaseCount('study_room_completion_receipts', 0);
        $this->assertDatabaseCount('activity_completions', 0);
    }

}
