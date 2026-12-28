<?php
namespace Tests\Feature;
use App\Models\Announcement;
use App\Models\ExamAttempt;
use App\Models\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;
class CompletionStudentTest extends TestCase {
    use PorikkharFixtures, RefreshDatabase;
    protected function setUp(): void { parent::setUp(); $this->clearIntegrationConfig(); }
    protected function tearDown(): void { $this->restoreIntegrationEnv(); parent::tearDown(); }

    public function test_notifications_ownership_read_and_read_all_bilingual(): void {
        $user=$this->makeUser(); $other=$this->makeUser();
        $mine=Notification::create(['user_id'=>$user->id,'type'=>'result','title_en'=>'Result','title_bn'=>'ফলাফল',
            'body_en'=>'You scored well','body_bn'=>'ভালো করেছেন']);
        Notification::create(['user_id'=>$other->id,'type'=>'result','title_en'=>'X','title_bn'=>'x','body_en'=>'y','body_bn'=>'y']);
        $list=$this->actingAs($user)->getJson('/api/notifications')->assertOk()
            ->assertJsonPath('unread_count',1)->assertJsonPath('data.0.title_bn','ফলাফল')
            ->assertJsonPath('data.0.body_bn','ভালো করেছেন');
        $this->assertCount(1,$list->json('data'));
        // IDOR: other's notification is 404, guest 401.
        $otherId=Notification::where('user_id',$other->id)->value('id');
        $this->assertErrorEnvelope($this->actingAs($user)->postJson("/api/notifications/{$otherId}/read"),404,'notification_not_found');
        $this->actingAs($user)->postJson("/api/notifications/{$mine->id}/read")->assertOk()
            ->assertJsonPath('message_bn','বিজ্ঞপ্তি পড়া হিসেবে চিহ্নিত হয়েছে।');
        Notification::create(['user_id'=>$user->id,'type'=>'x','title_en'=>'A','title_bn'=>'ক','body_en'=>'b','body_bn'=>'খ']);
        $this->actingAs($user)->postJson('/api/notifications/read-all')->assertOk()->assertJsonPath('updated',1);
        $this->actingAs($user)->getJson('/api/notifications?unread=1')->assertOk()->assertJsonPath('unread_count',0);
    }
    public function test_targeted_announcements_and_payment_accounts_and_subscriptions(): void {
        ['level'=>$level]=$this->makeCatalog();
        $user=$this->makeUser();
        foreach ([['all',null,null],['role','admin',null],['role','student',null],['level',null,$level->id]] as $i=>[$t,$role,$lid]) {
            Announcement::create(['title_en'=>"A{$i}",'title_bn'=>"ঘ{$i}",'body_en'=>'b','body_bn'=>'খ',
                'is_active'=>true,'published_at'=>now()->subHour(),'target_type'=>$t,'target_role'=>$role,'target_level_id'=>$lid]);
        }
        // No subscription: all + student-role only.
        $r=$this->actingAs($user)->getJson('/api/announcements')->assertOk();
        $this->assertSame(['A2','A0'],collect($r->json('data'))->pluck('title_en')->sort()->values()->all() === ['A0','A2']
            ? ['A2','A0'] : collect($r->json('data'))->pluck('title_en')->all());
        $this->assertCount(2,$r->json('data'));
        $this->giveSubscription($user,$level->id);
        $this->assertCount(3,$this->actingAs($user)->getJson('/api/announcements')->assertOk()->json('data'));
        $this->actingAs($user)->getJson('/api/subscriptions')->assertOk()->assertJsonPath('data.0.is_active',true);
        \App\Models\PaymentAccount::create(['method'=>'bkash','name_en'=>'bKash','name_bn'=>'বিকাশ',
            'account_number'=>'01XXXXXXXXX','instructions_en'=>'Send money','instructions_bn'=>'টাকা পাঠান','is_active'=>true]);
        \App\Models\PaymentAccount::create(['method'=>'nagad','name_en'=>'Nagad','name_bn'=>'নগদ',
            'account_number'=>'02','is_active'=>false]);
        $accounts=$this->actingAs($user)->getJson('/api/payment-accounts')->assertOk();
        $this->assertCount(1,$accounts->json('data'));
        $accounts->assertJsonPath('data.0.instructions_bn','টাকা পাঠান');
    }
    public function test_profile_password_change_revokes_other_sessions_and_session_endpoints(): void {
        $user=$this->makeUser('student','active','old-password-1');
        DB::table('sessions')->insert([
            ['id'=>'other-session-1','user_id'=>$user->id,'ip_address'=>'1.2.3.4','user_agent'=>'phone','payload'=>'x','last_activity'=>time()],
            ['id'=>'other-session-2','user_id'=>$user->id,'ip_address'=>null,'user_agent'=>null,'payload'=>'x','last_activity'=>time()-10],
        ]);
        $this->actingAs($user)->patchJson('/api/profile',['name'=>'New Name','locale'=>'en','phone'=>'01'])
            ->assertOk()->assertJsonPath('user.locale','en')->assertJsonPath('message_en','Profile updated.');
        $this->assertErrorEnvelope($this->actingAs($user)->postJson('/api/auth/password/change',
            ['current_password'=>'wrong','password'=>'new-password-1','password_confirmation'=>'new-password-1']),
            422,'current_password_incorrect');
        $this->actingAs($user)->postJson('/api/auth/password/change',
            ['current_password'=>'old-password-1','password'=>'new-password-1','password_confirmation'=>'new-password-1'])
            ->assertOk()->assertJsonPath('revoked_sessions',2);
        $this->assertTrue(Hash::check('new-password-1',$user->refresh()->password));
        $this->assertSame(0,DB::table('sessions')->whereIn('id',['other-session-1','other-session-2'])->count());
        DB::table('sessions')->insert(['id'=>'mine-1','user_id'=>$user->id,'payload'=>'x','last_activity'=>time()]);
        $other=$this->makeUser();
        DB::table('sessions')->insert(['id'=>'theirs-1','user_id'=>$other->id,'payload'=>'x','last_activity'=>time()]);
        $sessions=$this->actingAs($user)->getJson('/api/auth/sessions')->assertOk()->json('data');
        // Raw session ids are bearer credentials and must never be returned.
        $this->assertStringNotContainsString('mine-1',json_encode($sessions));
        $mine=collect($sessions)->firstWhere('is_current',false);
        $this->assertErrorEnvelope($this->actingAs($user)->deleteJson('/api/auth/sessions/theirs-1'),404,'session_not_found');
        $this->actingAs($user)->deleteJson('/api/auth/sessions/'.$mine['id'])->assertOk();
    }
    public function test_analytics_aggregates_and_catalog_tree_and_current_index(): void {
        ['subject'=>$subject,'level'=>$level]=$this->makeCatalog();
        ['question'=>$q,'options'=>$opts]=$this->makeQuestion($subject);
        $user=$this->makeUser();
        $attemptId=$this->actingAs($user)->postJson('/api/exams/attempts',
            ['level_id'=>$level->id,'subject_id'=>$subject->id,'question_count'=>1])->assertCreated()->json('attempt.id');
        $this->actingAs($user)->postJson("/api/exams/attempts/{$attemptId}/autosave",
            ['answers'=>[['question_id'=>$q->id,'selected_option_ids'=>[$opts[0]->id]]],'current_index'=>5])
            ->assertOk()->assertJsonPath('attempt.current_index',0); // clamped to last question
        $this->actingAs($user)->getJson("/api/exams/attempts/{$attemptId}")->assertOk()
            ->assertJsonPath('attempt.current_index',0);
        $this->actingAs($user)->postJson("/api/exams/attempts/{$attemptId}/submit",[])->assertOk();
        $a=$this->actingAs($user)->getJson('/api/analytics/summary')->assertOk()->json('analytics');
        $this->assertSame(1,$a['graded_attempts']); $this->assertSame(100.0,(float)$a['accuracy_percent']);
        $this->assertSame(1,$a['streak_days']); $this->assertSame($subject->id,$a['by_subject'][0]['subject_id']);
        $this->assertNotEmpty($a['daily_last_14_days']);
        $tree=$this->getJson('/api/catalog/tree')->assertOk();
        $this->assertSame($level->id,$tree->json('data.0.levels.0.id'));
        $this->assertSame($subject->id,$tree->json('data.0.levels.0.subjects.0.id'));
        $this->assertNotEmpty($tree->json('data.0.levels.0.subjects.0.chapters'));
        // Bilingual validation envelope.
        $err=$this->assertErrorEnvelope($this->actingAs($user)->patchJson('/api/profile',['locale'=>'fr']),422,'validation_failed');
        $this->assertNotEmpty($err['errors_bn']['locale'][0] ?? null);
    }
}
