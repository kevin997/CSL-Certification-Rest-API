<?php

namespace Tests\Unit;

use App\Services\TeachingChannels\TelegramWebhookProof as Tg;
use App\Services\TeachingChannels\WahaWebhookProof as Wa;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../app/Services/TeachingChannels/TelegramWebhookProof.php';
require_once __DIR__.'/../../app/Services/TeachingChannels/WahaWebhookProof.php';

final class TeachingChannelWebhookProofTest extends TestCase
{
    public function test_telegram_trusts_connection_secret_and_direct_sender_only(): void
    {
        $s = str_repeat('a', 40);
        $d = ['update_id'=>12,'message'=>['from'=>['id'=>42,'is_bot'=>false], 'chat'=>['id'=>42,'type'=>'private'], 'text'=>'/start '.str_repeat('A',43)]];
        $verify = fn ($d) => Tg::verify(11,12,$s,$s,json_encode($d));
        self::assertSame('42',$verify($d)['peer']);
        self::assertNull(Tg::verify(21,22,str_repeat('b',40),$s,json_encode($d)));
        $d['message']['forward_origin'] = ['type'=>'user'];
        self::assertNull($verify($d));
        unset($d['message']['forward_origin']);
        $d['message']['chat']['type'] = 'group';
        self::assertNull($verify($d));
    }

    public function test_waha_requires_signature_session_and_direct_incoming_message(): void
    {
        $s = str_repeat('z',40);
        $d = ['event'=>'message','id'=>'evt_test','session'=>'teach-a','payload'=>['fromMe'=>false,'from'=>'15550101234@c.us','body'=>str_repeat('Z',43)]];
        $raw = json_encode($d);
        $sig = hash_hmac('sha512',$raw,$s);
        self::assertSame(11,Wa::verify(11,12,'teach-a',$s,'sha512',$sig,$raw)['tenant']);
        self::assertSame('15550101234@c.us', Wa::verify(11,12,'teach-a',$s,'sha512',$sig,$raw)['peer']);
        $lid = $d;
        $lid['payload']['from'] = '111111111111111@lid';
        $lidRaw = json_encode($lid, JSON_THROW_ON_ERROR);
        self::assertSame('111111111111111@lid', Wa::verify(11,12,'teach-a',$s,'sha512',hash_hmac('sha512',$lidRaw,$s),$lidRaw)['peer']);
        self::assertNull(Wa::verify(21,22,'teach-b',$s,'sha512',$sig,$raw));
        self::assertNull(Wa::verify(11,12,'teach-a',$s,'sha512',$sig,$raw.' '));
        self::assertNull(Wa::verify(21,22,'teach-a',str_repeat('b',40),'sha512',$sig,$raw));
        foreach ([['fromMe'=>true],['from'=>'123@g.us'],['isForwarded'=>true]] as $changes) {
            $copy=$d; $copy['payload']=array_replace($d['payload'],$changes); $r=json_encode($copy);
            self::assertNull(Wa::verify(11,12,'teach-a',$s,'sha512',hash_hmac('sha512',$r,$s),$r));
        }
    }
}
