<?php

namespace Tests\Feature;

use App\Models\Question;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The public (commercial) edition must never serve content we may not publish. */
class EditionTest extends TestCase
{
    use RefreshDatabase;

    private const PRIVATE_FILES = [
        '/audio/welcome_1.mp3',            // recorded host voice
        '/audio/huroof_win.mp3',           // the TV show's win song
        '/audio/huroof_vo/index.json',     // TV show host clips
        '/audio/bg/main.mp3',              // the owner's music
        '/video/fab/final.mp4',            // intro films
        '/img/memes/extra/anya_cry.webp',  // meme pictures
    ];

    private function editionFor(?string $value): string
    {
        if ($value === null) {
            putenv('SAHRA_EDITION');
            unset($_ENV['SAHRA_EDITION'], $_SERVER['SAHRA_EDITION']);
        } else {
            putenv("SAHRA_EDITION={$value}");
            $_ENV['SAHRA_EDITION'] = $_SERVER['SAHRA_EDITION'] = $value;
        }

        return (require config_path('sahra.php'))['edition'];
    }

    public function test_commercial_is_the_default_and_only_an_exact_private_switches_it(): void
    {
        try {
            $this->assertSame('commercial', $this->editionFor(null));
            $this->assertSame('commercial', $this->editionFor(''));
            $this->assertSame('commercial', $this->editionFor('commercial'));
            $this->assertSame('commercial', $this->editionFor('Private'));
            $this->assertSame('commercial', $this->editionFor('privat'));
            $this->assertSame('private', $this->editionFor('private'));
        } finally {
            $this->editionFor(null);
        }
    }

    public function test_commercial_edition_serves_none_of_the_private_files(): void
    {
        config(['sahra.edition' => 'commercial']);
        foreach (self::PRIVATE_FILES as $url) {
            $this->get($url)->assertNotFound();
        }
    }

    public function test_private_edition_serves_them_and_nothing_outside_the_folder(): void
    {
        config(['sahra.edition' => 'private']);
        foreach (self::PRIVATE_FILES as $url) {
            $this->get($url)->assertOk();
        }
        $this->get('/audio/nope.mp3')->assertNotFound();
        $this->get('/img/..%2F..%2F..%2Fcomposer.json')->assertNotFound();
        $this->get('/audio/..%2F..%2F..%2F.env.example')->assertNotFound();
    }

    public function test_commercial_content_has_no_licensed_topics(): void
    {
        config(['sahra.edition' => 'commercial']);
        $this->seed(DatabaseSeeder::class);

        $topics = collect($this->getJson('/api/content')->assertOk()->json('questions'))->pluck('t')->filter()->unique();
        $this->assertNotEmpty($topics);
        $this->assertEmpty($topics->intersect(Question::LICENSED_TOPICS)->all());
        $this->assertSame('commercial', $this->getJson('/api/status')->json('edition'));
    }

    public function test_seeder_retires_the_character_question_in_an_existing_database(): void
    {
        $old = Question::create([
            'category' => 'سباك مشهور', 'topic' => 'رياضة وألعاب', 'lang' => 'ar',
            'text' => 'قبل أن يصبح سباكاً، كانت مهنة ماريو في أول ظهور له _____.',
            'answer' => 'نجار', 'alternates' => [], 'decoys' => ['طباخ', 'حلاق', 'ساعي بريد'], 'active' => true,
        ]);
        $city = Question::create([
            'category' => 'Superhero City', 'topic' => 'دول ومدن', 'lang' => 'en',
            'text' => 'There is a real city in southeastern Turkey called _____.',
            'answer' => 'Batman', 'alternates' => ['batman'], 'decoys' => ['Superman', 'Hulk', 'Spiderman'], 'active' => true,
        ]);

        $this->seed(DatabaseSeeder::class);

        $this->assertFalse($old->fresh()->active);
        $this->assertSame(['Heroville', 'Capeburg', 'Maskton'], $city->fresh()->decoys);
        $this->assertSame(0, Question::active()->where('text', 'like', '%ماريو%')->count());
    }
}
