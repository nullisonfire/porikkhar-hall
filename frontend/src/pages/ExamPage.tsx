import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useApp } from '../context/AppContext';
import { api, ApiError } from '../lib/api';
import type { Attempt } from '../lib/types';
import { formatDuration, remainingMs, timerTone } from '../lib/logic';
import { ErrorState, Skeleton } from '../components/ui';
import { formatNumber } from '../i18n/messages';
import { autosavePayload, mapAttempt } from '../lib/contract';
import type { RawAttempt } from '../lib/contract';

type SaveState = 'saved' | 'saving' | 'offline';
const demoAttempt = (): Attempt => ({
  id: 'demo', mode: 'exam', status: 'in_progress',
  started_at: new Date().toISOString(),
  deadline_at: new Date(Date.now() + 10 * 60_000).toISOString(),
  server_now: new Date().toISOString(),
  questions: [1, 2, 3].map((n) => ({
    id: `demo-q${n}`, position: n, marks: 1,
    text: `ডেমো প্রশ্ন ${n}: সঠিক উত্তরটি বেছে নিন। (Demo question ${n})`,
    options: ['ক', 'খ', 'গ', 'ঘ'].map((label, i) => ({
      id: `demo-q${n}-o${i}`, text: `বিকল্প ${label} / Option ${label}`,
    })),
  })),
});

export function ExamPage({ attemptId }: { attemptId: string }) {
  const { t, locale, navigate, online } = useApp();
  const isDemo = attemptId === 'demo';
  const [attempt, setAttempt] = useState<Attempt | null>(null);
  const [error, setError] = useState<unknown>(null);
  const [index, setIndex] = useState(0);
  const [answers, setAnswers] = useState<Record<string, string | null>>({});
  const [flagged, setFlagged] = useState<Set<string>>(new Set());
  const [saveState, setSaveState] = useState<SaveState>('saved');
  const [focusMode, setFocusMode] = useState(false);
  const [largeText, setLargeText] = useState(false);
  const [remaining, setRemaining] = useState(0);
  const [announced, setAnnounced] = useState('');
  const offsetRef = useRef(0);
  const dirtyRef = useRef(false);
  const saveTimer = useRef<number | undefined>(undefined);
  const stateRef = useRef({ answers, flagged, index });
  stateRef.current = { answers, flagged, index };

  const load = useCallback(() => {
    setError(null);
    const apply = (a: Attempt) => {
      offsetRef.current = Date.parse(a.server_now) - Date.now();
      setAttempt(a);
      // Local draft (tab-kill survival) merges under server state.
      let draft: { answers?: Record<string, string | null>; flagged?: string[]; index?: number } = {};
      try { draft = JSON.parse(localStorage.getItem(`ph-draft-${a.id}`) ?? '{}'); } catch { /* ignore */ }
      setAnswers({ ...draft.answers, ...a.answers });
      setFlagged(new Set([...(draft.flagged ?? []), ...(a.flagged ?? [])]));
      setIndex(a.current_index ?? draft.index ?? 0);
    };
    if (isDemo) { apply(demoAttempt()); return; }
    api<{ attempt: RawAttempt }>(`/exams/attempts/${attemptId}`)
      .then((d) => apply(mapAttempt(d.attempt, locale))).catch(setError);
  }, [attemptId, isDemo, locale]);
  useEffect(load, [load]);

  const persistDraft = useCallback(() => {
    if (!attempt) return;
    try {
      localStorage.setItem(`ph-draft-${attempt.id}`, JSON.stringify({
        answers: stateRef.current.answers,
        flagged: [...stateRef.current.flagged],
        index: stateRef.current.index,
      }));
    } catch { /* storage full/private: server autosave still runs */ }
  }, [attempt]);

  const autosave = useCallback(async () => {
    if (!attempt || isDemo) { setSaveState('saved'); dirtyRef.current = false; return; }
    if (!navigator.onLine) { setSaveState('offline'); return; }
    setSaveState('saving');
    try {
      const res = await api<{ server_now: string }>(`/exams/attempts/${attempt.id}/autosave`, {
        method: 'POST',
        body: autosavePayload(
          attempt.questions.map((q) => q.id),
          stateRef.current.answers, stateRef.current.flagged),
      });
      offsetRef.current = Date.parse(res.server_now) - Date.now();
      dirtyRef.current = false;
      setSaveState('saved');
    } catch { setSaveState('offline'); /* draft kept locally, retried on reconnect */ }
  }, [attempt, isDemo]);

  const queueSave = useCallback(() => {
    dirtyRef.current = true;
    persistDraft();
    setSaveState(navigator.onLine ? 'saving' : 'offline');
    window.clearTimeout(saveTimer.current);
    saveTimer.current = window.setTimeout(() => void autosave(), 700);
  }, [autosave, persistDraft]);

  // Resync when connectivity returns.
  useEffect(() => { if (online && dirtyRef.current) void autosave(); }, [online, autosave]);

  const submit = useCallback(async () => {
    if (!attempt) return;
    if (isDemo) { navigate('/results/demo'); return; }
    try {
      await autosave();
      await api(`/exams/attempts/${attempt.id}/submit`, {
        method: 'POST', body: { idempotency_key: `submit-${attempt.id}` },
        idempotencyKey: `submit-${attempt.id}`, // exactly-once grading (T3)
      });
      try { localStorage.removeItem(`ph-draft-${attempt.id}`); } catch { /* ignore */ }
      dirtyRef.current = false;
      navigate(`/results/${attempt.id}`);
    } catch (e) { setError(e); }
  }, [attempt, autosave, isDemo, navigate]);

  // Server-deadline countdown: derived from wall clock each tick, so
  // background-tab throttling and refresh grant no extra time (T4).
  useEffect(() => {
    if (!attempt) return;
    const deadline = Date.parse(attempt.deadline_at);
    const tick = () => {
      const secs = Math.ceil(remainingMs(deadline, offsetRef.current) / 1000);
      setRemaining(secs);
      if (secs === 300) setAnnounced(t('exam.timeWarning5'));
      if (secs === 60) setAnnounced(t('exam.timeWarning1'));
      if (secs <= 0) void submit();
    };
    tick();
    const id = window.setInterval(tick, 500);
    return () => window.clearInterval(id);
  }, [attempt, submit, t]);

  // Leave guard while unsynced.
  useEffect(() => {
    const guard = (e: BeforeUnloadEvent) => {
      if (dirtyRef.current) { e.preventDefault(); e.returnValue = ''; }
    };
    window.addEventListener('beforeunload', guard);
    return () => window.removeEventListener('beforeunload', guard);
  }, []);

  const question = attempt?.questions[index];
  const answeredCount = useMemo(
    () => Object.values(answers).filter(Boolean).length, [answers]);

  const choose = useCallback((optionId: string) => {
    if (!question) return;
    setAnswers((a) => ({ ...a, [String(question.id)]: optionId }));
    queueSave();
  }, [question, queueSave]);

  const toggleFlag = useCallback(() => {
    if (!question) return;
    setFlagged((f) => {
      const next = new Set(f);
      const qid = String(question.id);
      if (next.has(qid)) next.delete(qid); else next.add(qid);
      return next;
    });
    queueSave();
  }, [question, queueSave]);

  const go = useCallback((next: number) => {
    if (!attempt) return;
    setIndex(Math.min(attempt.questions.length - 1, Math.max(0, next)));
    queueSave();
  }, [attempt, queueSave]);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if ((e.target as HTMLElement)?.tagName === 'INPUT') return;
      if (e.key >= '1' && e.key <= '4') {
        const opt = question?.options[Number(e.key) - 1];
        if (opt) choose(String(opt.id));
      } else if (e.key === 'ArrowRight') go(index + 1);
      else if (e.key === 'ArrowLeft') go(index - 1);
      else if (e.key.toLowerCase() === 'm') toggleFlag();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [question, index, choose, go, toggleFlag]);

  if (error && !attempt) return <ErrorState error={error} onRetry={load} />;
  if (!attempt || !question) return <Skeleton rows={5} />;
  const tone = timerTone(remaining);
  const saveLabel = saveState === 'saved' ? t('exam.saved')
    : saveState === 'saving' ? t('exam.saving') : t('exam.offlineSave');

  return (
    <div className={`page exam-shell${focusMode ? ' focus-mode' : ''}${largeText ? ' large-text' : ''}`}>
      {isDemo && <div className="alert ok" role="status">{t('exam.demo')}</div>}
      {error instanceof ApiError && <div className="alert error" role="alert">{t(error.messageKey)}</div>}
      <div className="exam-top">
        <span className={`timer ${tone}`} role="timer"
          aria-label={t('exam.timeLeft', { time: formatDuration(remaining) })}>
          {formatDuration(remaining)}
        </span>
        <div className="progress" role="progressbar" aria-valuemin={0}
          aria-valuemax={attempt.questions.length} aria-valuenow={answeredCount}
          aria-label={t('exam.answered')}>
          <div style={{ transform: `scaleX(${attempt.questions.length ? answeredCount / attempt.questions.length : 0})`, width: '100%' }} />
        </div>
        <span className="save-status" role="status">{saveLabel}</span>
        <button type="button" className="btn secondary" aria-pressed={focusMode}
          onClick={() => setFocusMode((v) => !v)}>{t('exam.focus')}</button>
        <button type="button" className="btn secondary" aria-pressed={largeText}
          aria-label={t('exam.fontSize')} onClick={() => setLargeText((v) => !v)}>A+</button>
      </div>
      <p className="visually-hidden" aria-live="polite">{announced}</p>

      <section className="card" style={{ marginTop: 16 }}>
        <p className="muted">
          {t('exam.question', { n: formatNumber(locale, index + 1) })} ·{' '}
          {t('common.of', { a: formatNumber(locale, answeredCount), b: formatNumber(locale, attempt.questions.length) })}{' '}
          {t('exam.answered')}
        </p>
        <fieldset className="options">
          <legend className="question-text">{question.text}</legend>
          {question.image_url && <img src={question.image_url} alt="" loading="lazy" style={{ maxWidth: '100%' }} />}
          {question.options.map((opt, i) => (
            <button key={opt.id} type="button" role="radio" className="option"
              aria-checked={answers[String(question.id)] === String(opt.id)}
              onClick={() => choose(String(opt.id))}>
              <span className="key" aria-hidden="true">{formatNumber(locale, i + 1)}</span>
              <span>{opt.text}</span>
            </button>
          ))}
        </fieldset>
        <div className="exam-actions">
          <button type="button" className="btn secondary" disabled={index === 0}
            onClick={() => go(index - 1)}>{t('common.previous')}</button>
          <button type="button" className="btn secondary" aria-pressed={flagged.has(String(question.id))}
            onClick={toggleFlag}>
            {flagged.has(String(question.id)) ? `⚑ ${t('exam.flagged')}` : `⚑ ${t('exam.flag')}`}
          </button>
          <span className="spacer" />
          {index < attempt.questions.length - 1 ? (
            <button type="button" className="btn" onClick={() => go(index + 1)}>{t('common.next')}</button>
          ) : (
            <button type="button" className="btn" onClick={() => {
              if (window.confirm(t('exam.submitConfirm', {
                answered: formatNumber(locale, answeredCount),
                flagged: formatNumber(locale, flagged.size),
              }))) void submit();
            }}>{t('common.submit')}</button>
          )}
        </div>
        <p className="muted exam-hideable">{t('exam.shortcuts')}</p>
      </section>

      <section className="card exam-hideable" style={{ marginTop: 16 }} aria-label={t('exam.palette')}>
        <h2 style={{ marginTop: 0 }}>{t('exam.palette')}</h2>
        <div className="palette">
          {attempt.questions.map((q, i) => (
            <button key={q.id} type="button" onClick={() => go(i)}
              className={`${answers[String(q.id)] ? 'answered' : ''}${i === index ? ' current' : ''}`}
              aria-current={i === index ? 'true' : undefined}
              aria-label={`${t('exam.question', { n: formatNumber(locale, i + 1) })} — ${answers[String(q.id)] ? t('exam.answered') : t('exam.unanswered')}${flagged.has(String(q.id)) ? `, ${t('exam.flagged')}` : ''}`}>
              {formatNumber(locale, i + 1)}
              {flagged.has(String(q.id)) && <span className="flag-dot" aria-hidden="true" />}
            </button>
          ))}
        </div>
        <div className="legend">
          <span>■ {t('exam.answered')}</span>
          <span>□ {t('exam.unanswered')}</span>
          <span>⚑ {t('exam.flagged')}</span>
          <span>◎ {t('exam.legend.current')}</span>
        </div>
      </section>
    </div>
  );
}
