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

        config(['services.study_room_replay.enabled' => false]);
        $this->postJson($url, $payload)->assertServiceUnavailable();
        $this->assertDatabaseCount('study_room_completion_receipts', 1);
    }
    public function test_new_spaces_inherit_replay_without_allowing_cross_space_writes(): void
    {
        config(['devices.enforced' => false]);
        $learner = User::factory()->create(['role' => UserRole::LEARNER->value]);
        $spaces = [
            $this->readingFixture($learner, 'established-replay.test', 37),
            $this->readingFixture($learner, 'new-replay.test', null),
        ];
        [$first, $new] = $spaces;
        $newPayload = [
            'enrollment_id' => $new['enrollment']->id,
            'activity_id' => $new['activity']->id,
            'event_id' => (string) Str::uuid(),
        ];
        $url = '/api/learner/activity-completions/replay-reading';
        $this->actingAs($learner, 'sanctum');
        $this->withHeaders(['Host' => $first['host'], 'X-Frontend-Domain' => $first['host']])
            ->postJson($url, $newPayload)->assertNotFound();
        $this->withHeaders(['Host' => $new['host'], 'X-Frontend-Domain' => $new['host']])
            ->postJson($url, array_replace($newPayload, ['activity_id' => $first['activity']->id]))->assertNotFound();
        // The endpoint must fail closed even when the shared tenancy middleware
        // is in observation mode and the session has a previous training space.
        config(['tenancy.environment_guard' => 'log']);
        $this->withSession(['current_environment_id' => $new['enrollment']->environment_id])
            ->withHeaders(['Host' => 'unknown-replay.test', 'X-Frontend-Domain' => 'unknown-replay.test'])
            ->postJson($url, $newPayload)->assertNotFound();
        $this->assertDatabaseCount('study_room_completion_receipts', 0);
        $this->assertDatabaseCount('activity_completions', 0);

        foreach ($spaces as $fixture) {
            $this->withHeaders(['Host' => $fixture['host'], 'X-Frontend-Domain' => $fixture['host']])
                ->postJson($url, [
                    'enrollment_id' => $fixture['enrollment']->id,
                    'activity_id' => $fixture['activity']->id,
                    'event_id' => (string) Str::uuid(),
                ])->assertOk()->assertJsonPath('data.status', 'completed');
        }
        $this->assertDatabaseCount('study_room_completion_receipts', 2);
        $this->assertDatabaseCount('activity_completions', 2);
    }

    private function readingFixture(User $learner, string $host, ?int $id): array
    {
        $teacher = User::factory()->create(['role' => UserRole::INDIVIDUAL_TEACHER->value]);
        $space = Environment::factory()->create(array_filter([
            'id' => $id, 'owner_id' => $teacher->id, 'primary_domain' => $host, 'domain_verified_at' => now(),
        ]));
        EnvironmentUser::create([
            'environment_id' => $space->id, 'user_id' => $learner->id,
            'role' => UserRole::LEARNER->value, 'is_account_setup' => true,
        ]);
        $template = Template::withoutGlobalScopes()->create([
            'title' => 'Reading fixture', 'status' => 'draft', 'is_public' => false,
            'created_by' => $teacher->id, 'environment_id' => $space->id,
        ]);
        $block = Block::withoutGlobalScopes()->create([
            'title' => 'Block', 'template_id' => $template->id, 'order' => 1,
            'status' => 'active', 'created_by' => $teacher->id,
        ]);
        $course = Course::withoutGlobalScopes()->create([
            'title' => 'Reading course', 'slug' => 'reading-course-'.$space->id, 'description' => 'Synthetic',
            'status' => 'published', 'created_by' => $teacher->id,
            'environment_id' => $space->id, 'template_id' => $template->id,
        ]);
        $enrollment = Enrollment::withoutGlobalScopes()->create([
            'course_id' => $course->id, 'user_id' => $learner->id,
            'environment_id' => $space->id, 'status' => Enrollment::STATUS_ENROLLED, 'enrolled_at' => now(),
        ]);
        $activity = Activity::withoutGlobalScopes()->create([
            'title' => 'Reading', 'type' => 'text', 'block_id' => $block->id,
            'order' => 1, 'status' => 'active', 'created_by' => $teacher->id,
        ]);
        TextContent::create([
            'activity_id' => $activity->id, 'title' => 'Reading', 'content' => 'Synthetic',
            'format' => 'markdown', 'created_by' => $teacher->id,
        ]);

        return compact('host', 'enrollment', 'activity');
    }
}
