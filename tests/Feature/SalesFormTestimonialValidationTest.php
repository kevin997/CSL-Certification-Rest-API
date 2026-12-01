<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Sales\SalesFormController;
use Illuminate\Http\Request;
use Tests\TestCase;

class SalesFormTestimonialValidationTest extends TestCase
{
    public function test_sales_forms_accept_legacy_formats_and_https_video_and_links(): void
    {
        $this->assertFalse($this->validatorFor([
            ['type' => 'youtube', 'url' => 'https://youtu.be/abcdefghijk', 'caption' => 'YouTube review'],
            ['type' => 'facebook', 'url' => 'https://www.facebook.com/watch/?v=1234'],
            ['type' => 'image', 'url' => 'https://example.com/testimonial.jpg', 'aspect' => 'square'],
            ['type' => 'video', 'url' => 'https://example.com/testimonial.mp4', 'aspect' => 'portrait'],
            ['type' => 'link', 'url' => 'https://example.com/client-review'],
        ])->fails());
    }

    public function test_new_media_rejects_insecure_links_and_unknown_aspects(): void
    {
        $validator = $this->validatorFor([
            ['type' => 'video', 'url' => 'http://example.com/testimonial.mp4'],
            ['type' => 'link', 'url' => 'javascript:alert(1)', 'aspect' => 'full'],
        ]);

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('settings.carousel.items.0.url'));
        $this->assertTrue($validator->errors()->has('settings.carousel.items.1.url'));
        $this->assertTrue($validator->errors()->has('settings.carousel.items.1.aspect'));
    }

    private function validatorFor(array $testimonials)
    {
        $request = Request::create('/', 'POST', [
            'title' => 'Customer stories',
            'settings' => ['carousel' => ['enabled' => true, 'items' => $testimonials]],
        ]);

        return (new \ReflectionMethod(SalesFormController::class, 'validator'))
            ->invoke(app(SalesFormController::class), $request);
    }
}
