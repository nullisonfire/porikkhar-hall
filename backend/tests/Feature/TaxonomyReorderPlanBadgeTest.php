<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Level;
use App\Models\Subject;
use App\Models\SubscriptionPlan;
use App\Models\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

class TaxonomyReorderPlanBadgeTest extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    private function taxonomy(): array
    {
        $t1 = Track::create(['name_en' => 'School', 'name_bn' => 'স্কুল', 'slug' => 'school', 'sort_order' => 1, 'is_active' => true]);
        $t2 = Track::create(['name_en' => 'ICAB', 'name_bn' => 'আইসিএবি', 'slug' => 'icab', 'sort_order' => 2, 'is_active' => true]);
        $l1 = Level::create(['track_id' => $t2->id, 'name_en' => 'Certificate', 'name_bn' => 'সার্টিফিকেট', 'slug' => 'cert', 'sort_order' => 1, 'is_active' => true]);
        $l2 = Level::create(['track_id' => $t2->id, 'name_en' => 'Professional', 'name_bn' => 'প্রফেশনাল', 'slug' => 'prof', 'sort_order' => 2, 'is_active' => true]);
        $other = Level::create(['track_id' => $t1->id, 'name_en' => 'Class 6', 'name_bn' => 'ষষ্ঠ শ্রেণি', 'slug' => 'class-6', 'sort_order' => 1, 'is_active' => true]);
        $s1 = Subject::create(['level_id' => $l1->id, 'name_en' => 'Accounting', 'name_bn' => 'হিসাববিজ্ঞান', 'slug' => 'acc', 'sort_order' => 1, 'is_active' => true]);
        $s2 = Subject::create(['level_id' => $l1->id, 'name_en' => 'Law', 'name_bn' => 'আইন', 'slug' => 'law', 'sort_order' => 2, 'is_active' => true]);
        $c1 = Chapter::create(['subject_id' => $s1->id, 'name_en' => 'Intro', 'name_bn' => 'ভূমিকা', 'slug' => 'intro', 'sort_order' => 1, 'is_active' => true]);
        $c2 = Chapter::create(['subject_id' => $s1->id, 'name_en' => 'Ledger', 'name_bn' => 'খতিয়ান', 'slug' => 'ledger', 'sort_order' => 2, 'is_active' => true]);

        return compact('t1', 't2', 'l1', 'l2', 'other', 's1', 's2', 'c1', 'c2');
    }

    public function test_reorder_all_taxonomy_resources_ids_and_items(): void
    {
        ['t1' => $t1, 't2' => $t2, 'l1' => $l1, 'l2' => $l2,
         's1' => $s1, 's2' => $s2, 'c1' => $c1, 'c2' => $c2] = $this->taxonomy();
        $root = $this->makeUser('root');

        // The live 404: POST /api/admin/tracks/reorder {ids:[...]}
        $this->actingAs($root)->postJson('/api/admin/tracks/reorder', ['ids' => [$t2->id, $t1->id]])
            ->assertOk()->assertJsonPath('data.0.id', $t2->id);
        $this->assertSame(1, (int) $t2->fresh()->sort_order);
        $this->assertSame(2, (int) $t1->fresh()->sort_order);
        // Catalog tree respects the new order.
        $tree = $this->getJson('/api/catalog/tree')->assertOk()->json('data');
        $this->assertSame($t2->id, $tree[0]['id']);

        $this->actingAs($root)->putJson('/api/admin/levels/reorder', [
            'track_id' => $t2->id,
            'items' => [['id' => $l2->id, 'sort_order' => 1], ['id' => $l1->id, 'sort_order' => 2]],
        ])->assertOk();
        $this->assertSame(1, (int) $l2->fresh()->sort_order);

        $this->actingAs($root)->postJson('/api/admin/subjects/reorder', ['ids' => [$s2->id, $s1->id]])->assertOk();
        $this->assertSame(1, (int) $s2->fresh()->sort_order);

        $this->actingAs($root)->postJson('/api/admin/chapters/reorder', ['ids' => [$c2->id, $c1->id]])->assertOk();
        $this->assertSame(1, (int) $c2->fresh()->sort_order);
    }

    public function test_reorder_rejects_cross_parent_duplicates_missing_and_no_permission(): void
    {
        ['l1' => $l1, 'other' => $other] = $this->taxonomy();
        $root = $this->makeUser('root');

        // Levels from different tracks cannot be reordered together.
        $this->actingAs($root)->postJson('/api/admin/levels/reorder', ['ids' => [$l1->id, $other->id]])
            ->assertStatus(422);
        $this->actingAs($root)->postJson('/api/admin/tracks/reorder', ['ids' => [999999]])
            ->assertStatus(422);
        $track = Track::query()->first();
        $this->actingAs($root)->postJson('/api/admin/tracks/reorder', ['ids' => [$track->id, $track->id]])
            ->assertStatus(422);
        $this->actingAs($root)->postJson('/api/admin/tracks/reorder', [])
            ->assertStatus(422);

        $student = $this->makeUser('student');
        $this->actingAs($student)->postJson('/api/admin/tracks/reorder', ['ids' => [$track->id]])
            ->assertStatus(403);
    }

    public function test_catalog_plan_names_its_level_and_track(): void
    {
        ['l1' => $l1] = $this->taxonomy();
        SubscriptionPlan::create([
            'name_en' => 'ICAB Cert Monthly', 'name_bn' => 'আইসিএবি সার্টিফিকেট মাসিক',
            'slug' => 'icab-cert', 'price' => 300, 'duration_days' => 30,
            'level_id' => $l1->id, 'is_active' => true, 'sort_order' => 1,
        ]);
        SubscriptionPlan::create([
            'name_en' => 'All Levels', 'name_bn' => 'সব স্তর', 'slug' => 'all-levels',
            'price' => 1000, 'duration_days' => 365, 'level_id' => null,
            'is_active' => true, 'sort_order' => 2,
        ]);

        $plans = collect($this->getJson('/api/catalog/plans?per_page=50')->assertOk()->json('data'))
            ->keyBy('slug');
        $this->assertSame('Certificate', $plans['icab-cert']['level']['name_en']);
        $this->assertSame('সার্টিফিকেট', $plans['icab-cert']['level']['name_bn']);
        $this->assertSame('ICAB', $plans['icab-cert']['level']['track']['name_en']);
        $this->assertSame('Certificate', $plans['icab-cert']['level_name_en']);
        $this->assertNull($plans['all-levels']['level']);
    }
}
