<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\Controllers\Api\TemporaryCourseAccessController;
use App\Models\Environment;
use App\Models\User;
use App\Support\Tenancy\EnvironmentContext;
use App\Support\Tenancy\EnvironmentResolver;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Hashing\BcryptHasher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Validator;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\TransientToken;
use PHPUnit\Framework\TestCase;

final class TemporaryCourseAccessConfirmationTest extends TestCase
{
    public function test_confirmation_is_bound_to_cookie_session_and_exact_pilot_origin(): void
    {
        $old = Container::getInstance();
        $oldConnection = \Illuminate\Database\Eloquent\Model::getConnectionResolver();
        $c = new Container;
        Container::setInstance($c);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($c);
        $db = new Manager($c);
        $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->bootEloquent();
        $c->instance('db', $db->getDatabaseManager());
        $cfg = new Repository(['database' => ['default' => 'default', 'connections' => ['default'=> ['driver'=>'sqlite', 'database'=>':memory:']]], 'temporary-course-access' => [
            'enabled' => true, 'host' => 'learn.example.test', 'environment_id' => 7,
            'signing_key' => str_repeat('k', 32),
        ]]);
        $c->instance('config', $cfg);
        $hash = new BcryptHasher(['rounds' => 4]);
        $c->instance('hash', $hash);
        $c->instance('validator', new Factory(new Translator(new ArrayLoader(), 'en'), $c));
        $factory = new \ReflectionClass(\Illuminate\Routing\ResponseFactory::class);
        $c->instance(ResponseFactory::class, $factory->newInstanceWithoutConstructor());
        try {
            DB::statement('CREATE TABLE environments (id INTEGER PRIMARY KEY, is_active BOOLEAN, primary_domain TEXT, domain_verified_at TEXT, deleted_at TEXT NULL)');
            DB::table('environments')->insert(['id' => 7, 'is_active' => true, 'primary_domain' => 'learn.example.test', 'domain_verified_at' => '2026-12-01']);
            $actor = new User();
            $actor->setRawAttributes(['id' => 11, 'password' => $hash->make('fictional instructor password')]);
            $actor->withAccessToken(new TransientToken());
            $space = Environment::query()->findOrFail(7);
            $session = new Store('pilot-fixture', new ArraySessionHandler(60));
            $request = static function (string $password, string $origin) use ($actor, $space, $session): Request {
                $r=Request::create('/api/instructor/temporary-course-access/confirm','POST', [], [], [], [
                    'HTTP_ORIGIN'=>$origin,'CONTENT_TYPE'=>'application/json',
                ], json_encode(['current_password'=>$password]));
                $r->setUserResolver(fn () => $actor);
                $r->setLaravelSession($session);
                $r->attributes->set(EnvironmentResolver::REQUEST_ATTRIBUTE, new EnvironmentContext($space, EnvironmentContext::SOURCE_HOST, 'learn.example.test'));
                return $r;
            };
            $controller = new TemporaryCourseAccessController();
            $this->assertSame(404, $controller->confirm($request('fictional instructor password','https://other.example.test'))->getStatusCode());
            $this->assertSame(403, $controller->confirm($request('wrong','https://learn.example.test'))->getStatusCode());
            $this->assertFalse($session->has('temporary_course_access_confirmed'));
            $actor->withAccessToken(new PersonalAccessToken());
            $this->assertSame(404, $controller->confirm($request('fictional instructor password','https://learn.example.test'))->getStatusCode());
            $actor->withAccessToken(new TransientToken());
            $response = $controller->confirm($request('fictional instructor password','https://learn.example.test'));
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame(['confirmed'=>true], $response->getData(true));
            $this->assertSame(11, $session->get('temporary_course_access_confirmed.instructor'));
            $this->assertSame(7, $session->get('temporary_course_access_confirmed.space'));
            $this->assertFalse($session->has('auth.password_confirmed_at'));
            $this->assertStringNotContainsString('fictional instructor password', json_encode($session->all()));
        } finally {
            DB::disconnect();
            if ($oldConnection) {
                \Illuminate\Database\Eloquent\Model::setConnectionResolver($oldConnection);
            } else {
                \Illuminate\Database\Eloquent\Model::unsetConnectionResolver();
            }
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($old);
            Container::setInstance($old);
        }
    }
}
