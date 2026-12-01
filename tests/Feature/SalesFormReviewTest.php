<?php

namespace Tests\Feature;

use App\Models\Environment;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\SalesForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesFormReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_approved_form_product_reviews_are_public_and_emails_are_private(): void
    {
        $owner = User::factory()->create();
        $space = Environment::factory()->create(['owner_id' => $owner->id]);
        $product = Product::withoutGlobalScopes()->create([
            'environment_id' => $space->id, 'created_by' => $owner->id, 'name' => 'Training',
            'slug' => 'training', 'price' => 6, 'currency' => 'USD', 'status' => 'active',
        ]);
        $form = SalesForm::withoutGlobalScopes()->create([
            'environment_id' => $space->id, 'created_by' => $owner->id, 'title' => 'Training offer',
            'slug' => 'training-offer', 'status' => SalesForm::STATUS_PUBLISHED,
        ]);
        $form->products()->attach($product->id);
        $url = '/api/sales-forms/public/training-offer/reviews';
        $body = ['product_id' => $product->id, 'name' => 'Taylor', 'email' => 'private@example.com',
            'rating' => 5, 'comment' => 'A very practical and helpful course.'];
        $this->postJson($url, array_replace($body, ['product_id' => $product->id + 100]))->assertNotFound();
        $this->postJson($url, $body)->assertAccepted()->assertJsonPath('status', 'pending');
        $this->postJson($url, $body)->assertAccepted();
        $this->assertDatabaseCount('product_reviews', 1);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');

        ProductReview::query()->where('product_id', $product->id)->update(['status' => 'approved']);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Taylor')->assertJsonMissingPath('data.0.email')
            ->assertJsonMissingPath('data.0.user_id')->assertDontSee('private@example.com');

        $form->update(['status' => SalesForm::STATUS_DRAFT]);
        $this->getJson($url)->assertNotFound();
    }
}
