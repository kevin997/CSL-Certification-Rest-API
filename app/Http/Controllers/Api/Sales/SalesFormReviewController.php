<?php

namespace App\Http\Controllers\Api\Sales;

use App\Http\Controllers\Controller;
use App\Models\ProductReview;
use App\Models\SalesForm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SalesFormReviewController extends Controller
{
    public function index(string $slug): JsonResponse
    {
        [$space, $products] = $this->publishedFormProducts($slug);

        // Never return a review model wholesale to the public: email, user ID
        // and moderation metadata belong only in the instructor dashboard.
        $approved = ProductReview::query()
            ->where('environment_id', $space)
            ->whereIn('product_id', $products)
            ->where('status', 'approved');

        return response()->json([
            'data' => (clone $approved)->select(['id', 'product_id', 'name', 'rating', 'comment', 'created_at'])
                ->latest('id')->limit(6)->get(),
            'total' => $approved->count(),
        ]);
    }

    public function store(Request $request, string $slug): JsonResponse
    {
        [$space, $products] = $this->publishedFormProducts($slug);
        $data = $request->validate([
            'product_id' => 'required|integer|min:1',
            'name' => 'required|string|min:2|max:80',
            'email' => 'required|email|max:255',
            'rating' => 'required|integer|between:1,5',
            'comment' => 'required|string|min:10|max:1500',
        ]);
        $productId = (int) $data['product_id'];
        abort_unless(in_array($productId, $products, true), 404);

        // Pending reviews can be approved using the existing Reviews dashboard.
        // No email is sent or exposed, and duplicate attempts receive the same
        // answer so the endpoint cannot reveal whether a particular email reviewed.
        $email = mb_strtolower(trim($data['email']));
        $existing = ProductReview::query()->where('environment_id', $space)
            ->where('product_id', $productId)->where('email', $email)
            ->whereIn('status', ['pending', 'approved'])->exists();
        if (! $existing) {
            $review = new ProductReview;
            $review->environment_id = $space;
            $review->product_id = $productId;
            $review->name = trim($data['name']);
            $review->email = $email;
            $review->rating = (int) $data['rating'];
            $review->comment = trim($data['comment']);
            $review->status = 'pending';
            $review->save();
        }

        return response()->json(['status' => 'pending'], 202);
    }

    /** @return array{int, list<int>} */
    private function publishedFormProducts(string $slug): array
    {
        $form = SalesForm::withoutGlobalScopes()
            ->where('slug', $slug)->where('status', SalesForm::STATUS_PUBLISHED)->firstOrFail();
        $products = $form->products()->withoutGlobalScopes()
            ->where('products.environment_id', $form->environment_id)
            ->where('products.status', 'active')->pluck('products.id')->map(fn ($id) => (int) $id)->all();

        return [(int) $form->environment_id, $products];
    }
}
