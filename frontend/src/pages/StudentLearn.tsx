// Student learn routes: dashboard, scheduled, wrong-questions, history,
// favourites, analytics (lazy chunk, perf P0-1).
// Defensive by design: slice-D endpoints (/dashboard, /wrong-questions,
// /security/overview, /policies/status, targeted /announcements) are used
// when present and degrade to honest composed/pending states when not —
// never fake data. All UI text via i18n keys (bn + en).
import { useEffect, useState } from 'react';
import { useApp } from '../context/AppContext';
import {
  Badge, Button, EmptyState, Field, ListState,
  PageHeader, Pagination, Reveal, SegmentedControl,
  Skeleton, StatusBadge, ToastStack, useFetch, useToasts,
} from '../components/ui';
import { BarChart, LineChart, ProgressRing, Sparkline } from '../components/charts';
import { Icon } from '../components/icons';
import {
  ActiveAttemptModal, activeAttemptFromRecord, endActiveAttempt,
  useActiveAttemptConflict,
} from '../components/active-attempt';
import type { ActiveAttemptInfo } from '../components/active-attempt';
import { api, ApiError } from '../lib/api';
import {
  formatDate, localized, num, str, unwrapList,
  unwrapRecord,
} from '../lib/adapters';
import type { Rec } from '../lib/adapters';

// --- shared helpers ----------------------------------------------------------
import {
  AttemptRow, FavouriteButton, LeaderboardTable, LoginGate,
  QuestionCard, ReportButton, errText, fmt,
  greetingKey, useAnswerReveal, useSoftFetch,
} from './student-shared';

export function DashboardPage() {
  const { t, locale, me, navigate } = useApp();
  const dash = useSoftFetch('/dashboard');
  const analytics = useSoftFetch('/analytics/summary');
  const subs = useSoftFetch('/subscriptions');
  const tree = useSoftFetch('/catalog/tree');
  const available = useSoftFetch('/exams/available?per_page=20');
  const [lastAttempt, setLastAttempt] = useState<Rec | null>(null);

  const d = dash.data ? unwrapRecord(dash.data, 'dashboard', 'data') : {};
  const stats = (d.stats ?? {}) as Rec;
  const a = analytics.data ? unwrapRecord(analytics.data, 'analytics', 'data') : {};
  const graded = num(stats.graded_attempts ?? a.graded_attempts);
  const accuracy = stats.accuracy_percent !== undefined && stats.accuracy_percent !== null
    ? num(stats.accuracy_percent) : num(a.accuracy_percent);
  const avg = stats.avg_score_percent !== undefined && stats.avg_score_percent !== null
    ? num(stats.avg_score_percent) : num(a.avg_score_percent);
  const streak = num(stats.streak_days ?? a.streak_days);
  const wrongCount = stats.wrong_questions_count !== undefined
    ? num(stats.wrong_questions_count) : null;
  const favCount = stats.favourites_count !== undefined ? num(stats.favourites_count) : null;
  const unread = stats.unread_notifications !== undefined
    ? num(stats.unread_notifications) : null;

  const recent: Rec[] = Array.isArray(d.recent_attempts) ? d.recent_attempts as Rec[] : [];
  const running = recent.find((r) => str(r.status) === 'in_progress') ?? lastAttempt;
  useEffect(() => {
    // Resume hint from the runner (verified against the server before use).
    let id = '';
    try { id = localStorage.getItem('ph-last-attempt') ?? ''; } catch { /* ignore */ }
    if (!id || recent.some((r) => str(r.id) === id)) return;
    api<Rec>(`/exams/attempts/${id}`)
      .then((res) => {
        const att = unwrapRecord(res, 'attempt');
        if (str(att.status) === 'in_progress') setLastAttempt(att);
      })
      .catch(() => undefined);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const subList = subs.data ? unwrapList(subs.data).items : [];
  const activeSub = subList.find((s) => s.is_active === true || str(s.status) === 'active')
    ?? ((d.subscription ?? null) as Rec | null);
  const daysLeft = activeSub
    ? (activeSub.days_left !== undefined ? num(activeSub.days_left)
      : Math.max(0, Math.ceil((Date.parse(str(activeSub.expires_at)) - Date.now()) / 86400000)))
    : null;

  const daily: Rec[] = Array.isArray(a.daily_last_14_days) ? a.daily_last_14_days as Rec[] : [];
  const weekly = daily.slice(-7).map((r) => ({
    label: new Intl.DateTimeFormat(locale === 'bn' ? 'bn-BD' : 'en-GB', { weekday: 'short' })
      .format(new Date(str(r.day))),
    value: num(r.avg_score_percent),
  }));
  const focus: Rec[] = (Array.isArray(d.focus_subjects) && (d.focus_subjects as Rec[]).length
    ? d.focus_subjects as Rec[]
    : [...(Array.isArray(a.by_subject) ? a.by_subject as Rec[] : [])]
      .sort((x, y) => num(x.accuracy_percent) - num(y.accuracy_percent)).slice(0, 5));

  const tracks: Rec[] = tree.data ? unwrapList(tree.data).items : [];
  const exams: Rec[] = available.data ? unwrapList(available.data).items : [];
  const boardExam = exams.find((e) => e.leaderboard_enabled === true);
  const board = useSoftFetch(boardExam ? `/exams/${str(boardExam.id)}/leaderboard?per_page=5` : null);
  const boardRows = board.data ? unwrapList(board.data).items : [];


  const loading = dash.loading && analytics.loading;
  const nextStep = wrongCount && wrongCount > 0
    ? { text: t('dash.nextStepWrong', { count: fmt(locale, wrongCount) }), cta: t('dash.quickWrong'), to: '/wrong-questions' }
    : graded === 0
      ? { text: t('dash.nextStepFirst'), cta: t('stu.startExam'), to: '/exam/setup' }
      : { text: t('dash.nextStepStreak', { count: fmt(locale, streak) }), cta: t('stu.practiceNow'), to: '/exam/setup' };

  return (
    <LoginGate>
      <div className="page">
        <header className="page-head">
          <div>
            <h1>{t(greetingKey(), { name: str(me?.user.name).split(' ')[0] })}</h1>
            <p className="muted">{t('dash.subtitle')}</p>
          </div>
          <div className="page-head-actions">
              <span className="plan-chip">
                <Icon name={activeSub ? 'crown' : 'sparkles'} size={16} />
                {activeSub
                  ? `${t('dash.planActive')}${daysLeft !== null ? ` · ${t('stu.daysLeft', { count: fmt(locale, daysLeft) })}` : ''}`
                  : t('dash.planFree')}
              </span>
              {!activeSub && (
                <Button size="sm" icon="crown" onClick={() => navigate('/plans')}>
                  {t('dash.upgrade')}
                </Button>
              )}
              {unread !== null && unread > 0 && (
                <Button size="sm" variant="secondary" icon="bell"
                  onClick={() => navigate('/notifications')}>
                  {t('dash.unreadNotif', { count: fmt(locale, unread) })}
                </Button>
              )}
          </div>
        </header>
        {loading ? <Skeleton rows={6} variant="table" /> : (
          <div className="stagger u-stack-6">
            {running && (
              <section className="ds-panel">
                <div className="ds-panel-head">
                  <h2 className="ds-panel-title u-row">
                    <Icon name="timer" size={18} />{t('dash.continueTitle')}
                  </h2>
                  <Badge tone="accent">{t('status.in_progress')}</Badge>
                </div>
                <p className="muted u-small">{t('dash.continueBody')}</p>
                <Button icon="play" onClick={() => navigate(`/exam/${str(running.id)}`)}>
                  {t('dash.continueCta')}
                </Button>
              </section>
            )}
            <section className="ds-panel grid cols-2 cols-2-wide">
              <div className="u-row">
                <ProgressRing value={accuracy} label={`${fmt(locale, Math.round(accuracy))}%`}
                  sublabel={t('dash.statAccuracy')}
                  ariaLabel={t('dash.accuracyRing', { value: fmt(locale, Math.round(accuracy)) })}
                  tone={accuracy >= 70 ? 'success' : accuracy >= 40 ? 'warning' : 'danger'} />
                <div className="u-stack-2">
                  <span className="status-ind tone-warning">
                    <Icon name="flame" size={18} />
                    {fmt(locale, streak)} {t('dash.statStreak')}
                  </span>
                  {wrongCount !== null && (
                    <button type="button" className="btn ghost small" onClick={() => navigate('/wrong-questions')}>
                      <Icon name="rotateCcw" size={16} />
                      {t('dash.statWrong')}: {fmt(locale, wrongCount)}
                    </button>
                  )}
                  {favCount !== null && (
                    <button type="button" className="btn ghost small" onClick={() => navigate('/favourites')}>
                      <Icon name="heart" size={16} />
                      {t('dash.statFavourites')}: {fmt(locale, favCount)}
                    </button>
                  )}
                </div>
              </div>
              <div>
                <h2 className="ds-panel-title">{t('dash.nextStepTitle')}</h2>
                <p className="muted u-small u-mt-2">{nextStep.text}</p>
                <div className="exam-actions">
                  <Button icon="arrowRight" onClick={() => navigate(nextStep.to)}>{nextStep.cta}</Button>
                  <Button variant="secondary" icon="target" onClick={() => navigate('/exam/setup')}>
                    {t('nav.freeExam')}
                  </Button>
                </div>
              </div>
            </section>
            <section className="ds-stat-panel" aria-label={t('stu.head.analytics')}>
              <div>
                <p className="ds-stat-label">{t('dash.statExams')}</p>
                <p className="ds-stat-value">{fmt(locale, graded)}</p>
              </div>
              <div>
                <p className="ds-stat-label">{t('dash.statAccuracy')}</p>
                <p className="ds-stat-value">{fmt(locale, Math.round(accuracy))}%</p>
              </div>
              <div>
                <p className="ds-stat-label">{t('dash.statAvg')}</p>
                <p className="ds-stat-value">{fmt(locale, Math.round(avg))}%</p>
              </div>
              <div>
                <p className="ds-stat-label">{t('dash.statStreak')}</p>
                <p className="ds-stat-value">{fmt(locale, streak)}</p>
              </div>
            </section>
            <div className="grid cols-2 cols-2-wide">
              <section className="ds-panel">
                <h2 className="ds-panel-title">{t('dash.weeklyTitle')}</h2>
                <p className="muted u-small u-mt-2 u-mb-4">{t('dash.weeklyBody')}</p>
                {weekly.length >= 2
                  ? <LineChart points={weekly} ariaLabel={t('dash.weeklyTitle')} />
                  : <p className="muted u-small">{t('dash.weeklyEmpty')}</p>}
              </section>
              <section className="ds-panel">
                <h2 className="ds-panel-title">{t('dash.focusTitle')}</h2>
                <p className="muted u-small u-mt-2 u-mb-4">{t('dash.focusBody')}</p>
                {focus.length ? (
                  <BarChart ariaLabel={t('dash.focusTitle')} rows={focus.map((s) => ({
                    label: localized(s, 'name', locale) || str(s.subject_id),
                    value: num(s.accuracy_percent),
                    hint: t('analytics.answeredCount', { count: fmt(locale, num(s.answered ?? s.answered_total)) }),
                  }))} />
                ) : <p className="muted u-small">{t('dash.focusEmpty')}</p>}
                <div className="exam-actions">
                  <Button variant="secondary" size="sm" icon="chart"
                    onClick={() => navigate('/analytics')}>{t('dash.quickAnalytics')}</Button>
                </div>
              </section>
            </div>
            <Reveal>
              <section>
                <div className="ds-panel-head">
                  <div>
                    <h2 className="ds-panel-title">{t('dash.recommendedTitle')}</h2>
                    <p className="muted u-small u-mt-2">{t('dash.recommendedBody')}</p>
                  </div>
                  <Button variant="secondary" size="sm" onClick={() => navigate('/catalog')}>
                    {t('stu.viewAll')}
                  </Button>
                </div>
                {tree.loading ? <Skeleton rows={3} variant="table" /> : tracks.length ? (
                  <div className="grid cols-3">
                    {tracks.slice(0, 6).map((track) => {
                      const levels = Array.isArray(track.levels) ? track.levels as Rec[] : [];
                      return (
                        <article className="ds-panel u-stack-3" key={str(track.id)}>
                          <span className="icon-tile" aria-hidden="true">
                            <Icon name="graduation" size={20} />
                          </span>
                          <h3 className="ds-panel-title">{localized(track, 'name', locale)}</h3>
                          <p className="muted u-small">
                            {t('dash.levelsCount', { count: fmt(locale, levels.length) })}
                            {levels.some((l) => l.is_free === true) ? ` · ${t('dash.freeLevels')}` : ''}
                          </p>
                          <div className="u-row">
                            {levels.slice(0, 4).map((l) => (
                              <button key={str(l.id)} type="button" className="btn secondary small"
                                onClick={() => navigate(`/exam/setup?track=${str(track.id)}&level=${str(l.id)}`)}>
                                {localized(l, 'name', locale)}
                                {l.is_free === true ? ` · ${t('common.free')}` : ''}
                              </button>
                            ))}
                          </div>
                          <div className="exam-actions">
                            <Button size="sm" icon="play"
                              onClick={() => navigate(`/exam/setup?track=${str(track.id)}`)}>
                              {t('stu.practiceNow')}
                            </Button>
                          </div>
                        </article>
                      );
                    })}
                  </div>
                ) : <EmptyState icon="layers" />}
              </section>
            </Reveal>
            <div className="grid cols-2 cols-2-wide">
              <section className="ds-panel">
                <h2 className="ds-panel-title u-row">
                  <Icon name="trophy" size={18} />{t('dash.leaderboardTitle')}
                </h2>
                {boardExam ? (
                  <>
                    <p className="muted u-small u-mt-2 u-mb-4">
                      {t('dash.leaderboardBody', { exam: localized(boardExam, 'title', locale) })}
                    </p>
                    {board.loading ? <Skeleton rows={3} variant="table" />
                      : <LeaderboardTable rows={boardRows} />}
                  </>
                ) : <p className="muted u-small u-mt-2">{t('dash.leaderboardEmpty')}</p>}
                <div className="exam-actions">
                  <Button variant="secondary" size="sm" icon="calendar"
                    onClick={() => navigate('/scheduled')}>{t('dash.quickScheduled')}</Button>
                </div>
              </section>
              <section>
                <h2 className="ds-panel-title u-mb-4">{t('dash.recentTitle')}</h2>
                {recent.length ? (
                  <div className="ds-panel"><div className="ds-list">
                    {recent.slice(0, 5).map((r) => <AttemptRow key={str(r.id)} attempt={r} />)}
                  </div></div>
                ) : (
                  <EmptyState icon="history" titleKey="dash.recentTitle" bodyKey="dash.recentEmpty"
                    action={(
                      <Button icon="play" onClick={() => navigate('/exam/setup')}>
                        {t('stu.startExam')}
                      </Button>
                    )} />
                )}
                <div className="exam-actions">
                  <Button variant="ghost" size="sm" onClick={() => navigate('/history')}>
                    {t('stu.viewAll')}
                  </Button>
                </div>
              </section>
            </div>
            <section className="ds-panel">
              <h2 className="ds-panel-title u-mb-4">{t('dash.quickTitle')}</h2>
              <div className="u-row">
                <Button variant="secondary" icon="rotateCcw" onClick={() => navigate('/wrong-questions')}>
                  {t('dash.quickWrong')}
                </Button>
                <Button variant="secondary" icon="heart" onClick={() => navigate('/favourites')}>
                  {t('dash.quickFav')}
                </Button>
                <Button variant="secondary" icon="calendar" onClick={() => navigate('/scheduled')}>
                  {t('dash.quickScheduled')}
                </Button>
                <Button variant="secondary" icon="chart" onClick={() => navigate('/analytics')}>
                  {t('dash.quickAnalytics')}
                </Button>
              </div>
            </section>
          </div>
        )}
      </div>
    </LoginGate>
  );
}

// --- Scheduled exams + leaderboard ---------------------------------------------

/** Live countdown to answer release (server time corrected by caller). */
export function useCountdown(targetIso: string, serverNowIso?: string): number {
  const [remaining, setRemaining] = useState(() => {
    const target = Date.parse(targetIso);
    if (Number.isNaN(target)) return 0;
    const serverNow = serverNowIso ? Date.parse(serverNowIso) : NaN;
    const skew = Number.isNaN(serverNow) ? 0 : serverNow - Date.now();
    return Math.max(0, target - (Date.now() + skew));
  });
  useEffect(() => {
    const target = Date.parse(targetIso);
    if (Number.isNaN(target)) return undefined;
    const serverNow = serverNowIso ? Date.parse(serverNowIso) : NaN;
    const skew = Number.isNaN(serverNow) ? 0 : serverNow - Date.now();
    const tick = () => setRemaining(Math.max(0, target - (Date.now() + skew)));
    tick();
    const id = window.setInterval(tick, 1000);
    return () => window.clearInterval(id);
  }, [targetIso, serverNowIso]);
  return remaining;
}

export function countdownLabel(
  t: (key: 'scheduled.countdown', params?: Record<string, string | number>) => string,
  locale: 'bn' | 'en', remainingMs: number,
): string {
  const total = Math.max(0, Math.floor(remainingMs / 1000));
  return t('scheduled.countdown', {
    days: fmt(locale, Math.floor(total / 86400)),
    hours: fmt(locale, Math.floor((total % 86400) / 3600)),
    minutes: fmt(locale, Math.floor((total % 3600) / 60)),
    seconds: fmt(locale, total % 60),
  });
}

function ScheduledRow({ exam, starting, onStart, onBoard }: {
  exam: Rec; starting: boolean;
  onStart: (exam: Rec) => void; onBoard: (exam: Rec) => void;
}) {
  const { t, locale, navigate } = useApp();
  const left = exam.attempts_remaining;
  const noLeft = left !== null && left !== undefined && num(left) <= 0;
  const finished = exam.window_finished === true;
  const participated = exam.participated === true;
  const result = (exam.result ?? null) as Rec | null;
  const reviewAt = str(exam.review_available_at);
  const remaining = useCountdown(reviewAt, str(exam.server_now) || undefined);
  return (
    <article className="ds-list-row u-row">
      <div className="row-main u-stack-2">
        <h2 className="ds-panel-title">{localized(exam, 'title', locale)}</h2>
        <p className="u-row">
          <StatusBadge value={exam.mode} />
          {finished
            ? <Badge tone="neutral" icon="checkCircle">{t('scheduled.finished')}</Badge>
            : exam.is_open
              ? <Badge tone="success" icon="zap">{t('scheduled.openNow')}</Badge>
              : <Badge tone="warning" icon="clock">
                  {t('scheduled.startsIn', { date: formatDate(locale, exam.starts_at) })}
                </Badge>}
          {!!exam.negative_marking && (
            <Badge tone="warning">{t('scheduled.negative')}</Badge>
          )}
          {result && (
            <Badge tone="accent" icon="trophy">
              {t('scheduled.score', {
                score: fmt(locale, num(result.score), 1),
                total: fmt(locale, num(result.max_score), 1),
              })}
              {exam.rank !== null && exam.rank !== undefined && (
                <> · {t('scheduled.rank', {
                  rank: fmt(locale, num(exam.rank)),
                  total: fmt(locale, num(exam.participants)),
                })}</>
              )}
            </Badge>
          )}
        </p>
        <p className="u-meta">
          <Icon name="timer" size={15} /> {t('common.minutes', { count: fmt(locale, num(exam.duration_minutes)) })}
          {' · '}{t('common.questions', { count: fmt(locale, num(exam.question_count)) })}
          {left !== null && left !== undefined && !finished
            && ` · ${t('scheduled.attemptsLeft', { count: fmt(locale, num(left)) })}`}
          {str(exam.ends_at) && ` · ${t('scheduled.endsAt', { date: formatDate(locale, exam.ends_at) })}`}
        </p>
        {participated && !exam.review_available && reviewAt && (
          <p className="u-meta" role="status">
            <Icon name="lock" size={15} />{' '}
            {t('scheduled.reviewIn', { time: countdownLabel(t, locale, remaining) })}
            {' · '}{t('scheduled.reviewAt', { date: formatDate(locale, reviewAt) })}
          </p>
        )}
      </div>
      <div className="row-actions">
        {!finished && (
          <Button icon="play" disabled={!exam.is_open || noLeft}
            loading={starting} onClick={() => onStart(exam)}>
            {noLeft ? t('scheduled.noAttemptsLeft') : t('scheduled.start')}
          </Button>
        )}
        {exam.review_available === true && (
          <Button icon="eye" onClick={() => navigate(`/scheduled/${str(exam.id)}`)}>
            {t('scheduled.review')}
          </Button>
        )}
        <Button variant="secondary" icon="calendar"
          onClick={() => navigate(`/scheduled/${str(exam.id)}`)}>
          {t('scheduled.detail')}
        </Button>
        {!!exam.leaderboard_enabled && (
          <Button variant="secondary" icon="trophy" onClick={() => onBoard(exam)}>
            {t('scheduled.leaderboard')}
          </Button>
        )}
      </div>
    </article>
  );
}

export function ScheduledPage() {
  const { t, locale, navigate } = useApp();
  const [toasts, push] = useToasts();
  const conflict = useActiveAttemptConflict((e) => push(errText(t, e), 'danger'));
  const [board, setBoard] = useState<Rec | null>(null);
  const [starting, setStarting] = useState('');
  // /exams/scheduled: upcoming + open + finished exams the viewer took.
  const { data, error, loading, reload } = useFetch<unknown>('/exams/scheduled?per_page=50');
  const exams = unwrapList(data).items;
  const leaderboard = useFetch<unknown>(
    board ? `/exams/${str(board.id)}/leaderboard?per_page=50` : null);
  const rows = leaderboard.data ? unwrapList(leaderboard.data).items : [];
  async function start(exam: Rec) {
    setStarting(str(exam.id));
    try {
      const res = await api<Rec>('/exams/attempts',
        { method: 'POST', body: { exam_id: num(exam.id) } });
      navigate(`/exam/${str(unwrapRecord(res, 'attempt').id)}`);
    } catch (e) {
      if (!conflict.handle(e, () => start(exam))) push(errText(t, e), 'danger');
    } finally { setStarting(''); }
  }
  return (
    <LoginGate>
      <div className="page">
        <ToastStack items={toasts} />
        {conflict.modal}
        <PageHeader titleKey="stu.head.scheduled" bodyKey="scheduled.body" />
        <ListState loading={loading} error={error} empty={exams.length === 0}
          onRetry={reload} skeleton="table" emptyState={(<EmptyState icon="calendar" titleKey="stu.head.scheduled" bodyKey="scheduled.emptyBody"
            action={(
              <Button icon="play" onClick={() => navigate('/exam/setup')}>
                {t('stu.practiceNow')}
              </Button>
            )} />)}>
          <div className="ds-panel stagger"><div className="ds-list">
            {exams.map((exam) => (
              <ScheduledRow key={str(exam.id)} exam={exam}
                starting={starting === str(exam.id)}
                onStart={(e) => void start(e)} onBoard={setBoard} />
            ))}
          </div></div>
        </ListState>
        {board && (
          <section className="ds-panel u-mt-6" aria-label={t('leaderboard.title')}>
            <h2 className="ds-panel-title u-mb-4">
              {t('leaderboard.title')} — {localized(board, 'title', locale)}
            </h2>
            <ListState loading={leaderboard.loading} error={leaderboard.error}
              empty={rows.length === 0} onRetry={leaderboard.reload} skeleton="table">
              <LeaderboardTable rows={rows} />
            </ListState>
            <div className="exam-actions">
              <Button variant="secondary" onClick={() => setBoard(null)}>{t('common.close')}</Button>
            </div>
          </section>
        )}
      </div>
    </LoginGate>
  );
}

/**
 * /scheduled/:id — detail + answer review. Result/rank show immediately;
 * correct answers + explanations + own choices appear only when the API
 * releases them (after the window; staff anytime). Before release the
 * page shows a live countdown and never requests answers it cannot see.
 */
export function ScheduledDetailPage({ examId }: { examId: string }) {
  const { t, locale, navigate, me } = useApp();
  const [toasts, push] = useToasts();
  const conflict = useActiveAttemptConflict((e) => push(errText(t, e), 'danger'));
  const [starting, setStarting] = useState(false);
  const detail = useFetch<unknown>(`/exams/scheduled/${examId}`);
  const exam = detail.data ? unwrapRecord(detail.data, 'exam', 'data') : null;
  const staff = me?.user.role === 'admin' || me?.user.role === 'root';
  const canReview = !!exam && (exam.review_available === true || staff);
  const review = useFetch<unknown>(canReview ? `/exams/scheduled/${examId}/review` : null);
  const questions: Rec[] = review.data && Array.isArray((review.data as Rec).questions)
    ? (review.data as Rec).questions as Rec[] : [];
  const reviewAt = exam ? str(exam.review_available_at) : '';
  const remaining = useCountdown(reviewAt, exam ? str(exam.server_now) || undefined : undefined);
  // When the countdown hits zero, refetch detail so review unlocks live.
  const [unlocked, setUnlocked] = useState(false);
  useEffect(() => {
    if (reviewAt && remaining === 0 && !unlocked) {
      setUnlocked(true);
      detail.reload();
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [remaining, reviewAt]);

  async function start() {
    if (!exam) return;
    setStarting(true);
    try {
      const res = await api<Rec>('/exams/attempts',
        { method: 'POST', body: { exam_id: num(exam.id) } });
      navigate(`/exam/${str(unwrapRecord(res, 'attempt').id)}`);
    } catch (e) {
      if (!conflict.handle(e, start)) push(errText(t, e), 'danger');
    } finally { setStarting(false); }
  }

  const result = exam ? (exam.result ?? null) as Rec | null : null;
  const myAttempts: Rec[] = exam && Array.isArray(exam.my_attempts)
    ? exam.my_attempts as Rec[] : [];
  const left = exam?.attempts_remaining;
  const noLeft = left !== null && left !== undefined && num(left) <= 0;

  return (
    <LoginGate>
      <div className="page">
        <ToastStack items={toasts} />
        {conflict.modal}
        <Button variant="ghost" size="sm" icon="arrowLeft"
          onClick={() => navigate('/scheduled')}>
          {t('scheduled.backToList')}
        </Button>
        <ListState loading={detail.loading} error={detail.error} empty={!exam}
          onRetry={detail.reload} skeleton="table">
          {exam && (
            <>
              <header className="page-head"><div><h1>{localized(exam, 'title', locale)}</h1></div></header>
              <section className="ds-panel u-stack-4">
                <p className="u-row">
                  <StatusBadge value={exam.mode} />
                  {exam.window_finished === true
                    ? <Badge tone="neutral" icon="checkCircle">{t('scheduled.finished')}</Badge>
                    : exam.is_open
                      ? <Badge tone="success" icon="zap">{t('scheduled.openNow')}</Badge>
                      : <Badge tone="warning" icon="clock">
                          {t('scheduled.startsIn', { date: formatDate(locale, exam.starts_at) })}
                        </Badge>}
                  {!!exam.negative_marking && (
                    <Badge tone="warning">{t('scheduled.negative')}</Badge>
                  )}
                </p>
                <p className="u-meta">
                  <Icon name="timer" size={15} /> {t('common.minutes', { count: fmt(locale, num(exam.duration_minutes)) })}
                  {' · '}{t('common.questions', { count: fmt(locale, num(exam.question_count)) })}
                  {str(exam.ends_at) && ` · ${t('scheduled.endsAt', { date: formatDate(locale, exam.ends_at) })}`}
                  {' · '}{t('scheduled.participants', { count: fmt(locale, num(exam.participants)) })}
                </p>
                {result && (
                  <p className="u-row" role="status">
                    <Badge tone="accent" icon="trophy">
                      {t('scheduled.yourResult')}: {t('scheduled.score', {
                        score: fmt(locale, num(result.score), 1),
                        total: fmt(locale, num(result.max_score), 1),
                      })}
                    </Badge>
                    {exam.rank !== null && exam.rank !== undefined && (
                      <Badge tone="neutral" icon="award">
                        {t('scheduled.rank', {
                          rank: fmt(locale, num(exam.rank)),
                          total: fmt(locale, num(exam.participants)),
                        })}
                      </Badge>
                    )}
                  </p>
                )}
                {myAttempts.length > 0 && (
                  <div>
                    <h2 className="ds-panel-title u-mb-2">{t('scheduled.myAttempts')}</h2>
                    <div className="ds-list">
                      {myAttempts.map((a) => (
                        <div key={str(a.id)} className="ds-list-row u-row">
                          <StatusBadge value={a.status} />
                          <span className="u-meta">
                            {formatDate(locale, a.submitted_at ?? a.started_at)}
                          </span>
                          {a.score !== null && a.score !== undefined && (
                            <span className="u-meta">
                              {t('scheduled.score', {
                                score: fmt(locale, num(a.score), 1),
                                total: fmt(locale, num(a.max_score), 1),
                              })}
                            </span>
                          )}
                        </div>
                      ))}
                    </div>
                  </div>
                )}
                {exam.window_finished !== true && (
                  <div className="exam-actions">
                    <Button icon="play" disabled={!exam.is_open || noLeft}
                      loading={starting} onClick={() => void start()}>
                      {noLeft ? t('scheduled.noAttemptsLeft') : t('scheduled.start')}
                    </Button>
                  </div>
                )}
              </section>

              {exam.participated === true && exam.review_available !== true && reviewAt && (
                <section className="ds-panel u-mt-4" role="status">
                  <p className="u-row">
                    <Icon name="lock" size={18} />
                    <strong>{t('scheduled.reviewLocked')}</strong>
                  </p>
                  <p className="u-meta u-mt-2">
                    {t('scheduled.reviewIn', { time: countdownLabel(t, locale, remaining) })}
                    {' · '}{t('scheduled.reviewAt', { date: formatDate(locale, reviewAt) })}
                  </p>
                </section>
              )}

              {canReview && (
                <section className="u-mt-6" aria-label={t('scheduled.answersTitle')}>
                  <h2 className="ds-panel-title u-mb-4">{t('scheduled.answersTitle')}</h2>
                  <ListState loading={review.loading} error={review.error}
                    empty={questions.length === 0} onRetry={review.reload} skeleton="table">
                    <div className="u-stack-4">
                      {questions.map((q, i) => (
                        <div key={str(q.id)}>
                          <p className="u-meta u-mb-2">{fmt(locale, i + 1)}.</p>
                          <QuestionCard q={q} reveal />
                        </div>
                      ))}
                    </div>
                  </ListState>
                </section>
              )}
            </>
          )}
        </ListState>
      </div>
    </LoginGate>
  );
}

// --- Leaderboard (own route so nav can surface it) -------------------------------
export function LeaderboardPage() {
  const { t, locale } = useApp();
  const [boardId, setBoardId] = useState('');
  const { data, error, loading, reload } = useFetch<unknown>('/exams/available?per_page=50');
  const exams = unwrapList(data).items.filter((e) => e.leaderboard_enabled === true);
  const board = exams.find((e) => str(e.id) === boardId) ?? exams[0];
  const leaderboard = useFetch<unknown>(
    board ? `/exams/${str(board.id)}/leaderboard?per_page=50` : null);
  const rows = leaderboard.data ? unwrapList(leaderboard.data).items : [];
  return (
    <LoginGate>
      <div className="page">
        <PageHeader titleKey="leaderboard.title" bodyKey="leaderboard.body" />
        <ListState loading={loading} error={error} empty={exams.length === 0}
          onRetry={reload} skeleton="table"
          emptyState={(
            <EmptyState icon="trophy" titleKey="leaderboard.title"
              bodyKey="dash.leaderboardEmpty" />
          )}>
          <div className="ds-toolbar">
            <Field labelKey="leaderboard.exam">
              <select value={board ? str(board.id) : ''}
                onChange={(e) => setBoardId(e.target.value)}>
                {exams.map((e) => (
                  <option key={str(e.id)} value={str(e.id)}>
                    {localized(e, 'title', locale)}
                  </option>
                ))}
              </select>
            </Field>
          </div>
          <section className="ds-panel" aria-label={t('leaderboard.title')}>
            <ListState loading={leaderboard.loading} error={leaderboard.error}
              empty={rows.length === 0} onRetry={leaderboard.reload} skeleton="table">
              <LeaderboardTable rows={rows} />
            </ListState>
          </section>
        </ListState>
      </div>
    </LoginGate>
  );
}

// --- Wrong questions + mastery --------------------------------------------------

export function WrongQuestionsPage() {
  const { t, locale, navigate } = useApp();
  const [toasts, push] = useToasts();
  const conflict = useActiveAttemptConflict((e) => push(errText(t, e), 'danger'));
  const [subjectId, setSubjectId] = useState('');
  const [difficulty, setDifficulty] = useState('');
  const [page, setPage] = useState(1);
  const reveal = useAnswerReveal(true);
  const [drillCount, setDrillCount] = useState(20);
  const [drilling, setDrilling] = useState(false);
  const subjects = useSoftFetch('/catalog/subjects?per_page=50');
  const subjectList = subjects.data ? unwrapList(subjects.data).items : [];
  const qs = new URLSearchParams({ page: String(page), per_page: '20' });
  if (subjectId) qs.set('subject_id', subjectId);
  if (difficulty) qs.set('difficulty', difficulty);
  const wrong = useSoftFetch(`/wrong-questions?${qs.toString()}`);
  const list = wrong.data ? unwrapList(wrong.data) : { items: [], page: 1, pages: 1, total: 0 };
  const mastery = wrong.data ? unwrapRecord(wrong.data, 'mastery') : {};
  const bySubject: Rec[] = Array.isArray(mastery.by_subject) ? mastery.by_subject as Rec[] : [];
  const everWrong = num(mastery.ever_wrong_count);
  const mastered = num(mastery.mastered_count);
  const masteryPct = everWrong > 0 ? Math.round((mastered / everWrong) * 100) : 0;

  const drillCap = list.total > 0 ? Math.min(drillCount, list.total) : drillCount;
  async function drill() {
    setDrilling(true);
    try {
      const res = await api<Rec>('/wrong-questions/drill', {
        method: 'POST',
        body: {
          count: Math.max(1, drillCap),
          subject_id: subjectId ? num(subjectId) : undefined,
        },
      });
      navigate(`/exam/${str(unwrapRecord(res, 'attempt').id)}`);
    } catch (e) {
      // Running exam first: modal with Resume / End, then drill retries.
      if (conflict.handle(e, drill)) { /* modal shown */ }
      // Endpoint not live yet: honest route into setup with the same intent.
      else if (e instanceof ApiError && (e.status === 404 || e.status === 501)) {
        navigate('/exam/setup?only_wrong=1');
      } else push(errText(t, e), 'danger');
    } finally { setDrilling(false); }
  }

  return (
    <LoginGate>
      <div className="page">
        <ToastStack items={toasts} />
        {conflict.modal}
        <PageHeader titleKey="stu.head.wrong" bodyKey="wrong.body" />
        {wrong.loading ? <Skeleton rows={5} variant="table" />
          : wrong.failed ? (
            <EmptyState icon="rotateCcw" titleKey="wrong.pendingTitle" bodyKey="wrong.pendingBody"
              action={(
                <div className="u-row u-justify-center">
                  <Button icon="play" onClick={() => navigate('/exam/setup?only_wrong=1')}>
                    {t('wrong.drill')}
                  </Button>
                  <Button variant="secondary" icon="refresh" onClick={wrong.reload}>
                    {t('common.retry')}
                  </Button>
                </div>
              )} />
          ) : (
            <div className="u-stack-6">
              <section className="ds-panel grid cols-2 cols-2-wide">
                <div className="u-row">
                <ProgressRing value={masteryPct} label={`${fmt(locale, masteryPct)}%`}
                  sublabel={t('wrong.masteryTitle')}
                  ariaLabel={`${t('wrong.masteryTitle')}: ${fmt(locale, masteryPct)}%`}
                  tone="success" />
                <div className="u-grow">
                  <h2 className="ds-panel-title">{t('wrong.masteryTitle')}</h2>
                  <p className="u-row u-mt-2">
                    <Badge tone="success" icon="checkCircle">
                      {t('wrong.mastered', { count: fmt(locale, mastered) })}
                    </Badge>
                    <Badge tone="warning" icon="rotateCcw">
                      {t('wrong.stillWrong', { count: fmt(locale, num(mastery.wrong_count)) })}
                    </Badge>
                    <Badge>{t('wrong.everWrong', { count: fmt(locale, everWrong) })}</Badge>
                  </p>
                  <div className="ds-toolbar u-mt-4">
                    <Field labelKey="wrong.drillCount">
                      <select value={drillCap} onChange={(e) => setDrillCount(num(e.target.value))}>
                        {[5, 10, 20, 30, 50]
                          .filter((n) => list.total === 0 || n <= list.total)
                          .concat(list.total > 0 && ![5, 10, 20, 30, 50].includes(list.total)
                            ? [list.total] : [])
                          .sort((a, b) => a - b)
                          .map((n) => (
                            <option key={n} value={n}>{fmt(locale, n)}</option>
                          ))}
                      </select>
                    </Field>
                    <Button icon="zap" loading={drilling} disabled={list.total === 0}
                      onClick={() => void drill()}>
                      {t('wrong.drill')}
                    </Button>
                  </div>
                </div>
                </div>
                {bySubject.length > 0 && (
                  <div>
                    <h3 className="ds-panel-title u-mb-4">{t('wrong.bySubject')}</h3>
                    <BarChart ariaLabel={t('wrong.bySubject')} rows={bySubject.slice(0, 6).map((s) => ({
                      label: localized(s, 'name', locale) || str(s.subject_id),
                      value: num(s.accuracy_percent),
                    }))} />
                  </div>
                )}
              </section>
              <div className="ds-toolbar">
                <Field labelKey="setup.subject">
                  <select value={subjectId}
                    onChange={(e) => { setSubjectId(e.target.value); setPage(1); }}>
                    <option value="">{t('stu.allSubjects')}</option>
                    {subjectList.map((s) => (
                      <option key={str(s.id)} value={str(s.id)}>{localized(s, 'name', locale)}</option>
                    ))}
                  </select>
                </Field>
                <Field labelKey="setup.difficulty">
                  <select value={difficulty}
                    onChange={(e) => { setDifficulty(e.target.value); setPage(1); }}>
                    <option value="">{t('stu.allDifficulties')}</option>
                    <option value="easy">{t('setup.difficulty.easy')}</option>
                    <option value="medium">{t('setup.difficulty.medium')}</option>
                    <option value="hard">{t('setup.difficulty.hard')}</option>
                  </select>
                </Field>
                <Button variant="secondary" icon={reveal.revealAll ? 'eyeOff' : 'eye'}
                  aria-pressed={reveal.revealAll}
                  onClick={() => void reveal.toggleAll(list.items.map((q) => str(q.id)))}>
                  {reveal.revealAll ? t('qbank.hideAll') : t('qbank.showAll')}
                </Button>
              </div>
              {list.items.length === 0 ? (
                <EmptyState icon="checkCircle" titleKey="wrong.emptyTitle" bodyKey="wrong.emptyBody"
                  action={(
                    <Button icon="play" onClick={() => navigate('/exam/setup')}>
                      {t('stu.startExam')}
                    </Button>
                  )} />
              ) : (
                <div className="grid stagger">
                  {list.items.map((q) => {
                    const id = str(q.id);
                    const show = reveal.isRevealed(id);
                    return (
                      <QuestionCard key={id} q={q} reveal={show} footer={(
                        <div className="exam-actions">
                          <Button variant="secondary" size="sm" icon={show ? 'eyeOff' : 'eye'}
                            aria-pressed={show}
                            onClick={() => void reveal.toggleOne(id)}>
                            {show ? t('qbank.hideAnswer') : t('qbank.showAnswer')}
                          </Button>
                          <FavouriteButton questionId={id} />
                          <ReportButton questionId={id} />
                        </div>
                      )} />
                    );
                  })}
                </div>
              )}
              <Pagination page={list.page} pages={list.pages} onPage={setPage} />
            </div>
          )}
      </div>
    </LoginGate>
  );
}

// --- History ---------------------------------------------------------------------

export function HistoryPage() {
  const { t, navigate } = useApp();
  const [toasts, push] = useToasts();
  const [endingInfo, setEndingInfo] = useState<ActiveAttemptInfo | null>(null);
  const [ending, setEnding] = useState<'submit' | 'abandon' | null>(null);
  const [page, setPage] = useState(1);
  const [mode, setMode] = useState('all');
  const [query, setQuery] = useState('');
  const { data, error, loading, reload } =
    useFetch<unknown>(`/exams/history?page=${page}&per_page=20`);
  const list = unwrapList(data);
  const filtered = list.items.filter((r) => {
    if (mode !== 'all' && str(r.mode) !== mode) return false;
    if (!query.trim()) return true;
    const hay = `${str(r.mode)} ${str(r.status)} ${str(r.title_en)} ${str(r.title_bn)} ${str(r.score)} ${str(r.id)}`.toLowerCase();
    return hay.includes(query.trim().toLowerCase());
  });
  const trend = [...list.items].reverse()
    .filter((r) => str(r.status) === 'graded' && num(r.max_score) > 0)
    .map((r) => Math.round((num(r.score) / num(r.max_score)) * 100));
  async function endFromHistory(kind: 'submit' | 'abandon') {
    if (!endingInfo || ending) return;
    setEnding(kind);
    try {
      await endActiveAttempt(endingInfo, kind);
      setEndingInfo(null);
      push(t(kind === 'submit' ? 'setup.endedSubmitted' : 'exam.abandoned'));
      reload();
    } catch (e) {
      setEndingInfo(null);
      push(errText(t, e), 'danger');
      reload();
    } finally { setEnding(null); }
  }
  return (
    <LoginGate>
      <div className="page">
        <ToastStack items={toasts} />
        {endingInfo && (
          <ActiveAttemptModal info={endingInfo} context="history" ending={ending}
            onClose={() => setEndingInfo(null)}
            onResume={() => { setEndingInfo(null); navigate(`/exam/${endingInfo.id}`); }}
            onEnd={(kind) => void endFromHistory(kind)} />
        )}
        <PageHeader titleKey="stu.head.history" bodyKey="hist.body"
          actions={trend.length >= 2 ? (
            <span className="u-stack-2">
              <Sparkline values={trend} ariaLabel={t('hist.trend')} width={160} height={44} />
              <span className="u-meta">{t('hist.trend')}</span>
            </span>
          ) : undefined} />
        <div className="ds-toolbar">
          <SegmentedControl ariaLabel={t('admin.mode')} value={mode} onChange={setMode}
            options={[
              { value: 'all', label: t('hist.filterAll') },
              { value: 'practice', label: t('status.practice'), icon: 'bookOpen' },
              { value: 'adhoc', label: t('status.adhoc'), icon: 'clipboard' },
              { value: 'scheduled', label: t('status.scheduled'), icon: 'calendar' },
              { value: 'model_test', label: t('status.model_test'), icon: 'trophy' },
            ]} />
          <label className="ds-search">
            <Icon name="search" size={18} />
            <span className="visually-hidden">{t('hist.search')}</span>
            <input className="input" value={query} placeholder={t('hist.search')}
              onChange={(e) => setQuery(e.target.value)} />
          </label>
        </div>
        <ListState loading={loading} error={error} empty={list.items.length === 0}
          onRetry={reload} skeleton="table" emptyState={(<EmptyState icon="history" titleKey="stu.head.history" bodyKey="hist.emptyBody"
            action={(
              <Button icon="play" onClick={() => navigate('/exam/setup')}>{t('stu.startExam')}</Button>
            )} />)}>
          {filtered.length === 0
            ? <p className="muted" role="status">{t('hist.noMatch')}</p>
            : (
              <div className="ds-panel stagger"><div className="ds-list">
                {filtered.map((r) => (
                  <AttemptRow key={str(r.id)} attempt={r}
                    onEnd={(a) => setEndingInfo(activeAttemptFromRecord(a))} />
                ))}
              </div></div>
            )}
          <Pagination page={list.page} pages={list.pages} onPage={setPage} />
        </ListState>
      </div>
    </LoginGate>
  );
}

// --- Favourites --------------------------------------------------------------------

export function FavouritesPage() {
  const { t, locale, navigate } = useApp();
  const [toasts, push] = useToasts();
  const reveal = useAnswerReveal();
  const [notes, setNotes] = useState<Record<string, string>>({});
  const [query, setQuery] = useState('');
  const [difficulty, setDifficulty] = useState('');
  const [page, setPage] = useState(1);
  const { data, error, loading, reload } =
    useFetch<unknown>(`/favourites?page=${page}&per_page=20`);
  const list = unwrapList(data);
  const filtered = list.items.filter((fav) => {
    const q = (fav.question as Rec | undefined) ?? fav;
    if (difficulty && str(q.difficulty) !== difficulty) return false;
    if (!query.trim()) return true;
    return localized(q, 'body', locale).toLowerCase().includes(query.trim().toLowerCase())
      || str(fav.note).toLowerCase().includes(query.trim().toLowerCase());
  });
  return (
    <LoginGate>
      <div className="page">
        <ToastStack items={toasts} />
        <PageHeader titleKey="stu.head.favourites"
          actions={(
            <Button icon="play" disabled={list.total === 0}
              onClick={() => navigate('/exam/setup?only_favourites=1')}>
              {t('fav.practice')}
            </Button>
          )} />
        <p className="muted u-small u-mb-4">{t('fav.count', { count: fmt(locale, list.total) })}</p>
        <div className="ds-toolbar">
          <label className="ds-search">
            <Icon name="search" size={18} />
            <span className="visually-hidden">{t('fav.search')}</span>
            <input className="input" value={query} placeholder={t('fav.search')}
              onChange={(e) => setQuery(e.target.value)} />
          </label>
          <Field labelKey="setup.difficulty">
            <select value={difficulty} onChange={(e) => setDifficulty(e.target.value)}>
              <option value="">{t('stu.allDifficulties')}</option>
              <option value="easy">{t('setup.difficulty.easy')}</option>
              <option value="medium">{t('setup.difficulty.medium')}</option>
              <option value="hard">{t('setup.difficulty.hard')}</option>
            </select>
          </Field>
          <Button variant="secondary" icon={reveal.revealAll ? 'eyeOff' : 'eye'}
            aria-pressed={reveal.revealAll} loading={reveal.busy}
            onClick={async () => {
              const ok = await reveal.toggleAll(
                filtered.map((f) => str(f.question_id ?? (f.question as Rec | undefined)?.id ?? f.id)));
              if (!ok && !reveal.revealAll) push(t('qbank.answerUnavailable'), 'warning');
            }}>
            {reveal.revealAll ? t('qbank.hideAll') : t('qbank.showAll')}
          </Button>
        </div>
        <ListState loading={loading} error={error} empty={list.items.length === 0}
          onRetry={reload} skeleton="cards" emptyState={(<EmptyState icon="heart" titleKey="stu.head.favourites" bodyKey="fav.emptyBody"
            action={(
              <Button icon="play" onClick={() => navigate('/exam/setup')}>{t('stu.startExam')}</Button>
            )} />)}>
          {filtered.length === 0
            ? <p className="muted" role="status">{t('hist.noMatch')}</p>
            : (
              <div className="grid stagger">
                {filtered.map((fav) => {
                  const q = (fav.question as Rec | undefined) ?? fav;
                  const qid = str(fav.question_id ?? q.id);
                  return (
                    <QuestionCard key={str(fav.id ?? qid)} q={reveal.withAnswer(q)} reveal={reveal.isRevealed(qid)} footer={(
                      <>
                        <Field labelKey="favourites.note">
                          <input value={notes[qid] ?? str(fav.note)}
                            placeholder={t('favourites.notePlaceholder')} maxLength={1000}
                            onChange={(e) => setNotes({ ...notes, [qid]: e.target.value })} />
                        </Field>
                        <div className="exam-actions">
                          <Button variant="secondary" size="sm"
                            icon={reveal.isRevealed(qid) ? 'eyeOff' : 'eye'}
                            aria-pressed={reveal.isRevealed(qid)}
                            onClick={async () => {
                              const ok = await reveal.toggleOne(qid);
                              if (!ok) push(t('qbank.answerUnavailable'), 'warning');
                            }}>
                            {reveal.isRevealed(qid) ? t('qbank.hideAnswer') : t('qbank.showAnswer')}
                          </Button>
                          <Button variant="secondary" size="sm" icon="check" onClick={async () => {
                            try {
                              await api('/favourites', {
                                method: 'POST',
                                body: { question_id: num(qid), note: notes[qid] ?? str(fav.note) },
                              });
                              push(t('fav.noteSaved')); reload();
                            } catch (e) { push(errText(t, e), 'danger'); }
                          }}>{t('common.save')}</Button>
                          <FavouriteButton questionId={qid} initial
                            onChange={(isFav) => { if (!isFav) { push(t('fav.removed')); reload(); } }} />
                          <ReportButton questionId={qid} />
                        </div>
                      </>
                    )} />
                  );
                })}
              </div>
            )}
          <Pagination page={list.page} pages={list.pages} onPage={setPage} />
        </ListState>
      </div>
    </LoginGate>
  );
}

// --- Analytics -----------------------------------------------------------------------

export function AnalyticsPage() {
  const { t, locale, navigate } = useApp();
  const [windowDays, setWindowDays] = useState('14');
  const { data, error, loading, reload } = useFetch<Rec>('/analytics/summary');
  const stats = data ? unwrapRecord(data, 'analytics', 'data') : {};
  const bySubject: Rec[] = Array.isArray(stats.by_subject) ? stats.by_subject as Rec[] : [];
  const daily14: Rec[] = Array.isArray(stats.daily_last_14_days)
    ? stats.daily_last_14_days as Rec[] : [];
  // Exams older than 14 days still chart: fall back to the most
  // recent graded days the API returns alongside the 14-day window.
  const dailyRecent: Rec[] = Array.isArray(stats.daily_recent)
    ? stats.daily_recent as Rec[] : [];
  const daily = daily14.length >= 2 ? daily14 : dailyRecent;
  const empty = !loading && !error && num(stats.total_attempts) === 0;
  const accuracy = num(stats.accuracy_percent);
  const sorted = [...bySubject].sort((x, y) => num(x.accuracy_percent) - num(y.accuracy_percent));
  const weakest = sorted.slice(0, 3);
  const strongest = [...sorted].reverse().slice(0, 3);
  const points = daily.slice(-num(windowDays)).map((r) => ({
    label: new Intl.DateTimeFormat(locale === 'bn' ? 'bn-BD' : 'en-GB',
      { day: 'numeric', month: 'short' }).format(new Date(str(r.day))),
    value: num(r.avg_score_percent),
  }));
  const subjectRows = (rows: Rec[]) => rows.map((s) => ({
    label: localized(s, 'name', locale) || str(s.subject_id),
    value: num(s.accuracy_percent),
    hint: `${t('analytics.answeredCount', { count: fmt(locale, num(s.answered_total ?? s.answered)) })}${s.skipped_total !== undefined ? ` · ${t('result.skipped')}: ${fmt(locale, num(s.skipped_total))}` : ''}`,
  }));
  return (
    <LoginGate>
      <div className="page">
        <PageHeader titleKey="stu.head.analytics" bodyKey="analytics.body" />
        <ListState loading={loading} error={error} empty={empty} onRetry={reload} skeleton="table" emptyState={(<EmptyState icon="chart" titleKey="stu.head.analytics" bodyKey="analytics.emptyBody"
            action={(
              <Button icon="play" onClick={() => navigate('/exam/setup')}>{t('stu.startExam')}</Button>
            )} />)}>
          <div className="stagger u-stack-6">
            <section className="ds-panel grid cols-2 cols-2-wide">
              <div className="u-row u-justify-center">
                <ProgressRing value={accuracy} label={`${fmt(locale, Math.round(accuracy))}%`}
                  sublabel={t('dash.statAccuracy')}
                  ariaLabel={t('analytics.masteryRing', { value: fmt(locale, Math.round(accuracy)) })}
                  tone={accuracy >= 70 ? 'success' : accuracy >= 40 ? 'warning' : 'danger'} />
              </div>
              <div className="stat-grid">
                {([
                  ['analytics.gradedAttempts', fmt(locale, num(stats.graded_attempts)), null],
                  ['analytics.averageScore', `${fmt(locale, Math.round(num(stats.avg_score_percent)))}%`, null],
                  ['analytics.streakDays', fmt(locale, num(stats.streak_days)), t('analytics.streakHint')],
                  ['analytics.correctTotal', fmt(locale, num(stats.correct_total)), null],
                  ['analytics.wrongTotal', fmt(locale, num(stats.wrong_total)), null],
                  ['analytics.skippedTotal', fmt(locale, num(stats.skipped_total)), null],
                ] as const).map(([labelKey, value, hint]) => (
                  <div key={labelKey} className="u-min-w-0">
                    <p className="ds-stat-label">{t(labelKey)}</p>
                    <p className="ds-stat-value">{value}</p>
                    {hint && <p className="ds-stat-hint">{hint}</p>}
                  </div>
                ))}
              </div>
            </section>
            <section className="ds-panel">
              <div className="ds-panel-head">
                <h2 className="ds-panel-title">{t('analytics.daily')}</h2>
                <SegmentedControl ariaLabel={t('analytics.daily')} value={windowDays}
                  onChange={setWindowDays}
                  options={[
                    { value: '7', label: t('analytics.window7') },
                    { value: '14', label: t('analytics.window14') },
                  ]} />
              </div>
              {points.length >= 1
                ? <LineChart points={points} ariaLabel={t('analytics.dailyChart')} height={190} />
                : <p className="muted u-small">{t('dash.weeklyEmpty')}</p>}
            </section>
            {bySubject.length > 0 && (
              <>
                <section className="ds-panel">
                  <h2 className="ds-panel-title u-mb-4">{t('analytics.subjectAccuracy')}</h2>
                  <BarChart ariaLabel={t('analytics.subjectAccuracy')} rows={subjectRows(sorted)} />
                </section>
                <div className="grid cols-2 cols-2-wide">
                  <section className="ds-panel">
                    <h2 className="ds-panel-title u-row u-mb-4">
                      <Icon name="alert" size={18} />{t('analytics.weakest')}
                    </h2>
                    <BarChart ariaLabel={t('analytics.weakest')} rows={subjectRows(weakest)} />
                    <div className="exam-actions">
                      <Button variant="secondary" size="sm" icon="zap"
                        onClick={() => navigate('/wrong-questions')}>{t('dash.quickWrong')}</Button>
                    </div>
                  </section>
                  <section className="ds-panel">
                    <h2 className="ds-panel-title u-row u-mb-4">
                      <Icon name="award" size={18} />{t('analytics.strongest')}
                    </h2>
                    <BarChart ariaLabel={t('analytics.strongest')} rows={subjectRows(strongest)} />
                  </section>
                </div>
              </>
            )}
          </div>
        </ListState>
      </div>
    </LoginGate>
  );
}

// --- Notifications ---------------------------------------------------------------------

// --- Question bank (entitled browse; payload carries no correct answers) ---
export function QuestionBankPage() {
  const { t, navigate } = useApp();
  const [toasts, push] = useToasts();
  const reveal = useAnswerReveal();
  const [query, setQuery] = useState('');
  const [debounced, setDebounced] = useState('');
  const [difficulty, setDifficulty] = useState('');
  const [type, setType] = useState('');
  const [page, setPage] = useState(1);
  useEffect(() => {
    const id = window.setTimeout(() => { setDebounced(query.trim()); setPage(1); }, 350);
    return () => window.clearTimeout(id);
  }, [query]);
  const params = new URLSearchParams({ page: String(page), per_page: '20' });
  if (debounced) params.set('q', debounced);
  if (difficulty) params.set('difficulty', difficulty);
  if (type) params.set('type', type);
  const { data, error, loading, reload } = useFetch<unknown>(`/question-bank?${params}`);
  const list = unwrapList(data);
  const favourites = useSoftFetch('/favourites?per_page=50');
  const favouriteIds = new Set(
    (favourites.data ? unwrapList(favourites.data).items : [])
      .map((f) => str(f.question_id)));
  return (
    <LoginGate>
      <div className="page">
        <ToastStack items={toasts} />
        <PageHeader titleKey="stu.head.qbank" bodyKey="qbank.body"
          actions={(
            <Button icon="play" onClick={() => navigate('/exam/setup')}>
              {t('stu.startExam')}
            </Button>
          )} />
        <p className="muted u-small u-mb-4">{t('qbank.lockedHint')}</p>
        <div className="ds-toolbar">
          <label className="ds-search">
            <Icon name="search" size={18} />
            <span className="visually-hidden">{t('qbank.search')}</span>
            <input className="input" type="search" value={query}
              placeholder={t('qbank.search')} maxLength={120}
              onChange={(e) => setQuery(e.target.value)} />
          </label>
          <Field labelKey="qbank.difficulty">
            <select value={difficulty}
              onChange={(e) => { setDifficulty(e.target.value); setPage(1); }}>
              <option value="">{t('stu.allDifficulties')}</option>
              <option value="easy">{t('setup.difficulty.easy')}</option>
              <option value="medium">{t('setup.difficulty.medium')}</option>
              <option value="hard">{t('setup.difficulty.hard')}</option>
            </select>
          </Field>
          <Field labelKey="qbank.type">
            <select value={type} onChange={(e) => { setType(e.target.value); setPage(1); }}>
              <option value="">{t('common.all')}</option>
              <option value="single_choice">{t('status.single_choice')}</option>
              <option value="multiple_choice">{t('status.multiple_choice')}</option>
              <option value="true_false">{t('status.true_false')}</option>
              <option value="numeric">{t('status.numeric')}</option>
            </select>
          </Field>
          <Button variant="secondary" icon={reveal.revealAll ? 'eyeOff' : 'eye'}
            aria-pressed={reveal.revealAll} loading={reveal.busy}
            onClick={async () => {
              const ok = await reveal.toggleAll(list.items.map((q) => str(q.id)));
              if (!ok && !reveal.revealAll) push(t('qbank.answerUnavailable'), 'warning');
            }}>
            {reveal.revealAll ? t('qbank.hideAll') : t('qbank.showAll')}
          </Button>
        </div>
        <ListState loading={loading} error={error} empty={list.items.length === 0}
          onRetry={reload} skeleton="cards" emptyState={(<EmptyState icon="bookOpen" titleKey="qbank.emptyTitle" bodyKey="qbank.emptyBody"
            action={(
              <Button icon="crown" onClick={() => navigate('/plans')}>{t('nav.plans')}</Button>
            )} />)}>
          <div className="grid cols-2 cols-2-wide stagger">
            {list.items.map((q) => (
              <QuestionCard key={str(q.id)} q={reveal.withAnswer(q)}
                reveal={reveal.isRevealed(str(q.id))} footer={(
                <div className="exam-actions">
                  <Button variant="secondary" size="sm"
                    icon={reveal.isRevealed(str(q.id)) ? 'eyeOff' : 'eye'}
                    aria-pressed={reveal.isRevealed(str(q.id))}
                    onClick={async () => {
                      const ok = await reveal.toggleOne(str(q.id));
                      if (!ok) push(t('qbank.answerUnavailable'), 'warning');
                    }}>
                    {reveal.isRevealed(str(q.id)) ? t('qbank.hideAnswer') : t('qbank.showAnswer')}
                  </Button>
                  <FavouriteButton questionId={str(q.id)}
                    initial={favouriteIds.has(str(q.id))} />
                  <ReportButton questionId={str(q.id)} />
                  {!!str(q.access_scope) && <StatusBadge value={q.access_scope} />}
                </div>
              )} />
            ))}
          </div>
          <Pagination page={list.page} pages={list.pages} onPage={setPage} />
        </ListState>
      </div>
    </LoginGate>
  );
}
