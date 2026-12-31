<?php
namespace App\Http\Controllers\Api;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Notification;
use App\Models\PaymentAccount;
use App\Models\Subscription;
use App\Support\AuditLogger;
use App\Support\UserSerializer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

/** Student self-service: notifications, analytics, profile, sessions. */
class StudentController extends Controller {
    private function ok(string $en, string $bn, array $extra = []): JsonResponse {
        return response()->json(array_merge(['status'=>'ok','message_en'=>$en,'message_bn'=>$bn], $extra));
    }
    private function meta($p): array { return ['current_page'=>$p->currentPage(),'last_page'=>$p->lastPage(),'per_page'=>$p->perPage(),'total'=>$p->total()]; }
    private function perPage(Request $r, int $max=50): int { return max(1, min((int)$r->query('per_page',20), $max)); }

    public function notifications(Request $request): JsonResponse {
        $request->validate(['unread'=>['nullable','boolean']]);
        $p = Notification::query()->where('user_id',$request->user()->id)
            ->when($request->boolean('unread'), fn($q)=>$q->whereNull('read_at'))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($this->perPage($request));
        return response()->json([
            'data'=>collect($p->items())->map(fn(Notification $n)=>$this->serializeNotification($n))->all(),
            'meta'=>$this->meta($p),
            'unread_count'=>Notification::query()->where('user_id',$request->user()->id)->whereNull('read_at')->count(),
        ]);
    }
    public function markNotificationRead(Request $request, int $id): JsonResponse {
        $n = Notification::query()->where('user_id',$request->user()->id)->find($id);
        if ($n===null) throw new ApiException('notification_not_found',404,'Notification not found.','বিজ্ঞপ্তিটি পাওয়া যায়নি।');
        $n->markAsRead();
        return $this->ok('Notification marked as read.','বিজ্ঞপ্তি পড়া হিসেবে চিহ্নিত হয়েছে।',['notification'=>$this->serializeNotification($n->refresh())]);
    }
    public function markAllNotificationsRead(Request $request): JsonResponse {
        $count = Notification::query()->where('user_id',$request->user()->id)->whereNull('read_at')->update(['read_at'=>now()]);
        return $this->ok('All notifications marked as read.','সব বিজ্ঞপ্তি পড়া হিসেবে চিহ্নিত হয়েছে।',['updated'=>$count]);
    }
    private function serializeNotification(Notification $n): array {
        return ['id'=>(int)$n->id,'type'=>$n->type,'title_en'=>$n->title_en,'title_bn'=>$n->title_bn,
            'body_en'=>$n->body_en ?? $n->body,'body_bn'=>$n->body_bn,
            'data'=>$n->data,'read_at'=>$n->read_at?->toIso8601String(),'created_at'=>$n->created_at?->toIso8601String()];
    }

    /**
     * Targeted announcements: all, my role, or a level I subscribe to.
     * Optional ?type=banner|modal|ticker (alias ?display_type=) so each
     * surface can fetch its own queue; dismissed rows are excluded.
     */
    public function announcements(Request $request): JsonResponse {
        $request->validate([
            'type'=>['nullable',Rule::in(['banner','modal','ticker'])],
            'display_type'=>['nullable',Rule::in(['banner','modal','ticker'])],
        ]);
        $user = $request->user();
        $entitlement = \App\Support\Entitlement::covered((int) $user->id);
        $levelIds = $entitlement['all']
            ? \Illuminate\Support\Facades\DB::table('levels')->pluck('id')->map(fn($id)=>(int)$id)->all()
            : $entitlement['level_ids'];
        $hasAnySub = Subscription::query()->where('user_id',$user->id)->active()->exists();
        $dismissed = DB::table('announcement_dismissals')->where('user_id',$user->id)->pluck('announcement_id');
        $type = $request->query('type') ?: $request->query('display_type');
        $p = Announcement::query()->published()->whereNotIn('id', $dismissed)
            ->visibleTo($user, $levelIds, $hasAnySub)
            ->when($type, fn($q)=>$q->where('display_type',$type))
            ->paginate($this->perPage($request));
        return response()->json(['data'=>collect($p->items())->map(fn(Announcement $a)=>[
            'id'=>(int)$a->id,'title_en'=>$a->title_en,'title_bn'=>$a->title_bn,
            'body_en'=>$a->body_en,'body_bn'=>$a->body_bn,
            'display_type'=>$a->display_type ?? 'banner','type'=>$a->display_type ?? 'banner',
            'is_important'=>(bool)($a->is_important ?? false),
            'target_type'=>$a->target_type ?? 'all',
            'published_at'=>$a->published_at?->toIso8601String(),
            'ends_at'=>$a->ends_at?->toIso8601String(),'is_dismissed'=>false,
        ])->all(),'meta'=>$this->meta($p)]);
    }

    public function dismissAnnouncement(Request $request, int $id): JsonResponse {
        $exists = Announcement::query()->whereKey($id)->exists();
        if (!$exists) throw new ApiException('announcement_not_found',404,'Announcement not found.','ঘোষণাটি পাওয়া যায়নি।');
        DB::table('announcement_dismissals')->insertOrIgnore([
            'user_id'=>$request->user()->id,'announcement_id'=>$id,
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        return $this->ok('Announcement dismissed.','ঘোষণা সরানো হয়েছে।');
    }

    public function subscriptions(Request $request): JsonResponse {
        $rows = Subscription::query()->where('user_id',$request->user()->id)
            ->orderByDesc('expires_at')->limit(50)->get();
        return response()->json(['data'=>$rows->map(fn(Subscription $s)=>array_merge([
            'id'=>(int)$s->id,'plan_id'=>$s->plan_id!==null?(int)$s->plan_id:null,
            'level_id'=>$s->level_id!==null?(int)$s->level_id:null,'status'=>$s->status,
            'starts_at'=>$s->starts_at?->toIso8601String(),'expires_at'=>$s->expires_at?->toIso8601String(),
            'source'=>$s->source,'is_active'=>$s->isActive(),
        ], \App\Support\PlanScopeSerializer::scopeFields($s)))->all()]);
    }

    /** Active payment accounts students pay into (manual payment flow). */
    public function paymentAccounts(): JsonResponse {
        $rows = PaymentAccount::query()->active()->limit(50)->get();
        return response()->json(['data'=>$rows->map(fn(PaymentAccount $a)=>[
            'id'=>(int)$a->id,'method'=>$a->method,'name_en'=>$a->name_en,'name_bn'=>$a->name_bn,
            'account_number'=>$a->account_number,'account_name'=>$a->account_name,
            'instructions_en'=>$a->instructions_en,'instructions_bn'=>$a->instructions_bn,
            'bank_name'=>$a->bank_name??null,'branch_name'=>$a->branch_name??null,
            'branch'=>$a->branch_name??null,'routing_number'=>$a->routing_number??null,
        ])->all()])->header('Cache-Control','private, max-age=60');
    }

    public function updateProfile(Request $request): JsonResponse {
        $v = $request->validate([
            'name'=>['sometimes','string','min:2','max:120'],
            'phone'=>['sometimes','nullable','string','max:32'],
            'locale'=>['sometimes',Rule::in(['bn','en'])],
            'avatar_attachment_id'=>['sometimes','nullable','integer','min:1'],
            'email_preferences'=>['sometimes','array'],
            'email_preferences.*'=>['boolean'],
        ]);
        if (!empty($v['avatar_attachment_id'])) {
            $att=\App\Models\Attachment::query()->where('id',$v['avatar_attachment_id'])
                ->where('user_id',$request->user()->id)->where('purpose','avatar')
                ->where('status','verified')->first();
            if ($att===null) throw new ApiException('attachment_not_found',404,'Avatar attachment not found.','অবতার সংযুক্তি পাওয়া যায়নি।');
            // Claim for this user only (V-7); re-setting the same avatar
            // is idempotent, another link/purpose can never take it.
            if (!\App\Models\Attachment::claim((int)$att->id,(int)$request->user()->id,'avatar','user:'.$request->user()->id))
                throw new ApiException('attachment_not_found',404,'Avatar attachment not found.','অবতার সংযুক্তি পাওয়া যায়নি।');
        }
        $request->user()->forceFill($v)->save();
        AuditLogger::log($request,'profile.updated',\App\Models\User::class,$request->user()->id,['fields'=>array_keys($v)]);
        return $this->ok('Profile updated.','প্রোফাইল হালনাগাদ হয়েছে।',['user'=>UserSerializer::make($request->user()->refresh())]);
    }

    public function changePassword(Request $request): JsonResponse {
        $v = $request->validate([
            'current_password'=>['required','string','max:200'],
            'password'=>['required','string','min:10','max:200','confirmed'],
        ]);
        $user = $request->user();
        if ($user->password === null || !Hash::check($v['current_password'], (string)$user->password)) {
            throw new ApiException('current_password_incorrect',422,'Current password is incorrect.','বর্তমান পাসওয়ার্ড সঠিক নয়।');
        }
        if (Hash::check($v['password'], (string)$user->password)) {
            throw new ApiException('password_reused',422,'New password must differ from the current password.','নতুন পাসওয়ার্ড বর্তমান পাসওয়ার্ড থেকে আলাদা হতে হবে।');
        }
        $user->forceFill(['password'=>Hash::make($v['password']),'remember_token'=>\Illuminate\Support\Str::random(60)])->save();
        // Revoke every other server-side session; destroy the old current
        // session row too (regenerate with destroy=true, S-24).
        $revoked = DB::table('sessions')->where('user_id',$user->id)
            ->where('id','!=',$request->session()->getId())->delete();
        $request->session()->regenerate(true);
        $request->session()->put('auth_login_at', time());
        $request->session()->put('auth_confirmed_at', time());
        AuditLogger::log($request,'auth.password_changed',\App\Models\User::class,$user->id,[]);
        app(\App\Services\EmailService::class)->queueRaw($user->email,'Your password was changed',"Your Porikkhar Hall password was just changed and other sessions were signed out. If this was not you, contact support immediately.\n",'password_changed',null,(int)$user->id);
        return $this->ok('Password changed. Other sessions were signed out.','পাসওয়ার্ড বদল হয়েছে। অন্য সেশনগুলো বন্ধ করা হয়েছে।',['revoked_sessions'=>$revoked]);
    }

    public function sessions(Request $request): JsonResponse {
        $current = $request->session()->getId();
        $rows = DB::table('sessions')->where('user_id',$request->user()->id)
            ->orderByDesc('last_activity')->limit(50)
            ->get(['id','ip_address','user_agent','last_activity']);
        // Raw session ids are bearer credentials: return HMAC fingerprints.
        return response()->json(['data'=>$rows->map(fn($s)=>[
            'id'=>SecurityController::sessionFingerprint((string)$s->id),
            'fingerprint'=>SecurityController::sessionFingerprint((string)$s->id),
            'ip_address'=>$s->ip_address,'user_agent'=>$s->user_agent,
            'last_activity'=>date('c',(int)$s->last_activity),'is_current'=>$s->id===$current,
        ])->all()]);
    }
    public function revokeSession(Request $request, string $id): JsonResponse {
        $rows = DB::table('sessions')->where('user_id',$request->user()->id)->pluck('id');
        $match = $rows->first(fn($sid)=>hash_equals(SecurityController::sessionFingerprint((string)$sid), $id));
        $deleted = $match !== null ? DB::table('sessions')->where('id',$match)->delete() : 0;
        if ($deleted===0) throw new ApiException('session_not_found',404,'Session not found.','সেশনটি পাওয়া যায়নি।');
        AuditLogger::log($request,'auth.session_revoked',\App\Models\User::class,$request->user()->id,[]);
        return $this->ok('Session signed out.','সেশন বন্ধ করা হয়েছে।');
    }
    public function revokeOtherSessions(Request $request): JsonResponse {
        $deleted = DB::table('sessions')->where('user_id',$request->user()->id)
            ->where('id','!=',$request->session()->getId())->delete();
        return $this->ok('Other sessions signed out.','অন্য সেশনগুলো বন্ধ করা হয়েছে।',['revoked_sessions'=>$deleted]);
    }

    /** Aggregate-SQL analytics; never bulk-loads attempts/questions. */
    public function analytics(Request $request): JsonResponse {
        $uid = (int)$request->user()->id;
        $totals = DB::table('exam_attempts')->where('user_id',$uid)
            ->selectRaw("COUNT(*) as total_attempts,
                SUM(CASE WHEN status='graded' THEN 1 ELSE 0 END) as graded_attempts,
                SUM(CASE WHEN status='in_progress' THEN 1 ELSE 0 END) as in_progress_attempts,
                AVG(CASE WHEN status='graded' AND max_score>0 THEN score*100.0/max_score END) as avg_score_percent,
                SUM(CASE WHEN status='graded' THEN correct_count ELSE 0 END) as correct_total,
                SUM(CASE WHEN status='graded' THEN wrong_count ELSE 0 END) as wrong_total,
                SUM(CASE WHEN status='graded' THEN skipped_count ELSE 0 END) as skipped_total")
            ->first();
        $bySubject = DB::table('attempt_questions')
            ->join('exam_attempts','exam_attempts.id','=','attempt_questions.attempt_id')
            ->join('questions','questions.id','=','attempt_questions.question_id')
            ->join('subjects','subjects.id','=','questions.subject_id')
            ->where('exam_attempts.user_id',$uid)->where('exam_attempts.status','graded')
            ->groupBy('subjects.id','subjects.name_en','subjects.name_bn')
            // Same definition as dashboard focus_subjects + overall
            // accuracy: "answered" excludes skipped (is_correct null);
            // skipped is reported separately, never in the denominator.
            ->selectRaw("subjects.id as subject_id, subjects.name_en, subjects.name_bn,
                SUM(CASE WHEN attempt_questions.is_correct IS NOT NULL THEN 1 ELSE 0 END) as answered_total,
                SUM(CASE WHEN attempt_questions.is_correct IS NULL THEN 1 ELSE 0 END) as skipped_total,
                SUM(CASE WHEN attempt_questions.is_correct=1 THEN 1 ELSE 0 END) as correct_total")
            ->orderByDesc('answered_total')->limit(50)->get()
            ->map(fn($r)=>['subject_id'=>(int)$r->subject_id,'name_en'=>$r->name_en,'name_bn'=>$r->name_bn,
                'answered_total'=>(int)$r->answered_total,'skipped_total'=>(int)($r->skipped_total??0),'correct_total'=>(int)$r->correct_total,
                'accuracy_percent'=>$r->answered_total>0?round($r->correct_total*100.0/$r->answered_total,2):null])->all();
        $daily = DB::table('exam_attempts')->where('user_id',$uid)->where('status','graded')
            ->where('submitted_at','>=',now()->subDays(13)->startOfDay())
            ->groupByRaw('DATE(submitted_at)')
            ->selectRaw("DATE(submitted_at) as day, COUNT(*) as attempts,
                AVG(CASE WHEN max_score>0 THEN score*100.0/max_score END) as avg_score_percent")
            ->orderBy('day')->get()
            ->map(fn($r)=>['day'=>(string)$r->day,'attempts'=>(int)$r->attempts,
                'avg_score_percent'=>$r->avg_score_percent!==null?round((float)$r->avg_score_percent,2):null])->all();
        // Most recent 14 graded DAYS (any date) so the chart still has
        // data when the last exam was >14 days ago.
        $dailyRecent = DB::table('exam_attempts')->where('user_id',$uid)->where('status','graded')
            ->groupByRaw('DATE(submitted_at)')
            ->selectRaw("DATE(submitted_at) as day, COUNT(*) as attempts,
                AVG(CASE WHEN max_score>0 THEN score*100.0/max_score END) as avg_score_percent")
            ->orderByDesc('day')->limit(14)->get()->reverse()->values()
            ->map(fn($r)=>['day'=>(string)$r->day,'attempts'=>(int)$r->attempts,
                'avg_score_percent'=>$r->avg_score_percent!==null?round((float)$r->avg_score_percent,2):null])->all();
        $days = DB::table('exam_attempts')->where('user_id',$uid)->where('status','graded')
            ->selectRaw('DATE(submitted_at) as day')->groupByRaw('DATE(submitted_at)')
            ->orderByDesc('day')->limit(366)->pluck('day')->map(fn($d)=>(string)$d)->all();
        $streak = 0; $cursor = now()->startOfDay();
        if (!in_array($cursor->toDateString(),$days,true)) $cursor->subDay();
        while (in_array($cursor->toDateString(),$days,true)) { $streak++; $cursor->subDay(); }
        $correct=(int)($totals->correct_total??0); $wrong=(int)($totals->wrong_total??0);
        return response()->json(['analytics'=>[
            'total_attempts'=>(int)($totals->total_attempts??0),
            'graded_attempts'=>(int)($totals->graded_attempts??0),
            'in_progress_attempts'=>(int)($totals->in_progress_attempts??0),
            'avg_score_percent'=>isset($totals->avg_score_percent)&&$totals->avg_score_percent!==null?round((float)$totals->avg_score_percent,2):null,
            'correct_total'=>$correct,'wrong_total'=>$wrong,'skipped_total'=>(int)($totals->skipped_total??0),
            'accuracy_percent'=>($correct+$wrong)>0?round($correct*100.0/($correct+$wrong),2):null,
            'streak_days'=>$streak,'by_subject'=>$bySubject,'daily_last_14_days'=>$daily,'daily_recent'=>$dailyRecent,
        ]]);
    }
}
