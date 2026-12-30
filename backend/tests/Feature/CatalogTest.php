<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

class CatalogTest extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearIntegrationConfig();
    }

    protected function tearDown(): void
    {
        $this->restoreIntegrationEnv();
        parent::tearDown();
    }

    public function test_catalog_pagination_per_page_cap_cache_header_and_inactive_excluded(): void
    {
        for ($i = 1; $i <= 60; $i++) {
            Track::create([
                'name_en' => "Track {$i}", 'slug' => "track-{$i}",
                'sort_order' => $i, 'is_active' => true,
            ]);
        }
        Track::create([
            'name_en' => 'Hidden Track', 'slug' => 'hidden-track',
            'sort_order' => 999, 'is_active' => false,
        ]);

        // Tracks/levels/subjects cap at 200 (completion slice); 60 fit one page.
        $response = $this->getJson('/api/catalog/tracks?per_page=1000');
        $response->assertOk()
            ->assertJsonPath('meta.per_page', 200)  // capped at 200
            ->assertJsonPath('meta.total', 60)      // inactive excluded
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 1);
        $this->assertCount(60, $response->json('data'));
        $this->assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=300', (string) $response->headers->get('Cache-Control'));

        $page2 = $this->getJson('/api/catalog/tracks?per_page=25&page=2');
        $page2->assertOk()->assertJsonPath('meta.current_page', 2);
        $this->assertCount(25, $page2->json('data'));

        $slugs = collect($response->json('data'))->merge($page2->json('data'))->pluck('slug');
        $this->assertNotContains('hidden-track', $slugs);
    }

    public function test_catalog_endpoints_filter_and_never_leak_answers(): void
    {
        ['track' => $track, 'level' => $level, 'subject' => $subject] = $this->makeCatalog();
        $other = $this->makeCatalog();
        // A question with a correct option exists; catalog must not expose it.
        $this->makeQuestion($subject);
        $this->makePlan(199);
        Announcement::create([
            'title_en' => 'Hello', 'body_en' => 'Welcome', 'is_active' => true,
            'published_at' => now()->subHour(),
        ]);
        Announcement::create([
            'title_en' => 'Future', 'body_en' => 'Not yet', 'is_active' => true,
            'published_at' => now()->addDay(),
        ]);

        $endpoints = [
            '/api/catalog/tracks',
            '/api/catalog/levels?track_id='.$track->id,
            '/api/catalog/subjects?level_id='.$level->id,
            '/api/catalog/chapters?subject_id='.$subject->id,
            '/api/catalog/plans',
            '/api/catalog/announcements',
        ];

        foreach ($endpoints as $url) {
            $response = $this->getJson($url);
            $response->assertOk();
            $this->assertStringContainsString(
                'max-age=300',
                (string) $response->headers->get('Cache-Control'),
                "Missing cache header on {$url}",
            );
            $this->assertNoKeysRecursive($response->json(), [
                'is_correct', 'explanation_en', 'explanation_bn',
                'numeric_answer', 'password', 'remember_token', 'code_hash',
            ]);
        }

        // Parent filters actually filter.
        $levels = $this->getJson('/api/catalog/levels?track_id='.$track->id)->json('data');
        $this->assertSame([$level->id], collect($levels)->pluck('id')->all());
        $this->assertNotContains(
            $other['level']->id,
            collect($levels)->pluck('id')->all(),
        );

        // Future announcement is not published yet.
        $titles = collect($this->getJson('/api/catalog/announcements')->json('data'))->pluck('title_en');
        $this->assertContains('Hello', $titles);
        $this->assertNotContains('Future', $titles);
    }

    public function test_tree_level_unlocked_reflects_subscription_entitlement(): void
    {
        $paid = $this->makeCatalog();
        $paid['level']->update(['is_free' => false]);
        $free = $this->makeCatalog();
        $unlockedFor = function () use ($paid, $free) {
            $levels = collect($this->getJson('/api/catalog/tree')->json('data'))
                ->flatMap(fn ($t) => $t['levels'])->keyBy('id');
            return [(bool) $levels[$paid['level']->id]['unlocked'],
                (bool) $levels[$free['level']->id]['unlocked']];
        };

        // Guest: paid locked, free unlocked, public cache.
        $this->assertSame([false, true], $unlockedFor());
        $this->assertStringContainsString('public',
            (string) $this->getJson('/api/catalog/tree')->headers->get('Cache-Control'));

        // No plan / wrong level / expired: still locked.
        $student = $this->makeUser();
        $this->actingAs($student);
        $this->assertSame([false, true], $unlockedFor());
        $this->giveSubscription($student, $free['level']->id);
        $this->assertSame([false, true], $unlockedFor());
        $expired = $this->giveSubscription($student, $paid['level']->id);
        $expired->update(['expires_at' => now()->subDay()]);
        $this->assertSame([false, true], $unlockedFor());

        // Covering active plan unlocks; response must not be shared-cached.
        $expired->update(['expires_at' => now()->addDays(30)]);
        $this->assertSame([true, true], $unlockedFor());
        $this->assertStringContainsString('private',
            (string) $this->getJson('/api/catalog/tree')->headers->get('Cache-Control'));

        // All-levels plan (level_id null) and staff unlock everything.
        $allLevels = $this->makeUser();
        $this->giveSubscription($allLevels, null);
        $this->actingAs($allLevels);
        $this->assertSame([true, true], $unlockedFor());
        $this->actingAs($this->makeUser('root'));
        $this->assertSame([true, true], $unlockedFor());
    }
}
