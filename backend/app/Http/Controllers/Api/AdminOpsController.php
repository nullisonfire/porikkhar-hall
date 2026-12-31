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
use App\Support\ConfirmPassword;
use App\Support\PaymentReceiptSerializer;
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
    /** Sensitive keys: only root may grant or remove them (S-03). */
    private const SENSITIVE_PERMISSIONS = ['manage_permissions','manage_admins','manage_settings',
        'manage_payment_accounts','approve_payments','manage_security','manage_backups','manage_email',
        'manage_maintenance','manage_subscriptions','manage_content','manage_policies','manage_plans',
        'manage_vouchers','manage_results'];
    /** All 31 seeded permission keys (PermissionSeeder is canonical). */
    private const ALL_PERMISSION_KEYS = ['manage_tracks','manage_levels','manage_subjects','manage_chapters',
        'manage_questions','import_questions','manage_exams','view_results','manage_results','manage_students',
        'manage_admins','manage_permissions','manage_plans','view_orders','approve_payments','reject_payments',
        'manage_vouchers','manage_announcements','manage_support','view_analytics','manage_settings',
        'manage_policies','view_audit_logs','manage_backups','manage_email','manage_reports',
        'manage_subscriptions','manage_payment_accounts','manage_maintenance','manage_security','manage_content'];
    /** Default grant when an admin is created/promoted with no preset or
     *  permissions chosen, so an admin never lands in the zero-permission
     *  trap (admin button visible, every section denied). Non-sensitive
     *  keys only; applied by the system, not chosen by the actor, so a
     *  manage_admins-only promoter can still promote (explicit preset /
     *  permissions choices remain bound by the held + sensitive rules). */
    private const DEFAULT_ADMIN_PRESET = 'support_agent';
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
            'questions_active'=>DB::table('questions')->where('type','!=','passage')->whereIn('status',\App\Models\Question::LIVE_STATUSES)->count(),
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
            ->when($request->filled('q'),function($q)use($request){
                $term='%'.addcslashes((string)$request->query('q'),'%_\\').'%';
                $q->where(fn($w)=>$w->where('name','like',$term)->orWhere('email','like',$term)->orWhere('phone','like',$term));
            })
            ->when($request->filled('from'),fn($q)=>$q->whereDate('created_at','>=',$request->query('from')))
            ->when($request->filled('to'),fn($q)=>$q->whereDate('created_at','<=',$request->query('to')))
            ->orderBy(in_array($request->query('sort'),['created_at','name','email'],true)?$request->query('sort'):'created_at',
                $request->query('direction')==='asc'?'asc':'desc')
            ->orderByDesc('id')->paginate($this->perPage($request));
        return response()->json(['data'=>collect($p->items())->map(fn(User $u)=>UserSerializer::make($u))->all(),'meta'=>$this->meta($p)]);
    }
    public function usersShow(Request $request,int $id): JsonResponse {
        $u = User::query()->find($id) ?? $this->notFound('User not found.','ব্যবহারকারী পাওয়া যায়নি।');
        $user = UserSerializer::make($u);
        $user['admin_notes'] = $u->admin_notes ?? null;
        $user['ban_reason'] = $u->ban_reason ?? null;
        $user['restricted_until'] = $u->restricted_until?->toIso8601String();
        return response()->json(['user'=>$user,'inspector'=>[
            'subscriptions'=>DB::table('subscriptions')->where('user_id',$id)->orderByDesc('id')->limit(10)
                ->get(['id','plan_id','level_id','scope_type','track_id','status','starts_at','expires_at','source'])->all(),
            'orders'=>DB::table('orders')->where('user_id',$id)->orderByDesc('id')->limit(10)
                ->get(['id','public_code','plan_id','total_amount','status','created_at'])->all(),
            // Purchases summary, strictly scoped to this user (the
            // inspector previously showed every user's purchases via
            // an unscoped /admin/orders?q= call).
            'purchases'=>[
                'orders_count'=>DB::table('orders')->where('user_id',$id)->count(),
                'payments_count'=>DB::table('payments')->where('user_id',$id)->count(),
                'approved_total'=>(float)DB::table('payments')->where('user_id',$id)
                    ->where('status','approved')->sum('amount'),
            ],
            'attempts_total'=>DB::table('exam_attempts')->where('user_id',$id)->count(),
            'attempts_graded'=>DB::table('exam_attempts')->where('user_id',$id)->where('status','graded')->count(),
            'sessions_active'=>DB::table('sessions')->where('user_id',$id)->count(),
            'permissions'=>$u->isRoot()?['*']:$u->permissions()->pluck('permissions.key')->all(),
        ]]);
    }
    public function usersStore(Request $request): JsonResponse {
        $v=$request->validate(['name'=>['required','string','min:2','max:120'],
            'email'=>['required','email:rfc','max:190'],'phone'=>['nullable','string','max:32'],
            'role'=>['sometimes',Rule::in(['student','admin'])],
            'locale'=>['sometimes',Rule::in(['bn','en'])],
            // Atomic grant-admin: optional preset and/or exact
            // permissions; neither => default support_agent preset.
            'preset'=>['sometimes','nullable','string','max:64'],
            'permissions'=>['sometimes','nullable','array','max:100'],
            'permissions.*'=>['string','max:64'],
            'current_password'=>['sometimes','nullable','string','max:255']]);
        $isAdmin = ($v['role']??'student')==='admin';
        if ($isAdmin && !$request->user()->hasPermission('manage_admins'))
            throw new ApiException('forbidden',403,'You do not have permission to do this.','এটি করার অনুমতি আপনার নেই।');
        if (!$isAdmin && (($v['preset']??null)!==null || !empty($v['permissions'])))
            throw new ApiException('permissions_require_admin',422,'Permissions can only be granted to admins.','শুধু অ্যাডমিনকে অনুমতি দেওয়া যায়।');
        // Resolve (and actor-check) grants BEFORE creating anything,
        // so a forbidden grant never leaves a zero-permission admin.
        $grant = $isAdmin
            ? $this->resolveGrantPermissions($request->user(),$v['preset']??null,$v['permissions']??null,[],true)
            : null;
        if ($isAdmin) ConfirmPassword::assert($request);
        if (User::query()->where('email',strtolower($v['email']))->exists())
            throw new ApiException('registration_unavailable',422,'This account could not be created.','এই অ্যাকাউন্ট তৈরি করা যায়নি।');
        $token=Str::random(64);
        $u=DB::transaction(function () use ($request,$v,$grant,$token): User {
            $u=User::create(['name'=>$v['name'],'email'=>strtolower($v['email']),'phone'=>$v['phone']??null,
                'role'=>$v['role']??'student','status'=>'active','locale'=>$v['locale']??'bn',
                'password'=>\Illuminate\Support\Facades\Hash::make(Str::random(48))]);
            if ($grant !== null) $this->syncGrantPermissions($u,$grant['permissions']);
            // Invited user sets their own password via the reset flow.
            DB::table('password_reset_tokens')->insert(['email'=>$u->email,'token'=>hash('sha256',$token),'created_at'=>now()]);
            AuditLogger::logStrict($request,'user.created',User::class,$u->id,[
                'role'=>$u->role,
                'preset'=>$grant['preset']??null,
                'permissions'=>$grant['permissions']??[],
                'default_preset_applied'=>$grant['is_default']??false,
            ]);
            return $u;
        });
        $frontend=rtrim((string)(config('services.frontend.url')?:''),'/');
        app(\App\Services\EmailService::class)->queueRaw($u->email,'Your Porikkhar Hall account',
            "An account was created for you. Set your password: ".($frontend!==''?$frontend.'/reset-password#token='.urlencode($token).'&email='.urlencode($u->email):$token)."\n",'invite',null,(int)$u->id);
        return $this->ok('User created. An invite email was sent.','ব্যবহারকারী তৈরি হয়েছে। আমন্ত্রণ ইমেইল পাঠানো হয়েছে।',['user'=>UserSerializer::make($u->refresh())],201);
    }
    public function usersBulkStatus(Request $request): JsonResponse {
        $v=$request->validate(['user_ids'=>['required','array','min:1','max:200'],'user_ids.*'=>['integer','min:1'],
            'status'=>['required',Rule::in(['active','suspended','banned'])]]);
        $actor=$request->user(); $updated=0; $skipped=[];
        foreach (array_unique($v['user_ids']) as $uid) {
            $target=User::query()->find($uid);
            if ($target===null || (int)$target->id===(int)$actor->id || $target->isRoot()
                || ($target->role==='admin' && !$actor->hasPermission('manage_admins'))) { $skipped[]=$uid; continue; }
            $target->forceFill(['status'=>$v['status']])->save();
            if ($v['status']!=='active') DB::table('sessions')->where('user_id',$target->id)->delete();
            $updated++;
        }
        AuditLogger::log($request,'user.bulk_status',User::class,null,['status'=>$v['status'],'updated'=>$updated,'skipped'=>$skipped]);
        return $this->ok('Users updated.','ব্যবহারকারীরা হালনাগাদ হয়েছে।',['updated'=>$updated,'skipped'=>$skipped]);
    }
    public function userForceLogout(Request $request,int $id): JsonResponse {
        $u=User::query()->find($id) ?? $this->notFound('User not found.','ব্যবহারকারী পাওয়া যায়নি।');
        if ($u->isRoot() && !$request->user()->isRoot())
            throw new ApiException('forbidden',403,'Only root can manage root accounts.','শুধু রুট অ্যাকাউন্ট রুটই ব্যবস্থাপনা করতে পারে।');
        // W-5: manage_students alone must not DoS staff sessions —
        // force-logging-out an admin needs manage_admins (root exempt
        // via hasPermission), mirroring usersBulkStatus.
        if ($u->role==='admin' && !$request->user()->hasPermission('manage_admins'))
            throw new ApiException('forbidden',403,'Only an admin manager can sign out an admin.','শুধু অ্যাডমিন ব্যবস্থাপক অ্যাডমিনকে সাইন আউট করতে পারে।');
        $n=DB::table('sessions')->where('user_id',$id)->delete();
        AuditLogger::log($request,'user.force_logout',User::class,$id,['sessions_revoked'=>$n]);
        return $this->ok('User signed out everywhere.','ব্যবহারকারী সব জায়গা থেকে সাইন আউট হয়েছে।',['sessions_revoked'=>$n]);
    }
    public function rootAdmins(Request $request): JsonResponse {
        $admins=User::query()->whereIn('role',['admin','root'])->orderBy('role')->orderBy('id')->get();
        return response()->json(['data'=>$admins->map(fn(User $u)=>array_merge(UserSerializer::make($u),[
            'permissions'=>$u->isRoot()?['*']:$u->permissions()->pluck('permissions.key')->all(),
            'sessions_active'=>DB::table('sessions')->where('user_id',$u->id)->count(),
        ]))->all()]);
    }
    public function permissionPresets(): JsonResponse {
        return response()->json(['data'=>self::presets()]);
    }
    public function applyPermissionPreset(Request $request,int $id): JsonResponse {
        $v=$request->validate(['preset'=>['required','string','max:64']]);
        $presets=self::presets();
        if (!isset($presets[$v['preset']]))
            throw new ApiException('unknown_preset',422,'Unknown preset.','অজানা প্রিসেট।');
        $request->merge(['permissions'=>$presets[$v['preset']]['permissions']]);
        return $this->setUserPermissions($request,$id);
    }
    private static function presets(): array {
        return [
            // Also the default preset for a newly granted admin.
            'support_agent'=>['name_en'=>'Support agent','name_bn'=>'সাপোর্ট এজেন্ট','permissions'=>['manage_support','manage_students','view_analytics']],
            'content_editor'=>['name_en'=>'Content editor','name_bn'=>'কনটেন্ট সম্পাদক','permissions'=>['manage_questions','manage_subjects','manage_chapters','manage_content','import_questions']],
            'exam_manager'=>['name_en'=>'Exam manager','name_bn'=>'পরীক্ষা ব্যবস্থাপক','permissions'=>['manage_exams','manage_questions','view_results','manage_results','view_analytics']],
            'finance'=>['name_en'=>'Finance','name_bn'=>'অর্থ','permissions'=>['view_orders','approve_payments','reject_payments','manage_subscriptions','manage_vouchers']],
            'ops'=>['name_en'=>'Operations','name_bn'=>'অপারেশনস','permissions'=>['manage_settings','manage_maintenance','manage_backups','manage_email','manage_security','view_analytics']],
            'read_only'=>['name_en'=>'Read only','name_bn'=>'শুধু দেখা','permissions'=>['view_analytics','view_orders','view_results','view_audit_logs']],
            // Every seeded key incl. sensitive ones: applying it is
            // root-only via the setUserPermissions sensitive rule.
            'full_admin'=>['name_en'=>'Full admin','name_bn'=>'পূর্ণ অ্যাডমিন','permissions'=>self::ALL_PERMISSION_KEYS],
        ];
    }
    /**
     * Resolve the grant set for an atomic grant-admin (usersStore /
     * usersUpdate). Contract: a non-empty `permissions` array is the
     * EXACT final set (preset then only records the chosen base);
     * otherwise the named preset's set; otherwise — when $applyDefault
     * — the default support_agent preset so the admin is never left
     * with zero permissions. Returns null when nothing was supplied
     * and no default applies (existing grants stay untouched).
     * Explicit choices mirror setUserPermissions actor rules: root
     * any; non-root only keys they hold, sensitive keys root-only,
     * in both the add and remove directions. The system-applied
     * default preset is exempt from the held rule (non-sensitive
     * keys only; see DEFAULT_ADMIN_PRESET).
     * @param list<string> $before current grant keys of the target
     * @return array{preset:?string,permissions:list<string>,is_default:bool}|null
     */
    private function resolveGrantPermissions(User $actor, ?string $preset, ?array $permissions, array $before, bool $applyDefault): ?array {
        $supplied = $preset !== null || ($permissions !== null && $permissions !== []);
        if (!$supplied && !$applyDefault) return null;
        $isDefault = !$supplied;
        if ($isDefault) $preset = self::DEFAULT_ADMIN_PRESET;
        $presets = self::presets();
        if ($preset !== null && !isset($presets[$preset]))
            throw new ApiException('unknown_preset',422,'Unknown preset.','অজানা প্রিসেট।');
        $requested = ($permissions !== null && $permissions !== [])
            ? array_values(array_unique($permissions))
            : $presets[$preset]['permissions'];
        $this->ensurePermissionRows($requested);
        if (!$actor->isRoot() && !$isDefault) {
            $held = $actor->permissions()->pluck('permissions.key')->all();
            $added = array_diff($requested,$before);
            $removed = array_diff($before,$requested);
            if (array_diff($added,$held) !== [] || array_diff($removed,$held) !== []
                || array_intersect($added,self::SENSITIVE_PERMISSIONS) !== []
                || array_intersect($removed,self::SENSITIVE_PERMISSIONS) !== [])
                throw new ApiException('forbidden',403,'You can only grant or remove permissions you hold, and sensitive permissions are root-only.','আপনি শুধু নিজের অনুমতিই দিতে বা সরাতে পারবেন, আর সংবেদনশীল অনুমতি শুধু রুট দিতে পারে।');
        }
        return ['preset'=>$preset,'permissions'=>$requested,'is_default'=>$isDefault];
    }
    /**
     * Canonical keys are valid even if PermissionSeeder has not run
     * yet (fresh install / partial seed): materialize their rows so a
     * grant — above all the default preset — never fails or lands
     * empty. Non-canonical keys stay unknown_permission. The seeder
     * later fills in the proper Bangla names via updateOrCreate.
     * @param list<string> $keys
     */
    private function ensurePermissionRows(array $keys): void {
        if (array_diff($keys,self::ALL_PERMISSION_KEYS) !== [])
            throw new ApiException('unknown_permission',422,'One or more permission keys are unknown.','এক বা একাধিক অনুমতির কী অজানা।');
        $existing = Permission::query()->whereIn('key',$keys)->pluck('key')->all();
        foreach (array_diff($keys,$existing) as $key) {
            try {
                Permission::query()->firstOrCreate(['key'=>$key],
                    ['name_en'=>Str::headline(str_replace('_',' ',$key)),'name_bn'=>$key]);
            } catch (\Illuminate\Database\QueryException) {
                // Concurrent insert won; the row exists now.
            }
        }
    }
    /** Sync a resolved grant set onto the target (inside caller's transaction). */
    private function syncGrantPermissions(User $target, array $keys): void {
        $ids = Permission::query()->whereIn('key',$keys)->pluck('id')->all();
        $target->permissions()->sync($ids);
        $target->unsetRelation('permissions');
    }
    public function usersUpdate(Request $request,int $id): JsonResponse {
        $v = $request->validate([
            'name'=>['sometimes','string','min:2','max:120'],
            'phone'=>['sometimes','nullable','string','max:32'],
            'locale'=>['sometimes',Rule::in(['bn','en'])],
            'role'=>['sometimes',Rule::in(['student','admin','root'])],
            'status'=>['sometimes',Rule::in(['active','suspended','banned'])],
            'admin_notes'=>['sometimes','nullable','string','max:5000'],
            'ban_reason'=>['sometimes','nullable','string','max:1000'],
            'restricted_until'=>['sometimes','nullable','date'],
            // Atomic grant-admin: optional preset and/or exact
            // permissions when the target becomes/is admin. Neither
            // supplied + zero current grants => default support_agent
            // preset, never a zero-permission admin.
            'preset'=>['sometimes','nullable','string','max:64'],
            'permissions'=>['sometimes','nullable','array','max:100'],
            'permissions.*'=>['string','max:64'],
            'current_password'=>['sometimes','nullable','string','max:255'],
        ]);
        $preset = $v['preset'] ?? null;
        $permissions = $v['permissions'] ?? null;
        unset($v['current_password'],$v['preset'],$v['permissions']);
        $actor=$request->user();
        return DB::transaction(function () use ($request,$v,$id,$actor,$preset,$permissions): JsonResponse {
            // Lock root rows + target: final-root check cannot race (S-21).
            User::query()->where('role','root')->lockForUpdate()->get();
            $target=User::query()->lockForUpdate()->find($id) ?? $this->notFound('User not found.','ব্যবহারকারী পাওয়া যায়নি।');
            $roleChange = isset($v['role']) && $v['role']!==$target->role;
            $statusChange = isset($v['status']) && $v['status']!==$target->status;
            $finalRole = $v['role'] ?? $target->role;
            $grantSupplied = $preset !== null || ($permissions !== null && $permissions !== []);
            if ((int)$target->id===(int)$actor->id && ($roleChange||$statusChange||$grantSupplied)) {
                throw new ApiException('self_change_forbidden',422,'You cannot change your own role or status.','নিজের ভূমিকা বা অবস্থা বদলানো যাবে না।');
            }
            if (($roleChange||$statusChange) && !$actor->hasPermission('manage_admins')) {
                throw new ApiException('forbidden',403,'You do not have permission to do this.','এটি করার অনুমতি আপনার নেই।');
            }
            // Editing an admin/root profile needs manage_admins (S-42).
            if ($target->role!=='student' && (int)$target->id!==(int)$actor->id && !$actor->hasPermission('manage_admins')) {
                throw new ApiException('forbidden',403,'You do not have permission to do this.','এটি করার অনুমতি আপনার নেই।');
            }
            if (($target->isRoot() || ($v['role']??null)==='root') && !$actor->isRoot()) {
                throw new ApiException('forbidden',403,'Only root can manage root accounts.','শুধু রুট অ্যাকাউন্ট রুটই ব্যবস্থাপনা করতে পারে।');
            }
            if ($target->isRoot() && ($roleChange || ($statusChange && $v['status']!=='active'))
                && User::query()->where('role','root')->where('status','active')->count()<=1) {
                throw new ApiException('final_root_protected',422,'The last active root account cannot be demoted or restricted.','সর্বশেষ সক্রিয় রুট অ্যাকাউন্ট নামানো বা সীমাবদ্ধ করা যাবে না।');
            }
            if ($grantSupplied && $finalRole!=='admin') {
                throw new ApiException('permissions_require_admin',422,'Permissions can only be granted to admins.','শুধু অ্যাডমিনকে অনুমতি দেওয়া যায়।');
            }
            // Grant changes need manage_admins even without a role
            // change (route also allows manage_students profile edits).
            if ($grantSupplied && !$actor->hasPermission('manage_admins')) {
                throw new ApiException('forbidden',403,'You do not have permission to do this.','এটি করার অনুমতি আপনার নেই।');
            }
            $beforePermissions = $target->permissions()->pluck('permissions.key')->all();
            $grant = null;
            if ($finalRole==='admin') {
                // Default applies when becoming admin, when admin is
                // explicitly re-asserted, or root is demoted to admin
                // (root grant rows hold all 31 via the seeder; a demoted
                // root must not silently keep full_admin) — in each
                // case only if no explicit choice was supplied and the
                // target would otherwise have zero grants, except the
                // root demotion which always resets to the default.
                $applyDefault = !$grantSupplied && (
                    ($target->isRoot() && $roleChange)
                    || ((isset($v['role']) && $v['role']==='admin') && $beforePermissions===[])
                );
                $grant = $this->resolveGrantPermissions($actor,$preset,$permissions,$beforePermissions,$applyDefault);
            }
            if ($roleChange || $statusChange || $grant !== null) ConfirmPassword::assert($request);
            $before=['name'=>$target->name,'phone'=>$target->phone,'locale'=>$target->locale,
                'role'=>$target->role,'status'=>$target->status];
            $target->forceFill($v)->save();
            if ($roleChange && $v['role']==='student') {
                // Demotion strips grants + sessions atomically (S-04).
                $target->permissions()->sync([]);
                $target->unsetRelation('permissions');
            } elseif ($grant !== null) {
                $this->syncGrantPermissions($target,$grant['permissions']);
            } elseif ($roleChange && $v['role']==='root') {
                // Keep root grant rows complete/visible immediately,
                // mirroring PermissionSeeder.
                $target->permissions()->syncWithoutDetaching(Permission::query()->pluck('id')->all());
                $target->unsetRelation('permissions');
            }
            $grantsChanged = $grant !== null && (
                array_diff($grant['permissions'],$beforePermissions) !== []
                || array_diff($beforePermissions,$grant['permissions']) !== []);
            if ($roleChange || ($statusChange && $v['status']!=='active') || $grantsChanged) {
                DB::table('sessions')->where('user_id',$target->id)->delete();
                $target->forceFill(['remember_token'=>Str::random(60)])->save();
            }
            AuditLogger::logStrict($request,'user.updated',User::class,$target->id,[
                'before'=>$before,
                'after'=>['name'=>$target->name,'phone'=>$target->phone,'locale'=>$target->locale,
                    'role'=>$target->role,'status'=>$target->status],
                'ban_reason'=>$v['ban_reason']??null,
                'preset'=>$grant['preset']??null,
                'permissions'=>$grant['permissions']??null,
                'permissions_before'=>$grant!==null?array_values($beforePermissions):null,
                'default_preset_applied'=>$grant['is_default']??false,
            ]);
            return $this->ok('User updated.','ব্যবহারকারী হালনাগাদ হয়েছে।',['user'=>UserSerializer::make($target->refresh())]);
        });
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
        $v=$request->validate(['permissions'=>['present','array','max:100'],'permissions.*'=>['string','max:64'],
            'current_password'=>['sometimes','nullable','string','max:255']]);
        $actor=$request->user();
        $u=User::query()->find($id) ?? $this->notFound('User not found.','ব্যবহারকারী পাওয়া যায়নি।');
        if ($u->isRoot()) throw new ApiException('root_permissions_fixed',422,'Root already has every permission.','রুটের সব অনুমতিই আছে।');
        // Takeover defences (S-03): no self-edit, admins only, grant only
        // what you hold, sensitive keys are root-only.
        if ((int)$u->id===(int)$actor->id)
            throw new ApiException('self_change_forbidden',422,'You cannot change your own permissions.','নিজের অনুমতি বদলানো যাবে না।');
        if ($u->role!=='admin')
            throw new ApiException('target_not_admin',422,'Permissions can only be granted to admins. Promote the user first.','শুধু অ্যাডমিনকে অনুমতি দেওয়া যায়। আগে ব্যবহারকারীকে অ্যাডমিন করুন।');
        $requested=array_values(array_unique($v['permissions']));
        $sensitive=self::SENSITIVE_PERMISSIONS;
        $this->ensurePermissionRows($requested);
        $ids=Permission::query()->whereIn('key',$requested)->pluck('id')->all();
        $before=$u->permissions()->pluck('permissions.key')->all();
        if (!$actor->isRoot()) {
            $held=$actor->permissions()->pluck('permissions.key')->all();
            // Subset rule BOTH directions (V-6): granting keys you don't
            // hold AND stripping keys you don't hold (or any sensitive
            // key, held or not) are root-only. Otherwise a lone
            // manage_permissions holder could strip every other admin.
            $added=array_diff($requested,$before);
            $removed=array_diff($before,$requested);
            if (array_diff($added,$held)!==[] || array_diff($removed,$held)!==[]
                || array_intersect($added,$sensitive)!==[] || array_intersect($removed,$sensitive)!==[])
                throw new ApiException('forbidden',403,'You can only grant or remove permissions you hold, and sensitive permissions are root-only.','আপনি শুধু নিজের অনুমতিই দিতে বা সরাতে পারবেন, আর সংবেদনশীল অনুমতি শুধু রুট দিতে পারে।');
        }
        ConfirmPassword::assert($request);
        DB::transaction(function () use ($request,$u,$ids,$before,$requested): void {
            $u->permissions()->sync($ids);
            DB::table('sessions')->where('user_id',$u->id)->delete();
            AuditLogger::logStrict($request,'user.permissions_updated',User::class,$u->id,
                ['before'=>array_values($before),'after'=>$requested]);
        });
        return $this->ok('Permissions updated.','অনুমতি হালনাগাদ হয়েছে।',['user_id'=>(int)$u->id,'permissions'=>$requested]);
    }

    // ---- Plans ----
    public function plansIndex(Request $request): JsonResponse {
        $p=SubscriptionPlan::query()->orderBy('sort_order')->orderBy('id')->paginate($this->perPage($request));
        return response()->json(['data'=>collect($p->items())->map(fn($x)=>$this->serializePlan($x))->all(),'meta'=>$this->meta($p)]);
    }
    public function plansStore(Request $request): JsonResponse {
        $v=$request->validate($this->planRules());
        $scope=\App\Support\PlanScope::normalize($v,null,\App\Support\PlanScope::all());
        unset($v['scope_type'],$v['track_id'],$v['level_ids']);
        $v=array_merge($v,\App\Support\PlanScope::columns($scope));
        $this->assertPlanShape($request,array_merge($v,['scope'=>$scope]),null);
        if (($v['promo_price']??null)!==null) ConfirmPassword::assert($request);
        $v['slug']=$v['slug']??Str::slug($v['name_en']).'-'.Str::lower(Str::random(6));
        if (SubscriptionPlan::query()->where('slug',$v['slug'])->exists())
            throw new ApiException('slug_taken',422,'A plan with this slug already exists.','এই স্লাগের একটি প্ল্যান ইতিমধ্যে আছে।');
        $v['created_by']=$request->user()->id;
        $v['updated_by']=$request->user()->id;
        $plan=DB::transaction(function () use ($v,$scope) {
            $plan=SubscriptionPlan::create($v);
            \App\Support\PlanScope::syncPivot($plan,$scope);
            return $plan;
        });
        AuditLogger::log($request,'plan.created',SubscriptionPlan::class,$plan->id,['after'=>$this->serializePlan($plan)]);
        return $this->ok('Plan created.','প্ল্যান তৈরি হয়েছে।',['plan'=>$this->serializePlan($plan)],201);
    }
    public function plansUpdate(Request $request,int $id): JsonResponse {
        $plan=SubscriptionPlan::query()->find($id) ?? $this->notFound('Plan not found.','প্ল্যান পাওয়া যায়নি।');
        $v=$request->validate($this->planRules(true));
        // Merged-state checks (V-2): PATCHing only promo_price=0, only
        // duration, or only is_active on a free plan is judged on the
        // resulting plan, not the fragment sent.
        $existingScope=\App\Support\PlanScope::fromModel($plan);
        $scope=\App\Support\PlanScope::normalize($v,$existingScope);
        unset($v['scope_type'],$v['track_id'],$v['level_ids']);
        $v=array_merge($v,\App\Support\PlanScope::columns($scope));
        $merged=array_merge([
            'price'=>(float)$plan->price,
            'promo_price'=>$plan->promo_price!==null?(float)$plan->promo_price:null,
            'duration_days'=>(int)$plan->duration_days,
            'level_id'=>$plan->level_id!==null?(int)$plan->level_id:null,
            'is_active'=>(bool)$plan->is_active,
        ],$v,['scope'=>$scope]);
        $this->assertPlanShape($request,$merged,$plan);
        // Scope is economics: changing it needs step-up and records
        // an economics editor (barred from ordering the plan).
        $sensitiveChange=\App\Support\PlanScope::signature($scope)!==\App\Support\PlanScope::signature($existingScope);
        foreach (['price','promo_price','duration_days','level_id'] as $f) {
            if (array_key_exists($f,$v)) {
                $old=$f==='price'?(float)$plan->price:($f==='promo_price'?($plan->promo_price!==null?(float)$plan->promo_price:null):($f==='duration_days'?(int)$plan->duration_days:($plan->level_id!==null?(int)$plan->level_id:null)));
                $new=$v[$f]===null?null:(is_numeric($v[$f])?(float)$v[$f]:$v[$f]);
                if ($old===null||$new===null ? $old!==$new : (float)$old!==(float)$new) $sensitiveChange=true;
            }
        }
        if ($sensitiveChange) ConfirmPassword::assert($request);
        if (isset($v['slug']) && SubscriptionPlan::query()->where('slug',$v['slug'])->where('id','!=',$id)->exists())
            throw new ApiException('slug_taken',422,'A plan with this slug already exists.','এই স্লাগের একটি প্ল্যান ইতিমধ্যে আছে।');
        $before=$this->serializePlan($plan);
        // W-2: track last editor always; economics editors (price/
        // promo/duration/level actually changed) are barred from
        // ordering the plan, so repricing-then-buying cannot work and
        // a later edit by someone else cannot launder eligibility.
        $v['updated_by']=$request->user()->id;
        DB::transaction(function () use ($request,$plan,$v,$before,$sensitiveChange,$scope): void {
            $plan->forceFill($v)->save();
            \App\Support\PlanScope::syncPivot($plan,$scope);
            if ($sensitiveChange) {
                DB::table('plan_economics_editors')->updateOrInsert(
                    ['plan_id'=>$plan->id,'user_id'=>$request->user()->id],
                    ['created_at'=>now(),'updated_at'=>now()]);
            }
            AuditLogger::logStrict($request,'plan.updated',SubscriptionPlan::class,$plan->id,
                ['before'=>$before,'after'=>$this->serializePlan($plan->refresh()),
                 'economics_change'=>$sensitiveChange]);
        });
        return $this->ok('Plan updated.','প্ল্যান হালনাগাদ হয়েছে।',['plan'=>$this->serializePlan($plan->refresh())]);
    }
    public function plansDestroy(Request $request,int $id): JsonResponse {
        $plan=SubscriptionPlan::query()->find($id) ?? $this->notFound('Plan not found.','প্ল্যান পাওয়া যায়নি।');
        $usage=['subscriptions'=>DB::table('subscriptions')->where('plan_id',$id)->count(),
            'orders'=>DB::table('orders')->where('plan_id',$id)->count()];
        $inUse=array_sum($usage)>0;
        if ($inUse) { $plan->forceFill(['is_active'=>false])->save(); $archived=true; }
        else { $plan->delete(); $archived=false; }
        AuditLogger::log($request,'plan.deleted',SubscriptionPlan::class,$id,['archived'=>$archived,'usage'=>$usage,'counts'=>$usage]);
        return $this->ok($archived?'Plan deactivated because it is in use.':'Plan deleted.',
            $archived?'ব্যবহৃত হওয়ায় প্ল্যান নিষ্ক্রিয় করা হয়েছে।':'প্ল্যান মুছে ফেলা হয়েছে।',['archived'=>$archived,'deleted'=>!$archived,'usage'=>$usage,'counts'=>$usage]);
    }
    /** V-2/W-2: free OR epsilon effective price (price OR promo: <10 BDT
     *  or <1% of list) is root-only to create, reach, or activate;
     *  non-root duration is capped and price must be sane for the
     *  duration; promo must be a real discount. Root activation is the
     *  approval for a free/epsilon plan. */
    private function assertPlanShape(Request $request,array $m,?SubscriptionPlan $existing): void {
        $price=(float)($m['price']??0);
        $promo=($m['promo_price']??null)!==null?(float)$m['promo_price']:null;
        // Effective price mirrors OrderService: promo counts only when lower.
        $effective=($promo!==null && $promo<$price)?$promo:$price;
        if ($promo!==null && $promo>=$price && $effective>0)
            throw new ApiException('validation_failed',422,'Promo price must be lower than the price.','প্রমো মূল্য মূল্যের চেয়ে কম হতে হবে।');
        $duration=(int)($m['duration_days']??0);
        if ($request->user()->isRoot()) return;
        $economicsChanged=$existing!==null && ($price!==(float)$existing->price
            || $promo!==($existing->promo_price!==null?(float)$existing->promo_price:null)
            || $duration!==(int)$existing->duration_days
            || (isset($m['scope'])
                ? \App\Support\PlanScope::signature($m['scope'])!==\App\Support\PlanScope::signature(\App\Support\PlanScope::fromModel($existing))
                : (($m['level_id']??null)!==null?(int)$m['level_id']:null)!==($existing->level_id!==null?(int)$existing->level_id:null)));
        if (\App\Services\OrderService::isEpsilonPrice($effective,$price)) {
            // Non-sensitive edits (name/description) of an existing
            // free/epsilon plan stay allowed; creating/reaching/
            // activating one, or changing its economics, is root-only.
            $wasEpsilon=$existing!==null && \App\Services\OrderService::isEpsilonPrice(
                \App\Services\OrderService::effectivePrice($existing),(float)$existing->price);
            $activating=($m['is_active']??true) && !($existing?->is_active);
            if (!$wasEpsilon || $activating || $economicsChanged)
                throw new ApiException('forbidden',403,'Only root can create, make nearly-free, activate, or change a free or nearly-free plan.','শুধু রুট ফ্রি বা প্রায়-ফ্রি প্ল্যান তৈরি, চালু বা বদলাতে পারে।');
        } elseif ($economicsChanged || $existing===null) {
            // Duration/price sanity (W-2): a non-root plan must cost at
            // least ~1 BDT per 10 days of access (366d => >=36.6 BDT),
            // so a just-above-epsilon price cannot buy a year.
            if ($effective < $duration/10)
                throw new ApiException('forbidden',403,'Plan price is too low for its duration. Only root can create such a plan.','মেয়াদের তুলনায় প্ল্যানের মূল্য খুব কম। শুধু রুট এমন প্ল্যান তৈরি করতে পারে।');
        }
        if ($duration>366)
            throw new ApiException('forbidden',403,'Only root can create a plan longer than 366 days.','শুধু রুট ৩৬৬ দিনের বেশি মেয়াদের প্ল্যান তৈরি করতে পারে।');
    }
    private function planRules(bool $partial=false): array {
        $req=$partial?'sometimes':'required';
        return ['name_en'=>[$req,'string','max:120'],'name_bn'=>[$req,'string','max:120'],
            'slug'=>['sometimes','nullable','string','max:120','regex:/^[a-z0-9-]+$/'],
            'price'=>[$req,'numeric','min:0','max:1000000'],'duration_days'=>[$req,'integer','min:1','max:3650'],
            'level_id'=>['sometimes','nullable','integer','min:1','exists:levels,id'],
            'scope_type'=>['sometimes','nullable',Rule::in(['all','track','levels'])],
            'track_id'=>['sometimes','nullable','integer','min:1','exists:tracks,id'],
            'level_ids'=>['sometimes','nullable','array','max:500'],
            'level_ids.*'=>['integer','min:1','exists:levels,id'],
            'is_active'=>['sometimes','boolean'],'sort_order'=>['sometimes','integer','min:0','max:100000'],
            'promo_price'=>['sometimes','nullable','numeric','min:0','max:1000000'],
            'description_en'=>['sometimes','nullable','string','max:5000'],
            'description_bn'=>['sometimes','nullable','string','max:5000']];
    }
    private function serializePlan(SubscriptionPlan $p): array {
        return array_merge(['id'=>(int)$p->id,'name_en'=>$p->name_en,'name_bn'=>$p->name_bn,'slug'=>$p->slug,
            'price'=>(float)$p->price,'duration_days'=>(int)$p->duration_days,
            'level_id'=>$p->level_id!==null?(int)$p->level_id:null,'is_active'=>(bool)$p->is_active,'sort_order'=>(int)$p->sort_order,
            'promo_price'=>$p->promo_price!==null?(float)$p->promo_price:null,
            'created_by'=>$p->created_by!==null?(int)$p->created_by:null,
            'updated_by'=>$p->updated_by!==null?(int)$p->updated_by:null,
            'description_en'=>$p->description_en??null,'description_bn'=>$p->description_bn??null],
            \App\Support\PlanScopeSerializer::scopeFields($p));
    }

    // ---- Payment accounts ----
    public function paymentAccountsIndex(Request $request): JsonResponse {
        $p=PaymentAccount::query()->orderBy('sort_order')->orderBy('id')->paginate($this->perPage($request));
        return response()->json(['data'=>collect($p->items())->map(fn($a)=>$this->serializeAccount($a))->all(),'meta'=>$this->meta($p)]);
    }
    public function paymentAccountsStore(Request $request): JsonResponse {
        ConfirmPassword::assert($request);
        $data=$request->validate($this->accountRules()); if(isset($data['branch'])){$data['branch_name']=$data['branch'];unset($data['branch']);} $a=PaymentAccount::create($data);
        AuditLogger::log($request,'payment_account.created',PaymentAccount::class,$a->id,
            ['after'=>array_merge($this->serializeAccount($a),['account_number'=>self::mask((string)$a->account_number)])]);
        return $this->ok('Payment account created.','পেমেন্ট অ্যাকাউন্ট তৈরি হয়েছে।',['payment_account'=>$this->serializeAccount($a)],201);
    }
    public function paymentAccountsUpdate(Request $request,int $id): JsonResponse {
        $a=PaymentAccount::query()->find($id) ?? $this->notFound('Payment account not found.','পেমেন্ট অ্যাকাউন্ট পাওয়া যায়নি।');
        ConfirmPassword::assert($request);
        $before=array_merge($this->serializeAccount($a),['account_number'=>self::mask((string)$a->account_number)]);
        $data=$request->validate($this->accountRules(true)); if(isset($data['branch'])){$data['branch_name']=$data['branch'];unset($data['branch']);} $a->forceFill($data)->save();
        AuditLogger::log($request,'payment_account.updated',PaymentAccount::class,$a->id,
            ['before'=>$before,'after'=>array_merge($this->serializeAccount($a->refresh()),['account_number'=>self::mask((string)$a->account_number)])]);
        return $this->ok('Payment account updated.','পেমেন্ট অ্যাকাউন্ট হালনাগাদ হয়েছে।',['payment_account'=>$this->serializeAccount($a->refresh())]);
    }
    public function paymentAccountsDestroy(Request $request,int $id): JsonResponse {
        $a=PaymentAccount::query()->find($id) ?? $this->notFound('Payment account not found.','পেমেন্ট অ্যাকাউন্ট পাওয়া যায়নি।');
        ConfirmPassword::assert($request);
        $before=array_merge($this->serializeAccount($a),['account_number'=>self::mask((string)$a->account_number)]);
        $a->delete(); AuditLogger::log($request,'payment_account.deleted',PaymentAccount::class,$id,['before'=>$before]);
        return $this->ok('Payment account deleted.','পেমেন্ট অ্যাকাউন্ট মুছে ফেলা হয়েছে।',['deleted'=>true]);
    }
    private static function mask(string $v): string {
        return strlen($v)<=4 ? '****' : str_repeat('*',max(0,strlen($v)-4)).substr($v,-4);
    }
    private function accountRules(bool $partial=false): array {
        $req=$partial?'sometimes':'required';
        return ['method'=>[$req,'string','max:32','regex:/^[a-z0-9_-]+$/'],'name_en'=>[$req,'string','max:120'],'name_bn'=>[$req,'string','max:120'],
            'account_number'=>[$req,'string','max:64'],'account_name'=>['sometimes','nullable','string','max:120'],
            'instructions_en'=>['sometimes','nullable','string','max:2000'],'instructions_bn'=>['sometimes','nullable','string','max:2000'],
            'is_active'=>['sometimes','boolean'],'sort_order'=>['sometimes','integer','min:0','max:100000'],
            'bank_name'=>['sometimes','nullable','string','max:120'],
            'branch_name'=>['sometimes','nullable','string','max:120'],
            'branch'=>['sometimes','nullable','string','max:120'],
            'routing_number'=>['sometimes','nullable','string','max:32']];
    }
    private function serializeAccount(PaymentAccount $a): array {
        return ['id'=>(int)$a->id,'method'=>$a->method,'name_en'=>$a->name_en,'name_bn'=>$a->name_bn,
            'account_number'=>$a->account_number,'account_name'=>$a->account_name,
            'instructions_en'=>$a->instructions_en,'instructions_bn'=>$a->instructions_bn,
            'is_active'=>(bool)$a->is_active,'sort_order'=>(int)$a->sort_order,
            'bank_name'=>$a->bank_name??null,'branch_name'=>$a->branch_name??null,
            'branch'=>$a->branch_name??null,'routing_number'=>$a->routing_number??null];
    }

    // ---- Payments list (approve/reject already in CommerceController) ----
    public function paymentsIndex(Request $request): JsonResponse {
        $request->validate(['status'=>['nullable',Rule::in(['submitted','approved','rejected'])],
            'q'=>['nullable','string','max:128'],'search'=>['nullable','string','max:128'],
            'user_id'=>['nullable','integer','min:1']]);
        $search=$request->filled('search')?(string)$request->query('search')
            :($request->filled('q')?(string)$request->query('q'):null);
        $p=Payment::query()->with(['user:id,name,email','order:id,public_code,total_amount,status','attachment'])
            ->when($request->filled('user_id'),fn($q)=>$q->where('user_id',(int)$request->query('user_id')))
            ->when($request->filled('status'),fn($q)=>$q->where('status',$request->query('status')))
            ->when($search!==null,function($q)use($search){
                $term='%'.addcslashes($search,'%_\\').'%';
                $q->where(fn($w)=>$w->where('transaction_id','like',$term)
                    ->orWhereHas('user',fn($u)=>$u->where('email','like',$term)->orWhere('name','like',$term)));
            })
            ->when($request->filled('from'),fn($q)=>$q->whereDate('created_at','>=',$request->query('from')))
            ->when($request->filled('to'),fn($q)=>$q->whereDate('created_at','<=',$request->query('to')))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($this->perPage($request));
        // Route is permission:view_orders, so the viewer may read
        // receipts; the serializer re-checks that per payment anyway.
        return response()->json(['data'=>collect($p->items())->map(function(Payment $x)use($request){
            $receipt=PaymentReceiptSerializer::forPayment($x,$request->user());
            return [
            'id'=>(int)$x->id,'order_id'=>(int)$x->order_id,'order_code'=>$x->order?->public_code,
            'user'=>$x->user?['id'=>(int)$x->user->id,'name'=>$x->user->name,'email'=>$x->user->email]:null,
            'method'=>$x->method,'transaction_id'=>$x->transaction_id,'amount'=>(float)$x->amount,'status'=>$x->status,
            'attachment_id'=>$x->attachment_id!==null?(int)$x->attachment_id:null,
            'receipt_attachment_id'=>$x->attachment_id!==null?(int)$x->attachment_id:null,
            'receipt'=>$receipt,'attachment'=>$receipt,'receipt_url'=>$receipt['url']??null,
            'sender_name'=>$x->sender_name??null,'sender_number'=>$x->sender_number??null,
            'sender_mismatch'=>(bool)($x->sender_mismatch??false),
            'sender_flag_reason'=>$x->sender_flag_reason??null,
            'bank_name'=>$x->bank_name??null,'admin_note'=>$x->admin_note??null,
            'reviewed_by'=>$x->reviewed_by!==null?(int)$x->reviewed_by:null,
            'reviewed_at'=>$x->reviewed_at?->toIso8601String(),'created_at'=>$x->created_at?->toIso8601String(),
            ];})->all(),'meta'=>$this->meta($p)]);
    }

    // ---- Vouchers update/delete (create/list in CommerceController) ----
    public function vouchersShow(Request $request,int $id): JsonResponse {
        $v=Voucher::query()->find($id) ?? $this->notFound('Voucher not found.','ভাউচার পাওয়া যায়নি।');
        return response()->json(['voucher'=>$this->serializeVoucher($v)]);
    }
    public function vouchersUpdate(Request $request,int $id): JsonResponse {
        $voucher=Voucher::query()->find($id) ?? $this->notFound('Voucher not found.','ভাউচার পাওয়া যায়নি।');
        $v=$request->validate(['is_active'=>['sometimes','boolean'],
            'max_redemptions'=>['sometimes','nullable','integer','min:1','max:1000000'],
            'per_user_limit'=>['sometimes','integer','min:1','max:100'],
            'starts_at'=>['sometimes','nullable','date'],'expires_at'=>['sometimes','nullable','date'],
            'discount_value'=>['sometimes','nullable','numeric','min:0','max:100000'],
            'min_order_amount'=>['sometimes','nullable','numeric','min:0','max:10000000'],
            'max_discount_amount'=>['sometimes','nullable','numeric','min:0','max:10000000'],
            'allowed_email'=>['sometimes','nullable','email:rfc','max:190'],
            // Read only to reject changes: type/scope are immutable (W-1),
            // so an access voucher can never be widened to another
            // plan/level or flipped discount<->access after minting.
            'type'=>['sometimes',Rule::in(['access','discount'])],
            'discount_type'=>['sometimes','nullable',Rule::in(['percent','fixed'])],
            'plan_id'=>['sometimes','nullable','integer','min:1'],
            'level_id'=>['sometimes','nullable','integer','min:1'],
            'scope_type'=>['sometimes','nullable',Rule::in(['all','track','levels'])],
            'track_id'=>['sometimes','nullable','integer','min:1'],
            'level_ids'=>['sometimes','nullable','array','max:500'],
            'level_ids.*'=>['integer','min:1'],
            'current_password'=>['sometimes','nullable','string','max:255']]);
        unset($v['current_password']);
        // Scope fields are accepted (the edit form round-trips them)
        // but immutable: any scope different from the stored one is
        // rejected, exactly like type/plan_id/level_id below.
        $scopeInput=array_intersect_key($v,array_flip(['scope_type','track_id','level_ids','level_id']));
        unset($v['scope_type'],$v['track_id'],$v['level_ids']);
        if ($scopeInput!==[]) {
            $existingScope=\App\Support\PlanScope::fromModel($voucher);
            $incomingType=$scopeInput['scope_type']??null;
            $incoming=($incomingType!==null && $incomingType!==$existingScope['scope_type'])
                ? null
                : \App\Support\PlanScope::normalize($scopeInput,$existingScope,$existingScope,legacyNullMeansAll:false);
            if ($incoming===null
                || \App\Support\PlanScope::signature($incoming)!==\App\Support\PlanScope::signature($existingScope))
                throw new ApiException('voucher_scope_immutable',422,'Voucher type and scope cannot be changed. Create a new voucher instead.','ভাউচারের ধরন ও পরিধি বদলানো যাবে না। নতুন ভাউচার তৈরি করুন।');
        }
        foreach (['type','discount_type','plan_id','level_id'] as $f) {
            if (array_key_exists($f,$v)) {
                $cur=$voucher->$f;
                $same=($cur===null && $v[$f]===null)
                    || ($cur!==null && $v[$f]!==null && (string)$cur===(string)$v[$f]);
                if (!$same)
                    throw new ApiException('voucher_scope_immutable',422,'Voucher type and scope cannot be changed. Create a new voucher instead.','ভাউচারের ধরন ও পরিধি বদলানো যাবে না। নতুন ভাউচার তৈরি করুন।');
                unset($v[$f]);
            }
        }
        if (isset($v['discount_value']) && $voucher->discount_type==='percent' && (float)$v['discount_value']>100)
            throw new ApiException('validation_failed',422,'Percent discount cannot exceed 100.','শতাংশ ডিসকাউন্ট ১০০-এর বেশি হতে পারে না।');
        // Window coherence on merged values, same as store (V-8).
        $startsAt=array_key_exists('starts_at',$v)?$v['starts_at']:$voucher->starts_at;
        $expiresAt=array_key_exists('expires_at',$v)?$v['expires_at']:$voucher->expires_at;
        if ($startsAt!==null && $expiresAt!==null && strtotime((string)$expiresAt)<=strtotime((string)$startsAt))
            throw new ApiException('validation_failed',422,'Voucher expiry must be after its start.','ভাউচারের মেয়াদ শুরুর পরে হতে হবে।');
        if (isset($v['max_redemptions']) && $v['max_redemptions']!==null && $v['max_redemptions']<$voucher->redeemed_count)
            throw new ApiException('validation_failed',422,'Max redemptions cannot be below the redeemed count.','সর্বোচ্চ ব্যবহার ইতিমধ্যে ব্যবহৃত সংখ্যার কম হতে পারে না।');
        if (array_key_exists('allowed_email',$v) && $v['allowed_email']!==null)
            $v['allowed_email']=strtolower(trim($v['allowed_email']));
        // Economics change detection (W-1): discount/caps/window/
        // allowed_email/min/max/active actually changing requires
        // step-up and a before/after audit; every editor is recorded
        // and barred from redeeming the voucher (VoucherService).
        $norm=function(string $f,mixed $x): mixed {
            if ($x===null) return null;
            return match($f) {
                'discount_value','min_order_amount','max_discount_amount'=>(float)$x,
                'max_redemptions','per_user_limit'=>(int)$x,
                'is_active'=>(bool)$x,
                'starts_at','expires_at'=>strtotime((string)$x),
                'allowed_email'=>strtolower(trim((string)$x)),
                default=>$x,
            };
        };
        $economicsFields=['discount_value','allowed_email','min_order_amount','max_discount_amount',
            'max_redemptions','per_user_limit','starts_at','expires_at','is_active'];
        $changed=[];
        foreach ($economicsFields as $f) {
            if (array_key_exists($f,$v) && $norm($f,$v[$f])!==$norm($f,$voucher->$f)) $changed[]=$f;
        }
        // Non-root cannot raise to 100% or target self/staff (W-1);
        // judged only on fields actually being changed, so staff can
        // still deactivate a root-minted 100% voucher.
        \App\Services\VoucherService::assertEconomicsAllowed($request->user(),
            $voucher->discount_type,
            in_array('discount_value',$changed,true)?$v['discount_value']:null,
            in_array('allowed_email',$changed,true)?$v['allowed_email']:null);
        // Y-1: widening/reactivating edits are judged on the merged
        // voucher vs full non-root mint bounds; pure tightening and
        // deactivation of a root voucher still work. Any economics
        // change (incl. allowed_email/window) needs step-up below.
        \App\Services\VoucherService::assertUpdateAllowed($request->user(), $voucher,
            array_merge($this->serializeVoucher($voucher), $v), $changed);
        if ($changed!==[]) ConfirmPassword::assert($request);
        $before=$this->serializeVoucher($voucher);
        // A no-op update is not an economics edit: it must not stamp
        // an editor or taint provenance (Y-1).
        if ($changed!==[]) $v['updated_by']=$request->user()->id;
        // Y-1 sticky provenance: any non-root economics edit taints
        // the voucher for redemption horizon guards (even a
        // tightening/retargeting one); a root edit that leaves the
        // voucher active endorses unknown-provenance vouchers.
        if ($changed!==[] && $request->user()->role!=='root') $v['non_root_touched']=true;
        if ($changed!==[] && $request->user()->role==='root'
            && (array_key_exists('is_active',$v)?(bool)$v['is_active']:(bool)$voucher->is_active))
            $v['minted_by_root']=true;
        DB::transaction(function () use ($request,$voucher,$v,$before,$changed): void {
            $voucher->forceFill($v)->save();
            if ($changed!==[]) DB::table('voucher_editors')->updateOrInsert(
                ['voucher_id'=>$voucher->id,'user_id'=>$request->user()->id],
                ['created_at'=>now(),'updated_at'=>now()]);
            AuditLogger::logStrict($request,'voucher.updated',Voucher::class,$voucher->id,
                ['before'=>$before,'after'=>$this->serializeVoucher($voucher->refresh()),
                 'changed_fields'=>$changed]);
        });
        return $this->ok('Voucher updated.','ভাউচার হালনাগাদ হয়েছে।',['voucher'=>$this->serializeVoucher($voucher->refresh())]);
    }
    public function vouchersDestroy(Request $request,int $id): JsonResponse {
        $voucher=Voucher::query()->find($id) ?? $this->notFound('Voucher not found.','ভাউচার পাওয়া যায়নি।');
        $usage=['redemptions'=>DB::table('voucher_redemptions')->where('voucher_id',$id)->count()];
        if ($usage['redemptions']>0) {
            // Archive-deactivation is an economics edit too: stamp
            // editor + Y-1 provenance taint like an update would.
            $voucher->forceFill(['is_active'=>false,'updated_by'=>$request->user()->id,
                'non_root_touched'=>$voucher->non_root_touched || $request->user()->role!=='root'])->save();
            DB::table('voucher_editors')->updateOrInsert(
                ['voucher_id'=>$voucher->id,'user_id'=>$request->user()->id],
                ['created_at'=>now(),'updated_at'=>now()]);
            $archived=true;
        } else { $voucher->delete(); $archived=false; }
        AuditLogger::log($request,'voucher.deleted',Voucher::class,$id,['archived'=>$archived,'usage'=>$usage,'counts'=>$usage]);
        return $this->ok($archived?'Voucher deactivated because it was redeemed.':'Voucher deleted.',
            $archived?'ব্যবহৃত হওয়ায় ভাউচার নিষ্ক্রিয় করা হয়েছে।':'ভাউচার মুছে ফেলা হয়েছে।',['archived'=>$archived,'deleted'=>!$archived,'usage'=>$usage,'counts'=>$usage]);
    }
    private function serializeVoucher(Voucher $v): array {
        return array_merge(['id'=>(int)$v->id,'type'=>$v->type,'discount_type'=>$v->discount_type,
            'discount_value'=>$v->discount_value!==null?(float)$v->discount_value:null,
            'plan_id'=>$v->plan_id!==null?(int)$v->plan_id:null,'level_id'=>$v->level_id!==null?(int)$v->level_id:null,
            'max_redemptions'=>$v->max_redemptions!==null?(int)$v->max_redemptions:null,
            'per_user_limit'=>(int)$v->per_user_limit,'redeemed_count'=>(int)$v->redeemed_count,
            'starts_at'=>$v->starts_at?->toIso8601String(),'expires_at'=>$v->expires_at?->toIso8601String(),
            'is_active'=>(bool)$v->is_active,
            'min_order_amount'=>$v->min_order_amount!==null?(float)$v->min_order_amount:null,
            'max_discount_amount'=>$v->max_discount_amount!==null?(float)$v->max_discount_amount:null,
            'allowed_email'=>$v->allowed_email??null,'created_by'=>$v->created_by!==null?(int)$v->created_by:null,
            'updated_by'=>$v->updated_by!==null?(int)$v->updated_by:null,
            'minted_by_root'=>(bool)$v->minted_by_root,'non_root_touched'=>(bool)$v->non_root_touched,
            'created_at'=>$v->created_at?->toIso8601String()],
            \App\Support\PlanScopeSerializer::scopeFields($v));
    }

    // ---- Announcements ----
    public function announcementsIndex(Request $request): JsonResponse {
        $p=Announcement::query()->orderByDesc('created_at')->orderByDesc('id')->paginate($this->perPage($request));
        return response()->json(['data'=>collect($p->items())->map(fn($a)=>$this->serializeAnnouncement($a))->all(),'meta'=>$this->meta($p)]);
    }
    public function announcementsStore(Request $request): JsonResponse {
        $data=$this->normalizeAnnouncementType($request->validate($this->announcementRules()));
        $this->assertAnnouncementShape($data);
        $a=Announcement::create($data);
        AuditLogger::log($request,'announcement.created',Announcement::class,$a->id,['target_type'=>$a->target_type]);
        return $this->ok('Announcement created.','ঘোষণা তৈরি হয়েছে।',['announcement'=>$this->serializeAnnouncement($a)],201);
    }
    public function announcementsUpdate(Request $request,int $id): JsonResponse {
        $a=Announcement::query()->find($id) ?? $this->notFound('Announcement not found.','ঘোষণা পাওয়া যায়নি।');
        $data=$this->normalizeAnnouncementType($request->validate($this->announcementRules(true)));
        $this->assertAnnouncementShape(array_merge($a->only(['target_type','target_role','target_level_id','published_at','ends_at']),$data));
        $a->forceFill($data)->save();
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
            'target_level_id'=>['sometimes','nullable','integer','min:1','exists:levels,id'],
            'display_type'=>['sometimes',Rule::in(['banner','modal','ticker'])],
            // `type` is an accepted alias of display_type on write and
            // is mirrored back on every announcement payload.
            'type'=>['sometimes',Rule::in(['banner','modal','ticker'])],
            'is_important'=>['sometimes','boolean']];
    }
    private function normalizeAnnouncementType(array $data): array {
        if (isset($data['type']) && !isset($data['display_type'])) $data['display_type']=$data['type'];
        unset($data['type']);
        return $data;
    }
    private function assertAnnouncementShape(array $d): void {
        $type=$d['target_type']??'all';
        if ($type==='role' && empty($d['target_role']))
            throw new ApiException('validation_failed',422,'Role-targeted announcements need a target role.','ভূমিকা-ভিত্তিক ঘোষণার জন্য লক্ষ্য ভূমিকা প্রয়োজন।');
        if ($type==='level' && empty($d['target_level_id']))
            throw new ApiException('validation_failed',422,'Level-targeted announcements need a target level.','লেভেল-ভিত্তিক ঘোষণার জন্য লক্ষ্য লেভেল প্রয়োজন।');
        if (!empty($d['published_at']) && !empty($d['ends_at']) && strtotime((string)$d['ends_at'])<=strtotime((string)$d['published_at']))
            throw new ApiException('validation_failed',422,'End time must be after publish time.','শেষের সময় প্রকাশের সময়ের পরে হতে হবে।');
    }
    private function serializeAnnouncement(Announcement $a): array {
        return ['id'=>(int)$a->id,'title_en'=>$a->title_en,'title_bn'=>$a->title_bn,'body_en'=>$a->body_en,'body_bn'=>$a->body_bn,
            'is_active'=>(bool)$a->is_active,'published_at'=>$a->published_at?->toIso8601String(),'ends_at'=>$a->ends_at?->toIso8601String(),
            'target_type'=>$a->target_type??'all','target_role'=>$a->target_role,
            'target_level_id'=>$a->target_level_id!==null?(int)$a->target_level_id:null,
            'display_type'=>$a->display_type??'banner','type'=>$a->display_type??'banner',
            'is_important'=>(bool)($a->is_important??false),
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
        if (in_array($r->status,['resolved','rejected'],true) && $r->status!==$v['status'] && !$request->user()->isRoot())
            throw new ApiException('report_already_resolved',422,'This report was already resolved.','এই রিপোর্ট ইতিমধ্যে নিষ্পত্তি হয়েছে।');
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
            ->when($request->filled('q'),fn($q)=>$q->where('subject','like','%'.addcslashes((string)$request->query('q'),'%_\\').'%'))
            ->orderByRaw('last_message_at IS NULL, last_message_at DESC')->orderByDesc('id')
            ->paginate($this->perPage($request));
        return response()->json(['data'=>collect($p->items())->map(fn(SupportConversation $c)=>$this->serializeConversation($c))->all(),'meta'=>$this->meta($p)]);
    }
    public function supportAssign(Request $request,int $id): JsonResponse {
        $v=$request->validate(['assigned_to'=>['present','nullable','integer','min:1','exists:users,id']]);
        $c=SupportConversation::query()->find($id) ?? $this->notFound('Conversation not found.','কথোপকথন পাওয়া যায়নি।');
        if ($v['assigned_to']!==null) {
            $assignee=User::query()->find($v['assigned_to']);
            if ($assignee===null || $assignee->status!=='active' || $assignee->role==='student' || !$assignee->hasPermission('manage_support'))
                throw new ApiException('assignee_not_staff',422,'Assignee must be support staff.','দায়িত্বপ্রাপ্ত ব্যক্তিকে সাপোর্ট কর্মী হতে হবে।');
        }
        $c->forceFill(['assigned_to'=>$v['assigned_to']])->save();
        AuditLogger::log($request,'support.assigned',SupportConversation::class,$c->id,['assigned_to'=>$v['assigned_to']]);
        $this->chat->conversationEvent($c,'conversation.assigned');
        return $this->ok('Conversation assigned.','কথোপকথনের দায়িত্ব দেওয়া হয়েছে।',['conversation'=>$this->serializeConversation($c->refresh())]);
    }
    public function supportClose(Request $request,int $id): JsonResponse {
        $c=SupportConversation::query()->find($id) ?? $this->notFound('Conversation not found.','কথোপকথন পাওয়া যায়নি।');
        if ($c->status==='closed')
            throw new ApiException('conversation_closed',422,'This conversation is already closed.','এই কথোপকথন ইতিমধ্যে বন্ধ।');
        $c->forceFill(['status'=>'closed'])->save();
        AuditLogger::log($request,'support.closed',SupportConversation::class,$c->id,[]);
        $this->chat->conversationEvent($c,'conversation.closed');
        return $this->ok('Conversation closed.','কথোপকথন বন্ধ করা হয়েছে।',['conversation'=>$this->serializeConversation($c->refresh())]);
    }
    public function supportReopen(Request $request,int $id): JsonResponse {
        $c=SupportConversation::query()->find($id) ?? $this->notFound('Conversation not found.','কথোপকথন পাওয়া যায়নি।');
        if ($c->status!=='closed')
            throw new ApiException('conversation_not_closed',422,'This conversation is not closed.','এই কথোপকথন বন্ধ নয়।');
        $c->forceFill(['status'=>'open'])->save();
        AuditLogger::log($request,'support.reopened',SupportConversation::class,$c->id,[]);
        $this->chat->conversationEvent($c,'conversation.updated');
        return $this->ok('Conversation reopened.','কথোপকথন আবার খোলা হয়েছে।',['conversation'=>$this->serializeConversation($c->refresh())]);
    }
    public function supportInternalNote(Request $request,int $id): JsonResponse {
        $v=$request->validate(['internal_note'=>['present','nullable','string','max:5000']]);
        $c=SupportConversation::query()->find($id) ?? $this->notFound('Conversation not found.','কথোপকথন পাওয়া যায়নি।');
        $c->forceFill(['internal_note'=>$v['internal_note']])->save();
        AuditLogger::log($request,'support.internal_note',SupportConversation::class,$c->id,[]);
        return $this->ok('Internal note saved.','অভ্যন্তরীণ নোট সংরক্ষিত হয়েছে।',['conversation'=>$this->serializeConversation($c->refresh())]);
    }
    public function cannedRepliesIndex(): JsonResponse {
        $rows=\App\Models\CannedReply::query()->orderBy('title')->get();
        return response()->json(['data'=>$rows->map(fn($r)=>['id'=>(int)$r->id,'title'=>$r->title,
            'body_en'=>$r->body_en,'body_bn'=>$r->body_bn,'is_active'=>(bool)$r->is_active])->all()]);
    }
    public function cannedRepliesStore(Request $request): JsonResponse {
        $v=$request->validate(['title'=>['required','string','max:120'],'body_en'=>['required','string','max:5000'],
            'body_bn'=>['required','string','max:5000'],'is_active'=>['sometimes','boolean']]);
        $r=\App\Models\CannedReply::create($v);
        AuditLogger::log($request,'support.canned_reply_created',\App\Models\CannedReply::class,$r->id,[]);
        return $this->ok('Canned reply created.','প্রস্তুত উত্তর তৈরি হয়েছে।',['canned_reply'=>['id'=>(int)$r->id,'title'=>$r->title,'body_en'=>$r->body_en,'body_bn'=>$r->body_bn,'is_active'=>(bool)$r->is_active]],201);
    }
    public function cannedRepliesUpdate(Request $request,int $id): JsonResponse {
        $r=\App\Models\CannedReply::query()->find($id) ?? $this->notFound('Canned reply not found.','প্রস্তুত উত্তর পাওয়া যায়নি।');
        $v=$request->validate(['title'=>['sometimes','string','max:120'],'body_en'=>['sometimes','string','max:5000'],
            'body_bn'=>['sometimes','string','max:5000'],'is_active'=>['sometimes','boolean']]);
        $r->forceFill($v)->save();
        AuditLogger::log($request,'support.canned_reply_updated',\App\Models\CannedReply::class,$r->id,[]);
        return $this->ok('Canned reply updated.','প্রস্তুত উত্তর হালনাগাদ হয়েছে।',['canned_reply'=>['id'=>(int)$r->id,'title'=>$r->title,'body_en'=>$r->body_en,'body_bn'=>$r->body_bn,'is_active'=>(bool)$r->is_active]]);
    }
    public function cannedRepliesDestroy(Request $request,int $id): JsonResponse {
        $r=\App\Models\CannedReply::query()->find($id) ?? $this->notFound('Canned reply not found.','প্রস্তুত উত্তর পাওয়া যায়নি।');
        $r->delete();
        AuditLogger::log($request,'support.canned_reply_deleted',\App\Models\CannedReply::class,$id,[]);
        return $this->ok('Canned reply deleted.','প্রস্তুত উত্তর মুছে ফেলা হয়েছে।',['deleted'=>true]);
    }
    private function serializeConversation(SupportConversation $c): array {
        return ['id'=>(int)$c->id,'user_id'=>(int)$c->user_id,'subject'=>$c->subject,'status'=>$c->status,
            'internal_note'=>$c->internal_note??null,
            'unread_count'=>DB::table('support_messages')->where('conversation_id',$c->id)
                ->where('sender_id',$c->user_id)->whereNull('read_at')->count(),
            'age_hours'=>$c->created_at!==null?round($c->created_at->diffInMinutes(now(),absolute:true)/60,1):null,
            'assigned_to'=>$c->assigned_to!==null?(int)$c->assigned_to:null,
            'user'=>$c->relationLoaded('user')&&$c->user?['id'=>(int)$c->user->id,'name'=>$c->user->name,'email'=>$c->user->email]:null,
            'last_message_at'=>$c->last_message_at?->toIso8601String(),'created_at'=>$c->created_at?->toIso8601String()];
    }

    // ---- Settings + audit ----
    private static function secretShaped(string $key): bool {
        return (bool)preg_match('/secret|password|passwd|token|credential|private|dsn|auth|smtp|api[_-]?key|(^|[._-])(pass|pwd|key)([._-]|$)/i',$key);
    }
    public function settingsIndex(): JsonResponse {
        $rows=SystemSetting::query()->orderBy('key')->limit(200)->get();
        return response()->json(['data'=>$rows->map(fn(SystemSetting $s)=>['key'=>$s->key,
            'value'=>self::secretShaped($s->key)?'[redacted]':$s->value,
            'updated_at'=>$s->updated_at?->toIso8601String()])->all()]);
    }
    public function settingsShow(Request $request,string $key): JsonResponse {
        if ($key==='site.name') {
            $svc=app(\App\Services\SettingsService::class);
            return response()->json(['key'=>$key,'value'=>['en'=>$svc->get('site.name_en'),'bn'=>$svc->get('site.name_bn')]]);
        }
        $s=SystemSetting::query()->where('key',$key)->first() ?? $this->notFound('Setting not found.','সেটিং পাওয়া যায়নি।');
        return response()->json(['key'=>$s->key,'value'=>self::secretShaped($key)?'[redacted]':$s->value,
            'updated_at'=>$s->updated_at?->toIso8601String()]);
    }
    public function settingsUpdate(Request $request,string $key): JsonResponse {
        // Appearance (snowfall) is root-only (see RootAppearanceController).
        if (str_starts_with($key,'appearance.') && !$request->user()?->isRoot())
            throw new ApiException('forbidden',403,'Only root can change platform appearance.','শুধু রুট প্ল্যাটফর্মের চেহারা বদলাতে পারে।');
        // Registry allowlist only; secrets never live in system_settings (S-18).
        if (self::secretShaped($key))
            throw new ApiException('setting_forbidden',422,'Secret values cannot be stored as settings. Use environment configuration.','গোপন মান সেটিং হিসেবে রাখা যাবে না। এনভায়রনমেন্ট কনফিগারেশন ব্যবহার করুন।');
        $v=$request->validate(['value'=>['present']]);
        $svc=app(\App\Services\SettingsService::class);
        if ($key==='site.name' && is_array($v['value'])) {
            // Same typed validation as every other registry key (S-18).
            $pair=['site.name_en'=>(string)($v['value']['en']??''),'site.name_bn'=>(string)($v['value']['bn']??'')];
            $errors=$svc->validateValues($pair);
            if ($errors!==[])
                throw new ApiException('validation_failed',422,'Invalid setting value.','সেটিংয়ের মান সঠিক নয়।',['errors'=>$errors]);
            ConfirmPassword::assert($request);
            $svc->setMany($pair);
            AuditLogger::log($request,'setting.updated',SystemSetting::class,null,['key'=>$key]);
            return $this->ok('Setting updated.','সেটিং হালনাগাদ হয়েছে।',['key'=>$key,'value'=>['en'=>$svc->get('site.name_en'),'bn'=>$svc->get('site.name_bn')]]);
        }
        if (!$svc->isKnownKey($key))
            throw new ApiException('unknown_setting',422,'Unknown setting key. Use the structured site settings endpoint.','অজানা সেটিং কী। কাঠামোবদ্ধ সাইট সেটিং এন্ডপয়েন্ট ব্যবহার করুন।');
        $errors=$svc->validateValues([$key=>$v['value']]);
        if ($errors!==[])
            throw new ApiException('validation_failed',422,'Invalid setting value.','সেটিংয়ের মান সঠিক নয়।',['errors'=>$errors]);
        ConfirmPassword::assert($request);
        $before=$svc->get($key);
        $svc->set($key,$v['value']);
        AuditLogger::log($request,'setting.updated',SystemSetting::class,null,['key'=>$key,'before'=>$before,'after'=>$v['value']]);
        return $this->ok('Setting updated.','সেটিং হালনাগাদ হয়েছে।',['key'=>$key,'value'=>$svc->get($key)]);
    }
    public function auditLogsIndex(Request $request): JsonResponse {
        $request->validate(['action'=>['nullable','string','max:128'],'user_id'=>['nullable','integer','min:1'],
            'q'=>['nullable','string','max:120'],'ip'=>['nullable','string','max:64']]);
        $p=AuditLog::query()->with('user:id,name,email')
            ->when($request->filled('action'),fn($q)=>$q->where('action','like','%'.addcslashes((string)$request->query('action'),'%_\\').'%'))
            ->when($request->filled('user_id'),fn($q)=>$q->where('user_id',(int)$request->query('user_id')))
            ->when($request->filled('ip'),fn($q)=>$q->where('ip_address',$request->query('ip')))
            ->when($request->filled('from'),fn($q)=>$q->whereDate('created_at','>=',$request->query('from')))
            ->when($request->filled('to'),fn($q)=>$q->whereDate('created_at','<=',$request->query('to')))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($this->perPage($request));
        return response()->json(['data'=>collect($p->items())->map(fn(AuditLog $l)=>[
            'id'=>(int)$l->id,'action'=>$l->action,'subject_type'=>$l->subject_type,
            'subject_id'=>$l->subject_id!==null?(int)$l->subject_id:null,'meta'=>$l->meta,'ip_address'=>$l->ip_address,
            'user'=>$l->user?['id'=>(int)$l->user->id,'name'=>$l->user->name,'email'=>$l->user->email]:null,
            'created_at'=>$l->created_at?->toIso8601String(),
        ])->all(),'meta'=>$this->meta($p)]);
    }
}
