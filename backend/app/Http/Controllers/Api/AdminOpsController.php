<?php
namespace App\Http\Controllers\Api;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\Permission;
use App\Models\QuestionReport;
use App\Models\SubscriptionPlan;
use App\Models\SupportConversation;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\Voucher;
use App\Services\ChatBroadcaster;
use App\Support\AuditLogger;
use App\Support\UserSerializer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Admin operations: users, permissions, plans, payment accounts, payments,
 *  vouchers, announcements, reports, support inbox, settings, audit, stats.
 *  Every route is permission-gated in routes/api.php; mutations audit-logged. */
class AdminOpsController extends Controller {
    public function __construct(private readonly ChatBroadcaster $chat) {}
    private function ok(string $en,string $bn,array $extra=[],int $status=200): JsonResponse {
        return response()->json(array_merge(['status'=>'ok','message_en'=>$en,'message_bn'=>$bn],$extra),$status);
    }
    private function meta($p): array { return ['current_page'=>$p->currentPage(),'last_page'=>$p->lastPage(),'per_page'=>$p->perPage(),'total'=>$p->total()]; }
    private function perPage(Request $r): int { return max(1,min((int)$r->query('per_page',20),50)); }
    private function notFound(string $en,string $bn): never { throw new ApiException('not_found',404,$en,$bn); }

    public function dashboard(Request $request): JsonResponse {
        $one = fn(string $sql, array $b=[]) => DB::selectOne($sql,$b);
        $users = $one("SELECT COUNT(*) total, SUM(CASE WHEN role='student' THEN 1 ELSE 0 END) students,
            SUM(CASE WHEN created_at>=? THEN 1 ELSE 0 END) new_7d FROM users",[now()->subDays(7)]);
        $attempts = $one("SELECT COUNT(*) total, SUM(CASE WHEN status='graded' THEN 1 ELSE 0 END) graded,
            SUM(CASE WHEN DATE(started_at)=DATE(?) THEN 1 ELSE 0 END) today FROM exam_attempts",[now()]);
        $money = $one("SELECT COALESCE(SUM(CASE WHEN status='approved' THEN amount ELSE 0 END),0) revenue,
            SUM(CASE WHEN status='submitted' THEN 1 ELSE 0 END) pending_payments FROM payments");
        return response()->json(['stats'=>[
            'users_total'=>(int)$users->total,'students_total'=>(int)($users->students??0),'users_new_7d'=>(int)($users->new_7d??0),
            'attempts_total'=>(int)$attempts->total,'attempts_graded'=>(int)($attempts->graded??0),'attempts_today'=>(int)($attempts->today??0),
            'questions_active'=>DB::table('questions')->where('status','active')->count(),
            'exams_active'=>DB::table('exams')->where('status','active')->count(),
            'orders_pending'=>DB::table('orders')->whereIn('status',['pending','payment_submitted'])->count(),
            'payments_pending'=>(int)($money->pending_payments??0),'revenue_approved'=>(float)$money->revenue,
            'subscriptions_active'=>DB::table('subscriptions')->where('status','active')->where('expires_at','>=',now())->count(),
            'support_open'=>DB::table('support_conversations')->whereIn('status',['open','pending'])->count(),
            'reports_open'=>DB::table('question_reports')->where('status','open')->count(),
        ]]);
    }

    // ---- Users ----
    public function usersIndex(Request $request): JsonResponse {
        $request->validate(['role'=>['nullable',Rule::in(['student','admin','root'])],
            'status'=>['nullable',Rule::in(['active','suspended','banned'])],'q'=>['nullable','string','max:120']]);
        $p = User::query()
            ->when($request->filled('role'),fn($q)=>$q->where('role',$request->query('role')))
            ->when($request->filled('status'),fn($q)=>$q->where('status',$request->query('status')))
            ->when($request->filled('q'),fn($q)=>$q->where(fn($w)=>$w->where('name','like','%'.$request->query('q').'%')
                ->orWhere('email','like','%'.$request->query('q').'%')->orWhere('phone','like','%'.$request->query('q').'%')))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($this->perPage($request));
        return response()->json(['data'=>collect($p->items())->map(fn(User $u)=>UserSerializer::make($u))->all(),'meta'=>$this->meta($p)]);
    }
    public function usersShow(Request $request,int $id): JsonResponse {
        $u = User::query()->find($id) ?? $this->notFound('User not found.','ব্যবহারকারী পাওয়া যায়নি।');
        return response()->json(['user'=>UserSerializer::make($u)]);
    }
    public function usersUpdate(Request $request,int $id): JsonResponse {
        $v = $request->validate([
            'name'=>['sometimes','string','min:2','max:120'],
            'phone'=>['sometimes','nullable','string','max:32'],
            'locale'=>['sometimes',Rule::in(['bn','en'])],
            'role'=>['sometimes',Rule::in(['student','admin','root'])],
            'status'=>['sometimes',Rule::in(['active','suspended','banned'])],
        ]);
        $actor=$request->user(); $target=User::query()->find($id) ?? $this->notFound('User not found.','ব্যবহারকারী পাওয়া যায়নি।');
        $roleChange = isset($v['role']) && $v['role']!==$target->role;
        $statusChange = isset($v['status']) && $v['status']!==$target->status;
        if ((int)$target->id===(int)$actor->id && ($roleChange||$statusChange)) {
            throw new ApiException('self_change_forbidden',422,'You cannot change your own role or status.','নিজের ভূমিকা বা অবস্থা বদলানো যাবে না।');
        }
        if (($roleChange||$statusChange) && !$actor->hasPermission('manage_admins')) {
            throw new ApiException('forbidden',403,'You do not have permission to do this.','এটি করার অনুমতি আপনার নেই।');
        }
        // Only root may touch root accounts or grant root.
        if (($target->isRoot() || ($v['role']??null)==='root') && !$actor->isRoot()) {
            throw new ApiException('forbidden',403,'Only root can manage root accounts.','শুধু রুট অ্যাকাউন্ট রুটই ব্যবস্থাপনা করতে পারে।');
        }
        // Final-root protection.
        if ($target->isRoot() && ($roleChange || ($statusChange && $v['status']!=='active'))
            && User::query()->where('role','root')->where('status','active')->count()<=1) {
            throw new ApiException('final_root_protected',422,'The last active root account cannot be demoted or restricted.','সর্বশেষ সক্রিয় রুট অ্যাকাউন্ট নামানো বা সীমাবদ্ধ করা যাবে না।');
        }
        $before=['role'=>$target->role,'status'=>$target->status];
        $target->forceFill($v)->save();
        if ($statusChange && $v['status']!=='active') {
            DB::table('sessions')->where('user_id',$target->id)->delete();
        }
        AuditLogger::log($request,'user.updated',User::class,$target->id,['before'=>$before,'after'=>['role'=>$target->role,'status'=>$target->status]]);
        return $this->ok('User updated.','ব্যবহারকারী হালনাগাদ হয়েছে।',['user'=>UserSerializer::make($target->refresh())]);
    }
    public function permissionsIndex(): JsonResponse {
        $rows=Permission::query()->orderBy('key')->get();
        return response()->json(['data'=>$rows->map(fn(Permission $p)=>['id'=>(int)$p->id,'key'=>$p->key,'name_en'=>$p->name_en,'name_bn'=>$p->name_bn])->all()]);
    }
    public function userPermissions(Request $request,int $id): JsonResponse {
        $u=User::query()->find($id) ?? $this->notFound('User not found.','ব্যবহারকারী পাওয়া যায়নি।');
        $keys=$u->isRoot()?Permission::query()->pluck('key')->all():$u->permissions()->pluck('permissions.key')->all();
        return response()->json(['user_id'=>(int)$u->id,'role'=>$u->role,'permissions'=>array_values($keys)]);
    }
    public function setUserPermissions(Request $request,int $id): JsonResponse {
        $v=$request->validate(['permissions'=>['present','array','max:100'],'permissions.*'=>['string','max:64']]);
        $u=User::query()->find($id) ?? $this->notFound('User not found.','ব্যবহারকারী পাওয়া যায়নি।');
        if ($u->isRoot()) throw new ApiException('root_permissions_fixed',422,'Root already has every permission.','রুটের সব অনুমতিই আছে।');
        $ids=Permission::query()->whereIn('key',$v['permissions'])->pluck('id')->all();
        if (count($ids)!==count(array_unique($v['permissions']))) {
            throw new ApiException('unknown_permission',422,'One or more permission keys are unknown.','এক বা একাধিক অনুমতির কী অজানা।');
        }
        $u->permissions()->sync($ids);
        AuditLogger::log($request,'user.permissions_updated',User::class,$u->id,['permissions'=>$v['permissions']]);
        return $this->ok('Permissions updated.','অনুমতি হালনাগাদ হয়েছে।',['user_id'=>(int)$u->id,'permissions'=>array_values($v['permissions'])]);
    }

    // ---- Plans ----
    public function plansIndex(Request $request): JsonResponse {
        $p=SubscriptionPlan::query()->orderBy('sort_order')->orderBy('id')->paginate($this->perPage($request));
        return response()->json(['data'=>collect($p->items())->map(fn($x)=>$this->serializePlan($x))->all(),'meta'=>$this->meta($p)]);
    }
    public function plansStore(Request $request): JsonResponse {
        $v=$request->validate($this->planRules());
        $v['slug']=$v['slug']??Str::slug($v['name_en']).'-'.Str::lower(Str::random(6));
        if (SubscriptionPlan::query()->where('slug',$v['slug'])->exists())
            throw new ApiException('slug_taken',422,'A plan with this slug already exists.','এই স্লাগের একটি প্ল্যান ইতিমধ্যে আছে।');
        $plan=SubscriptionPlan::create($v);
        AuditLogger::log($request,'plan.created',SubscriptionPlan::class,$plan->id,[]);
        return $this->ok('Plan created.','প্ল্যান তৈরি হয়েছে।',['plan'=>$this->serializePlan($plan)],201);
    }
    public function plansUpdate(Request $request,int $id): JsonResponse {
        $plan=SubscriptionPlan::query()->find($id) ?? $this->notFound('Plan not found.','প্ল্যান পাওয়া যায়নি।');
        $v=$request->validate($this->planRules(true));
        if (isset($v['slug']) && SubscriptionPlan::query()->where('slug',$v['slug'])->where('id','!=',$id)->exists())
            throw new ApiException('slug_taken',422,'A plan with this slug already exists.','এই স্লাগের একটি প্ল্যান ইতিমধ্যে আছে।');
        $plan->forceFill($v)->save();
        AuditLogger::log($request,'plan.updated',SubscriptionPlan::class,$plan->id,['fields'=>array_keys($v)]);
        return $this->ok('Plan updated.','প্ল্যান হালনাগাদ হয়েছে।',['plan'=>$this->serializePlan($plan->refresh())]);
    }
    public function plansDestroy(Request $request,int $id): JsonResponse {
        $plan=SubscriptionPlan::query()->find($id) ?? $this->notFound('Plan not found.','প্ল্যান পাওয়া যায়নি।');
        $inUse=DB::table('orders')->where('plan_id',$id)->exists()||DB::table('subscriptions')->where('plan_id',$id)->exists();
        if ($inUse) { $plan->forceFill(['is_active'=>false])->save(); $archived=true; }
        else { $plan->delete(); $archived=false; }
        AuditLogger::log($request,'plan.deleted',SubscriptionPlan::class,$id,['archived'=>$archived]);
        return $this->ok($archived?'Plan deactivated because it is in use.':'Plan deleted.',
            $archived?'ব্যবহৃত হওয়ায় প্ল্যান নিষ্ক্রিয় করা হয়েছে।':'প্ল্যান মুছে ফেলা হয়েছে।',['archived'=>$archived,'deleted'=>!$archived]);
    }
    private function planRules(bool $partial=false): array {
        $req=$partial?'sometimes':'required';
        return ['name_en'=>[$req,'string','max:120'],'name_bn'=>[$req,'string','max:120'],
            'slug'=>['sometimes','nullable','string','max:120','regex:/^[a-z0-9-]+$/'],
            'price'=>[$req,'numeric','min:0'],'duration_days'=>[$req,'integer','min:1','max:3650'],
            'level_id'=>['sometimes','nullable','integer','min:1','exists:levels,id'],
            'is_active'=>['sometimes','boolean'],'sort_order'=>['sometimes','integer','min:0']];
    }
    private function serializePlan(SubscriptionPlan $p): array {
        return ['id'=>(int)$p->id,'name_en'=>$p->name_en,'name_bn'=>$p->name_bn,'slug'=>$p->slug,
            'price'=>(float)$p->price,'duration_days'=>(int)$p->duration_days,
            'level_id'=>$p->level_id!==null?(int)$p->level_id:null,'is_active'=>(bool)$p->is_active,'sort_order'=>(int)$p->sort_order];
    }

    // ---- Payment accounts ----
    public function paymentAccountsIndex(Request $request): JsonResponse {
        $p=PaymentAccount::query()->orderBy('sort_order')->orderBy('id')->paginate($this->perPage($request));
        return response()->json(['data'=>collect($p->items())->map(fn($a)=>$this->serializeAccount($a))->all(),'meta'=>$this->meta($p)]);
    }
    public function paymentAccountsStore(Request $request): JsonResponse {
        $a=PaymentAccount::create($request->validate($this->accountRules()));
        AuditLogger::log($request,'payment_account.created',PaymentAccount::class,$a->id,['method'=>$a->method]);
        return $this->ok('Payment account created.','পেমেন্ট অ্যাকাউন্ট তৈরি হয়েছে।',['payment_account'=>$this->serializeAccount($a)],201);
    }
    public function paymentAccountsUpdate(Request $request,int $id): JsonResponse {
        $a=PaymentAccount::query()->find($id) ?? $this->notFound('Payment account not found.','পেমেন্ট অ্যাকাউন্ট পাওয়া যায়নি।');
        $a->forceFill($request->validate($this->accountRules(true)))->save();
        AuditLogger::log($request,'payment_account.updated',PaymentAccount::class,$a->id,[]);
        return $this->ok('Payment account updated.','পেমেন্ট অ্যাকাউন্ট হালনাগাদ হয়েছে।',['payment_account'=>$this->serializeAccount($a->refresh())]);
    }
    public function paymentAccountsDestroy(Request $request,int $id): JsonResponse {
        $a=PaymentAccount::query()->find($id) ?? $this->notFound('Payment account not found.','পেমেন্ট অ্যাকাউন্ট পাওয়া যায়নি।');
        $a->delete(); AuditLogger::log($request,'payment_account.deleted',PaymentAccount::class,$id,[]);
        return $this->ok('Payment account deleted.','পেমেন্ট অ্যাকাউন্ট মুছে ফেলা হয়েছে।',['deleted'=>true]);
    }
    private function accountRules(bool $partial=false): array {
        $req=$partial?'sometimes':'required';
        return ['method'=>[$req,'string','max:32'],'name_en'=>[$req,'string','max:120'],'name_bn'=>[$req,'string','max:120'],
            'account_number'=>[$req,'string','max:64'],'account_name'=>['sometimes','nullable','string','max:120'],
            'instructions_en'=>['sometimes','nullable','string','max:2000'],'instructions_bn'=>['sometimes','nullable','string','max:2000'],
            'is_active'=>['sometimes','boolean'],'sort_order'=>['sometimes','integer','min:0']];
    }
    private function serializeAccount(PaymentAccount $a): array {
        return ['id'=>(int)$a->id,'method'=>$a->method,'name_en'=>$a->name_en,'name_bn'=>$a->name_bn,
            'account_number'=>$a->account_number,'account_name'=>$a->account_name,
            'instructions_en'=>$a->instructions_en,'instructions_bn'=>$a->instructions_bn,
            'is_active'=>(bool)$a->is_active,'sort_order'=>(int)$a->sort_order];
    }

    // ---- Payments list (approve/reject already in CommerceController) ----
    public function paymentsIndex(Request $request): JsonResponse {
        $request->validate(['status'=>['nullable',Rule::in(['submitted','approved','rejected'])]]);
        $p=Payment::query()->with(['user:id,name,email','order:id,public_code,total_amount,status'])
            ->when($request->filled('status'),fn($q)=>$q->where('status',$request->query('status')))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($this->perPage($request));
        return response()->json(['data'=>collect($p->items())->map(fn(Payment $x)=>[
            'id'=>(int)$x->id,'order_id'=>(int)$x->order_id,'order_code'=>$x->order?->public_code,
            'user'=>$x->user?['id'=>(int)$x->user->id,'name'=>$x->user->name,'email'=>$x->user->email]:null,
            'method'=>$x->method,'transaction_id'=>$x->transaction_id,'amount'=>(float)$x->amount,'status'=>$x->status,
            'reviewed_by'=>$x->reviewed_by!==null?(int)$x->reviewed_by:null,
            'reviewed_at'=>$x->reviewed_at?->toIso8601String(),'created_at'=>$x->created_at?->toIso8601String(),
        ])->all(),'meta'=>$this->meta($p)]);
    }

    // ---- Vouchers update/delete (create/list in CommerceController) ----
    public function vouchersShow(Request $request,int $id): JsonResponse {
        $v=Voucher::query()->find($id) ?? $this->notFound('Voucher not found.','ভাউচার পাওয়া যায়নি।');
        return response()->json(['voucher'=>$this->serializeVoucher($v)]);
    }
    public function vouchersUpdate(Request $request,int $id): JsonResponse {
        $voucher=Voucher::query()->find($id) ?? $this->notFound('Voucher not found.','ভাউচার পাওয়া যায়নি।');
        $v=$request->validate(['is_active'=>['sometimes','boolean'],
            'max_redemptions'=>['sometimes','nullable','integer','min:1'],
            'starts_at'=>['sometimes','nullable','date'],'expires_at'=>['sometimes','nullable','date'],
            'discount_value'=>['sometimes','nullable','numeric','min:0']]);
        $voucher->forceFill($v)->save();
        AuditLogger::log($request,'voucher.updated',Voucher::class,$voucher->id,['fields'=>array_keys($v)]);
        return $this->ok('Voucher updated.','ভাউচার হালনাগাদ হয়েছে।',['voucher'=>$this->serializeVoucher($voucher->refresh())]);
    }
    public function vouchersDestroy(Request $request,int $id): JsonResponse {
        $voucher=Voucher::query()->find($id) ?? $this->notFound('Voucher not found.','ভাউচার পাওয়া যায়নি।');
        if (DB::table('voucher_redemptions')->where('voucher_id',$id)->exists()) {
            $voucher->forceFill(['is_active'=>false])->save(); $archived=true;
        } else { $voucher->delete(); $archived=false; }
        AuditLogger::log($request,'voucher.deleted',Voucher::class,$id,['archived'=>$archived]);
        return $this->ok($archived?'Voucher deactivated because it was redeemed.':'Voucher deleted.',
            $archived?'ব্যবহৃত হওয়ায় ভাউচার নিষ্ক্রিয় করা হয়েছে।':'ভাউচার মুছে ফেলা হয়েছে।',['archived'=>$archived,'deleted'=>!$archived]);
    }
    private function serializeVoucher(Voucher $v): array {
        return ['id'=>(int)$v->id,'type'=>$v->type,'discount_type'=>$v->discount_type,
            'discount_value'=>$v->discount_value!==null?(float)$v->discount_value:null,
            'plan_id'=>$v->plan_id!==null?(int)$v->plan_id:null,'level_id'=>$v->level_id!==null?(int)$v->level_id:null,
            'max_redemptions'=>$v->max_redemptions!==null?(int)$v->max_redemptions:null,
            'per_user_limit'=>(int)$v->per_user_limit,'redeemed_count'=>(int)$v->redeemed_count,
            'starts_at'=>$v->starts_at?->toIso8601String(),'expires_at'=>$v->expires_at?->toIso8601String(),
            'is_active'=>(bool)$v->is_active,'created_at'=>$v->created_at?->toIso8601String()];
    }

    // ---- Announcements ----
    public function announcementsIndex(Request $request): JsonResponse {
        $p=Announcement::query()->orderByDesc('created_at')->orderByDesc('id')->paginate($this->perPage($request));
        return response()->json(['data'=>collect($p->items())->map(fn($a)=>$this->serializeAnnouncement($a))->all(),'meta'=>$this->meta($p)]);
    }
    public function announcementsStore(Request $request): JsonResponse {
        $a=Announcement::create($request->validate($this->announcementRules()));
        AuditLogger::log($request,'announcement.created',Announcement::class,$a->id,['target_type'=>$a->target_type]);
        return $this->ok('Announcement created.','ঘোষণা তৈরি হয়েছে।',['announcement'=>$this->serializeAnnouncement($a)],201);
    }
    public function announcementsUpdate(Request $request,int $id): JsonResponse {
        $a=Announcement::query()->find($id) ?? $this->notFound('Announcement not found.','ঘোষণা পাওয়া যায়নি।');
        $a->forceFill($request->validate($this->announcementRules(true)))->save();
        AuditLogger::log($request,'announcement.updated',Announcement::class,$a->id,[]);
        return $this->ok('Announcement updated.','ঘোষণা হালনাগাদ হয়েছে।',['announcement'=>$this->serializeAnnouncement($a->refresh())]);
    }
    public function announcementsDestroy(Request $request,int $id): JsonResponse {
        $a=Announcement::query()->find($id) ?? $this->notFound('Announcement not found.','ঘোষণা পাওয়া যায়নি।');
        $a->delete(); AuditLogger::log($request,'announcement.deleted',Announcement::class,$id,[]);
        return $this->ok('Announcement deleted.','ঘোষণা মুছে ফেলা হয়েছে।',['deleted'=>true]);
    }
    private function announcementRules(bool $partial=false): array {
        $req=$partial?'sometimes':'required';
        return ['title_en'=>[$req,'string','max:255'],'title_bn'=>[$req,'string','max:255'],
            'body_en'=>[$req,'string','max:10000'],'body_bn'=>[$req,'string','max:10000'],
            'is_active'=>['sometimes','boolean'],'published_at'=>['sometimes','nullable','date'],
            'ends_at'=>['sometimes','nullable','date'],
            'target_type'=>['sometimes',Rule::in(['all','role','level'])],
            'target_role'=>['sometimes','nullable',Rule::in(['student','admin','root'])],
            'target_level_id'=>['sometimes','nullable','integer','min:1','exists:levels,id']];
    }
    private function serializeAnnouncement(Announcement $a): array {
        return ['id'=>(int)$a->id,'title_en'=>$a->title_en,'title_bn'=>$a->title_bn,'body_en'=>$a->body_en,'body_bn'=>$a->body_bn,
            'is_active'=>(bool)$a->is_active,'published_at'=>$a->published_at?->toIso8601String(),'ends_at'=>$a->ends_at?->toIso8601String(),
            'target_type'=>$a->target_type??'all','target_role'=>$a->target_role,
            'target_level_id'=>$a->target_level_id!==null?(int)$a->target_level_id:null,
            'created_at'=>$a->created_at?->toIso8601String()];
    }

    // ---- Question reports ----
    public function reportsIndex(Request $request): JsonResponse {
        $request->validate(['status'=>['nullable',Rule::in(['open','reviewed','resolved','rejected'])]]);
        $p=QuestionReport::query()->with(['user:id,name,email','question:id,body_en,body_bn,subject_id,status'])
            ->when($request->filled('status'),fn($q)=>$q->where('status',$request->query('status')))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($this->perPage($request));
        return response()->json(['data'=>collect($p->items())->map(fn(QuestionReport $r)=>$this->serializeReport($r))->all(),'meta'=>$this->meta($p)]);
    }
    public function reportsResolve(Request $request,int $id): JsonResponse {
        $v=$request->validate(['status'=>['required',Rule::in(['reviewed','resolved','rejected'])],
            'resolution_note'=>['nullable','string','max:2000']]);
        $r=QuestionReport::query()->find($id) ?? $this->notFound('Report not found.','রিপোর্ট পাওয়া যায়নি।');
        $r->forceFill(['status'=>$v['status'],'resolution_note'=>$v['resolution_note']??null,
            'resolved_by'=>$request->user()->id,'resolved_at'=>now()])->save();
        AuditLogger::log($request,'question_report.'.$v['status'],QuestionReport::class,$r->id,[]);
        return $this->ok('Report updated.','রিপোর্ট হালনাগাদ হয়েছে।',['report'=>$this->serializeReport($r->refresh())]);
    }
    private function serializeReport(QuestionReport $r): array {
        return ['id'=>(int)$r->id,'question_id'=>(int)$r->question_id,'reason'=>$r->reason,'status'=>$r->status,
            'user'=>$r->relationLoaded('user')&&$r->user?['id'=>(int)$r->user->id,'name'=>$r->user->name,'email'=>$r->user->email]:null,
            'question'=>$r->relationLoaded('question')&&$r->question?['id'=>(int)$r->question->id,'body_en'=>$r->question->body_en,'body_bn'=>$r->question->body_bn]:null,
            'resolved_by'=>$r->resolved_by!==null?(int)$r->resolved_by:null,
            'resolved_at'=>$r->resolved_at?->toIso8601String(),'resolution_note'=>$r->resolution_note,
            'created_at'=>$r->created_at?->toIso8601String()];
    }

    // ---- Support inbox ----
    public function supportInbox(Request $request): JsonResponse {
        $request->validate(['status'=>['nullable',Rule::in(['open','pending','closed'])],
            'assigned_to'=>['nullable','integer','min:1'],'q'=>['nullable','string','max:120']]);
        $p=SupportConversation::query()->with('user:id,name,email')
            ->when($request->filled('status'),fn($q)=>$q->where('status',$request->query('status')))
            ->when($request->filled('assigned_to'),fn($q)=>$q->where('assigned_to',(int)$request->query('assigned_to')))
            ->when($request->boolean('unassigned'),fn($q)=>$q->whereNull('assigned_to'))
            ->when($request->filled('q'),fn($q)=>$q->where('subject','like','%'.$request->query('q').'%'))
            ->orderByRaw('last_message_at IS NULL, last_message_at DESC')->orderByDesc('id')
            ->paginate($this->perPage($request));
        return response()->json(['data'=>collect($p->items())->map(fn(SupportConversation $c)=>$this->serializeConversation($c))->all(),'meta'=>$this->meta($p)]);
    }
    public function supportAssign(Request $request,int $id): JsonResponse {
        $v=$request->validate(['assigned_to'=>['present','nullable','integer','min:1','exists:users,id']]);
        $c=SupportConversation::query()->find($id) ?? $this->notFound('Conversation not found.','কথোপকথন পাওয়া যায়নি।');
        if ($v['assigned_to']!==null) {
            $assignee=User::query()->find($v['assigned_to']);
            if ($assignee===null || !$assignee->hasPermission('manage_support'))
                throw new ApiException('assignee_not_staff',422,'Assignee must be support staff.','দায়িত্বপ্রাপ্ত ব্যক্তিকে সাপোর্ট কর্মী হতে হবে।');
        }
        $c->forceFill(['assigned_to'=>$v['assigned_to']])->save();
        AuditLogger::log($request,'support.assigned',SupportConversation::class,$c->id,['assigned_to'=>$v['assigned_to']]);
        $this->chat->conversationEvent($c,'conversation.assigned');
        return $this->ok('Conversation assigned.','কথোপকথনের দায়িত্ব দেওয়া হয়েছে।',['conversation'=>$this->serializeConversation($c->refresh())]);
    }
    public function supportClose(Request $request,int $id): JsonResponse {
        $c=SupportConversation::query()->find($id) ?? $this->notFound('Conversation not found.','কথোপকথন পাওয়া যায়নি।');
        $c->forceFill(['status'=>'closed'])->save();
        AuditLogger::log($request,'support.closed',SupportConversation::class,$c->id,[]);
        $this->chat->conversationEvent($c,'conversation.closed');
        return $this->ok('Conversation closed.','কথোপকথন বন্ধ করা হয়েছে।',['conversation'=>$this->serializeConversation($c->refresh())]);
    }
    public function supportReopen(Request $request,int $id): JsonResponse {
        $c=SupportConversation::query()->find($id) ?? $this->notFound('Conversation not found.','কথোপকথন পাওয়া যায়নি।');
        $c->forceFill(['status'=>'open'])->save();
        AuditLogger::log($request,'support.reopened',SupportConversation::class,$c->id,[]);
        $this->chat->conversationEvent($c,'conversation.updated');
        return $this->ok('Conversation reopened.','কথোপকথন আবার খোলা হয়েছে।',['conversation'=>$this->serializeConversation($c->refresh())]);
    }
    private function serializeConversation(SupportConversation $c): array {
        return ['id'=>(int)$c->id,'user_id'=>(int)$c->user_id,'subject'=>$c->subject,'status'=>$c->status,
            'assigned_to'=>$c->assigned_to!==null?(int)$c->assigned_to:null,
            'user'=>$c->relationLoaded('user')&&$c->user?['id'=>(int)$c->user->id,'name'=>$c->user->name,'email'=>$c->user->email]:null,
            'last_message_at'=>$c->last_message_at?->toIso8601String(),'created_at'=>$c->created_at?->toIso8601String()];
    }

    // ---- Settings + audit ----
    public function settingsIndex(): JsonResponse {
        $rows=SystemSetting::query()->orderBy('key')->limit(200)->get();
        return response()->json(['data'=>$rows->map(fn(SystemSetting $s)=>['key'=>$s->key,'value'=>$s->value,
            'updated_at'=>$s->updated_at?->toIso8601String()])->all()]);
    }
    public function settingsShow(Request $request,string $key): JsonResponse {
        $s=SystemSetting::query()->where('key',$key)->first() ?? $this->notFound('Setting not found.','সেটিং পাওয়া যায়নি।');
        return response()->json(['key'=>$s->key,'value'=>$s->value,'updated_at'=>$s->updated_at?->toIso8601String()]);
    }
    public function settingsUpdate(Request $request,string $key): JsonResponse {
        if (!preg_match('/^[a-z0-9_.-]{1,120}$/',$key))
            throw new ApiException('invalid_setting_key',422,'Invalid setting key.','সেটিং কী সঠিক নয়।');
        $v=$request->validate(['value'=>['present']]);
        $s=SystemSetting::setValue($key,$v['value']);
        $sensitive=(bool)preg_match('/secret|password|token|key/i',$key);
        AuditLogger::log($request,'setting.updated',SystemSetting::class,$s->id,['key'=>$key,'value'=>$sensitive?'[redacted]':$v['value']]);
        return $this->ok('Setting updated.','সেটিং হালনাগাদ হয়েছে।',['key'=>$s->key,'value'=>$s->value]);
    }
    public function auditLogsIndex(Request $request): JsonResponse {
        $request->validate(['action'=>['nullable','string','max:128'],'user_id'=>['nullable','integer','min:1']]);
        $p=AuditLog::query()->with('user:id,name,email')
            ->when($request->filled('action'),fn($q)=>$q->where('action',$request->query('action')))
            ->when($request->filled('user_id'),fn($q)=>$q->where('user_id',(int)$request->query('user_id')))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($this->perPage($request));
        return response()->json(['data'=>collect($p->items())->map(fn(AuditLog $l)=>[
            'id'=>(int)$l->id,'action'=>$l->action,'subject_type'=>$l->subject_type,
            'subject_id'=>$l->subject_id!==null?(int)$l->subject_id:null,'meta'=>$l->meta,'ip_address'=>$l->ip_address,
            'user'=>$l->user?['id'=>(int)$l->user->id,'name'=>$l->user->name,'email'=>$l->user->email]:null,
            'created_at'=>$l->created_at?->toIso8601String(),
        ])->all(),'meta'=>$this->meta($p)]);
    }
}
