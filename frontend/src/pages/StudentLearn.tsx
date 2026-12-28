// Student learn routes: dashboard, scheduled, wrong-questions, history,
// favourites, analytics (lazy chunk, perf P0-1).
// Defensive by design: slice-D endpoints (/dashboard, /wrong-questions,
// /security/overview, /policies/status, targeted /announcements) are used
// when present and degrade to honest composed/pending states when not —
// never fake data. All UI text via i18n keys (bn + en).
import { useEffect, useState } from 'react';
import { useApp } from '../context/AppContext';
import {
  Badge, Button, EmptyState, Field, ListState, Modal,
  PageHeader, Pagination, Reveal, SegmentedControl,
  Skeleton, StatCard, StatusBadge, ToastStack, useFetch, useToasts,
} from '../components/ui';
import { BarChart, LineChart, ProgressRing, Sparkline } from '../components/charts';
import { Icon } from '../components/icons';
import { api, ApiError } from '../lib/api';
import {
  formatDate, localized, num, str, unwrapList,
  unwrapRecord,
} from '../lib/adapters';
import type { Rec } from '../lib/adapters';

// --- shared helpers ----------------------------------------------------------
import {
  AttemptRow, FavouriteButton, LeaderboardTable, LoginGate, PolicyPrompt,
  QuestionCard, ReportButton, dismissAnnouncement, errText, fmt,
  greetingKey, readDismissed, useSoftFetch,
} from './student-shared';

export function DashboardPage() {
  const { t, locale, me, navigate } = useApp();
  const dash = useSoftFetch('/dashboard');
  const analytics = useSoftFetch('/analytics/summary');
  const subs = useSoftFetch('/subscriptions');
  const tree = useSoftFetch('/catalog/tree');
  const available = useSoftFetch('/exams/available?per_page=20');
  const announce = useSoftFetch('/announcements?per_page=5');
  const announceFallback = useSoftFetch(
    announce.failed ? '/catalog/announcements?per_page=5' : null);
  const [dismissed, setDismissed] = useState<Set<string>>(readDismissed);
  const [modalSeen, setModalSeen] = useState(false);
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

  const announceSource = announce.failed ? announceFallback : announce;
  const announcements: Rec[] = announceSource.data
    ? unwrapList(announceSource.data).items : [];
  const dashAnnounce = (d.announcement ?? null) as Rec | null;
  const visibleAnnounce = announcements.filter((x) => !dismissed.has(str(x.id)));
  const banner = visibleAnnounce[0] ?? (dashAnnounce && !dismissed.has(str(dashAnnounce.id)) ? dashAnnounce : null);
  const modalAnnounce = visibleAnnounce.find((x) => str(x.display_type) === 'modal');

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
        <PolicyPrompt />
        {banner && str(banner.display_type) !== 'modal' && (
          <section className="announce-banner" role="status">
            <Icon name="megaphone" size={20} />
            <div style={{ flex: 1 }}>
              <strong>{localized(banner, 'title', locale)}</strong>
              <p style={{ margin: '2px 0 0' }}>{localized(banner, 'body', locale)}</p>
            </div>
            <button type="button" className="icon-btn" aria-label={t('dash.dismiss')}
              onClick={() => { dismissAnnouncement(str(banner.id)); setDismissed(readDismissed()); }}>
              <Icon name="x" size={18} />
            </button>
          </section>
        )}
        {modalAnnounce && !modalSeen && (
          <Modal open onClose={() => setModalSeen(true)} titleKey="dash.announceTitle">
            <h3 style={{ marginTop: 0 }}>{localized(modalAnnounce, 'title', locale)}</h3>
            <p>{localized(modalAnnounce, 'body', locale)}</p>
            <div className="exam-actions">
              <Button onClick={() => {
                dismissAnnouncement(str(modalAnnounce.id));
                setDismissed(readDismissed()); setModalSeen(true);
              }}>{t('dash.dismiss')}</Button>
            </div>
          </Modal>
        )}
        {loading ? <Skeleton rows={4} variant="cards" /> : (
          <div className="stagger" style={{ display: 'grid', gap: 20 }}>
            {running && (
              <section className="card" style={{ borderColor: 'var(--accent)' }}>
                <h2 style={{ marginTop: 0, display: 'flex', gap: 8, alignItems: 'center' }}>
                  <Icon name="timer" size={22} />{t('dash.continueTitle')}
                </h2>
                <p className="muted">{t('dash.continueBody')}</p>
                <Button icon="play" onClick={() => navigate(`/exam/${str(running.id)}`)}>
                  {t('dash.continueCta')}
                </Button>
              </section>
            )}
            <section className="card" style={{ display: 'flex', gap: 20, flexWrap: 'wrap', alignItems: 'center' }}>
              <ProgressRing value={accuracy} label={`${fmt(locale, Math.round(accuracy))}%`}
                sublabel={t('dash.statAccuracy')}
                ariaLabel={t('dash.accuracyRing', { value: fmt(locale, Math.round(accuracy)) })}
                tone={accuracy >= 70 ? 'success' : accuracy >= 40 ? 'warning' : 'danger'} />
              <div style={{ flex: '1 1 260px' }}>
                <h2 style={{ marginTop: 0 }}>{t('dash.nextStepTitle')}</h2>
                <p className="muted">{nextStep.text}</p>
                <div className="exam-actions">
                  <Button icon="arrowRight" onClick={() => navigate(nextStep.to)}>{nextStep.cta}</Button>
                  <Button variant="secondary" icon="target" onClick={() => navigate('/exam/setup')}>
                    {t('nav.freeExam')}
                  </Button>
                </div>
              </div>
              <div style={{ display: 'grid', gap: 6 }}>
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
            </section>
            <div className="grid cols-4">
              <StatCard icon="clipboard" labelKey="dash.statExams" value={fmt(locale, graded)} />
              <StatCard icon="target" labelKey="dash.statAccuracy"
                value={`${fmt(locale, Math.round(accuracy))}%`} tone="success" />
              <StatCard icon="trending" labelKey="dash.statAvg"
                value={`${fmt(locale, Math.round(avg))}%`} tone="info" />
              <StatCard icon="flame" labelKey="dash.statStreak" value={fmt(locale, streak)} tone="warning" />
            </div>
            <div className="grid cols-2">
              <section className="card">
                <h2 style={{ marginTop: 0 }}>{t('dash.weeklyTitle')}</h2>
                <p className="muted">{t('dash.weeklyBody')}</p>
                {weekly.length >= 2
                  ? <LineChart points={weekly} ariaLabel={t('dash.weeklyTitle')} />
                  : <p className="muted">{t('dash.weeklyEmpty')}</p>}
              </section>
              <section className="card">
                <h2 style={{ marginTop: 0 }}>{t('dash.focusTitle')}</h2>
                <p className="muted">{t('dash.focusBody')}</p>
                {focus.length ? (
                  <BarChart ariaLabel={t('dash.focusTitle')} rows={focus.map((s) => ({
                    label: localized(s, 'name', locale) || str(s.subject_id),
                    value: num(s.accuracy_percent),
                    hint: t('analytics.answeredCount', { count: fmt(locale, num(s.answered ?? s.answered_total)) }),
                  }))} />
                ) : <p className="muted">{t('dash.focusEmpty')}</p>}
                <div className="exam-actions">
                  <Button variant="secondary" size="sm" icon="chart"
                    onClick={() => navigate('/analytics')}>{t('dash.quickAnalytics')}</Button>
                </div>
              </section>
            </div>
            <Reveal>
              <section>
                <div className="section-head">
                  <div>
                    <h2>{t('dash.recommendedTitle')}</h2>
                    <p className="muted">{t('dash.recommendedBody')}</p>
                  </div>
                  <Button variant="secondary" size="sm" onClick={() => navigate('/catalog')}>
                    {t('stu.viewAll')}
                  </Button>
                </div>
                {tree.loading ? <Skeleton rows={3} variant="cards" /> : tracks.length ? (
                  <div className="grid cols-3">
                    {tracks.slice(0, 6).map((track, i) => {
                      const levels = Array.isArray(track.levels) ? track.levels as Rec[] : [];
                      const grads = ['grad-teal', 'grad-blue', 'grad-violet', 'grad-amber', 'grad-navy'];
                      return (
                        <article className="card hover-lift" key={str(track.id)}>
                          <span className={`icon-tile ${grads[i % grads.length]}`} aria-hidden="true">
                            <Icon name="graduation" size={22} />
                          </span>
                          <h3>{localized(track, 'name', locale)}</h3>
                          <p className="muted">
                            {t('dash.levelsCount', { count: fmt(locale, levels.length) })}
                            {levels.some((l) => l.is_free === true) ? ` · ${t('dash.freeLevels')}` : ''}
                          </p>
                          <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
                            {levels.slice(0, 4).map((l) => (
                              <button key={str(l.id)} type="button" className="badge"
                                style={{ cursor: 'pointer', minHeight: 32 }}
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
            <div className="grid cols-2">
              <section className="card">
                <h2 style={{ marginTop: 0, display: 'flex', gap: 8, alignItems: 'center' }}>
                  <Icon name="trophy" size={22} />{t('dash.leaderboardTitle')}
                </h2>
                {boardExam ? (
                  <>
                    <p className="muted">
                      {t('dash.leaderboardBody', { exam: localized(boardExam, 'title', locale) })}
                    </p>
                    {board.loading ? <Skeleton rows={3} variant="table" />
                      : <LeaderboardTable rows={boardRows} />}
                  </>
                ) : <p className="muted">{t('dash.leaderboardEmpty')}</p>}
                <div className="exam-actions">
                  <Button variant="secondary" size="sm" icon="calendar"
                    onClick={() => navigate('/scheduled')}>{t('dash.quickScheduled')}</Button>
                </div>
              </section>
              <section>
                <h2 style={{ marginTop: 0 }}>{t('dash.recentTitle')}</h2>
                {recent.length ? (
                  <div style={{ display: 'grid', gap: 12 }}>
                    {recent.slice(0, 5).map((r) => <AttemptRow key={str(r.id)} attempt={r} />)}
                  </div>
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
            <section className="card">
              <h2 style={{ marginTop: 0 }}>{t('dash.quickTitle')}</h2>
              <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap' }}>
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

export function ScheduledPage() {
  const { t, locale, navigate } = useApp();
  const [toasts, push] = useToasts();
  const [board, setBoard] = useState<Rec | null>(null);
  const [starting, setStarting] = useState('');
  const { data, error, loading, reload } = useFetch<unknown>('/exams/available?per_page=50');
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
    } catch (e) { push(errText(t, e), 'danger'); } finally { setStarting(''); }
  }
  return (
    <LoginGate>
      <div className="page">
        <ToastStack items={toasts} />
        <PageHeader titleKey="scheduled.title" bodyKey="scheduled.body" />
        <ListState loading={loading} error={error} empty={exams.length === 0}
          onRetry={reload} skeleton="cards">
          <div className="grid cols-2 stagger">
            {exams.map((exam) => {
              const left = exam.attempts_remaining;
              const noLeft = left !== null && left !== undefined && num(left) <= 0;
              return (
                <article className="card hover-lift" key={str(exam.id)}>
                  <h2 style={{ marginTop: 0 }}>{localized(exam, 'title', locale)}</h2>
                  <p style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                    <StatusBadge value={exam.mode} />
                    {exam.is_open
                      ? <Badge tone="success" icon="zap">{t('scheduled.openNow')}</Badge>
                      : <Badge tone="warning" icon="clock">
                          {t('scheduled.startsIn', { date: formatDate(locale, exam.starts_at) })}
                        </Badge>}
                    {!!exam.negative_marking && (
                      <Badge tone="warning">{t('scheduled.negative')}</Badge>
                    )}
                  </p>
                  <p className="muted">
                    <Icon name="timer" size={15} /> {t('common.minutes', { count: fmt(locale, num(exam.duration_minutes)) })}
                    {' · '}{t('common.questions', { count: fmt(locale, num(exam.question_count)) })}
                    {left !== null && left !== undefined
                      && ` · ${t('scheduled.attemptsLeft', { count: fmt(locale, num(left)) })}`}
                    {str(exam.ends_at) && ` · ${t('scheduled.endsAt', { date: formatDate(locale, exam.ends_at) })}`}
                  </p>
                  <div className="exam-actions">
                    <Button icon="play" disabled={!exam.is_open || noLeft}
                      loading={starting === str(exam.id)} onClick={() => void start(exam)}>
                      {noLeft ? t('scheduled.noAttemptsLeft') : t('scheduled.start')}
                    </Button>
                    {!!exam.leaderboard_enabled && (
                      <Button variant="secondary" icon="trophy" onClick={() => setBoard(exam)}>
                        {t('scheduled.leaderboard')}
                      </Button>
                    )}
                  </div>
                </article>
              );
            })}
          </div>
        </ListState>
        {!loading && !error && exams.length === 0 && (
          <EmptyState icon="calendar" titleKey="scheduled.title" bodyKey="scheduled.emptyBody"
            action={(
              <Button icon="play" onClick={() => navigate('/exam/setup')}>
                {t('stu.practiceNow')}
              </Button>
            )} />
        )}
        {board && (
          <section className="card" aria-label={t('leaderboard.title')} style={{ marginTop: 20 }}>
            <h2 style={{ marginTop: 0 }}>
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

// --- Wrong questions + mastery --------------------------------------------------

export function WrongQuestionsPage() {
  const { t, locale, navigate } = useApp();
  const [toasts, push] = useToasts();
  const [subjectId, setSubjectId] = useState('');
  const [difficulty, setDifficulty] = useState('');
  const [page, setPage] = useState(1);
  const [revealAll, setRevealAll] = useState(false);
  const [revealed, setRevealed] = useState<Set<string>>(new Set());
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

  async function drill() {
    setDrilling(true);
    try {
      const res = await api<Rec>('/wrong-questions/drill', {
        method: 'POST',
        body: {
          count: drillCount,
          subject_id: subjectId ? num(subjectId) : undefined,
        },
      });
      navigate(`/exam/${str(unwrapRecord(res, 'attempt').id)}`);
    } catch (e) {
      // Endpoint not live yet: honest route into setup with the same intent.
      if (e instanceof ApiError && (e.status === 404 || e.status === 501)) {
        navigate('/exam/setup?only_wrong=1');
      } else push(errText(t, e), 'danger');
    } finally { setDrilling(false); }
  }

  return (
    <LoginGate>
      <div className="page">
        <ToastStack items={toasts} />
        <PageHeader titleKey="wrong.title" bodyKey="wrong.body" />
        {wrong.loading ? <Skeleton rows={4} variant="cards" />
          : wrong.failed ? (
            <EmptyState icon="rotateCcw" titleKey="wrong.pendingTitle" bodyKey="wrong.pendingBody"
              action={(
                <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap', justifyContent: 'center' }}>
                  <Button icon="play" onClick={() => navigate('/exam/setup?only_wrong=1')}>
                    {t('wrong.drill')}
                  </Button>
                  <Button variant="secondary" icon="refresh" onClick={wrong.reload}>
                    {t('common.retry')}
                  </Button>
                </div>
              )} />
          ) : (
            <div style={{ display: 'grid', gap: 20 }}>
              <section className="card" style={{ display: 'flex', gap: 20, flexWrap: 'wrap', alignItems: 'center' }}>
                <ProgressRing value={masteryPct} label={`${fmt(locale, masteryPct)}%`}
                  sublabel={t('wrong.masteryTitle')}
                  ariaLabel={`${t('wrong.masteryTitle')}: ${fmt(locale, masteryPct)}%`}
                  tone="success" />
                <div style={{ flex: '1 1 240px' }}>
                  <h2 style={{ marginTop: 0 }}>{t('wrong.masteryTitle')}</h2>
                  <p style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                    <Badge tone="success" icon="checkCircle">
                      {t('wrong.mastered', { count: fmt(locale, mastered) })}
                    </Badge>
                    <Badge tone="warning" icon="rotateCcw">
                      {t('wrong.stillWrong', { count: fmt(locale, num(mastery.wrong_count)) })}
                    </Badge>
                    <Badge>{t('wrong.everWrong', { count: fmt(locale, everWrong) })}</Badge>
                  </p>
                  <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap', alignItems: 'end' }}>
                    <Field labelKey="wrong.drillCount">
                      <select value={drillCount} onChange={(e) => setDrillCount(num(e.target.value))}>
                        {[5, 10, 20, 30, 50].map((n) => (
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
                {bySubject.length > 0 && (
                  <div style={{ flex: '1 1 280px' }}>
                    <h3 style={{ marginTop: 0 }}>{t('wrong.bySubject')}</h3>
                    <BarChart ariaLabel={t('wrong.bySubject')} rows={bySubject.slice(0, 6).map((s) => ({
                      label: localized(s, 'name', locale) || str(s.subject_id),
                      value: num(s.accuracy_percent),
                    }))} />
                  </div>
                )}
              </section>
              <div style={{ display: 'flex', gap: 12, flexWrap: 'wrap', alignItems: 'end' }}>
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
                <Button variant="secondary" icon={revealAll ? 'eyeOff' : 'eye'}
                  aria-pressed={revealAll} onClick={() => setRevealAll(!revealAll)}>
                  {revealAll ? t('wrong.hide') : t('wrong.reveal')}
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
                    const show = revealAll || revealed.has(id);
                    return (
                      <QuestionCard key={id} q={q} reveal={show} footer={(
                        <div className="exam-actions">
                          <Button variant="secondary" size="sm" icon={show ? 'eyeOff' : 'eye'}
                            onClick={() => setRevealed((cur) => {
                              const next = new Set(cur);
                              if (next.has(id)) next.delete(id); else next.add(id);
                              return next;
                            })}>
                            {show ? t('wrong.hide') : t('wrong.reveal')}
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
  const [page, setPage] = useState(1);
  const [mode, setMode] = useState('all');
  const [query, setQuery] = useState('');
  const { data, error, loading, reload } =
    useFetch<unknown>(`/exams/history?page=${page}&per_page=20`);
  const list = unwrapList(data);
  const filtered = list.items.filter((r) => {
    if (mode !== 'all' && str(r.mode) !== mode) return false;
    if (!query.trim()) return true;
    const hay = `${str(r.mode)} ${str(r.score)} ${str(r.id)}`.toLowerCase();
    return hay.includes(query.trim().toLowerCase());
  });
  const trend = [...list.items].reverse()
    .filter((r) => num(r.max_score) > 0)
    .map((r) => Math.round((num(r.score) / num(r.max_score)) * 100));
  return (
    <LoginGate>
      <div className="page">
        <PageHeader titleKey="history.title" bodyKey="hist.body"
          actions={trend.length >= 2 ? (
            <span style={{ display: 'grid', justifyItems: 'end' }}>
              <Sparkline values={trend} ariaLabel={t('hist.trend')} width={160} height={44} />
              <span className="muted">{t('hist.trend')}</span>
            </span>
          ) : undefined} />
        <div style={{ display: 'flex', gap: 12, flexWrap: 'wrap', alignItems: 'center', marginBottom: 16 }}>
          <SegmentedControl ariaLabel={t('admin.mode')} value={mode} onChange={setMode}
            options={[
              { value: 'all', label: t('hist.filterAll') },
              { value: 'practice', label: t('status.practice'), icon: 'bookOpen' },
              { value: 'adhoc', label: t('status.adhoc'), icon: 'clipboard' },
              { value: 'scheduled', label: t('status.scheduled'), icon: 'calendar' },
              { value: 'model_test', label: t('status.model_test'), icon: 'trophy' },
            ]} />
          <label className="search-box" style={{ flex: '1 1 200px' }}>
            <Icon name="search" size={18} />
            <span className="visually-hidden">{t('hist.search')}</span>
            <input className="input" value={query} placeholder={t('hist.search')}
              onChange={(e) => setQuery(e.target.value)} />
          </label>
        </div>
        <ListState loading={loading} error={error} empty={list.items.length === 0}
          onRetry={reload} skeleton="table">
          {filtered.length === 0
            ? <p className="muted" role="status">{t('hist.noMatch')}</p>
            : (
              <div className="grid stagger">
                {filtered.map((r) => <AttemptRow key={str(r.id)} attempt={r} />)}
              </div>
            )}
          <Pagination page={list.page} pages={list.pages} onPage={setPage} />
        </ListState>
        {!loading && !error && list.items.length === 0 && (
          <EmptyState icon="history" titleKey="history.title" bodyKey="hist.emptyBody"
            action={(
              <Button icon="play" onClick={() => navigate('/exam/setup')}>{t('stu.startExam')}</Button>
            )} />
        )}
      </div>
    </LoginGate>
  );
}

// --- Favourites --------------------------------------------------------------------

export function FavouritesPage() {
  const { t, locale, navigate } = useApp();
  const [toasts, push] = useToasts();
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
        <PageHeader titleKey="favourites.title"
          actions={(
            <Button icon="play" disabled={list.total === 0}
              onClick={() => navigate('/exam/setup?only_favourites=1')}>
              {t('fav.practice')}
            </Button>
          )} />
        <p className="muted">{t('fav.count', { count: fmt(locale, list.total) })}</p>
        <div style={{ display: 'flex', gap: 12, flexWrap: 'wrap', alignItems: 'end', marginBottom: 16 }}>
          <label className="search-box" style={{ flex: '1 1 220px' }}>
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
        </div>
        <ListState loading={loading} error={error} empty={list.items.length === 0}
          onRetry={reload} skeleton="cards">
          {filtered.length === 0
            ? <p className="muted" role="status">{t('hist.noMatch')}</p>
            : (
              <div className="grid stagger">
                {filtered.map((fav) => {
                  const q = (fav.question as Rec | undefined) ?? fav;
                  const qid = str(fav.question_id ?? q.id);
                  return (
                    <QuestionCard key={str(fav.id ?? qid)} q={q} footer={(
                      <>
                        <Field labelKey="favourites.note">
                          <input value={notes[qid] ?? str(fav.note)}
                            placeholder={t('favourites.notePlaceholder')} maxLength={1000}
                            onChange={(e) => setNotes({ ...notes, [qid]: e.target.value })} />
                        </Field>
                        <div className="exam-actions">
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
        {!loading && !error && list.items.length === 0 && (
          <EmptyState icon="heart" titleKey="favourites.title" bodyKey="fav.emptyBody"
            action={(
              <Button icon="play" onClick={() => navigate('/exam/setup')}>{t('stu.startExam')}</Button>
            )} />
        )}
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
  const daily: Rec[] = Array.isArray(stats.daily_last_14_days)
    ? stats.daily_last_14_days as Rec[] : [];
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
    hint: t('analytics.answeredCount', { count: fmt(locale, num(s.answered_total ?? s.answered)) }),
  }));
  return (
    <LoginGate>
      <div className="page">
        <PageHeader titleKey="analytics.title" bodyKey="analytics.body" />
        <ListState loading={loading} error={error} empty={empty} onRetry={reload} skeleton="cards">
          <div className="stagger" style={{ display: 'grid', gap: 20 }}>
            <section className="card" style={{ display: 'flex', gap: 20, flexWrap: 'wrap', alignItems: 'center' }}>
              <ProgressRing value={accuracy} label={`${fmt(locale, Math.round(accuracy))}%`}
                sublabel={t('dash.statAccuracy')}
                ariaLabel={t('analytics.masteryRing', { value: fmt(locale, Math.round(accuracy)) })}
                tone={accuracy >= 70 ? 'success' : accuracy >= 40 ? 'warning' : 'danger'} />
              <div className="grid cols-3" style={{ flex: '1 1 420px' }}>
                <StatCard icon="clipboard" labelKey="analytics.gradedAttempts"
                  value={fmt(locale, num(stats.graded_attempts))} />
                <StatCard icon="trending" labelKey="analytics.averageScore"
                  value={`${fmt(locale, Math.round(num(stats.avg_score_percent)))}%`} tone="info" />
                <StatCard icon="flame" labelKey="analytics.streakDays"
                  value={fmt(locale, num(stats.streak_days))} tone="warning"
                  hint={t('analytics.streakHint')} />
                <StatCard icon="checkCircle" labelKey="analytics.correctTotal"
                  value={fmt(locale, num(stats.correct_total))} tone="success" />
                <StatCard icon="x" labelKey="analytics.wrongTotal"
                  value={fmt(locale, num(stats.wrong_total))} tone="danger" />
                <StatCard icon="eyeOff" labelKey="analytics.skippedTotal"
                  value={fmt(locale, num(stats.skipped_total))} />
              </div>
            </section>
            <section className="card">
              <div style={{ display: 'flex', justifyContent: 'space-between', gap: 12, flexWrap: 'wrap' }}>
                <h2 style={{ marginTop: 0 }}>{t('analytics.daily')}</h2>
                <SegmentedControl ariaLabel={t('analytics.daily')} value={windowDays}
                  onChange={setWindowDays}
                  options={[
                    { value: '7', label: t('analytics.window7') },
                    { value: '14', label: t('analytics.window14') },
                  ]} />
              </div>
              {points.length >= 2
                ? <LineChart points={points} ariaLabel={t('analytics.dailyChart')} height={190} />
                : <p className="muted">{t('dash.weeklyEmpty')}</p>}
            </section>
            {bySubject.length > 0 && (
              <>
                <section className="card">
                  <h2 style={{ marginTop: 0 }}>{t('analytics.subjectAccuracy')}</h2>
                  <BarChart ariaLabel={t('analytics.subjectAccuracy')} rows={subjectRows(sorted)} />
                </section>
                <div className="grid cols-2">
                  <section className="card">
                    <h2 style={{ marginTop: 0, display: 'flex', gap: 8, alignItems: 'center' }}>
                      <Icon name="alert" size={20} />{t('analytics.weakest')}
                    </h2>
                    <BarChart ariaLabel={t('analytics.weakest')} rows={subjectRows(weakest)} />
                    <div className="exam-actions">
                      <Button variant="secondary" size="sm" icon="zap"
                        onClick={() => navigate('/wrong-questions')}>{t('dash.quickWrong')}</Button>
                    </div>
                  </section>
                  <section className="card">
                    <h2 style={{ marginTop: 0, display: 'flex', gap: 8, alignItems: 'center' }}>
                      <Icon name="award" size={20} />{t('analytics.strongest')}
                    </h2>
                    <BarChart ariaLabel={t('analytics.strongest')} rows={subjectRows(strongest)} />
                  </section>
                </div>
              </>
            )}
          </div>
        </ListState>
        {empty && (
          <EmptyState icon="chart" titleKey="analytics.title" bodyKey="analytics.emptyBody"
            action={(
              <Button icon="play" onClick={() => navigate('/exam/setup')}>{t('stu.startExam')}</Button>
            )} />
        )}
      </div>
    </LoginGate>
  );
}

// --- Notifications ---------------------------------------------------------------------

// --- Question bank (entitled browse; payload carries no correct answers) ---
export function QuestionBankPage() {
  const { t, navigate } = useApp();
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
        <PageHeader titleKey="qbank.title" bodyKey="qbank.body"
          actions={(
            <Button icon="play" onClick={() => navigate('/exam/setup')}>
              {t('stu.startExam')}
            </Button>
          )} />
        <p className="muted">{t('qbank.lockedHint')}</p>
        <div style={{ display: 'flex', gap: 12, flexWrap: 'wrap', alignItems: 'end', marginBottom: 16 }}>
          <label className="search-box" style={{ flex: '1 1 220px' }}>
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
        </div>
        <ListState loading={loading} error={error} empty={list.items.length === 0}
          onRetry={reload} skeleton="cards">
          <div className="grid stagger">
            {list.items.map((q) => (
              <QuestionCard key={str(q.id)} q={q} footer={(
                <div className="exam-actions">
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
        {!loading && !error && list.items.length === 0 && (
          <EmptyState icon="bookOpen" titleKey="qbank.emptyTitle" bodyKey="qbank.emptyBody"
            action={(
              <Button icon="crown" onClick={() => navigate('/plans')}>{t('nav.plans')}</Button>
            )} />
        )}
      </div>
    </LoginGate>
  );
}
