<?php

namespace Tests\Feature;

use App\Models\Question;
use App\Models\Room;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GameApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'reverb.apps.apps.0.key' => 'test-key',
            'reverb.apps.apps.0.secret' => 'test-secret',
        ]);
    }

    /** a fake public key: 65 bytes as base64 */
    private const KEY = 'BAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';

    private function joinAs(string $code, string $sk, array $extra = [])
    {
        return $this->postJson('/api/rooms/auth', $extra + [
            'socket_id' => '123.456', 'channel_name' => 'presence-room.'.$code, 'sk' => $sk, 'ek' => self::KEY,
        ]);
    }

    private function secret(string $s): string
    {
        return str_pad($s, 24, 'x');
    }

    public function test_content_is_seeded_and_served(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->getJson('/api/content')
            ->assertOk()
            ->assertJsonStructure(['questions' => [['id', 'c', 'q', 'a', 'alt', 'd']], 'prompts', 'words']);

        $this->assertGreaterThan(100, Question::count());

        // Second request is served from the cache and must still be real data.
        $this->getJson('/api/content')
            ->assertOk()
            ->assertJsonPath('questions.0.id', Question::active()->orderBy('id')->value('id'));
    }

    public function test_seeder_can_run_twice_without_duplicates(): void
    {
        $this->seed(DatabaseSeeder::class);
        $count = Question::count();
        $this->seed(DatabaseSeeder::class);

        $this->assertSame($count, Question::count());
    }

    public function test_host_gets_host_role_and_others_get_player_role(): void
    {
        $room = $this->postJson('/api/rooms')->assertCreated()->json();
        $channel = 'presence-room.'.$room['code'];

        $host = $this->postJson('/api/rooms/auth', [
            'socket_id' => '123.456', 'channel_name' => $channel, 'sk' => $this->secret('host'), 'ek' => self::KEY, 'vk' => self::KEY,
            'host_token' => $room['host_token'],
        ])->assertOk()->json();

        $player = $this->postJson('/api/rooms/auth', [
            'socket_id' => '123.789', 'channel_name' => $channel, 'sk' => $this->secret('nora'), 'ek' => self::KEY, 'name' => 'نورة', 'host_token' => 'wrong',
        ])->assertOk()->json();

        $hostInfo = json_decode($host['channel_data'], true);
        $playerInfo = json_decode($player['channel_data'], true);
        $this->assertSame('host', $hostInfo['user_info']['role']);
        $this->assertSame(self::KEY, $hostInfo['user_info']['vk']);
        $this->assertSame('player', $playerInfo['user_info']['role']);
        $this->assertSame(self::KEY, $playerInfo['user_info']['ek']);
        // the id comes from the phone's secret, never from something others can see
        $this->assertMatchesRegularExpression('/^p-[a-f0-9]{16}$/', $playerInfo['user_id']);
        $this->assertStringNotContainsString($this->secret('nora'), $player['channel_data']);

        // Signature matches the Pusher protocol.
        $expected = 'test-key:'.hash_hmac('sha256', "123.789:{$channel}:{$player['channel_data']}", 'test-secret');
        $this->assertSame($expected, $player['auth']);
    }

    public function test_unknown_room_is_rejected(): void
    {
        $this->getJson('/api/rooms/ZZZZ')->assertNotFound();
        $this->joinAs('ZZZZ', $this->secret('a'))->assertNotFound();
    }

    public function test_drawings_round_trip_and_are_cleaned(): void
    {
        Room::create(['code' => 'ABCD', 'host_token_hash' => hash('sha256', 'x'), 'last_active_at' => now()]);

        $id = $this->postJson('/api/rooms/ABCD/drawings', [
            'strokes' => [['c' => 1, 'w' => 2, 'p' => [10, 20, 5000, -3]], ['c' => 9, 'p' => [1]]],
        ])->assertCreated()->json('id');

        $this->getJson("/api/drawings/{$id}")
            ->assertOk()
            ->assertExactJson(['strokes' => [['c' => 1, 'w' => 2, 'p' => [10, 20, 1000, 0]]]]);
    }

    public function test_admin_is_hidden_without_a_password_and_locked_with_one(): void
    {
        config(['services.admin.password' => null]);
        $this->get('/admin/questions')->assertNotFound();

        config(['services.admin.password' => 'secret']);
        $this->get('/admin/questions')->assertRedirect('/admin/login');
        $this->post('/admin/login', ['password' => 'secret'])->assertRedirect('/admin/questions');
        $this->get('/admin/questions')->assertOk();
    }

    public function test_kicked_player_cannot_rejoin_and_only_host_can_kick(): void
    {
        $room = $this->postJson('/api/rooms')->assertCreated()->json();
        $join = fn (string $sk) => $this->joinAs($room['code'], $this->secret($sk), ['name' => 'سعود']);

        $id = substr(json_decode($join('kick')->assertOk()->json('channel_data'), true)['user_id'], 2);
        $this->postJson("/api/rooms/{$room['code']}/kick", ['host_token' => 'wrong', 'uid' => $id])->assertForbidden();
        $this->postJson("/api/rooms/{$room['code']}/kick", ['host_token' => $room['host_token'], 'uid' => $id])->assertOk();

        $join('kick')->assertForbidden();
        $join('other')->assertOk();
    }

    public function test_rude_nicknames_are_refused(): void
    {
        $room = $this->postJson('/api/rooms')->assertCreated()->json();
        $auth = fn (string $name) => $this->joinAs($room['code'], $this->secret('name'), ['name' => $name]);

        $auth('ش ر م و ط')->assertStatus(422);
        $auth('f u c k')->assertStatus(422);
        $auth('عبدالله')->assertOk();
        $auth('زبدة')->assertOk();
    }

    public function test_host_keeps_room_alive(): void
    {
        $room = $this->postJson('/api/rooms')->assertCreated()->json();

        $this->postJson("/api/rooms/{$room['code']}/alive", ['host_token' => $room['host_token']])->assertOk();
        $this->postJson("/api/rooms/{$room['code']}/alive", ['host_token' => 'nope'])->assertForbidden();
    }

    public function test_privacy_page_and_security_headers(): void
    {
        $this->get('/privacy')->assertOk()->assertSee('سياسة الخصوصية')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->get('/no-such-page')->assertNotFound()->assertSee('العودة للصفحة الرئيسية');
    }

    public function test_host_must_bring_a_signing_key(): void
    {
        $room = $this->postJson('/api/rooms')->assertCreated()->json();
        $this->joinAs($room['code'], $this->secret('h'), ['host_token' => $room['host_token']])->assertStatus(422);
        $this->joinAs($room['code'], $this->secret('p'), ['ek' => 'not-a-key'])->assertStatus(422);
    }

    public function test_selfies_are_stored_encrypted_and_only_while_the_room_is_open(): void
    {
        $room = $this->postJson('/api/rooms')->assertCreated()->json();
        $cipher = base64_encode(random_bytes(600));

        // a plain picture is refused: the phone must encrypt it first
        $this->postJson("/api/rooms/{$room['code']}/avatars", ['sk' => $this->secret('nora'), 'image' => 'data:image/jpeg;base64,AAAA'])->assertStatus(422);

        $id = $this->postJson("/api/rooms/{$room['code']}/avatars", ['sk' => $this->secret('nora'), 'd' => $cipher])->assertCreated()->json('id');
        $got = $this->get("/api/avatars/{$id}")->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(base64_decode($cipher), $got->getContent());

        // only its owner (or the big screen) may delete it
        $this->deleteJson("/api/rooms/{$room['code']}/avatars/{$id}", ['sk' => $this->secret('other')])->assertForbidden();
        $this->deleteJson("/api/rooms/{$room['code']}/avatars/{$id}", ['sk' => $this->secret('nora')])->assertOk();
        $this->get("/api/avatars/{$id}")->assertNotFound();

        // ending the room deletes everything in it
        $id = $this->postJson("/api/rooms/{$room['code']}/avatars", ['sk' => $this->secret('nora'), 'd' => $cipher])->assertCreated()->json('id');
        $this->postJson("/api/rooms/{$room['code']}/drawings", ['strokes' => [['c' => 1, 'w' => 2, 'p' => [1, 2, 3, 4]]]])->assertCreated();
        $this->deleteJson("/api/rooms/{$room['code']}", ['host_token' => 'wrong'])->assertForbidden();
        $this->deleteJson("/api/rooms/{$room['code']}", ['host_token' => $room['host_token']])->assertOk();
        $this->get("/api/avatars/{$id}")->assertNotFound();
        $this->assertSame(0, \App\Models\Avatar::count());
        $this->assertSame(0, \App\Models\Drawing::count());
        $this->getJson("/api/rooms/{$room['code']}")->assertNotFound();
    }

    public function test_a_room_whose_screen_is_gone_expires_with_its_pictures(): void
    {
        $room = $this->postJson('/api/rooms')->assertCreated()->json();
        $this->postJson("/api/rooms/{$room['code']}/avatars", ['sk' => $this->secret('nora'), 'd' => base64_encode(random_bytes(600))])->assertCreated();

        $this->travel(Room::IDLE_MINUTES + 1)->minutes();
        $this->getJson("/api/rooms/{$room['code']}")->assertNotFound();
        $this->assertSame(0, Room::count());
        $this->assertSame(0, \App\Models\Avatar::count());
    }

    public function test_kicking_deletes_the_players_picture(): void
    {
        $room = $this->postJson('/api/rooms')->assertCreated()->json();
        $id = substr(json_decode($this->joinAs($room['code'], $this->secret('saud'))->json('channel_data'), true)['user_id'], 2);
        $this->postJson("/api/rooms/{$room['code']}/avatars", ['sk' => $this->secret('saud'), 'd' => base64_encode(random_bytes(600))])->assertCreated();

        $this->postJson("/api/rooms/{$room['code']}/kick", ['host_token' => $room['host_token'], 'uid' => $id])->assertOk();
        $this->assertSame(0, \App\Models\Avatar::count());
        $this->postJson("/api/rooms/{$room['code']}/avatars", ['sk' => $this->secret('saud'), 'd' => base64_encode(random_bytes(600))])->assertForbidden();
    }

    public function test_client_errors_are_logged_without_personal_data(): void
    {
        $this->postJson('/api/errors', ['m' => 'TypeError: x is undefined', 'game' => 'mafia', 'ph' => 'mnight', 'role' => 'player'])->assertStatus(202);
        $this->postJson('/api/errors', ['m' => 'x', 'game' => 'Robert"); DROP'])->assertStatus(422);
    }

    public function test_game_page_has_a_content_security_policy_with_a_nonce(): void
    {
        $res = $this->get('/')->assertOk();
        $csp = (string) $res->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("object-src 'none'", $csp);
        preg_match("/'nonce-([^']+)'/", $csp, $m);
        $this->assertNotEmpty($m[1] ?? null);
        $res->assertSee('nonce="'.$m[1].'"', false);
        $res->assertDontSee('fonts.googleapis.com');
    }

    public function test_bots_are_only_offered_where_they_are_turned_on(): void
    {
        $this->get('/')->assertOk()->assertSee('"bots":false', false);
        config(['sahra.bots' => true]);
        $this->get('/')->assertOk()->assertSee('"bots":true', false);
    }

    public function test_a_locked_address_stays_locked_whatever_the_variables_say(): void
    {
        config(['sahra.maintenance' => false, 'sahra.locked_hosts' => ['sahra-production']]);
        $prod = 'https://sahra-production-5pbfil.laravel.cloud';

        $this->get($prod.'/')->assertStatus(503)->assertSee('صيانة');
        $this->get($prod.'/?key=anything')->assertStatus(503);
        $this->getJson($prod.'/api/status')->assertStatus(503);
        $this->postJson($prod.'/api/rooms')->assertStatus(503);
        $this->get($prod.'/up')->assertOk();

        // the test environment stays open
        $this->get('https://sahra-staging-abc123.laravel.cloud/')->assertOk();
        config(['sahra.maintenance' => true]);
        $this->get('https://sahra-staging-abc123.laravel.cloud/')->assertStatus(503);
    }

    public function test_guessing_room_codes_locks_the_guesser_out(): void
    {
        $room = $this->postJson('/api/rooms')->assertCreated()->json();
        for ($i = 0; $i < 20; $i++) {
            $this->getJson('/api/rooms/ZZZ'.chr(65 + $i % 20))->assertNotFound();
        }
        // the 21st wrong try, and even the right code, are refused for a while; joining too
        $this->getJson('/api/rooms/QQQQ')->assertStatus(429)->assertJson(['message' => 'too_many_wrong_codes']);
        $this->getJson('/api/rooms/'.$room['code'])->assertStatus(429);
        $this->joinAs($room['code'], $this->secret('guess'))->assertStatus(429);
    }

    public function test_a_phone_line_is_only_for_that_phone_and_the_big_screen(): void
    {
        $room = $this->postJson('/api/rooms')->assertCreated()->json();
        $uid = substr(json_decode($this->joinAs($room['code'], $this->secret('mine'))->assertOk()->json('channel_data'), true)['user_id'], 2);
        $line = fn (string $sk, ?string $token = null) => $this->postJson('/api/rooms/auth', [
            'socket_id' => '1.2', 'channel_name' => "private-p.{$room['code']}.{$uid}", 'sk' => $this->secret($sk), 'host_token' => $token,
        ]);

        $ok = $line('mine')->assertOk()->json();
        $this->assertSame('test-key:'.hash_hmac('sha256', "1.2:private-p.{$room['code']}.{$uid}", 'test-secret'), $ok['auth']);
        $this->assertArrayNotHasKey('channel_data', $ok);
        $line('someone-else')->assertForbidden();
        $line('screen', $room['host_token'])->assertOk();

        // a removed phone loses its line too
        $this->postJson("/api/rooms/{$room['code']}/kick", ['host_token' => $room['host_token'], 'uid' => $uid])->assertOk();
        $line('mine')->assertForbidden();
    }

    public function test_one_device_cannot_hammer_the_join_endpoint(): void
    {
        $room = $this->postJson('/api/rooms')->assertCreated()->json();
        for ($i = 0; $i < 90; $i++) {
            $this->joinAs($room['code'], $this->secret('loop'))->assertOk();
        }
        $this->joinAs($room['code'], $this->secret('loop'))->assertStatus(429);
        // the rest of the house (same IP) can still join
        $this->joinAs($room['code'], $this->secret('cousin'))->assertOk();
    }

    public function test_health_reports_each_part_and_counts_trouble(): void
    {
        config(['reverb.apps.apps.0.app_id' => '42', 'reverb.apps.apps.0.options.host' => 'ws.test', 'sahra.ws_daily_messages' => 1000]);
        \Illuminate\Support\Facades\Http::fake(['ws.test*' => \Illuminate\Support\Facades\Http::response(['connections' => 7])]);

        $h = $this->getJson('/api/health?ip=1')->assertOk()->json();
        $this->assertSame('ok', $h['status']);
        $this->assertTrue($h['checks']['database']['ok']);
        $this->assertSame(7, $h['checks']['websockets']['connections']);
        $this->assertArrayHasKey('you', $h);

        // the big screens report the messages they used; past 70% of the day's allowance it warns
        $room = $this->postJson('/api/rooms')->assertCreated()->json();
        $this->postJson("/api/rooms/{$room['code']}/alive", ['host_token' => $room['host_token'], 'o' => 100, 'd' => 500, 'i' => 50])->assertOk();
        $h = $this->getJson('/api/health')->assertOk()->json();
        $this->assertSame(700, $h['checks']['messages_today']['used']);
        $this->assertSame('degraded', $h['status']);
    }

    public function test_health_is_down_when_the_websocket_server_does_not_answer(): void
    {
        config(['reverb.apps.apps.0.app_id' => '42', 'reverb.apps.apps.0.options.host' => 'ws.test']);
        \Illuminate\Support\Facades\Http::fake(['ws.test*' => \Illuminate\Support\Facades\Http::response('', 500)]);

        $this->getJson('/api/health')->assertStatus(503)->assertJson(['status' => 'down']);
    }

    public function test_kicking_cuts_the_phones_connection(): void
    {
        config(['reverb.apps.apps.0.app_id' => '42', 'reverb.apps.apps.0.options.host' => 'ws.test']);
        \Illuminate\Support\Facades\Http::fake(['ws.test*' => \Illuminate\Support\Facades\Http::response('{}', 200)]);
        $room = $this->postJson('/api/rooms')->assertCreated()->json();
        $uid = substr(json_decode($this->joinAs($room['code'], $this->secret('bye'))->assertOk()->json('channel_data'), true)['user_id'], 2);

        $this->postJson("/api/rooms/{$room['code']}/kick", ['host_token' => $room['host_token'], 'uid' => $uid])->assertOk();

        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => $r->method() === 'POST'
            && str_contains($r->url(), "/apps/42/users/p-{$uid}/terminate_connections")
            && str_contains($r->url(), 'auth_signature='));
    }

    public function test_opening_rooms_in_a_loop_is_stopped(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/rooms')->assertCreated();
        }
        $this->postJson('/api/rooms')->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_new_evenings_wait_in_line_when_the_websocket_plan_is_nearly_full(): void
    {
        config(['reverb.apps.apps.0.app_id' => '42', 'reverb.apps.apps.0.options.host' => 'ws.test', 'sahra.ws_max_connections' => 10]);
        \Illuminate\Support\Facades\Http::fake(['ws.test*' => \Illuminate\Support\Facades\Http::sequence()
            ->push(['connections' => 9])->push(['connections' => 9])->whenEmpty(\Illuminate\Support\Facades\Http::response(['connections' => 3]))]);

        $this->postJson('/api/rooms')->assertStatus(503)->assertJson(['message' => 'busy'])->assertHeader('Retry-After', '30');
        $this->assertSame('degraded', $this->getJson('/api/health')->json('status'));

        // with room to spare, evenings open as usual
        \Illuminate\Support\Facades\Cache::forget('ws:conns');
        $this->postJson('/api/rooms')->assertCreated();
    }
}
