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
}
