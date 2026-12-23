<?php

namespace Tests\Feature\Api;

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\Environment;
use App\Models\Template;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CourseApiTest extends TestCase
{
    use RefreshDatabase;
    use WithFaker;

    private User $owner;
    private Environment $environment;
    private Template $template;
    private string $coursesUrl;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['role' => UserRole::INDIVIDUAL_TEACHER->value]);
        $host = 'course-api.example.test';
        $this->environment = Environment::factory()->create([
            'owner_id' => $this->owner->id,
            'primary_domain' => $host,
            'is_active' => true,
        ]);
        $this->template = Template::query()->create([
            'title' => 'Published template for course-code API tests',
            'created_by' => $this->owner->id,
            'environment_id' => $this->environment->id,
            'status' => 'published',
        ]);

        Sanctum::actingAs($this->owner, ['environment_id:'.$this->environment->id]);
        $this->coursesUrl = 'https://'.$host.'/api/courses';
    }

    #[Test]
    public function it_can_create_a_course_with_course_code(): void
    {
        $courseData = [
            'title' => $this->faker->sentence,
            'course_code' => 'CSL-101',
            'description' => $this->faker->paragraph,
            'template_id' => $this->template->id,
            'environment_id' => $this->environment->id,
            'status' => 'draft',
        ];

        $response = $this->postJson($this->coursesUrl, $courseData);

        $response->assertStatus(201)
            ->assertJsonPath('data.environment_id', $this->environment->id)
            ->assertJsonPath('data.template_id', $this->template->id);

        $this->assertDatabaseHas('courses', [
            'id' => $response->json('data.id'),
            'title' => $courseData['title'],
            'course_code' => $courseData['course_code'],
            'environment_id' => $this->environment->id,
            'created_by' => $this->owner->id,
        ]);

        $response->assertJsonFragment([
            'title' => $courseData['title'],
            'course_code' => $courseData['course_code'],
        ]);
    }

    #[Test]
    public function it_can_update_a_course_with_course_code(): void
    {
        // Isolate update behavior from whether the store action persists an explicit code.
        $course = Course::query()->create([
            'title' => 'Draft course to update',
            'slug' => 'draft-course-to-update',
            'description' => 'Original description.',
            'course_code' => 'CSL-before-update',
            'created_by' => $this->owner->id,
            'template_id' => $this->template->id,
            'environment_id' => $this->environment->id,
            'status' => 'draft',
        ]);

        $updateData = [
            'title' => $this->faker->sentence,
            'course_code' => 'CSL-202',
            'description' => $this->faker->paragraph,
        ];

        $response = $this->putJson($this->coursesUrl.'/'.$course->id, $updateData);

        $response->assertStatus(200)
            ->assertJsonPath('data.id', $course->id)
            ->assertJsonPath('data.environment_id', $this->environment->id);

        $this->assertDatabaseHas('courses', [
            'id' => $course->id,
            'title' => $updateData['title'],
            'course_code' => $updateData['course_code'],
            'environment_id' => $this->environment->id,
            'created_by' => $this->owner->id,
        ]);

        $response->assertJsonFragment([
            'title' => $updateData['title'],
            'course_code' => $updateData['course_code'],
        ]);
    }

    #[Test]
    public function course_code_is_optional_when_creating_course(): void
    {
        $courseData = [
            'title' => $this->faker->sentence,
            'description' => $this->faker->paragraph,
            'template_id' => $this->template->id,
            'environment_id' => $this->environment->id,
            'status' => 'draft',
        ];

        $response = $this->postJson($this->coursesUrl, $courseData);

        $response->assertStatus(201)
            ->assertJsonPath('data.environment_id', $this->environment->id);

        $this->assertDatabaseHas('courses', [
            'id' => $response->json('data.id'),
            'title' => $courseData['title'],
            'course_code' => null,
            'environment_id' => $this->environment->id,
            'created_by' => $this->owner->id,
        ]);
    }

    #[Test]
    public function course_code_cannot_exceed_50_characters(): void
    {
        $courseData = [
            'title' => $this->faker->sentence,
            'course_code' => str_repeat('A', 51),
            'description' => $this->faker->paragraph,
            'template_id' => $this->template->id,
            'environment_id' => $this->environment->id,
            'status' => 'draft',
        ];

        $response = $this->postJson($this->coursesUrl, $courseData);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['course_code']);

        $this->assertDatabaseMissing('courses', [
            'title' => $courseData['title'],
            'environment_id' => $this->environment->id,
        ]);
    }

    #[Test]
    public function updating_other_fields_without_course_code_preserves_it(): void
    {
        $course = $this->seedCourseWithCode();

        $this->putJson($this->coursesUrl.'/'.$course->id, ['description' => 'Changed description.'])
            ->assertStatus(200)
            ->assertJsonPath('data.course_code', 'CSL-original')
            ->assertJsonPath('data.environment_id', $this->environment->id);

        $this->assertDatabaseHas('courses', [
            'id' => $course->id,
            'course_code' => 'CSL-original',
            'description' => 'Changed description.',
            'environment_id' => $this->environment->id,
        ]);
    }

    #[Test]
    public function invalid_course_code_on_update_does_not_mutate_the_course(): void
    {
        $course = $this->seedCourseWithCode();

        $this->putJson($this->coursesUrl.'/'.$course->id, [
            'title' => 'This title must not be saved',
            'description' => 'This description must not be saved.',
            'course_code' => str_repeat('A', 51),
        ])->assertStatus(422)->assertJsonValidationErrors(['course_code']);

        $this->assertDatabaseHas('courses', [
            'id' => $course->id,
            'title' => 'Original draft course',
            'description' => 'Original description.',
            'course_code' => 'CSL-original',
            'environment_id' => $this->environment->id,
        ]);
    }

    #[Test]
    public function explicit_null_clears_an_existing_course_code(): void
    {
        $course = $this->seedCourseWithCode();

        $this->putJson($this->coursesUrl.'/'.$course->id, ['course_code' => null])
            ->assertStatus(200)
            ->assertJsonStructure(['data' => ['course_code']])
            ->assertJsonPath('data.course_code', null);

        $this->assertDatabaseHas('courses', [
            'id' => $course->id,
            'course_code' => null,
            'environment_id' => $this->environment->id,
        ]);
    }

    private function seedCourseWithCode(): Course
    {
        return Course::query()->create([
            'title' => 'Original draft course',
            'slug' => 'original-draft-course',
            'description' => 'Original description.',
            'course_code' => 'CSL-original',
            'created_by' => $this->owner->id,
            'template_id' => $this->template->id,
            'environment_id' => $this->environment->id,
            'status' => 'draft',
        ]);
    }
}
