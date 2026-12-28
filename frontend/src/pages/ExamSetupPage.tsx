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
  const tracks: Rec[] = tree.data ? unwrapList(tree.data).items : [];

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
  const [eligibleState, setEligibleState] = useState<'idle' | 'checking' | 'unknown'>('idle');
  const eligibleSeq = useRef(0);

  const track = tracks.find((x) => str(x.id) === trackId) ?? tracks[0];
  const levels: Rec[] = Array.isArray(track?.levels) ? track.levels as Rec[] : [];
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
  if (!tracks.length) return <EmptyState icon="layers" />;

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
    <div style={{
      display: 'flex', justifyContent: 'space-between', alignItems: 'center',
      padding: '10px 0', borderTop: '1px solid var(--border-hairline)',
    }}>
      <span>{label}</span>
      <Switch checked={checked} label={label} onChange={set} />
    </div>
  );

  return (
    <LoginGate>
      <div className="page">
        <ToastStack items={toasts} />
        <PageHeader titleKey="setup.title" bodyKey="setup.body" />
        {activeAttemptId && (
          <div className="alert warn" role="alert">
            <Icon name="timer" size={18} />
            <span style={{ flex: 1 }}>{t('setup.activeAttempt')}</span>
            <Button size="sm" icon="play"
              onClick={() => navigate(activeAttemptId === 'dashboard'
                ? '/dashboard' : `/exam/${activeAttemptId}`)}>
              {t('setup.resumeActive')}
            </Button>
          </div>
        )}
        <form onSubmit={onSubmit}>
          <div className="grid cols-2 stagger" style={{ alignItems: 'start' }}>
            <section className="card">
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
                      {localized(x, 'name', locale)}{x.is_free === true ? ` · ${t('common.free')}` : ''}
                    </option>
                  ))}
                </select>
              </Field>
              {level && (
                <p>
                  {level.is_free === true
                    ? <Badge tone="success" icon="checkCircle">{t('setup.freeLevel')}</Badge>
                    : <Badge tone="warning" icon="crown">{t('setup.premiumLevel')}</Badge>}
                </p>
              )}
              <Field labelKey="setup.subject">
                <select value={subjectId}
                  onChange={(e) => { setSubjectId(e.target.value); setChapterIds(new Set()); }}>
                  <option value="">{t('setup.allSubjects')}</option>
                  {subjects.map((x) => (
                    <option key={str(x.id)} value={str(x.id)}>{localized(x, 'name', locale)}</option>
                  ))}
                </select>
              </Field>
              <fieldset style={{ border: 0, padding: 0, margin: 0 }}>
                <legend style={{ fontWeight: 600, marginBottom: 6 }}>
                  {t('setup.chapters')}
                  {chapterIds.size > 0
                    ? ` · ${t('setup.chaptersSelected', { count: fmt(locale, chapterIds.size) })}`
                    : ''}
                </legend>
                <p className="muted" style={{ marginTop: 0 }}>{t('setup.chaptersHint')}</p>
                <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                  <button type="button" className="badge" aria-pressed={chapterIds.size === 0}
                    style={{
                      cursor: 'pointer', minHeight: 36, padding: '6px 14px',
                      ...(chapterIds.size === 0
                        ? { background: 'var(--accent)', color: 'var(--on-accent)' } : {}),
                    }}
                    onClick={() => setChapterIds(new Set())}>
                    {t('setup.chaptersAll')}
                  </button>
                  {chapters.map((c) => {
                    const on = chapterIds.has(str(c.id));
                    return (
                      <button key={str(c.id)} type="button" className="badge" aria-pressed={on}
                        style={{
                          cursor: 'pointer', minHeight: 36, padding: '6px 14px',
                          ...(on ? { background: 'var(--accent)', color: 'var(--on-accent)' } : {}),
                        }}
                        onClick={() => setChapterIds((cur) => {
                          const next = new Set(cur);
                          if (next.has(str(c.id))) next.delete(str(c.id));
                          else next.add(str(c.id));
                          return next;
                        })}>
                        {on && <Icon name="check" size={14} />}
                        {localized(c, 'name', locale)}
                      </button>
                    );
                  })}
                </div>
              </fieldset>
            </section>
            <div style={{ display: 'grid', gap: 20 }}>
              <section className="card">
                <h2 style={{ marginTop: 0 }}>{t('setup.mode')}</h2>
                <div className="grid cols-2">
                  {([
                    ['practice', 'setup.mode.practice', 'setup.modePracticeBody', 'bookOpen', practiceOff],
                    ['exam', 'setup.mode.exam', 'setup.modeExamBody', 'clipboard', examOff],
                  ] as const).map(([value, title, body, icon, off]) => (
                    <button key={value} type="button" disabled={off} aria-pressed={mode === value}
                      onClick={() => setMode(value)}
                      className="card"
                      style={{
                        textAlign: 'start', cursor: off ? 'not-allowed' : 'pointer',
                        font: 'inherit', color: 'inherit',
                        borderColor: mode === value ? 'var(--accent)' : undefined,
                        background: mode === value ? 'var(--accent-soft)' : undefined,
                        opacity: off ? 0.55 : 1,
                      }}>
                      <span className="icon-tile" aria-hidden="true"><Icon name={icon} size={20} /></span>
                      <strong style={{ display: 'block', marginTop: 8 }}>{t(title)}</strong>
                      <span className="muted">{off ? t('setup.modeDisabled') : t(body)}</span>
                    </button>
                  ))}
                </div>
                <h3>{t('setup.presetTitle')}</h3>
                <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                  <Button variant="secondary" size="sm" icon="zap"
                    onClick={() => applyPreset(10, 10)}>{t('setup.presetQuick')}</Button>
                  <Button variant="secondary" size="sm" icon="target"
                    onClick={() => applyPreset(25, 25)}>{t('setup.presetStandard')}</Button>
                  <Button variant="secondary" size="sm" icon="trophy"
                    onClick={() => applyPreset(50, 60)}>{t('setup.presetFull')}</Button>
                </div>
                <Field labelKey="setup.count">
                  <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
                    {COUNT_PRESETS.map((n) => (
                      <button key={n} type="button" className="badge" aria-pressed={count === n}
                        style={{
                          cursor: 'pointer', minHeight: 36, padding: '6px 14px',
                          ...(count === n
                            ? { background: 'var(--accent)', color: 'var(--on-accent)' } : {}),
                        }}
                        onClick={() => {
                          setCount(n);
                          if (!durationTouched) setDuration(n);
                        }}>
                        {fmt(locale, n)}
                      </button>
                    ))}
                    <button type="button" className="badge" disabled={!eligible}
                      style={{ cursor: eligible ? 'pointer' : 'not-allowed', minHeight: 36, padding: '6px 14px' }}
                      onClick={() => {
                        if (!eligible) return;
                        const n = Math.min(200, eligible);
                        setCount(n);
                        if (!durationTouched) setDuration(n);
                      }}>
                      {t('setup.countPresetAll')}
                      {eligible ? ` (${fmt(locale, eligible)})` : ''}
                    </button>
                    <input type="number" min={1} max={200} value={count} required
                      aria-label={t('setup.count')} style={{ width: 110 }}
                      onChange={(e) => {
                        const n = num(e.target.value);
                        setCount(n);
                        if (!durationTouched) setDuration(Math.max(1, n));
                      }} />
                  </div>
                </Field>
                <Field labelKey="setup.duration">
                  <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
                    {DURATION_PRESETS.map((n) => (
                      <button key={n} type="button" className="badge" aria-pressed={duration === n}
                        style={{
                          cursor: 'pointer', minHeight: 36, padding: '6px 14px',
                          ...(duration === n
                            ? { background: 'var(--accent)', color: 'var(--on-accent)' } : {}),
                        }}
                        onClick={() => { setDuration(n); setDurationTouched(true); }}>
                        {t('common.minutes', { count: fmt(locale, n) })}
                      </button>
                    ))}
                    <input type="number" min={1} max={600} value={duration} required
                      aria-label={t('setup.duration')} style={{ width: 110 }}
                      onChange={(e) => { setDuration(num(e.target.value)); setDurationTouched(true); }} />
                  </div>
                </Field>
                {!durationTouched && <p className="muted">{t('setup.durationAuto')}</p>}
                <Field labelKey="setup.difficulty">
                  <SegmentedControl ariaLabel={t('setup.difficulty')} value={difficulty}
                    onChange={setDifficulty}
                    options={[
                      { value: 'any', label: t('setup.difficulty.any') },
                      { value: 'easy', label: t('setup.difficulty.easy') },
                      { value: 'medium', label: t('setup.difficulty.medium') },
                      { value: 'hard', label: t('setup.difficulty.hard') },
                    ]} />
                </Field>
              </section>
              <section className="card">
                <h2 style={{ marginTop: 0 }}>{t('setup.filtersTitle')}</h2>
                {toggleRow(t('setup.randomize'), randomize, setRandomize)}
                {toggleRow(t('setup.randomizeOptions'), randomizeOptions, setRandomizeOptions)}
                {toggleRow(t('setup.onlyWrong'), onlyWrong, setOnlyWrong)}
                {toggleRow(t('setup.onlyFavourites'), onlyFavourites, setOnlyFavourites)}
                {toggleRow(t('setup.excludeMastered'), excludeMastered, setExcludeMastered)}
                <p className="muted">{t('setup.filtersNote')}</p>
              </section>
            </div>
          </div>
          <section className="card" style={{ marginTop: 20 }}>
            <div style={{ display: 'flex', gap: 16, flexWrap: 'wrap', alignItems: 'center' }}>
              <span className="icon-tile" aria-hidden="true"><Icon name="scale" size={22} /></span>
              <div style={{ flex: '1 1 280px' }}>
                <strong>{t('setup.negativeTitle')}</strong>
                <p className="muted" style={{ margin: '2px 0 0' }}>{t('setup.negativeBody')}</p>
              </div>
              <div aria-live="polite">
                <strong>{t('setup.eligible')}: </strong>
                {eligibleState === 'checking'
                  ? <span className="muted">{t('setup.eligibleChecking')}</span>
                  : eligible !== null
                    ? <Badge tone={eligible === 0 ? 'danger' : eligible < count ? 'warning' : 'success'}>
                        {t('setup.eligibleCount', { count: fmt(locale, eligible) })}
                      </Badge>
                    : <span className="muted">{t('setup.eligibleUnknown')}</span>}
                {eligible !== null && eligible === 0 && (
                  <p className="field-error" role="alert">{t('setup.eligibleNone')}</p>
                )}
                {eligible !== null && eligible > 0 && eligible < count && (
                  <p className="muted">
                    {t('setup.eligibleLess', {
                      wanted: fmt(locale, count), count: fmt(locale, eligible),
                    })}
                  </p>
                )}
              </div>
            </div>
            <p style={{ fontWeight: 700 }}>
              {t('setup.summaryTitle')}: {localized(track ?? {}, 'name', locale)}
              {level ? ` · ${localized(level, 'name', locale)}` : ''}
              {subject ? ` · ${localized(subject, 'name', locale)}` : ''}
              {' — '}
              {t('setup.summaryLine', {
                count: fmt(locale, count), minutes: fmt(locale, duration),
                mode: t(mode === 'practice' ? 'exam.modePractice' : 'exam.modeExam'),
              })}
            </p>
            <Button type="submit" size="lg" icon="play" loading={busy}
              disabled={eligible === 0} style={{ width: '100%' }}>
              {t('setup.start')}
            </Button>
          </section>
        </form>
        <section style={{ marginTop: 28 }}>
          <div className="section-head">
            <h2>{t('setup.scheduledTitle')}</h2>
            <Button variant="secondary" size="sm" onClick={() => navigate('/scheduled')}>
              {t('stu.viewAll')}
            </Button>
          </div>
          {scheduled.loading ? <Skeleton rows={2} variant="cards" />
            : scheduledExams.length === 0
              ? <p className="muted">{t('setup.scheduledEmpty')}</p>
              : (
                <div className="grid cols-2">
                  {scheduledExams.slice(0, 4).map((exam) => (
                    <article className="card" key={str(exam.id)}>
                      <h3 style={{ marginTop: 0 }}>{localized(exam, 'title', locale)}</h3>
                      <p style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                        <StatusBadge value={exam.mode} />
                        {exam.is_open
                          ? <Badge tone="success" icon="zap">{t('scheduled.openNow')}</Badge>
                          : <Badge tone="warning" icon="clock">
                              {t('scheduled.startsIn', { date: formatDate(locale, exam.starts_at) })}
                            </Badge>}
                      </p>
                      <p className="muted">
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
