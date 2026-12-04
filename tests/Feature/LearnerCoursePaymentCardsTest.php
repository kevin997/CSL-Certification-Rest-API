<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Learner\CourseController;
use App\Http\Controllers\Api\Learner\DashboardController;
use App\Models\User;
use App\Services\Learner\CoursePaymentCards;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LearnerCoursePaymentCardsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Synthetic, disposable fixture; deliberately never use a workspace database.
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        foreach ([
            'orders' => 'id INTEGER PRIMARY KEY, environment_id INT, user_id INT, type TEXT, status TEXT, sales_form_submission_id INT, total_amount INT, created_at TEXT, deleted_at TEXT',
            'order_items' => 'id INTEGER PRIMARY KEY, order_id INT, product_id INT, total INT, deleted_at TEXT',
            'transactions' => 'order_id INT, status TEXT, paid_at TEXT, gateway_status TEXT',
            'products' => 'id INTEGER PRIMARY KEY, environment_id INT, deleted_at TEXT',
            'product_courses' => 'product_id INT, course_id INT',
            'sales_form_submissions' => 'id INTEGER PRIMARY KEY, environment_id INT, user_id INT, sales_form_id INT, status TEXT',
            'courses' => 'id INTEGER PRIMARY KEY, environment_id INT, template_id INT, title TEXT, description TEXT, created_at TEXT, deleted_at TEXT',
            'enrollments' => 'id INTEGER PRIMARY KEY, environment_id INT, user_id INT, course_id INT, enrolled_at TEXT, progress_percentage INT, status TEXT, sales_form_id INT, is_provisional INT, last_activity_at TEXT, deleted_at TEXT',
            'templates' => 'id INTEGER PRIMARY KEY, title TEXT, description TEXT, deleted_at TEXT',
            'activity_completions' => 'id INTEGER PRIMARY KEY, enrollment_id INT, completed_at TEXT, deleted_at TEXT',
        ] as $table => $columns) {
            DB::statement("CREATE TABLE $table ($columns)");
        }
        session(['current_environment_id' => 7]);
        $user = new User;
        $user->id = 13;
        $this->actingAs($user);
    }

    private function course(int $id): void
    {
        DB::table('courses')->insert(['id' => $id, 'environment_id' => 7, 'title' => "Course $id", 'created_at' => '2026-01-01']);
        DB::table('products')->insert(['id' => $id, 'environment_id' => 7]);
        DB::table('product_courses')->insert(['course_id' => $id, 'product_id' => $id]);
    }

    private function order(int $id, int $course, array $changes = []): void
    {
        DB::table('orders')->insert(array_merge(['id' => $id, 'environment_id' => 7, 'user_id' => 13, 'type' => 'storefront', 'status' => 'pending', 'total_amount' => 100], $changes));
        DB::table('order_items')->insert(['order_id' => $id, 'product_id' => $course, 'total' => 100]);
    }

    private function enroll(int $course, bool $provisional, ?int $form = null): void
    {
        DB::table('enrollments')->insert(['environment_id' => 7, 'user_id' => 13, 'course_id' => $course, 'status' => 'enrolled', 'is_provisional' => (int) $provisional, 'sales_form_id' => $form]);
    }

    private function listCards(int $perPage = 80): array
    {
        $response = app(CourseController::class)->index(Request::create('/api/learner/courses', 'GET', ['per_page' => $perPage]), new CoursePaymentCards);

        return $response->getData(true)['data'];
    }

    public function test_course_and_dashboard_contract_returns_pending_purchase_once_without_creating_enrollment(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->course($id);
        }
        $this->order(101, 1);
        DB::table('sales_form_submissions')->insert(['id' => 5, 'environment_id' => 7, 'user_id' => 13, 'sales_form_id' => 50, 'status' => 'pending']);
        $this->enroll(2, true, 50);
        $this->order(102, 2, ['type' => 'sales_form', 'sales_form_submission_id' => 5]);
        $this->enroll(3, false);
        $this->order(103, 3);
        $list = $this->listCards();
        $cards = collect($list['data'])->keyBy('id');
        $this->assertSame(3, $list['total']);
        $this->assertSame(1, count($this->listCards(1)['data']));
        $this->assertSame([], $cards[1]['enrollments']);
        $this->assertSame(['state' => 'payment_required', 'order_id' => 101], $cards[1]['payment_access']);
        $this->assertSame(102, $cards[2]['payment_access']['order_id']);
        $this->assertNull($cards[3]['payment_access']);
        $dashboard = app(DashboardController::class)->index(Request::create('/api/learner/dashboard'), new CoursePaymentCards)->getData(true)['data'];
        $this->assertSame([1], array_column($dashboard['pending_payment_courses'], 'id'));
        $this->assertSame(101, $dashboard['pending_payment_courses'][0]['payment_access']['order_id']);
        $this->assertSame(102, collect($dashboard['recent_enrollments'])->firstWhere('course_id', 2)['payment_access']['order_id']);
        $this->assertSame(2, DB::table('enrollments')->count());
    }

    public function test_foreign_terminal_free_deleted_wrong_form_and_ambiguous_attempts_do_not_get_resumable_links(): void
    {
        foreach (range(1, 14) as $course) {
            $this->course($course);
        }
        foreach ([
            1 => ['user_id' => 14], 2 => ['environment_id' => 8], 3 => ['status' => 'cancelled'],
            4 => ['status' => 'refunded'], 5 => ['status' => 'processing'], 6 => ['status' => 'failed'],
            7 => ['total_amount' => 0], 8 => ['deleted_at' => '2026-01-01'], 9 => [],
            10 => [], 11 => [], 12 => ['status' => 'completed'], 13 => [], 14 => [],
        ] as $id => $override) {
            $this->order($id, $id, $override);
        }
        DB::table('products')->where('id', 9)->update(['environment_id' => 8]);
        DB::table('order_items')->where('order_id', 10)->update(['deleted_at' => '2026-01-01']);
        DB::table('order_items')->where('order_id', 11)->update(['total' => 0]);
        $this->order(120, 12);
        $this->order(130, 13);
        $this->enroll(14, true, 101);
        DB::table('sales_form_submissions')->insert(['id' => 91, 'environment_id' => 7, 'user_id' => 13, 'sales_form_id' => 102, 'status' => 'pending']);
        $this->order(140, 14, ['type' => 'sales_form', 'sales_form_submission_id' => 91]);
        $cards = collect($this->listCards()['data'])->keyBy('id');
        $this->assertEqualsCanonicalizing([13, 14], $cards->keys()->all());
        foreach ([13, 14] as $id) {
            $this->assertSame(['state' => 'payment_required', 'order_id' => null], $cards[$id]['payment_access']);
        }
        $this->order(141, 14, ['status' => 'completed']);
        $this->assertSame(['state' => 'payment_required', 'order_id' => null],
            collect($this->listCards()['data'])->firstWhere('id', 14)['payment_access']);
        DB::table('orders')->where('id', 141)->update(['status' => 'processing']);
        $this->assertSame(['state' => 'payment_required', 'order_id' => null],
            collect($this->listCards()['data'])->firstWhere('id', 14)['payment_access']);
        DB::table('enrollments')->where('course_id', 14)->update(['is_provisional' => false, 'status' => 'active']);
        $this->assertNull(collect($this->listCards()['data'])->firstWhere('id', 14)['payment_access']);
    }

    public function test_stale_pending_orders_with_local_payment_evidence_never_offer_a_second_collection(): void
    {
        foreach (['completed', 'processing', 'disputed', 'unrecognized', 'pending', 'failed', 'cancelled', 'pending', 'pending'] as $offset => $status) {
            $id = $offset + 1;
            $this->course($id);
            $this->order($id, $id);
            DB::table('transactions')->insert(['order_id' => $id, 'status' => $status, 'paid_at' => $id === 8 ? '2026-01-01' : null, 'gateway_status' => $id === 9 ? 'SUCCESS' : null]);
        }
        $this->assertEqualsCanonicalizing([5, 6, 7], array_column($this->listCards()['data'], 'id'));
    }

    public function test_payment_order_query_count_is_constant_for_larger_page(): void
    {
        for ($id = 1; $id <= 25; $id++) {
            $this->course($id);
            $this->order($id, $id);
        }
        DB::enableQueryLog();
        $counts = [];
        foreach ([1, 25] as $size) {
            DB::flushQueryLog();
            $this->listCards($size);
            $counts[] = collect(DB::getQueryLog())->filter(fn ($entry) => str_contains($entry['query'], 'product_courses'))->count();
        }
        $this->assertSame([3, 3], $counts);
    }
}
