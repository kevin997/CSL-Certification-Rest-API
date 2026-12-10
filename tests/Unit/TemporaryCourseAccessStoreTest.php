<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Learner\CourseAccessEligibility;
use App\Services\Learner\PaidCoursePeriods;
use App\Services\Learner\TemporaryCourseAccess;
use App\Services\Learner\TemporaryCourseReader;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

final class TemporaryCourseAccessStoreTest extends TestCase
{
    private const HOST = 'learn.example.test';
    private TemporaryCourseAccess $access;
    private ?Container $originalContainer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalContainer = Container::getInstance();
        $container = new Container();
        Container::setInstance($container);
        $capsule = new Manager($container);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->bootEloquent();
        $container->instance('db', $capsule->getDatabaseManager());
        $container->instance('db.schema', $capsule->getConnection()->getSchemaBuilder());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);

        // Synthetic catalog/roster tables; use the actual Eloquent policy and feature schema fixture.
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, role VARCHAR(32))');
        DB::statement('CREATE TABLE environments (id INTEGER PRIMARY KEY, owner_id INTEGER, is_active BOOLEAN, deleted_at TIMESTAMP NULL)');
        DB::statement('CREATE TABLE environment_user (id INTEGER PRIMARY KEY, environment_id INTEGER, user_id INTEGER, role VARCHAR(32))');
        DB::statement('CREATE TABLE templates (id INTEGER PRIMARY KEY, environment_id INTEGER, status TEXT, deleted_at TIMESTAMP NULL)');
        DB::statement('CREATE TABLE courses (id INTEGER PRIMARY KEY, environment_id INTEGER, title TEXT, created_by INTEGER, status VARCHAR(32), template_id INTEGER, deleted_at TIMESTAMP NULL)');
        DB::statement('CREATE TABLE enrollments (id INTEGER PRIMARY KEY, environment_id INTEGER, user_id INTEGER, course_id INTEGER, status VARCHAR(32), is_provisional BOOLEAN, subscription_only BOOLEAN, deleted_at TIMESTAMP NULL)');
        (require __DIR__.'/../Fixtures/temporary-course-access/schema.php')->up();

        DB::table('users')->insert([['id' => 11, 'role' => 'individual_teacher'], ['id' => 13, 'role' => 'learner'], ['id' => 19, 'role' => 'company_teacher']]);
        DB::table('environments')->insert([['id' => 7, 'owner_id' => 11, 'is_active' => true], ['id' => 8, 'owner_id' => 19, 'is_active' => true]]);
        DB::table('environment_user')->insert([
            ['environment_id' => 7, 'user_id' => 11, 'role' => 'owner'],
            ['environment_id' => 7, 'user_id' => 13, 'role' => 'learner'],
            ['environment_id' => 7, 'user_id' => 19, 'role' => 'company_teacher'],
            ['environment_id' => 8, 'user_id' => 13, 'role' => 'learner'],
        ]);
        DB::table('templates')->insert(['id' => 18, 'environment_id' => 7, 'status' => 'published']);
        DB::table('courses')->insert(['id' => 14, 'environment_id' => 7, 'title' => 'Safe course', 'created_by' => 11, 'status' => 'published', 'template_id' => 18]);
        DB::table('enrollments')->insert(['id' => 12, 'environment_id' => 7, 'user_id' => 13, 'course_id' => 14, 'status' => 'enrolled', 'is_provisional' => false, 'subscription_only' => false]);
        $this->access = new TemporaryCourseAccess(new CourseAccessEligibility(new PaidCoursePeriods()));
    }

    protected function tearDown(): void
    {
        DB::disconnect();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->originalContainer);
        Container::setInstance($this->originalContainer);
        parent::tearDown();
    }

    public function test_it_issues_only_for_the_course_owner_and_rechecks_entitlement_on_read(): void
    {
        $start = $this->access->start(7, self::HOST, 1000);
        $ref = $start['reference'];
        $this->assertNull($this->access->approve(7, self::HOST, $ref, 19, 12, 13, 14, 1001));
        $this->assertNull($this->access->approve(8, self::HOST, $ref, 11, 12, 13, 14, 1001));
        DB::table('enrollments')->where('id', 12)->update(['is_provisional' => true]);
        $this->assertNull($this->access->approve(7, self::HOST, $ref, 11, 12, 13, 14, 1002));
        DB::table('enrollments')->where('id', 12)->update(['is_provisional' => false]);
        $code = $this->access->approve(7, self::HOST, $ref, 11, 12, 13, 14, 1003);
        $this->assertNotNull($code);
        $secret = $this->access->redeem(7, self::HOST, $ref, $start['browser_secret'], $code, 1004);
        $this->assertNotNull($secret);
        $this->assertNull($this->access->redeem(7, self::HOST, $ref, $start['browser_secret'], $code, 1005));
        $this->assertTrue($this->access->allowsRead(7, self::HOST, $ref, 14, $secret, 1005));
        $this->assertFalse($this->access->allowsRead(7, self::HOST, $ref, 15, $secret, 1005));
        $this->assertFalse($this->access->allowsRead(8, self::HOST, $ref, 14, $secret, 1005));
        DB::table('enrollments')->where('id', 12)->update(['status' => 'cancelled']);
        $this->assertFalse($this->access->allowsRead(7, self::HOST, $ref, 14, $secret, 1006));
        $this->assertFalse($this->access->revoke(7, self::HOST, $ref, 19, 1006));
        $this->assertTrue($this->access->revoke(7, self::HOST, $ref, 11, 1006));
        $events = DB::table('temporary_course_access_events')->where('reference', $ref)->get();
        $this->assertSame(['approved', 'redeemed', 'revoked'], $events->pluck('action')->all());
        $this->assertStringNotContainsString($secret, $events->toJson());
        $this->assertStringNotContainsString($code, $events->toJson());
        $this->assertStringNotContainsString($start['browser_secret'], $events->toJson());
    }

    public function test_approval_and_redeem_are_bounded_and_rolled_back_when_audit_fails(): void
    {
        $start = $this->access->start(7, self::HOST, 1000);
        $ref = $start['reference'];
        DB::statement("CREATE TRIGGER audit_failure BEFORE INSERT ON temporary_course_access_events BEGIN SELECT RAISE(ABORT, 'audit unavailable'); END");
        try {
            $this->access->approve(7, self::HOST, $ref, 11, 12, 13, 14, 1001);
            $this->fail('Expected audit failure');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertNull(DB::table('temporary_course_access')->where('reference', $ref)->value('issuer_id'));
        }
        DB::statement('DROP TRIGGER audit_failure');
        $code = $this->access->approve(7, self::HOST, $ref, 11, 12, 13, 14, 1002);
        $this->assertNotNull($code);
        for ($i = 0; $i < 5; $i++) {
            $this->assertNull($this->access->redeem(7, self::HOST, $ref, $start['browser_secret'], str_repeat('0', 19), 1003));
        }
        $this->assertSame(5, (int) DB::table('temporary_course_access')->where('reference', $ref)->value('attempts'));
        $this->assertNull($this->access->redeem(7, self::HOST, $ref, $start['browser_secret'], $code, 1003));
        $this->assertSame(1, DB::table('temporary_course_access_events')->where('reference', $ref)->count());
    }
    public function test_an_unrelated_browser_cannot_spend_the_learners_code_attempts(): void
    {
        $start = $this->access->start(7, self::HOST, 1000);
        $other = $this->access->start(7, self::HOST, 1000);
        $ref = $start['reference'];
        $code = $this->access->approve(7, self::HOST, $ref, 11, 12, 13, 14, 1001);
        $this->assertNotNull($code);
        for ($i = 0; $i < 6; $i++) {
            $this->assertNull($this->access->redeem(7, self::HOST, $ref, $other['browser_secret'], $code, 1002));
        }
        $this->assertSame(0, (int) DB::table('temporary_course_access')->where('reference', $ref)->value('attempts'));
        $secret = $this->access->redeem(7, self::HOST, $ref, $start['browser_secret'], $code, 1002);
        $this->assertNotNull($secret);
        $this->assertTrue($this->access->allowsRead(7, self::HOST, $ref, 14, $secret, 1003));
    }

    public function test_subscription_only_requires_a_verified_paid_period_and_denies_immediately_after_refund(): void
    {
        DB::statement("CREATE TABLE paid_course_periods (id INTEGER PRIMARY KEY, environment_id INTEGER, user_id INTEGER, course_id INTEGER, order_item_id INTEGER, transaction_id INTEGER, product_subscription_id INTEGER, starts_at TIMESTAMP, ends_at TIMESTAMP)");
        DB::statement("CREATE TABLE product_subscriptions (id INTEGER PRIMARY KEY, environment_id INTEGER, user_id INTEGER, product_id INTEGER, status TEXT)");
        DB::statement("CREATE TABLE order_items (id INTEGER PRIMARY KEY, order_id INTEGER, product_id INTEGER, subscription_id INTEGER, deleted_at TIMESTAMP)");
        DB::statement("CREATE TABLE orders (id INTEGER PRIMARY KEY, environment_id INTEGER, user_id INTEGER, status TEXT, deleted_at TIMESTAMP)");
        DB::statement("CREATE TABLE transactions (id INTEGER PRIMARY KEY, order_id INTEGER, environment_id INTEGER, status TEXT, verified_at TIMESTAMP, paid_at TIMESTAMP, refunded_at TIMESTAMP, deleted_at TIMESTAMP)");
        DB::table('enrollments')->where('id', 12)->update(['subscription_only' => true]);
        $start = $this->access->start(7, self::HOST, 1000);
        $ref = $start['reference'];
        $this->assertNull($this->access->approve(7, self::HOST, $ref, 11, 12, 13, 14, 1001));
        DB::table('product_subscriptions')->insert(['id' => 1, 'environment_id' => 7, 'user_id' => 13, 'product_id' => 2, 'status' => 'active']);
        DB::table('orders')->insert(['id' => 3, 'environment_id' => 7, 'user_id' => 13, 'status' => 'completed']);
        DB::table('order_items')->insert(['id' => 4, 'order_id' => 3, 'product_id' => 2, 'subscription_id' => 1]);
        DB::table('transactions')->insert(['id' => 5, 'order_id' => 3, 'environment_id' => 7, 'status' => 'completed', 'verified_at' => now()->subHour(), 'paid_at' => now()->subHour()]);
        DB::table('paid_course_periods')->insert([
            'id' => 6, 'environment_id' => 7, 'user_id' => 13, 'course_id' => 14,
            'order_item_id' => 4, 'transaction_id' => 5, 'product_subscription_id' => 1,
            'starts_at' => now()->subHour(), 'ends_at' => now()->subSecond(),
        ]);
        $this->assertNull($this->access->approve(7, self::HOST, $ref, 11, 12, 13, 14, 1001));
        DB::table('paid_course_periods')->where('id', 6)->update(['ends_at' => now()->addHour()]);
        $code = $this->access->approve(7, self::HOST, $ref, 11, 12, 13, 14, 1002);
        $this->assertNotNull($code);
        $secret = $this->access->redeem(7, self::HOST, $ref, $start['browser_secret'], $code, 1003);
        $this->assertNotNull($secret);
        $this->assertTrue($this->access->allowsRead(7, self::HOST, $ref, 14, $secret, 1004));
        DB::table('transactions')->where('id', 5)->update(['refunded_at' => now()]);
        $this->assertFalse($this->access->allowsRead(7, self::HOST, $ref, 14, $secret, 1005));
    }

    public function test_reader_projects_only_published_unrestricted_plain_text_and_revoke_blocks_it(): void
    {
        DB::statement('CREATE TABLE blocks (id INTEGER PRIMARY KEY, template_id INTEGER, status TEXT, "order" INTEGER, deleted_at TIMESTAMP NULL)');
        DB::statement('CREATE TABLE activities (id INTEGER PRIMARY KEY, block_id INTEGER, content_type TEXT, content_id INTEGER, type TEXT, status TEXT, "order" INTEGER, conditions TEXT, settings TEXT, title TEXT, deleted_at TIMESTAMP NULL)');
        DB::statement('CREATE TABLE text_contents (id INTEGER PRIMARY KEY, activity_id INTEGER, format TEXT, content TEXT, deleted_at TIMESTAMP NULL)');
        DB::table('blocks')->insert([['id' => 61, 'template_id' => 18, 'status' => 'published', 'order' => 0], ['id' => 62, 'template_id' => 18, 'status' => 'draft', 'order' => 1], ['id' => 63, 'template_id' => 21, 'status' => 'published', 'order' => 0]]);
        $insert = function (int $id, array $changes = [], string $format = 'plain'): void {
            DB::table('activities')->insert(array_replace([
                'id' => $id, 'block_id' => 61, 'status' => 'published',
                'type' => 'text', 'content_type' => \App\Models\TextContent::class, 'content_id' => 100 + $id,
                'order' => $id, 'conditions' => null, 'settings' => null, 'title' => 'Item '.$id,
            ], $changes));
            DB::table('text_contents')->insert(['id' => 100 + $id, 'activity_id' => $id, 'format' => $format, 'content' => 'Text '.$id]);
        };
        $insert(1);
        $insert(2, ['conditions' => '{"opens":"later"}']);
        $insert(3, ['settings' => '{"visibility":"private"}']);
        $insert(4, [], 'html');
        $insert(5, ['block_id' => 62]);
        $insert(6, ['block_id' => 63]);
        $insert(7, ['status' => 'draft']);
        $insert(8, ['content_id' => 999]);
        $insert(9, ['type' => 'documentation']);
        $start = $this->access->start(7, self::HOST, 1000);
        $ref = $start['reference'];
        $reader = new TemporaryCourseReader($this->access);
        $this->assertNull($reader->read(7, self::HOST, $ref, 14, $start['browser_secret'], 1001));
        $code = $this->access->approve(7, self::HOST, $ref, 11, 12, 13, 14, 1001);
        $this->assertNotNull($code);
        $secret = $this->access->redeem(7, self::HOST, $ref, $start['browser_secret'], $code, 1002);
        $this->assertNotNull($secret);
        $this->assertSame(['title' => 'Safe course', 'items' => [['title' => 'Item 1', 'text' => 'Text 1']]],
            $reader->read(7, self::HOST, $ref, 14, $secret, 1003));
        $this->assertNull($reader->read(7, self::HOST, $ref, 15, $secret, 1003));
        $this->assertNull($reader->read(8, self::HOST, $ref, 14, $secret, 1003));
        $this->assertTrue($this->access->revoke(7, self::HOST, $ref, 11, 1004));
        $this->assertNull($reader->read(7, self::HOST, $ref, 14, $secret, 1004));
    }

}
