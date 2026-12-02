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
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\SalesForm;
use App\Models\Template;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudyRoomReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmed_halfway_review_is_private_until_staff_approves_it_on_linked_forms(): void
    {
        [$owner, $learner, $space, $course, $enrollment, $product, $activities] = $this->fixture();
        $form = SalesForm::withoutGlobalScopes()->create([
            'environment_id' => $space->id, 'created_by' => $owner->id, 'title' => 'Offer',
            'slug' => 'study-room-review-offer', 'status' => SalesForm::STATUS_PUBLISHED,
        ]);
        $form->products()->attach($product->id);
        $url = "/api/learner/courses/{$course->id}/review";
        $public = '/api/sales-forms/public/study-room-review-offer/reviews';
        $payload = ['product_id' => $product->id, 'rating' => 3, 'comment' => 'Helpful content, but I would like more examples.'];

        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($learner, 'sanctum')->getJson($url)->assertOk()->assertJsonPath('milestone', 0);
        $this->completion($enrollment, $activities[0], 'in_progress');
        $this->postJson($url, $payload)->assertConflict();
        $this->completion($enrollment, $activities[0]);
        $this->getJson($url)->assertJsonPath('milestone', 0);
        $this->completion($enrollment, $activities[1]);
        $this->getJson($url)->assertOk()->assertJsonPath('milestone', 50)->assertJsonPath('products.0.id', $product->id);
        $this->postJson($url, array_replace($payload, ['product_id' => $product->id + 1]))->assertNotFound();
        $this->postJson($url, array_replace($payload, ['rating' => 6]))->assertUnprocessable();
        $this->postJson($url, $payload + ['name' => 'Spoofed', 'email' => 'spoof@example.com', 'status' => 'approved'])
            ->assertAccepted()->assertJsonPath('status', 'pending')->assertJsonMissingPath('data');
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('status', 'already_reviewed');
        $this->getJson($url)->assertJsonPath('milestone', 0);
        $this->assertDatabaseCount('product_reviews', 1);

        $review = ProductReview::query()->sole();
        $this->assertSame($learner->name, $review->name);
        $this->assertSame($learner->id, $review->user_id);
        $this->assertSame('pending', $review->status);
        $this->getJson($public)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/product-reviews')->assertForbidden();
        $this->putJson("/api/product-reviews/{$review->id}", ['status' => 'approved'])->assertForbidden();

        $this->actingAs($owner, 'sanctum')->getJson('/api/product-reviews')->assertOk()->assertJsonPath('data.data.0.id', $review->id);
        $this->putJson("/api/product-reviews/{$review->id}", ['status' => 'approved'])->assertOk();
        $this->getJson($public)->assertOk()->assertJsonPath('data.0.rating', 3)
            ->assertJsonPath('data.0.comment', $payload['comment'])
            ->assertJsonMissingPath('data.0.email')->assertJsonMissingPath('data.0.user_id');
        foreach (["/api/storefront/{$space->id}/reviews", "/api/storefront/{$space->id}/products/{$product->id}/reviews"] as $storeUrl) {
            $this->getJson($storeUrl)->assertOk()->assertJsonPath('data.0.rating', 3)
                ->assertJsonMissingPath('data.0.email')->assertJsonMissingPath('data.0.user_id');
        }
    }

    public function test_no_invitation_for_a_preview_or_other_account_and_100_percent_is_available(): void
    {
        [, $learner, $space, $course, $enrollment, $product, $activities] = $this->fixture();
        $url = "/api/learner/courses/{$course->id}/review";
        $other = User::factory()->create(['role' => UserRole::LEARNER->value]);
        EnvironmentUser::create(['environment_id' => $space->id, 'user_id' => $other->id,
            'role' => UserRole::LEARNER->value, 'is_account_setup' => true]);
        $this->actingAs($other, 'sanctum')->getJson($url)->assertNotFound();
        $this->actingAs($learner, 'sanctum');
        foreach ($activities as $activity) {
            $this->completion($enrollment, $activity);
        }
        $this->getJson($url)->assertOk()->assertJsonPath('milestone', 100);
        $product->update(['status' => 'inactive']);
        $this->getJson($url)->assertOk()->assertJsonPath('milestone', 0);
        $product->update(['status' => 'active']);
        $enrollment->update(['is_provisional' => true]);
        $this->getJson($url)->assertNotFound();
        $enrollment->update(['is_provisional' => false]);
        $this->withHeaders(['Host' => 'unknown-review.test', 'X-Frontend-Domain' => 'unknown-review.test'])
            ->withSession(['current_environment_id' => $space->id])->getJson($url)->assertNotFound();
    }

    private function fixture(): array
    {
        config(['devices.enforced' => false, 'tenancy.environment_guard' => 'log']);
        $owner = User::factory()->create(['role' => UserRole::INDIVIDUAL_TEACHER->value]);
        $learner = User::factory()->create(['role' => UserRole::LEARNER->value]);
        $domain = 'study-room-review.test';
        $space = Environment::factory()->create(['owner_id' => $owner->id, 'primary_domain' => $domain, 'domain_verified_at' => now()]);
        EnvironmentUser::create(['environment_id' => $space->id, 'user_id' => $learner->id,
            'role' => UserRole::LEARNER->value, 'is_account_setup' => true]);
        $this->withHeaders(['Host' => $domain, 'X-Frontend-Domain' => $domain]);

        $template = Template::withoutGlobalScopes()->create(['title' => 'Review fixture', 'status' => 'draft',
            'environment_id' => $space->id, 'created_by' => $owner->id, 'is_public' => false]);
        $block = Block::create(['title' => 'Week 1', 'template_id' => $template->id, 'order' => 1, 'status' => 'active', 'created_by' => $owner->id]);
        $activities = [];
        foreach (range(1, 4) as $number) {
            $activities[] = Activity::create(['title' => "Lesson $number", 'type' => 'text', 'block_id' => $block->id,
                'order' => $number, 'status' => 'active', 'created_by' => $owner->id]);
        }
        $course = Course::withoutGlobalScopes()->create(['title' => 'Course', 'slug' => 'course-review',
            'status' => 'published', 'environment_id' => $space->id, 'created_by' => $owner->id, 'template_id' => $template->id]);
        $enrollment = Enrollment::withoutGlobalScopes()->create(['course_id' => $course->id, 'user_id' => $learner->id,
            'environment_id' => $space->id, 'status' => Enrollment::STATUS_ENROLLED, 'enrolled_at' => now(), 'is_provisional' => false]);
        $product = Product::withoutGlobalScopes()->create(['environment_id' => $space->id, 'created_by' => $owner->id,
            'name' => 'Training', 'slug' => 'training', 'price' => 6, 'currency' => 'USD', 'status' => 'active']);
        $product->courses()->attach($course->id);

        return [$owner, $learner, $space, $course, $enrollment, $product, $activities];
    }

    private function completion(Enrollment $enrollment, Activity $activity, string $status = 'completed'): void
    {
        ActivityCompletion::updateOrCreate(['enrollment_id' => $enrollment->id, 'activity_id' => $activity->id], [
            'status' => $status, 'progress_percentage' => $status === 'completed' ? 100 : 99,
            'completed_at' => $status === 'completed' ? now() : null,
        ]);
    }
}
