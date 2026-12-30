// Slice B exam setup: track/level/subject/chapter multi-select, practice vs
// exam mode cards, count/duration presets + custom + ALL, difficulty,
// negative-marking explainer, selection-rule toggles, live eligible count
// (GET /exams/eligible-count when slice D provides it), feature-flag gating
// (GET /site flags), scheduled/model list, launch presets via URL params
// (?track=&level=&subject=&chapter=&only_wrong=1&only_favourites=1).
// Extra selection fields are sent defensively: Laravel validation ignores
// unknown fields today and honours them when the backend lands them.
import { useEffect, useMemo, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { useApp } from '../context/AppContext';
import {
  Badge, Button, EmptyState, ErrorState, Field, PageHeader, SegmentedControl,
  Skeleton, StatusBadge, Switch, ToastStack, useToasts,
} from '../components/ui';
import { Icon } from '../components/icons';
import { api, ApiError } from '../lib/api';
import { formatDate, localized, num, str, unwrapList, unwrapRecord } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import { setupModeToApi } from '../lib/contract';
import type { RawAttempt } from '../lib/contract';
import { errText, fmt, LoginGate, useSoftFetch } from './student-shared';

const COUNT_PRESETS = [5, 10, 20, 25, 50, 100];
const DURATION_PRESETS = [5, 10, 20, 30, 60, 90];

export function ExamSetupPage() {
  const { t, locale, me, navigate } = useApp();
  const [toasts, push] = useToasts();
  const params = useMemo(() => new URLSearchParams(window.location.search), []);
  const tree = useSoftFetch('/catalog/tree');
  const site = useSoftFetch('/site');
  const scheduled = useSoftFetch('/exams/available?per_page=10');
  const allTracks: Rec[] = tree.data ? unwrapList(tree.data).items : [];
  // Hide tracks with zero published questions (QA: empty ICAB track
  // offered, then eligible=0). Counts ride the tree payload; when a
  // count is absent (older API) keep the track rather than hiding all.
  const hasQuestions = (x: Rec) => x.questions_count === undefined
    || x.questions_count === null || num(x.questions_count) > 0;
  const tracks = allTracks.filter(hasQuestions);

  const [trackId, setTrackId] = useState(params.get('track') ?? '');
  const [levelId, setLevelId] = useState(params.get('level') ?? '');
  const [subjectId, setSubjectId] = useState(params.get('subject') ?? '');
  const [chapterIds, setChapterIds] = useState<Set<string>>(
    () => new Set(params.get('chapter') ? [params.get('chapter') as string] : []));
  const [mode, setMode] = useState<'practice' | 'exam'>(
    params.get('only_wrong') || params.get('only_favourites') ? 'practice' : 'exam');
  const [count, setCount] = useState(20);
  const [duration, setDuration] = useState(20);
  const [durationTouched, setDurationTouched] = useState(false);
  const [difficulty, setDifficulty] = useState('any');
  const [randomize, setRandomize] = useState(true);
  const [randomizeOptions, setRandomizeOptions] = useState(true);
  const [onlyWrong, setOnlyWrong] = useState(params.get('only_wrong') === '1');
  const [onlyFavourites, setOnlyFavourites] = useState(params.get('only_favourites') === '1');
  const [excludeMastered, setExcludeMastered] = useState(false);
  const [busy, setBusy] = useState(false);
  const [activeAttemptId, setActiveAttemptId] = useState('');
  const [eligible, setEligible] = useState<number | null>(null);
  const [locked, setLocked] = useState(0);
  const [eligibleState, setEligibleState] = useState<'idle' | 'checking' | 'unknown'>('idle');
  const eligibleSeq = useRef(0);

  const track = tracks.find((x) => str(x.id) === trackId) ?? tracks[0];
  const levels: Rec[] = (Array.isArray(track?.levels) ? track.levels as Rec[] : [])
    .filter(hasQuestions);
  const level = levels.find((x) => str(x.id) === levelId) ?? levels[0];
  const subjects: Rec[] = Array.isArray(level?.subjects) ? level.subjects as Rec[] : [];
  const subject = subjects.find((x) => str(x.id) === subjectId);
  const chapters: Rec[] = subject && Array.isArray(subject.chapters)
    ? subject.chapters as Rec[]
    : subjects.flatMap((s) => (Array.isArray(s.chapters) ? s.chapters as Rec[] : []));

  const flags = (site.data ? unwrapRecord(site.data, 'site', 'data') : {}) as Rec;
  const flagMap = ((flags.flags ?? unwrapRecord(site.data ?? {}, 'flags')) ?? {}) as Rec;
  const flagOff = (...keys: string[]) => keys.some((k) => flagMap[k] === false);
  const practiceOff = flagOff('practice_mode', 'practiceModeEnabled', 'practice_mode_enabled');
  const examOff = flagOff('exam_mode', 'examModeEnabled', 'exam_mode_enabled');
  useEffect(() => {
    if (mode === 'practice' && practiceOff && !examOff) setMode('exam');
    if (mode === 'exam' && examOff && !practiceOff) setMode('practice');
  }, [mode, practiceOff, examOff]);

  // Live eligible count (debounced; honest "unknown" when endpoint absent).
  useEffect(() => {
    if (!me || !level) return;
    const seq = ++eligibleSeq.current;
    // Never carry a stale count across a cascade change: reset to
    // unknown/checking immediately, the debounced fetch refills it.
    setEligible(null); setLocked(0);
    setEligibleState('checking');
    const timer = window.setTimeout(() => {
      const qs = new URLSearchParams();
      qs.set('level_id', str(level.id));
      if (subjectId) qs.set('subject_id', subjectId);
      chapterIds.forEach((id) => qs.append('chapter_ids[]', id));
      if (difficulty !== 'any') qs.set('difficulty', difficulty);
      if (onlyWrong) qs.set('only_wrong', '1');
      if (onlyFavourites) qs.set('only_favourites', '1');
      if (excludeMastered) qs.set('exclude_mastered', '1');
      api<Rec>(`/exams/eligible-count?${qs.toString()}`)
        .then((d) => {
          if (eligibleSeq.current !== seq) return;
          const n = d.eligible_count ?? d.count ?? unwrapRecord(d, 'data').eligible_count;
          setLocked(num(d.locked_count ?? unwrapRecord(d, 'data').locked_count));
          if (n === undefined || n === null) { setEligible(null); setEligibleState('unknown'); }
          else { setEligible(num(n)); setEligibleState('idle'); }
        })
        .catch(() => {
          if (eligibleSeq.current === seq) { setEligible(null); setEligibleState('unknown'); }
        });
    }, 450);
    return () => window.clearTimeout(timer);
  }, [me, level, subjectId, chapterIds, difficulty, onlyWrong, onlyFavourites, excludeMastered]);

  const scheduledExams: Rec[] = scheduled.data ? unwrapList(scheduled.data).items : [];

  if (tree.failed) return <ErrorState error={new ApiError('x', 'error.network', 0)} onRetry={tree.reload} />;
  if (tree.loading) return <Skeleton rows={5} variant="cards" />;
  if (!tracks.length) return <EmptyState icon="layers" titleKey="setup.noQuestionsYet" bodyKey="setup.eligibleNone" />;

  function applyPreset(n: number, minutes: number) {
    setCount(n); setDuration(minutes); setDurationTouched(true);
  }

  async function onSubmit(e: FormEvent) {
    e.preventDefault();
    if (!me) { navigate('/login'); return; }
    if (!level) return;
    setBusy(true);
    try {
      const { attempt } = await api<{ attempt: RawAttempt }>('/exams/attempts', {
        method: 'POST',
        body: {
          level_id: num(level.id),
          subject_id: subjectId ? num(subjectId) : null,
          // Single chapter is honoured by today's API; multi-select rides
          // chapter_ids for slice D (ignored harmlessly until then).
          chapter_id: chapterIds.size === 1 ? num([...chapterIds][0]) : null,
          chapter_ids: [...chapterIds].map(num),
          mode: setupModeToApi(mode),
          question_count: Math.max(1, Math.min(200, count)),
          duration_minutes: Math.max(1, Math.min(600, duration)),
          difficulty: difficulty === 'any' ? null : difficulty,
          randomize_questions: randomize,
          randomize_options: randomizeOptions,
          only_wrong: onlyWrong,
          only_favourites: onlyFavourites,
          exclude_mastered: excludeMastered,
        },
      });
      navigate(`/exam/${attempt.id}`);
    } catch (err) {
      if (err instanceof ApiError && err.code === 'active_attempt_exists') {
        let last = '';
        try { last = localStorage.getItem('ph-last-attempt') ?? ''; } catch { /* ignore */ }
        setActiveAttemptId(last || 'dashboard');
        push(t('setup.activeAttempt'), 'warning');
      } else push(errText(t, err), 'danger');
    } finally { setBusy(false); }
  }

  const toggleRow = (label: string, checked: boolean, set: (v: boolean) => void) => (
    <div className="ds-list-row">
      <span className="u-grow">{label}</span>
      <Switch checked={checked} label={label} onChange={set} />
    </div>
  );

  const chip = (on: boolean) => (on ? 'primary' : 'secondary') as 'primary' | 'secondary';

  return (
    <LoginGate>
      <div className="page">
        <ToastStack items={toasts} />
        <PageHeader titleKey="setup.title" bodyKey="setup.body" />
        {activeAttemptId && (
          <div className="alert warn" role="alert">
            <Icon name="timer" size={18} />
            <span className="u-grow">{t('setup.activeAttempt')}</span>
            <Button size="sm" icon="play"
              onClick={() => navigate(activeAttemptId === 'dashboard'
                ? '/dashboard' : `/exam/${activeAttemptId}`)}>
              {t('setup.resumeActive')}
            </Button>
          </div>
        )}
        <section className="ds-panel u-mb-6" aria-label={t('setup.instructionsTitle')}>
          <div className="ds-panel-head">
            <h2 className="ds-panel-title">{t('setup.instructionsTitle')}</h2>
          </div>
          <div className="grid cols-3 setup-instructions">
            {(['setup.instructionTimer', 'setup.instructionAutosave',
              'setup.instructionReview'] as const).map((key, i) => (
              <p key={key} className="u-stack-2">
                <span className="mono u-text-3" aria-hidden="true">
                  {fmt(locale, i + 1).padStart(2, '০')}
                </span>
                <span className="u-small u-text-2">{t(key)}</span>
              </p>
            ))}
          </div>
        </section>
        <form onSubmit={onSubmit}>
          <div className="grid cols-2 setup-grid">
            <section className="ds-panel">
              <div className="ds-panel-head">
                <h2 className="ds-panel-title">{t('setup.scopeTitle')}</h2>
                {level && (level.is_free === true
                  ? <Badge tone="success" icon="checkCircle">{t('setup.freeLevel')}</Badge>
                  : level.unlocked === true
                    ? <Badge tone="success" icon="unlock">{t('catalog.unlocked')}</Badge>
                    : <Badge tone="warning" icon="crown">{t('setup.premiumLevel')}</Badge>)}
              </div>
              <Field labelKey="setup.track">
                <select value={str(track?.id)} required
                  onChange={(e) => { setTrackId(e.target.value); setLevelId(''); setSubjectId(''); setChapterIds(new Set()); }}>
                  {tracks.map((x) => (
                    <option key={str(x.id)} value={str(x.id)}>{localized(x, 'name', locale)}</option>
                  ))}
                </select>
              </Field>
              <Field labelKey="setup.level">
                <select value={str(level?.id)} required
                  onChange={(e) => { setLevelId(e.target.value); setSubjectId(''); setChapterIds(new Set()); }}>
                  {levels.map((x) => (
                    <option key={str(x.id)} value={str(x.id)}>
                      {localized(x, 'name', locale)}{x.is_free === true
                        ? ` · ${t('common.free')}`
                        : x.unlocked === true
                          ? ` · ${t('catalog.unlocked')}` : ` · ${t('setup.premiumLevel')}`}
                    </option>
                  ))}
                </select>
              </Field>
              <Field labelKey="setup.subject">
                <select value={subjectId}
                  onChange={(e) => { setSubjectId(e.target.value); setChapterIds(new Set()); }}>
                  <option value="">{t('setup.allSubjects')}</option>
                  {subjects.map((x) => (
                    <option key={str(x.id)} value={str(x.id)} disabled={!hasQuestions(x)}>
                      {localized(x, 'name', locale)}{hasQuestions(x) ? '' : ` · ${t('setup.noQuestionsYet')}`}
                    </option>
                  ))}
                </select>
              </Field>
              <fieldset className="options u-mt-0">
                <legend className="ds-panel-title">
                  {t('setup.chapters')}
                  {chapterIds.size > 0
                    ? ` · ${t('setup.chaptersSelected', { count: fmt(locale, chapterIds.size) })}`
                    : ''}
                </legend>
                <p className="u-small u-text-2">{t('setup.chaptersHint')}</p>
                <div className="u-row">
                  <Button size="sm" variant={chip(chapterIds.size === 0)}
                    aria-pressed={chapterIds.size === 0}
                    icon={chapterIds.size === 0 ? 'check' : undefined}
                    onClick={() => setChapterIds(new Set())}>
                    {t('setup.chaptersAll')}
                  </Button>
                  {chapters.map((c) => {
                    const on = chapterIds.has(str(c.id));
                    return (
                      <Button key={str(c.id)} size="sm" variant={chip(on)}
                        disabled={!hasQuestions(c)}
                        aria-pressed={on} icon={on ? 'check' : undefined}
                        onClick={() => setChapterIds((cur) => {
                          const next = new Set(cur);
                          if (next.has(str(c.id))) next.delete(str(c.id));
                          else next.add(str(c.id));
                          return next;
                        })}>
                        {localized(c, 'name', locale)}
                      </Button>
                    );
                  })}
                </div>
              </fieldset>
            </section>
            <div className="u-stack-4">
              <section className="ds-panel">
                <div className="ds-panel-head">
                  <h2 className="ds-panel-title">{t('setup.mode')}</h2>
                </div>
                <div className="grid cols-2 setup-mode-grid" role="radiogroup" aria-label={t('setup.mode')}>
                  {([
                    ['practice', 'setup.mode.practice', 'setup.modePracticeBody', 'bookOpen', practiceOff],
                    ['exam', 'setup.mode.exam', 'setup.modeExamBody', 'clipboard', examOff],
                  ] as const).map(([value, title, body, icon, off]) => (
                    <button key={value} type="button" disabled={off} role="radio"
                      aria-checked={mode === value}
                      onClick={() => setMode(value)} className="option">
                      <Icon name={icon} size={20} />
                      <span className="u-stack-2 u-grow">
                        <strong>{t(title)}</strong>
                        <span className="u-small u-text-2">
                          {off ? t('setup.modeDisabled') : t(body)}
                        </span>
                      </span>
                      {mode === value && <Icon name="checkCircle" size={19} />}
                    </button>
                  ))}
                </div>
                <h3 className="ds-panel-title u-mt-6 u-mb-4">{t('setup.presetTitle')}</h3>
                <div className="u-row">
                  <Button variant="secondary" size="sm" icon="zap"
                    onClick={() => applyPreset(10, 10)}>{t('setup.presetQuick')}</Button>
                  <Button variant="secondary" size="sm" icon="target"
                    onClick={() => applyPreset(25, 25)}>{t('setup.presetStandard')}</Button>
                  <Button variant="secondary" size="sm" icon="trophy"
                    onClick={() => applyPreset(50, 60)}>{t('setup.presetFull')}</Button>
                </div>
                <Field labelKey="setup.count">
                  <div className="u-row">
                    {COUNT_PRESETS.map((n) => (
                      <Button key={n} size="sm" variant={chip(count === n)}
                        aria-pressed={count === n}
                        onClick={() => {
                          setCount(n);
                          if (!durationTouched) setDuration(n);
                        }}>
                        <span className="num">{fmt(locale, n)}</span>
                      </Button>
                    ))}
                    <Button size="sm" variant="secondary" disabled={!eligible}
                      onClick={() => {
                        if (!eligible) return;
                        const n = Math.min(200, eligible);
                        setCount(n);
                        if (!durationTouched) setDuration(n);
                      }}>
                      {t('setup.countPresetAll')}
                      {eligible ? ` (${fmt(locale, eligible)})` : ''}
                    </Button>
                    <input type="number" min={1} max={200} value={count} required
                      inputMode="numeric" className="setup-number-input"
                      aria-label={t('setup.count')} style={{ width: 110 }}
                      onChange={(e) => {
                        const n = num(e.target.value);
                        setCount(n);
                        if (!durationTouched) setDuration(Math.max(1, n));
                      }} />
                  </div>
                </Field>
                <Field labelKey="setup.duration">
                  <div className="u-row">
                    {DURATION_PRESETS.map((n) => (
                      <Button key={n} size="sm" variant={chip(duration === n)}
                        aria-pressed={duration === n}
                        onClick={() => { setDuration(n); setDurationTouched(true); }}>
                        <span className="num">
                          {t('common.minutes', { count: fmt(locale, n) })}
                        </span>
                      </Button>
                    ))}
                    <input type="number" min={1} max={600} value={duration} required
                      inputMode="numeric" className="setup-number-input"
                      aria-label={t('setup.duration')} style={{ width: 110 }}
                      onChange={(e) => { setDuration(num(e.target.value)); setDurationTouched(true); }} />
                  </div>
                </Field>
                {!durationTouched && <p className="u-small u-text-2">{t('setup.durationAuto')}</p>}
                <Field labelKey="setup.difficulty">
                  <div className="setup-difficulty">
                    <SegmentedControl ariaLabel={t('setup.difficulty')} value={difficulty}
                      onChange={setDifficulty}
                      options={[
                        { value: 'any', label: t('setup.difficulty.any') },
                        { value: 'easy', label: t('setup.difficulty.easy') },
                        { value: 'medium', label: t('setup.difficulty.medium') },
                        { value: 'hard', label: t('setup.difficulty.hard') },
                      ]} />
                  </div>
                </Field>
              </section>
              <section className="ds-panel">
                <div className="ds-panel-head">
                  <h2 className="ds-panel-title">{t('setup.filtersTitle')}</h2>
                </div>
                <div className="ds-list">
                {toggleRow(t('setup.randomize'), randomize, setRandomize)}
                {toggleRow(t('setup.randomizeOptions'), randomizeOptions, setRandomizeOptions)}
                {toggleRow(t('setup.onlyWrong'), onlyWrong, setOnlyWrong)}
                {toggleRow(t('setup.onlyFavourites'), onlyFavourites, setOnlyFavourites)}
                {toggleRow(t('setup.excludeMastered'), excludeMastered, setExcludeMastered)}
                </div>
                <p className="u-small u-text-2 u-mt-3">{t('setup.filtersNote')}</p>
              </section>
            </div>
          </div>
          <section className="ds-panel u-mt-4">
            <div className="u-row-between">
              <div className="u-grow u-stack-2">
                <strong className="u-row">
                  <Icon name="scale" size={18} />{t('setup.negativeTitle')}
                </strong>
                <p className="u-small u-text-2">{t('setup.negativeBody')}</p>
              </div>
              <div aria-live="polite" className="u-stack-2">
                <span className="ds-stat-label">{t('setup.eligible')}</span>
                {eligibleState === 'checking'
                  ? <span className="u-text-2">{t('setup.eligibleChecking')}</span>
                  : eligible !== null
                    ? <span className="ds-stat-value num">{fmt(locale, eligible)}</span>
                    : <span className="u-text-2">{t('setup.eligibleUnknown')}</span>}
                {eligible !== null && eligible > 0 && (
                  <span className="ds-stat-hint">
                    {t('setup.eligibleCount', { count: fmt(locale, eligible) })}
                  </span>
                )}
                {eligible !== null && eligible === 0 && locked === 0 && (
                  <p className="field-error" role="alert">{t('setup.eligibleNone')}</p>
                )}
                {eligible !== null && eligible === 0 && locked > 0 && (
                  <p className="field-error" role="alert">
                    {t('setup.eligibleAllLocked')}{' '}
                    <button type="button" className="link-btn"
                      onClick={() => navigate('/plans')}>{t('nav.plans')}</button>
                  </p>
                )}
                {(count < 1 || count > 200) && (
                  <p className="field-error" role="alert">{t('setup.countInvalid')}</p>
                )}
                {eligible !== null && locked > 0 && (
                  <p className="u-small u-text-2">
                    {t('setup.eligibleLocked', { count: fmt(locale, locked) })}
                  </p>
                )}
                {eligible !== null && eligible > 0 && eligible < count && (
                  <p className="u-small u-text-2">
                    {t('setup.eligibleLess', {
                      wanted: fmt(locale, count), count: fmt(locale, eligible),
                    })}
                  </p>
                )}
              </div>
            </div>
            <hr className="ds-divider" />
            <p className="ds-panel-title">
              {t('setup.summaryTitle')}: {localized(track ?? {}, 'name', locale)}
              {level ? ` · ${localized(level, 'name', locale)}` : ''}
              {subject ? ` · ${localized(subject, 'name', locale)}` : ''}
              {' — '}
              {t('setup.summaryLine', {
                count: fmt(locale, eligible !== null ? Math.min(count, eligible) : count), minutes: fmt(locale, duration),
                mode: t(mode === 'practice' ? 'exam.modePractice' : 'exam.modeExam'),
              })}
            </p>
            <Button type="submit" size="lg" icon="play" loading={busy} className="u-full u-mt-4"
              disabled={eligible === 0 || count < 1 || count > 200
                || eligibleState === 'checking'}>
              {t('setup.start')}
            </Button>
          </section>
        </form>
        <section className="u-mt-8">
          <div className="ds-panel-head">
            <h2 className="ds-panel-title">{t('setup.scheduledTitle')}</h2>
            <Button variant="secondary" size="sm" onClick={() => navigate('/scheduled')}>
              {t('stu.viewAll')}
            </Button>
          </div>
          {scheduled.loading ? <Skeleton rows={2} variant="cards" />
            : scheduledExams.length === 0
              ? <p className="u-text-2">{t('setup.scheduledEmpty')}</p>
              : (
                <div className="grid cols-2 setup-scheduled-grid">
                  {scheduledExams.slice(0, 4).map((exam) => (
                    <article className="ds-panel u-stack-3" key={str(exam.id)}>
                      <h3 className="ds-panel-title">{localized(exam, 'title', locale)}</h3>
                      <p className="u-row">
                        <StatusBadge value={exam.mode} />
                        {exam.is_open
                          ? <Badge tone="success" icon="zap">{t('scheduled.openNow')}</Badge>
                          : <Badge tone="warning" icon="clock">
                              {t('scheduled.startsIn', { date: formatDate(locale, exam.starts_at) })}
                            </Badge>}
                      </p>
                      <p className="u-small u-text-2 num">
                        {t('common.minutes', { count: fmt(locale, num(exam.duration_minutes)) })}
                        {' · '}{t('common.questions', { count: fmt(locale, num(exam.question_count)) })}
                      </p>
                      <Button size="sm" icon="play" disabled={!exam.is_open}
                        onClick={async () => {
                          try {
                            const res = await api<Rec>('/exams/attempts',
                              { method: 'POST', body: { exam_id: num(exam.id) } });
                            navigate(`/exam/${str(unwrapRecord(res, 'attempt').id)}`);
                          } catch (e) { push(errText(t, e), 'danger'); }
                        }}>
                        {t('scheduled.start')}
                      </Button>
                    </article>
                  ))}
                </div>
              )}
        </section>
      </div>
    </LoginGate>
  );
}
