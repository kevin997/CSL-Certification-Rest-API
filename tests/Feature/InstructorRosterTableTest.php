<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\EnrollmentController;
use App\Http\Middleware\EnsureAcademyStaff;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InstructorRosterTableTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        foreach ([
            'users' => 'id INTEGER PRIMARY KEY, name TEXT, email TEXT, profile_photo_path TEXT',
            'courses' => 'id INTEGER PRIMARY KEY, environment_id INT, title TEXT, template_id INT, deleted_at TEXT',
            'templates' => 'id INTEGER PRIMARY KEY, environment_id INT, title TEXT, deleted_at TEXT',
            'enrollments' => 'id INTEGER PRIMARY KEY, environment_id INT, user_id INT, course_id INT, status TEXT, progress_percentage INT, created_at TEXT, updated_at TEXT, deleted_at TEXT',
            'environment_user' => 'id INTEGER PRIMARY KEY, environment_id INT, user_id INT, created_at TEXT, updated_at TEXT, joined_at TEXT',
        ] as $table => $columns) {
            DB::statement("CREATE TABLE $table ($columns)");
        }
        session(['current_environment_id' => 71]);
        foreach ([71, 72] as $space) {
            DB::table('courses')->insert(['id' => $space, 'environment_id' => $space, 'title' => "Course $space", 'template_id' => null]);
        }
        foreach (range(1, 21) as $id) {
            $space = $id === 21 ? 72 : 71;
            DB::table('users')->insert(['id' => $id, 'name' => "Learner $id", 'email' => "synthetic_$id@example.test"]);
            DB::table('environment_user')->insert(['id' => $id, 'environment_id' => $space, 'user_id' => $id, 'created_at' => '2026-01-01']);
            if ($id !== 20) {
                DB::table('enrollments')->insert(['id' => $id, 'environment_id' => $space, 'course_id' => $space,
                    'user_id' => $id, 'status' => $id % 2 ? 'completed' : 'enrolled', 'created_at' => '2026-01-01']);
            }
        }
    }

    private function listing(array $params)
    {
        $request = Request::create('/api/enrollments', 'GET', $params);
        $request->attributes->set(EnsureAcademyStaff::ACADEMY_ID, 71);

        return app(EnrollmentController::class)->index($request);
    }

    public function test_roster_pages_are_distinct_and_stable_under_timestamp_ties(): void
    {
        $page1 = $this->listing(['per_page' => 15])->getData(true)['data'];
        $page2 = $this->listing(['page' => 2, 'per_page' => 15])->getData(true)['data'];
        $this->assertSame(20, $page1['total']);
        $this->assertSame(2, $page2['current_page']);
        $this->assertSame(range(19, 5), array_column($page1['data'], 'id'));
        $this->assertSame([4, 3, 2, 1, 'environment-user-20'], array_column($page2['data'], 'id'));
    }

    public function test_search_covers_other_pages_and_members_but_never_the_other_space(): void
    {
        foreach (['synthetic_2@' => [2], 'Learner 20' => ['environment-user-20'],
            'environment-user-20' => ['environment-user-20'], '21@example.test' => [], '%' => [], 'Course 72' => []] as $term => $ids) {
            $this->assertSame($ids, array_column($this->listing(['search' => $term])->getData(true)['data']['data'], 'id'));
        }
        // Searching a course must not add its learners again as no-course members.
        $this->assertSame(19, $this->listing(['search' => 'Course 71'])->getData(true)['data']['total']);
        $this->assertSame(1, $this->listing(['status' => 'completed', 'search' => 'synthetic_3@'])->getData(true)['data']['total']);
        $this->assertSame(0, $this->listing(['status' => 'completed', 'search' => 'synthetic_2@'])->getData(true)['data']['total']);
        $this->assertSame(0, $this->listing(['status' => 'completed', 'search' => 'Learner 20'])->getData(true)['data']['total']);
    }

    public function test_invalid_query_is_rejected(): void
    {
        foreach ([['search' => ['invalid']], ['page' => 0], ['status' => 'unknown']] as $params) {
            $this->assertSame(422, $this->listing($params)->getStatusCode());
        }
    }
}
