<?php

namespace Tests\Feature;

use App\Http\Middleware\GuardSubscriptionContent;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class SubscriptionLearnerRoutesTest extends TestCase
{
    public function test_primary_study_room_routes_use_the_paid_period_guard(): void
    {
        foreach ([
            'GET api/learner/courses/{id}' => 'course,id',
            'GET api/learner/templates/{id}' => 'template,id',
            'GET api/learner/enrollments/{id}' => 'enrollment,id',
            'POST api/learner/activity-completions' => 'enrollment,input_enrollment',
            'GET api/learner/enrollments/{enrollmentId}/activity-completions' => 'enrollment,enrollmentId',
        ] as $route => $guard) {
            [$method, $uri] = explode(' ', $route, 2);
            $match = collect(Route::getRoutes()->getRoutes())->first(fn ($registered) =>
                $registered->uri() === $uri && in_array($method, $registered->methods(), true));
            $this->assertNotNull($match, $route);
            $this->assertContains(GuardSubscriptionContent::class.':'.$guard, $match->gatherMiddleware(), $route);
        }
    }
}
