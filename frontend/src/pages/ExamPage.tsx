// Slice B exam runner. Server-authoritative: deadline, autosave, grading.
// Pre-submission payload carries NO correct answers (backend invariant);
// practice mode reveals per question only via POST practice-check after the
// answer is autosaved. MathText, palette bottom-sheet, flag,
// favourite, report, focus mode, font size, leave guard, keyboard.
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useApp } from '../context/AppContext';
import { api, ApiError } from '../lib/api';
import { formatDuration, remainingMs, timerTone } from '../lib/logic';
import {
  Badge, BottomSheet, Button, ConfirmDialog, EmptyState, ErrorState,
  MathText, Modal, ProgressBar, SafeImage, Skeleton, StatusBadge, ToastStack,
  useToasts,
} from '../components/ui';
import { Icon } from '../components/icons';
import { localized, num, str, unwrapList, unwrapRecord } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import {
  errText, FavouriteButton, fmt, marksLabel, PassagePanel, ReportButton,
  seedFavourites, useSoftFetch,
} from './student-shared';
import { passageOf, passageTitle } from '../lib/passage';
import type { PassageInfo } from '../lib/passage';

type SaveState = 'saved' | 'saving' | 'offline';

interface RunnerQuestion {
  id: string; type: string; difficulty: string; marks: number;
  negative: number; text: string; imageUrl: string; source: string;
  /** Passage grouping: flat children carry parent_id + stimulus. */
  parentId: string; passage: PassageInfo | null; numericUnit: string;
  options: { id: string; text: string; imageUrl: string }[];
}
interface RunnerAttempt {
  id: string; mode: string; status: string; deadlineAt: string;
  serverNow: string; questions: RunnerQuestion[];
  answers: Record<string, string[]>; numeric: Record<string, string>;
  flagged: string[]; currentIndex: number;
}

function parseAttempt(raw: Rec, locale: 'bn' | 'en'): RunnerAttempt {
  // passages[] groups are the fallback stimulus source when a child
  // row omits its own passage object.
  const passageByParent = new Map<string, PassageInfo>();
  for (const entry of (Array.isArray(raw.passages) ? raw.passages as Rec[] : [])) {
    const info = passageOf({
      type: 'passage', id: entry.parent_id,
      passage_title_en: entry.title_en ?? entry.passage_title_en,
      passage_title_bn: entry.title_bn ?? entry.passage_title_bn,
      passage_en: entry.passage_en, passage_bn: entry.passage_bn,
      body_en: entry.body_en, body_bn: entry.body_bn,
    });
    if (info) passageByParent.set(info.parentId, info);
  }
  const questions = (Array.isArray(raw.questions) ? raw.questions as Rec[] : []).map((q) => ({
    id: str(q.id),
    type: str(q.type) || 'single_choice',
    difficulty: str(q.difficulty),
    marks: num(q.marks) || 1,
    negative: num(q.negative_marks),
    text: localized(q, 'body', locale),
    imageUrl: str(q.image_url),
    source: str(q.source),
    parentId: str(q.parent_id),
    passage: passageOf(q) ?? passageByParent.get(str(q.parent_id)) ?? null,
    numericUnit: str(q.numeric_unit),
    options: (Array.isArray(q.options) ? q.options as Rec[] : []).map((o) => ({
      id: str(o.id), text: localized(o, 'body', locale), imageUrl: str(o.image_url),
    })),
  }));
  const answers: Record<string, string[]> = {};
  const numeric: Record<string, string> = {};
  const flagged: string[] = [];
  for (const q of (Array.isArray(raw.questions) ? raw.questions as Rec[] : [])) {
    const sel = Array.isArray(q.selected_option_ids) ? q.selected_option_ids.map(String) : [];
    if (sel.length) answers[str(q.id)] = sel;
    if (q.selected_numeric_answer !== null && q.selected_numeric_answer !== undefined) {
      numeric[str(q.id)] = str(q.selected_numeric_answer);
    }
    if (q.flagged) flagged.push(str(q.id));
  }
  return {
    id: str(raw.id), mode: str(raw.mode), status: str(raw.status),
    deadlineAt: str(raw.deadline_at), serverNow: str(raw.server_now),
    questions, answers, numeric, flagged,
    currentIndex: num(raw.current_index),
  };
}

const demoAttempt = (): RunnerAttempt => ({
  id: 'demo', mode: 'practice', status: 'in_progress',
  deadlineAt: new Date(Date.now() + 10 * 60_000).toISOString(),
  serverNow: new Date().toISOString(), answers: {}, numeric: {}, flagged: [],
  currentIndex: 0,
  questions: [1, 2, 3].map((n) => ({
    id: `demo-q${n}`, type: 'single_choice', difficulty: 'easy', marks: 1,
    negative: 0.25, source: '', imageUrl: '', parentId: '', passage: null,
    numericUnit: '',
    text: `ডেমো প্রশ্ন ${n}: x^2 + H_2O — সঠিক উত্তরটি বেছে নিন। (Demo question ${n})`,
    options: ['ক', 'খ', 'গ', 'ঘ'].map((label, i) => ({
      id: `demo-q${n}-o${i}`, text: `বিকল্প ${label} / Option ${label}`, imageUrl: '',
    })),
  })),
});


/** Isolated 1s countdown leaf (P1-7): ticking re-renders only this span,
 * not the whole exam tree. Server deadline + offset = wall-clock truth;
 * warnings announced via live region; expiry fires once. */
function ExamTimer({ deadlineAt, offsetRef, onExpire }: {
  deadlineAt: string; offsetRef: { current: number }; onExpire: () => void;
}) {
  const { t } = useApp();
  const deadline = Date.parse(deadlineAt);
  const compute = () => Math.ceil(remainingMs(deadline, offsetRef.current) / 1000);
  const [remaining, setRemaining] = useState(compute);
  const [announced, setAnnounced] = useState('');
  const expireRef = useRef(onExpire);
  expireRef.current = onExpire;
  const firedRef = useRef(false);
  useEffect(() => {
    const tick = () => {
      const secs = compute();
      setRemaining((cur) => (cur === secs ? cur : secs));
      if (secs === 300) setAnnounced(t('exam.timeWarning5'));
      if (secs === 60) setAnnounced(t('exam.timeWarning1'));
      if (secs <= 0 && !firedRef.current) {
        firedRef.current = true;
        setAnnounced(t('exam.timeUp'));
        expireRef.current();
      }
    };
    tick();
    const id = window.setInterval(tick, 1000);
    return () => window.clearInterval(id);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [deadlineAt]);
  const tone = timerTone(remaining);
  return (
    <>
      <span className={`timer ${tone}`} role="timer"
        aria-label={t('exam.timeLeft', { time: formatDuration(remaining) })}>
        <Icon name="timer" size={18} /> {formatDuration(remaining)}
      </span>
      <p className="visually-hidden" aria-live="polite">{announced}</p>
    </>
  );
}

export function ExamPage({ attemptId }: { attemptId: string }) {
  const { t, locale, navigate, online } = useApp();
  const [toasts, push] = useToasts();
  const isDemo = attemptId === 'demo';
  const [attempt, setAttempt] = useState<RunnerAttempt | null>(
    () => (isDemo ? demoAttempt() : null));
  const [error, setError] = useState<unknown>(null);
  const [index, setIndex] = useState(0);
  const [answers, setAnswers] = useState<Record<string, string[]>>({});
  const [numeric, setNumeric] = useState<Record<string, string>>({});
  const [flagged, setFlagged] = useState<Set<string>>(new Set());
  const [practiceSeen, setPracticeSeen] = useState<Set<string>>(new Set());
  interface PracticeReveal {
    correctIds: string[]; isCorrect: boolean;
    explanation: string; correctNumeric: string;
  }
  const [reveals, setReveals] = useState<Record<string, PracticeReveal>>({});
  const [checking, setChecking] = useState(false);
  const [saveState, setSaveState] = useState<SaveState>('saved');
  const [focusMode, setFocusMode] = useState(false);
  const [fontStep, setFontStep] = useState(1); // 0 small, 1 normal, 2 large
  const [paletteOpen, setPaletteOpen] = useState(false);
  const [submitOpen, setSubmitOpen] = useState(false);
  const [abandonOpen, setAbandonOpen] = useState(false);
  const [leaveOpen, setLeaveOpen] = useState(false);
  const [imageZoom, setImageZoom] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const favourites = useSoftFetch(isDemo ? null : '/favourites?ids_only=1');
  const favouriteIds = useMemo(() => new Set(
    (favourites.data ? unwrapList(favourites.data).items : [])
      .map((f) => str((f as Rec).question_id ?? f))), [favourites.data]);
  useEffect(() => { if (favourites.data) seedFavourites(favouriteIds); },
    [favourites.data, favouriteIds]);

  const offsetRef = useRef(0);
  const dirtyRef = useRef(false);
  const submittedRef = useRef(false);
  const saveTimer = useRef<number | undefined>(undefined);
  const stateRef = useRef({ answers, numeric, flagged, index });
  stateRef.current = { answers, numeric, flagged, index };

  const load = useCallback(() => {
    setError(null);
    const apply = (a: RunnerAttempt) => {
      offsetRef.current = (Date.parse(a.serverNow) || Date.now()) - Date.now();
      if (a.status === 'graded') { navigate(`/results/${a.id}`); return; }
      setAttempt(a);
      let draft: {
        answers?: Record<string, string[]>; numeric?: Record<string, string>;
        flagged?: string[]; index?: number;
      } = {};
      try { draft = JSON.parse(localStorage.getItem(`ph-draft-${a.id}`) ?? '{}'); } catch { /* ignore */ }
      setAnswers({ ...draft.answers, ...a.answers });
      setNumeric({ ...draft.numeric, ...a.numeric });
      setFlagged(new Set([...(draft.flagged ?? []), ...a.flagged]));
      setIndex(Math.min(a.questions.length - 1,
        Math.max(0, a.currentIndex || draft.index || 0)));
      try { localStorage.setItem('ph-last-attempt', a.id); } catch { /* ignore */ }
    };
    if (isDemo) { apply(demoAttempt()); return; }
    api<Rec>(`/exams/attempts/${attemptId}`)
      .then((d) => apply(parseAttempt(unwrapRecord(d, 'attempt', 'data'), locale)))
      .catch(setError);
  }, [attemptId, isDemo, locale, navigate]);
  useEffect(load, [load]);

  const persistDraft = useCallback(() => {
    if (!attempt) return;
    try {
      localStorage.setItem(`ph-draft-${attempt.id}`, JSON.stringify({
        answers: stateRef.current.answers, numeric: stateRef.current.numeric,
        flagged: [...stateRef.current.flagged], index: stateRef.current.index,
      }));
    } catch { /* storage full/private: server autosave still runs */ }
  }, [attempt]);

  const autosave = useCallback(async () => {
    if (!attempt || isDemo) { setSaveState('saved'); dirtyRef.current = false; return; }
    if (!navigator.onLine) { setSaveState('offline'); return; }
    setSaveState('saving');
    try {
      const res = await api<Rec>(`/exams/attempts/${attempt.id}/autosave`, {
        method: 'POST',
        body: {
          current_index: stateRef.current.index,
          answers: attempt.questions.map((q) => ({
            question_id: num(q.id),
            selected_option_ids: (stateRef.current.answers[q.id] ?? []).map(num),
            numeric_answer: stateRef.current.numeric[q.id]
              ? Number(stateRef.current.numeric[q.id]) : null,
            flagged: stateRef.current.flagged.has(q.id),
          })),
        },
      });
      if (str(res.server_now)) offsetRef.current = Date.parse(str(res.server_now)) - Date.now();
      dirtyRef.current = false;
      setSaveState('saved');
    } catch { setSaveState('offline'); /* draft kept locally, retried on reconnect */ }
  }, [attempt, isDemo]);

  const queueSave = useCallback(() => {
    dirtyRef.current = true;
    // stateRef updates on render; persist after a tick with fresh state.
    window.setTimeout(persistDraft, 0);
    setSaveState(navigator.onLine ? 'saving' : 'offline');
    window.clearTimeout(saveTimer.current);
    saveTimer.current = window.setTimeout(() => void autosave(), 700);
  }, [autosave, persistDraft]);

  useEffect(() => { if (online && dirtyRef.current) void autosave(); }, [online, autosave]);

  const submit = useCallback(async () => {
    if (!attempt || submittedRef.current) return;
    if (isDemo) { navigate('/results/demo'); return; }
    submittedRef.current = true;
    setSubmitting(true);
    try {
      await autosave();
      await api(`/exams/attempts/${attempt.id}/submit`, {
        method: 'POST', body: { idempotency_key: `submit-${attempt.id}` },
        idempotencyKey: `submit-${attempt.id}`,
      });
      try {
        localStorage.removeItem(`ph-draft-${attempt.id}`);
        localStorage.removeItem('ph-last-attempt');
      } catch { /* ignore */ }
      dirtyRef.current = false;
      navigate(`/results/${attempt.id}`);
    } catch (e) {
      submittedRef.current = false;
      setSubmitting(false);
      setSubmitOpen(false);
      push(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'), 'danger');
    }
  }, [attempt, autosave, isDemo, navigate, push, t]);

  useEffect(() => {
    const guard = (e: BeforeUnloadEvent) => {
      if (dirtyRef.current) { e.preventDefault(); e.returnValue = ''; }
    };
    window.addEventListener('beforeunload', guard);
    return () => window.removeEventListener('beforeunload', guard);
  }, []);

  const question = attempt?.questions[index];
  const answeredCount = useMemo(() => (attempt?.questions ?? []).filter((q) =>
    (answers[q.id]?.length ?? 0) > 0 || (numeric[q.id] ?? '') !== '').length,
  [attempt, answers, numeric]);
  const isPractice = attempt?.mode === 'practice';

  const choose = useCallback((optionId: string) => {
    if (!question) return;
    setAnswers((a) => {
      const cur = a[question.id] ?? [];
      if (question.type === 'multiple_choice') {
        return {
          ...a,
          [question.id]: cur.includes(optionId)
            ? cur.filter((x) => x !== optionId) : [...cur, optionId],
        };
      }
      return { ...a, [question.id]: [optionId] };
    });
    if (isPractice) {
      setPracticeSeen((s) => new Set(s).add(question.id));
      setReveals((r) => { const next = { ...r }; delete next[question.id]; return next; });
    }
    queueSave();
  }, [question, isPractice, queueSave]);

  const clearAnswer = useCallback(() => {
    if (!question) return;
    setAnswers((a) => ({ ...a, [question.id]: [] }));
    setNumeric((n) => ({ ...n, [question.id]: '' }));
    queueSave();
  }, [question, queueSave]);

  const practiceCheck = useCallback(async () => {
    if (!attempt || !question || isDemo || checking) return;
    setChecking(true);
    try {
      await autosave(); // backend grades the saved answer, not local state
      const res = await api<Rec>(`/exams/attempts/${attempt.id}/practice-check`, {
        method: 'POST', body: { question_id: num(question.id) },
      });
      setReveals((r) => ({
        ...r,
        [question.id]: {
          correctIds: (Array.isArray(res.correct_option_ids)
            ? res.correct_option_ids : []).map(String),
          isCorrect: res.is_correct === true,
          explanation: localized(res, 'explanation', locale),
          correctNumeric: res.correct_numeric_answer === null
            || res.correct_numeric_answer === undefined
            ? '' : str(res.correct_numeric_answer),
        },
      }));
    } catch (e) {
      push(e instanceof ApiError ? t(e.messageKey) : t('exam.practiceCheckFailed'), 'danger');
    } finally { setChecking(false); }
  }, [attempt, question, isDemo, checking, autosave, locale, push, t]);

  const toggleFlag = useCallback(() => {
    if (!question) return;
    setFlagged((f) => {
      const next = new Set(f);
      if (next.has(question.id)) next.delete(question.id); else next.add(question.id);
      return next;
    });
    queueSave();
  }, [question, queueSave]);

  const go = useCallback((next: number) => {
    if (!attempt) return;
    setIndex(Math.min(attempt.questions.length - 1, Math.max(0, next)));
    setPaletteOpen(false);
    queueSave();
  }, [attempt, queueSave]);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      const tag = (e.target as HTMLElement)?.tagName;
      if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return;
      if (submitOpen || abandonOpen || leaveOpen || paletteOpen) return;
      if (e.key >= '1' && e.key <= '9') {
        const opt = question?.options[Number(e.key) - 1];
        if (opt) choose(opt.id);
      } else if (e.key === 'ArrowRight') go(index + 1);
      else if (e.key === 'ArrowLeft') go(index - 1);
      else if (e.key.toLowerCase() === 'm') toggleFlag();
      else if (e.key.toLowerCase() === 'p') setPaletteOpen(true);
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [question, index, choose, go, toggleFlag, submitOpen, abandonOpen, leaveOpen, paletteOpen]);

  if (error && !attempt) return <ErrorState error={error} onRetry={load} />;
  if (!attempt) return <Skeleton rows={5} variant="cards" />;
  if (attempt.status !== 'in_progress') {
    return (
      <EmptyState icon="clipboard" titleKey="exam.notInProgress"
        action={attempt.status === 'graded' ? (
          <Button icon="eye" onClick={() => navigate(`/results/${attempt.id}`)}>
            {t('exam.viewResult')}
          </Button>
        ) : (
          <Button icon="play" onClick={() => navigate('/exam/setup')}>{t('result.newExam')}</Button>
        )} />
    );
  }
  if (!question) return <Skeleton rows={5} />;

  const saveLabel = saveState === 'saved' ? t('exam.saved')
    : saveState === 'saving' ? t('exam.saving') : t('exam.offlineSave');
  const selected = answers[question.id] ?? [];
  const groupSiblings = question.parentId
    ? attempt.questions.filter((q) => q.parentId === question.parentId)
    : [];
  const groupPosition = groupSiblings.findIndex((q) => q.id === question.id);
  const fontScale = [0.92, 1, 1.18][fontStep];
  const isDone = (q: RunnerQuestion) =>
    (answers[q.id]?.length ?? 0) > 0 || (numeric[q.id] ?? '') !== '';
  // Palette segments: consecutive passage children stay under one
  // labelled group; standalone questions keep the flat grid.
  interface PaletteSegment {
    key: string; parentId: string; title: string;
    items: { q: RunnerQuestion; i: number }[];
  }
  const paletteSegments: PaletteSegment[] = [];
  attempt.questions.forEach((q, i) => {
    const last = paletteSegments[paletteSegments.length - 1];
    if (last && last.parentId === q.parentId) {
      // Consecutive passage children share a group; consecutive
      // standalone questions share one flat grid segment.
      last.items.push({ q, i });
    } else {
      paletteSegments.push({
        key: q.parentId ? `passage-${q.parentId}-${i}` : `q-${q.id}`,
        parentId: q.parentId,
        title: q.passage ? passageTitle(q.passage, locale) : '',
        items: [{ q, i }],
      });
    }
  });
  const paletteButton = (q: RunnerQuestion, i: number) => {
    const done = isDone(q);
    return (
      <button key={q.id} type="button" onClick={() => go(i)}
        className={`${done ? 'answered' : ''}${i === index ? ' current' : ''}`}
        aria-current={i === index ? 'true' : undefined}
        aria-label={`${t('exam.question', { n: fmt(locale, i + 1) })} — ${done ? t('exam.answered') : t('exam.unanswered')}${flagged.has(q.id) ? `, ${t('exam.flagged')}` : ''}`}>
        {fmt(locale, i + 1)}
        {flagged.has(q.id) && <span className="flag-dot" aria-hidden="true" />}
      </button>
    );
  };
  const palette = (
    <>
      <p className="u-small u-text-2 num" role="status">
        {t('exam.progress', {
          answered: fmt(locale, answeredCount),
          total: fmt(locale, attempt.questions.length),
        })}
        {flagged.size > 0 && ` · ${t('exam.flagged')}: ${fmt(locale, flagged.size)}`}
      </p>
      <div className="palette-groups">
        {paletteSegments.map((segment) => segment.parentId ? (
          <div key={segment.key} className="palette-group">
            <button type="button" className="palette-group-head"
              onClick={() => go(segment.items[0].i)}
              aria-label={t('exam.passagePaletteGroup', {
                from: fmt(locale, segment.items[0].i + 1),
                to: fmt(locale, segment.items[segment.items.length - 1].i + 1),
              })}>
              <Icon name="bookOpen" size={15} />
              <span className="u-grow u-min-w-0">
                {segment.title || t('passage.label')}
                {' · '}
                {t('exam.passagePaletteGroup', {
                  from: fmt(locale, segment.items[0].i + 1),
                  to: fmt(locale, segment.items[segment.items.length - 1].i + 1),
                })}
              </span>
              <span className="num u-text-2">
                {t('exam.passagePaletteAnswered', {
                  answered: fmt(locale,
                    segment.items.filter(({ q }) => isDone(q)).length),
                  total: fmt(locale, segment.items.length),
                })}
              </span>
            </button>
            <div className="palette">
              {segment.items.map(({ q, i }) => paletteButton(q, i))}
            </div>
          </div>
        ) : (
          <div key={segment.key} className="palette">
            {segment.items.map(({ q, i }) => paletteButton(q, i))}
          </div>
        ))}
      </div>
      <div className="legend">
        <span><Icon name="checkCircle" size={15} /> {t('exam.answered')}</span>
        <span><Icon name="eyeOff" size={15} /> {t('exam.unanswered')}</span>
        <span><Icon name="flag" size={15} /> {t('exam.flagged')}</span>
        <span><Icon name="target" size={15} /> {t('exam.legend.current')}</span>
      </div>
    </>
  );

  return (
    <div className={`page exam-shell${focusMode ? ' focus-mode' : ''}${fontStep === 2 ? ' large-text' : fontStep === 0 ? ' small-text' : ''}`}
      style={{ fontSize: `${fontScale}rem` }}>
      <header className="page-head exam-hideable">
        <div>
          <h1 className="visually-hidden">{t('exam.title')}</h1>
          <p className="ds-stat-value" aria-hidden="true">{t('exam.title')}</p>
          <p className="num">
            {t(isPractice ? 'exam.modePractice'
              : attempt.mode === 'scheduled' ? 'exam.modeScheduled'
              : attempt.mode === 'model_test' ? 'exam.modeModel' : 'exam.modeExam')}
            {' · '}{t('exam.progress', {
              answered: fmt(locale, answeredCount),
              total: fmt(locale, attempt.questions.length),
            })}
          </p>
        </div>
      </header>
      <ToastStack items={toasts} />
      {isDemo && <div className="alert ok" role="status">{t('exam.demo')}</div>}
      {!online && (
        <div className="alert warn" role="status">
          <Icon name="alert" size={18} /><span>{t('exam.offlineSave')}</span>
        </div>
      )}
      <div className="exam-top">
        <ExamTimer deadlineAt={attempt.deadlineAt} offsetRef={offsetRef}
          onExpire={() => void submit()} />
        <span className="exam-mode-badge">
          <Badge tone={isPractice ? 'info' : 'accent'}>
            {t(isPractice ? 'exam.modePractice'
              : attempt.mode === 'scheduled' ? 'exam.modeScheduled'
              : attempt.mode === 'model_test' ? 'exam.modeModel' : 'exam.modeExam')}
          </Badge>
        </span>
        <div className="u-grow exam-progress">
          <ProgressBar value={attempt.questions.length
            ? (answeredCount / attempt.questions.length) * 100 : 0}
            ariaLabel={t('exam.progress', {
              answered: fmt(locale, answeredCount),
              total: fmt(locale, attempt.questions.length),
            })} />
        </div>
        <span className="save-status" role="status" title={saveLabel}>
          <Icon name={saveState === 'saved' ? 'checkCircle' : 'refresh'} size={15} />
          <span className="save-status-text">{saveLabel}</span>
        </span>
        <div className="exam-top-icons u-row">
          <button type="button" className="icon-btn" aria-pressed={focusMode}
            aria-label={focusMode ? t('exam.focusOff') : t('exam.focusOn')}
            title={t('exam.focus')} onClick={() => setFocusMode((v) => !v)}>
            <Icon name="focus" size={20} />
          </button>
          <button type="button" className="icon-btn" aria-label={t('exam.fontSize')}
            title={t('exam.fontSize')}
            onClick={() => setFontStep((s) => (s + 1) % 3)}>
            <Icon name="type" size={20} />
          </button>
          <button type="button" className="icon-btn" aria-label={t('exam.paletteOpen')}
            title={t('exam.palette')} onClick={() => setPaletteOpen(true)}>
            <Icon name="grid" size={20} />
          </button>
          <button type="button" className="icon-btn" aria-label={t('common.back')}
            title={t('common.back')} onClick={() => setLeaveOpen(true)}>
            <Icon name="logout" size={20} />
          </button>
        </div>
      </div>

      <div className={`exam-question-layout u-mt-4${question.passage ? ' has-passage' : ''}`}>
      {question.passage && (
        <PassagePanel key={question.parentId} passage={question.passage}
          collapsible meta={groupSiblings.length > 0 ? (
            <Badge tone="neutral">
              {t('exam.passagePosition', {
                n: fmt(locale, groupPosition + 1),
                total: fmt(locale, groupSiblings.length),
              })}
            </Badge>
          ) : undefined} />
      )}
      <section className="ds-panel exam-question-card">
        <p className="u-row u-small u-text-2">
          <strong>
            {t('exam.question', { n: fmt(locale, index + 1) })}
            {' · '}{t('exam.progress', {
              answered: fmt(locale, answeredCount),
              total: fmt(locale, attempt.questions.length),
            })}
          </strong>
          {question.difficulty && <StatusBadge value={question.difficulty} />}
          <Badge icon="target">{marksLabel(t, locale, question.marks)}</Badge>
          {question.negative > 0 && (
            <Badge tone="warning">
              {t('exam.negativeMarks', { count: fmt(locale, question.negative, 2) })}
            </Badge>
          )}
          {question.source && <Badge>{t('exam.source', { source: question.source })}</Badge>}
          {question.type === 'multiple_choice' && <Badge tone="info">{t('exam.multiHint')}</Badge>}
          {question.type === 'true_false' && <Badge tone="info">{t('exam.trueFalseHint')}</Badge>}
          {groupSiblings.length > 0 && (
            <Badge tone="accent" icon="bookOpen">
              {t('exam.passagePosition', {
                n: fmt(locale, groupPosition + 1),
                total: fmt(locale, groupSiblings.length),
              })}
            </Badge>
          )}
        </p>
        <fieldset className="options">
          <legend className="question-text" id="exam-question-legend"><MathText text={question.text} /></legend>
          {question.imageUrl && (
            <button type="button" className="btn ghost question-image-btn"
              aria-label={t('exam.imageAlt')} onClick={() => setImageZoom(question.imageUrl)}>
              <SafeImage src={question.imageUrl} alt={t('exam.imageAlt')} />
            </button>
          )}
          {question.type === 'numeric' ? (
            <label className="field">
              <span>{t('exam.numericLabel')}
                {question.numericUnit
                  ? ` (${t('passage.numericUnit', { unit: question.numericUnit })})`
                  : ''}</span>
              <input type="number" step="any" inputMode="decimal"
                value={numeric[question.id] ?? ''}
                placeholder={t('exam.numericHint')}
                onChange={(e) => {
                  setNumeric((n) => ({ ...n, [question.id]: e.target.value }));
                  if (isPractice) {
                    setPracticeSeen((s) => new Set(s).add(question.id));
                    setReveals((r) => { const next = { ...r }; delete next[question.id]; return next; });
                  }
                  queueSave();
                }} />
            </label>
          ) : (
            <div role={question.type === 'multiple_choice' ? 'group' : 'radiogroup'}
              aria-labelledby="exam-question-legend" className="options-list"
              onKeyDown={(e) => {
                if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
                e.preventDefault();
                const btns = [...e.currentTarget.querySelectorAll<HTMLButtonElement>('[data-option]')];
                const cur = btns.indexOf(document.activeElement as HTMLButtonElement);
                const next = btns[(cur + (e.key === 'ArrowDown' ? 1 : -1) + btns.length) % btns.length];
                next?.focus();
                if (question.type !== 'multiple_choice' && next) choose(next.dataset.option ?? '');
              }}>
              {question.options.map((opt, i) => (
                <button key={opt.id} type="button" data-option={opt.id}
                  role={question.type === 'multiple_choice' ? 'checkbox' : 'radio'}
                  tabIndex={question.type === 'multiple_choice'
                    || selected.includes(opt.id)
                    || (selected.length === 0 && i === 0) ? 0 : -1}
                  className={`option${reveals[question.id]?.correctIds.includes(opt.id)
                    ? ' practice-correct' : reveals[question.id] && selected.includes(opt.id)
                      ? ' practice-wrong' : ''}`}
                  aria-checked={selected.includes(opt.id)}
                  onClick={() => choose(opt.id)}>
                  <span className="key num" aria-hidden="true">{fmt(locale, i + 1)}</span>
                  <span className="u-grow">
                    <MathText text={opt.text} />
                    {opt.imageUrl && (
                      <SafeImage src={opt.imageUrl} alt={t('exam.optionImageAlt')} />
                    )}
                  </span>
                  {reveals[question.id]?.correctIds.includes(opt.id)
                    ? <Icon name="checkCircle" size={19} />
                    : selected.includes(opt.id) && <Icon name="checkCircle" size={19} />}
                </button>
              ))}
            </div>
          )}
        </fieldset>
        {isPractice && practiceSeen.has(question.id)
          && (selected.length > 0 || (numeric[question.id] ?? '') !== '') && (
          reveals[question.id] ? (
            <div className={`alert ${reveals[question.id].isCorrect ? 'ok' : 'warn'}`} role="status">
              <Icon name={reveals[question.id].isCorrect ? 'checkCircle' : 'alert'} size={18} />
              <span>
                <strong>{t(reveals[question.id].isCorrect
                  ? 'exam.practiceCorrect' : 'exam.practiceWrong')}</strong>
                {reveals[question.id].correctNumeric && (
                  <> {t('exam.practiceCorrectNumeric',
                    { value: reveals[question.id].correctNumeric })}</>
                )}
                {reveals[question.id].explanation && (
                  <span className="u-stack-2 u-mt-2">
                    <strong>{t('result.explanation')}:</strong>{' '}
                    <MathText text={reveals[question.id].explanation} />
                  </span>
                )}
              </span>
            </div>
          ) : (
            <div className="alert info" role="status">
              <Icon name="bookOpen" size={18} />
              <span>
                <strong>{t('exam.practiceChosen')}.</strong> {t('exam.practiceRevealBody')}
              </span>
              {!isDemo && (
                <Button size="sm" icon="eye" loading={checking}
                  onClick={() => void practiceCheck()}>
                  {checking ? t('exam.practiceChecking') : t('exam.practiceCheck')}
                </Button>
              )}
            </div>
          )
        )}
        <div className="exam-actions exam-actions-main sticky-mobile">
          <Button variant="secondary" icon="chevronLeft" disabled={index === 0}
            onClick={() => go(index - 1)}>{t('common.previous')}</Button>
          <Button variant={flagged.has(question.id) ? 'primary' : 'secondary'} icon="flag"
            aria-pressed={flagged.has(question.id)} onClick={toggleFlag}>
            {flagged.has(question.id) ? t('exam.flagged') : t('exam.flag')}
          </Button>
          {!isDemo && (
            <FavouriteButton questionId={question.id}
              initial={favouriteIds.has(question.id)} />
          )}
          {!isDemo && <ReportButton questionId={question.id} />}
          {(selected.length > 0 || (numeric[question.id] ?? '') !== '') && (
            <Button variant="ghost" size="sm" icon="x" onClick={clearAnswer}>
              {t('exam.clearAnswer')}
            </Button>
          )}
          <span className="spacer" />
          {index < attempt.questions.length - 1 ? (
            <Button onClick={() => go(index + 1)}>
              {t('common.next')}<Icon name="chevronRight" size={17} />
            </Button>
          ) : (
            <Button icon="check" loading={submitting} onClick={() => setSubmitOpen(true)}>
              {t('common.submit')}
            </Button>
          )}
        </div>
        <div className="exam-actions exam-actions-secondary exam-hideable">
          <Button variant="ghost" size="sm" icon="grid" onClick={() => setPaletteOpen(true)}>
            {t('exam.palette')}
          </Button>
          <Button variant="ghost" size="sm" icon="check" loading={submitting}
            onClick={() => setSubmitOpen(true)}>
            {t('common.submit')}
          </Button>
          {!isDemo && (
            <Button variant="ghost" size="sm" icon="ban" onClick={() => setAbandonOpen(true)}>
              {t('exam.abandon')}
            </Button>
          )}
          <span className="u-meta exam-shortcuts" title={t('exam.shortcutsTitle')}>{t('exam.shortcutsBody')}</span>
        </div>
      </section>
      </div>

      <section className="ds-panel exam-hideable exam-palette-inline u-mt-4" aria-label={t('exam.palette')}>
        <div className="ds-panel-head">
          <h2 className="ds-panel-title">{t('exam.palette')}</h2>
        </div>
        {palette}
      </section>

      <BottomSheet open={paletteOpen} onClose={() => setPaletteOpen(false)}
        titleKey="exam.palette">
        {palette}
        <div className="exam-actions palette-sheet-foot">
          <Button icon="check" loading={submitting}
            onClick={() => { setPaletteOpen(false); setSubmitOpen(true); }}>
            {t('common.submit')}
          </Button>
          <Button variant="secondary" onClick={() => setPaletteOpen(false)}>
            {t('common.close')}
          </Button>
        </div>
      </BottomSheet>

      <Modal open={submitOpen} onClose={() => setSubmitOpen(false)} titleKey="exam.submitTitle">
        <div className="ds-stat-panel u-mb-4">
          <div>
            <p className="ds-stat-label">{t('exam.answered')}</p>
            <p className="ds-stat-value num">{fmt(locale, answeredCount)}</p>
          </div>
          <div>
            <p className="ds-stat-label">{t('exam.unanswered')}</p>
            <p className="ds-stat-value num">
              {fmt(locale, attempt.questions.length - answeredCount)}
            </p>
          </div>
          <div>
            <p className="ds-stat-label">{t('exam.flagged')}</p>
            <p className="ds-stat-value num">{fmt(locale, flagged.size)}</p>
          </div>
          <div>
            <p className="ds-stat-label">{t('exam.totalQuestions')}</p>
            <p className="ds-stat-value num">{fmt(locale, attempt.questions.length)}</p>
          </div>
        </div>
        <p className="u-text-2">
          {t('exam.submitBody', {
            answered: fmt(locale, answeredCount),
            unanswered: fmt(locale, attempt.questions.length - answeredCount),
            flagged: fmt(locale, flagged.size),
          })}
        </p>
        <div className="exam-actions">
          <Button icon="check" loading={submitting} onClick={() => void submit()}>
            {submitting ? t('exam.submitting') : t('exam.submitYes')}
          </Button>
          <Button variant="secondary" onClick={() => setSubmitOpen(false)}>
            {t('exam.keepGoing')}
          </Button>
        </div>
      </Modal>
      <ConfirmDialog open={abandonOpen} titleKey="exam.abandonTitle"
        messageKey="exam.abandonBody" confirmKey="exam.abandonYes"
        onCancel={() => setAbandonOpen(false)}
        onConfirm={async () => {
          setAbandonOpen(false);
          try {
            await api(`/exams/attempts/${attempt.id}/abandon`, { method: 'POST', body: {} });
            try {
              localStorage.removeItem(`ph-draft-${attempt.id}`);
              localStorage.removeItem('ph-last-attempt');
            } catch { /* ignore */ }
            dirtyRef.current = false;
            push(t('exam.abandoned'));
            navigate('/dashboard');
          } catch (e) { push(errText(t, e), 'danger'); }
        }} />
      <ConfirmDialog open={leaveOpen} titleKey="exam.leaveTitle"
        messageKey="exam.leaveBody" confirmKey="exam.leaveYes" danger={false}
        onCancel={() => setLeaveOpen(false)}
        onConfirm={async () => {
          setLeaveOpen(false);
          await autosave();
          dirtyRef.current = false;
          navigate('/dashboard');
        }} />
      <Modal open={!!imageZoom} onClose={() => setImageZoom('')} titleKey="exam.imageAlt" wide>
        {imageZoom && <SafeImage src={imageZoom} alt={t('exam.imageAlt')} eager />}
      </Modal>
    </div>
  );
}
