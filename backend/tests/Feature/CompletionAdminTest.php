<?php
namespace Tests\Feature;
use App\Models\Announcement;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\QuestionReport;
use App\Models\SupportConversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;
class CompletionAdminTest extends TestCase {
    use PorikkharFixtures, RefreshDatabase;
    protected function setUp(): void { parent::setUp(); $this->clearIntegrationConfig(); }
    protected function tearDown(): void { $this->restoreIntegrationEnv(); parent::tearDown(); }
    private function adminWith(array $keys) { $a=$this->makeUser('admin'); foreach($keys as $k) $this->grant($a,$k); return $a; }

    public function test_permission_denial_on_admin_ops(): void {
        $student=$this->makeUser(); $bareAdmin=$this->makeUser('admin');
        foreach (['/api/admin/dashboard','/api/admin/users','/api/admin/plans','/api/admin/payment-accounts',
                  '/api/admin/payments','/api/admin/announcements','/api/admin/question-reports',
                  '/api/admin/support/conversations','/api/admin/settings','/api/admin/audit-logs','/api/admin/permissions'] as $url) {
            $this->assertErrorEnvelope($this->actingAs($student)->getJson($url),403,'forbidden');
            $this->assertErrorEnvelope($this->actingAs($bareAdmin)->getJson($url),403,'forbidden');
        }
    }
    public function test_user_management_final_root_and_permission_grants(): void {
        $root=$this->makeUser('root');
        $admin=$this->adminWith(['manage_students','manage_admins','manage_permissions']);
        $student=$this->makeUser();
        $this->actingAs($admin)->getJson('/api/admin/users?q='.$student->email)->assertOk()
            ->assertJsonPath('data.0.id',$student->id);
        // Self role change forbidden; final root protected even for root actor via another root? single root demotion by admin blocked.
        $this->assertErrorEnvelope($this->actingAs($admin)->patchJson("/api/admin/users/{$admin->id}",['role'=>'student']),
            422,'self_change_forbidden');
        $this->actingAs($admin)->patchJson("/api/admin/users/{$root->id}",['role'=>'admin'])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/users/{$student->id}",['status'=>'suspended'])->assertOk()
            ->assertJsonPath('user.status','suspended');
        $this->assertDatabaseHas('audit_logs',['action'=>'user.updated']);
        // Grants (canonical permission rows are seeded in deployment)
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $this->actingAs($admin)->getJson('/api/admin/permissions')->assertOk();
        // S-03: grants only to admins, only permissions the actor holds.
        $this->assertErrorEnvelope($this->actingAs($admin)->putJson("/api/admin/users/{$student->id}/permissions",
            ['permissions'=>['manage_questions']]),422,'target_not_admin');
        $student->forceFill(['role'=>'admin'])->save();
        $this->grant($admin,'manage_questions'); $this->grant($admin,'manage_support');
        $this->actingAs($admin)->putJson("/api/admin/users/{$student->id}/permissions",
            ['permissions'=>['manage_questions','manage_support']])->assertOk();
        $this->actingAs($admin)->getJson("/api/admin/users/{$student->id}/permissions")->assertOk()
            ->assertJsonPath('permissions.0','manage_questions');
        $this->assertErrorEnvelope($this->actingAs($admin)->putJson("/api/admin/users/{$student->id}/permissions",
            ['permissions'=>['nope']]),422,'unknown_permission');
        // Root sees all, cannot be edited.
        $this->assertErrorEnvelope($this->actingAs($admin)->putJson("/api/admin/users/{$root->id}/permissions",
            ['permissions'=>[]]),422,'root_permissions_fixed');
    }
    public function test_plans_payment_accounts_vouchers_announcements_crud_bilingual(): void {
        $admin=$this->adminWith(['manage_plans','manage_payment_accounts','manage_vouchers','manage_announcements']);
        $plan=$this->actingAs($admin)->postJson('/api/admin/plans',
            ['name_en'=>'Monthly','name_bn'=>'মাসিক','price'=>300,'duration_days'=>30])->assertCreated()
            ->assertJsonPath('plan.name_bn','মাসিক')->json('plan');
        $this->actingAs($admin)->patchJson("/api/admin/plans/{$plan['id']}",['price'=>350])->assertOk()
            ->assertJsonPath('plan.price',350);
        $account=$this->actingAs($admin)->postJson('/api/admin/payment-accounts',
            ['method'=>'bkash','name_en'=>'bKash','name_bn'=>'বিকাশ','account_number'=>'01',
             'instructions_en'=>'Send','instructions_bn'=>'পাঠান'])->assertCreated()->json('payment_account');
        $this->actingAs($admin)->deleteJson("/api/admin/payment-accounts/{$account['id']}")->assertOk();
        // Voucher code shown once at creation (existing), update/delete here, hash never exposed.
        $created=$this->actingAs($admin)->postJson('/api/admin/vouchers',['type'=>'access','max_redemptions'=>5,'per_user_limit'=>1])->assertCreated();
        $code=$created->json('code'); $vid=$created->json('voucher.id');
        $this->assertNotEmpty($code);
        $show=$this->actingAs($admin)->getJson("/api/admin/vouchers/{$vid}")->assertOk();
        $this->assertStringNotContainsString($code,$show->getContent());
        $this->assertArrayNotHasKey('code_hash',$show->json('voucher'));
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$vid}",['is_active'=>false])->assertOk()
            ->assertJsonPath('voucher.is_active',false);
        $this->actingAs($admin)->deleteJson("/api/admin/vouchers/{$vid}")->assertOk()->assertJsonPath('deleted',true);
        $ann=$this->actingAs($admin)->postJson('/api/admin/announcements',
            ['title_en'=>'Hi','title_bn'=>'হাই','body_en'=>'Body','body_bn'=>'বিবরণ','target_type'=>'role','target_role'=>'student'])
            ->assertCreated()->json('announcement');
        $this->actingAs($admin)->patchJson("/api/admin/announcements/{$ann['id']}",['is_active'=>false])->assertOk();
        $this->actingAs($admin)->deleteJson("/api/admin/announcements/{$ann['id']}")->assertOk();
        $this->actingAs($admin)->deleteJson("/api/admin/plans/{$plan['id']}")->assertOk()->assertJsonPath('deleted',true);
        $this->assertGreaterThanOrEqual(5,AuditLog::count());
    }
    public function test_payments_list_reports_support_inbox_settings_audit_dashboard(): void {
        ['subject'=>$subject]=$this->makeCatalog();
        ['question'=>$q]=$this->makeQuestion($subject);
        $student=$this->makeUser(); $plan=$this->makePlan();
        $order=\App\Models\Order::create(['user_id'=>$student->id,'plan_id'=>$plan->id,'public_code'=>'ORD-TEST1',
            'amount'=>500,'discount_amount'=>0,'total_amount'=>500,'status'=>'payment_submitted']);
        Payment::create(['order_id'=>$order->id,'user_id'=>$student->id,'method'=>'bkash',
            'transaction_id'=>'TXN1','amount'=>500,'status'=>'submitted']);
        $report=QuestionReport::create(['user_id'=>$student->id,'question_id'=>$q->id,'reason'=>'Wrong answer','status'=>'open']);
        $conv=SupportConversation::create(['user_id'=>$student->id,'subject'=>'Help','status'=>'open','last_message_at'=>now()]);
        $admin=$this->adminWith(['view_orders','manage_reports','manage_support','manage_settings','view_audit_logs','view_analytics']);
        $this->actingAs($admin)->getJson('/api/admin/payments?status=submitted')->assertOk()
            ->assertJsonPath('data.0.transaction_id','TXN1')->assertJsonPath('data.0.order_code','ORD-TEST1');
        $this->actingAs($admin)->getJson('/api/admin/question-reports?status=open')->assertOk()
            ->assertJsonPath('data.0.id',$report->id);
        $this->actingAs($admin)->postJson("/api/admin/question-reports/{$report->id}/resolve",
            ['status'=>'resolved','resolution_note'=>'Fixed'])->assertOk()->assertJsonPath('report.status','resolved');
        $this->actingAs($admin)->getJson('/api/admin/support/conversations?status=open')->assertOk()
            ->assertJsonPath('data.0.id',$conv->id);
        $this->actingAs($admin)->postJson("/api/admin/support/conversations/{$conv->id}/assign",
            ['assigned_to'=>$admin->id])->assertOk()->assertJsonPath('conversation.assigned_to',$admin->id);
        // Assigning a student is rejected.
        $this->assertErrorEnvelope($this->actingAs($admin)->postJson("/api/admin/support/conversations/{$conv->id}/assign",
            ['assigned_to'=>$student->id]),422,'assignee_not_staff');
        $this->actingAs($admin)->postJson("/api/admin/support/conversations/{$conv->id}/close",[])->assertOk()
            ->assertJsonPath('conversation.status','closed');
        $this->actingAs($admin)->postJson("/api/admin/support/conversations/{$conv->id}/reopen",[])->assertOk()
            ->assertJsonPath('conversation.status','open');
        $this->actingAs($admin)->putJson('/api/admin/settings/site.name',['value'=>['en'=>'Porikkhar Hall','bn'=>'পরীক্ষার হল']])
            ->assertOk()->assertJsonPath('value.bn','পরীক্ষার হল');
        $this->actingAs($admin)->getJson('/api/admin/settings/site.name')->assertOk();
        $this->actingAs($admin)->getJson('/api/admin/settings')->assertOk();
        $this->actingAs($admin)->getJson('/api/admin/audit-logs')->assertOk();
        $stats=$this->actingAs($admin)->getJson('/api/admin/dashboard')->assertOk()->json('stats');
        $this->assertSame(1,$stats['payments_pending']); $this->assertGreaterThanOrEqual(2,$stats['users_total']);
    }
}
