<?php

use App\Services\TeachingChannels\LearnerBinding;
use App\Services\TeachingChannels\SpaceChannelStore;
use App\Services\TeachingChannels\TeachingBindingWorkflow;
use Illuminate\Encryption\Encrypter;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../app/Services/TeachingChannels/LearnerBinding.php';
require_once __DIR__.'/../../app/Services/TeachingChannels/SpaceChannelStore.php';
require_once __DIR__.'/../../app/Services/TeachingChannels/TeachingBindingWorkflow.php';
require_once __DIR__.'/../../app/Services/TeachingChannels/TelegramWebhookProof.php';
require_once __DIR__.'/../../app/Services/TeachingChannels/WahaWebhookProof.php';

final class TeachingSpacePersistenceTest extends TestCase
{
    public function test_disconnect_and_consent_are_space_scoped(): void
    {
        $old = Facade::getFacadeApplication();
        $container = new Container();
        $capsule = new Manager($container);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);
        $db = $capsule->getConnection();
        $container->instance('db.schema', $db->getSchemaBuilder());
        Facade::clearResolvedInstance('db.schema');
        Facade::setFacadeApplication($container);
        try {
            foreach (['users', 'environments'] as $table) {
                $db->statement("CREATE TABLE $table (id INTEGER PRIMARY KEY)");
                $db->statement("INSERT INTO $table VALUES (1),(2)");
            }
            $migration = require __DIR__.'/../../database/migrations/2026_12_05_230000_create_teaching_channels.php';
            $migration->up();
            $store = new SpaceChannelStore($db);
            $binding = new LearnerBinding($db->getPdo());
            $clock = new DateTimeImmutable();
            $crypt = new Encrypter(random_bytes(32), 'AES-256-CBC');
            $flow = new TeachingBindingWorkflow($db, $crypt);
            foreach ([1, 2] as $space) {
                $cid = $connections[$space] = $store->create($space, 'telegram');
                $claim = $binding->issue($space, $cid, 1, $clock);
                self::assertFalse($store->optIn($space, $cid, 1, $claim, $clock->getTimestamp()));
                $secret = str_repeat($space === 1 ? 'a' : 'b',40);
                $body = json_encode(['update_id'=>10,'message'=>[
                    'chat'=>['type'=>'private','id'=>11], 'from'=>['id'=>11,'is_bot'=>false], 'text'=>'/start '.$claim,
                ]], JSON_THROW_ON_ERROR);
                self::assertFalse($flow->telegram(3 - $space, $cid, $secret, $secret, $body, $clock->getTimestamp()));
                self::assertTrue($flow->telegram($space, $cid, $secret, $secret, $body, $clock->getTimestamp()));
                self::assertFalse($flow->telegram($space, $cid, $secret, $secret, $body, $clock->getTimestamp()));
                self::assertFalse($db->table('teaching_subscriptions')->where('tenant_id', $space)->exists());
                self::assertFalse($store->optIn(3 - $space, $cid, 1, $claim, $clock->getTimestamp()));
                self::assertTrue($store->optIn($space, $cid, 1, $claim, $clock->getTimestamp()));
                self::assertSame('11', $crypt->decrypt($db->table('teaching_subscriptions')->where('tenant_id',$space)->value('encrypted_peer')));
                self::assertFalse($store->optIn($space, $cid, 1, $claim, $clock->getTimestamp()));
            }
            try {
                $binding->issue(1, $connections[2], 1, $clock);
                self::fail('Cross-space claim should be rejected');
            } catch (PDOException $e) {
                self::assertSame('23000', $e->getCode());
            }
            self::assertTrue($store->claimTelegramBot(1, $connections[1], '301'));
            self::assertTrue($store->claimTelegramBot(1, $connections[1], '301'));
            self::assertFalse($store->claimTelegramBot(2, $connections[2], '301'));
            self::assertFalse($store->claimTelegramBot(1, $connections[2], '302'));
            self::assertTrue($store->claimTelegramBot(2, $connections[2], '302'));
            self::assertFalse($store->disconnect(1, $connections[2]));
            self::assertTrue($store->disconnect(1, $connections[1]));
            self::assertSame([2], $db->table('teaching_subscriptions')->pluck('tenant_id')->all());
            self::assertSame('302', $db->table('teaching_connections')->where('tenant_id',2)->value('telegram_bot_id'));
            $claim = $binding->issue(2, $connections[2], 1, $clock);
            $store->optOut(2, $connections[2], 1);
            self::assertFalse($binding->consume($claim, 2, $connections[2], 1, 'encrypted-peer', true, $clock));
            self::assertSame(0, $db->table('teaching_subscriptions')->count());
            $migration->down();
        } finally {
            Facade::clearResolvedInstance('db.schema');
            Facade::setFacadeApplication($old);
        }
    }
}
