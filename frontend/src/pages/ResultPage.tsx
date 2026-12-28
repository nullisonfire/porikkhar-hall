// Slice B results: progress ring + count-up + celebration, time/accuracy/
// avg cards, subject & chapter breakdown bars, filtered option-level review
// with explanations, favourite/report from review, retry-wrong, share/copy.
import { useEffect, useMemo, useRef, useState } from 'react';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';
import { countUpValue, prefersReducedMotion } from '../lib/logic';
import {
  Badge, Button, EmptyState, ErrorState, MathText, PageHeader,
  SafeImage, SegmentedControl, Skeleton, StatCard, StatusBadge, ToastStack,
  useToasts,
} from '../components/ui';
import { BarChart, ProgressRing } from '../components/charts';
import { Icon } from '../components/icons';
import { localized, num, str, unwrapList, unwrapRecord } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import {
  copyText, errText, FavouriteButton, fmt, ReportButton, useSoftFetch,
} from './student-shared';

function useCountUp(target: number, durationMs = 900): number {
  const reduced = () => prefersReducedMotion()
    || document.documentElement.dataset.motion === 'reduced';
  const [value, setValue] = useState(() => (reduced() ? target : 0));
  const raf = useRef(0);
  useEffect(() => {
    if (reduced()) { setValue(target); return; }
    const start = performance.now();
    const step = (now: number) => {
      const progress = (now - start) / durationMs;
      setValue(countUpValue(target, progress));
      if (progress < 1) raf.current = requestAnimationFrame(step);
    };
    raf.current = requestAnimationFrame(step);
    return () => cancelAnimationFrame(raf.current);
  }, [target, durationMs]);
  return value;
}

interface ReviewQ {
  id: string; text: string; type: string; difficulty: string;
  subjectId: string; chapterId: string; imageUrl: string;
  options: { id: string; text: string }[];
  selected: string[]; correct: string[]; explanation: string;
  awarded: number | null; isCorrect: boolean | null;
  numericSelected: string; numericCorrect: string;
}
interface Result {
  id: string; status: string; mode: string; score: number; total: number;
  correct: number; wrong: number; skipped: number;
  startedAt: string; submittedAt: string; review: ReviewQ[];
}

function parseResult(raw: Rec, locale: 'bn' | 'en'): Result {
  return {
    id: str(raw.id), status: str(raw.status), mode: str(raw.mode),
    score: num(raw.score), total: num(raw.max_score),
    correct: num(raw.correct_count), wrong: num(raw.wrong_count),
    skipped: num(raw.skipped_count),
    startedAt: str(raw.started_at), submittedAt: str(raw.submitted_at),
    review: (Array.isArray(raw.questions) ? raw.questions as Rec[] : []).map((q) => ({
      id: str(q.id), text: localized(q, 'body', locale),
      type: str(q.type), difficulty: str(q.difficulty),
      subjectId: str(q.subject_id), chapterId: str(q.chapter_id),
      imageUrl: str(q.image_url),
      options: (Array.isArray(q.options) ? q.options as Rec[] : []).map((o) => ({
        id: str(o.id), text: localized(o, 'body', locale),
      })),
      selected: Array.isArray(q.selected_option_ids) ? q.selected_option_ids.map(String) : [],
      correct: Array.isArray(q.correct_option_ids) ? q.correct_option_ids.map(String) : [],
      explanation: localized(q, 'explanation', locale),
      awarded: q.awarded_marks === null || q.awarded_marks === undefined
        ? null : num(q.awarded_marks),
      isCorrect: typeof q.is_correct === 'boolean' ? q.is_correct : null,
      numericSelected: q.selected_numeric_answer === null
        || q.selected_numeric_answer === undefined ? '' : str(q.selected_numeric_answer),
      numericCorrect: q.correct_numeric_answer === null
        || q.correct_numeric_answer === undefined ? '' : str(q.correct_numeric_answer),
    })),
  };
}

const demoResult = (): Result => ({
  id: 'demo', status: 'graded', mode: 'practice', score: 2, total: 3,
  correct: 2, wrong: 1, skipped: 0,
  startedAt: new Date(Date.now() - 180_000).toISOString(),
  submittedAt: new Date().toISOString(),
  review: [1, 2, 3].map((n) => ({
    id: `demo-q${n}`, text: `ডেমো প্রশ্ন ${n} (Demo question ${n})`,
    type: 'single_choice', difficulty: 'easy', subjectId: '', chapterId: '',
    imageUrl: '',
    options: ['ক', 'খ', 'গ', 'ঘ'].map((label, i) => ({
      id: `demo-q${n}-o${i}`, text: `বিকল্প ${label}`,
    })),
    selected: [`demo-q${n}-o0`],
    correct: [`demo-q${n}-o${n === 3 ? 1 : 0}`],
    explanation: 'ডেমো ব্যাখ্যা — আসল পরীক্ষায় সার্ভার থেকে আসবে।',
    awarded: n === 3 ? 0 : 1, isCorrect: n !== 3,
    numericSelected: '', numericCorrect: '',
  })),
});

type Filter = 'all' | 'wrong' | 'correct' | 'skipped';
const outcome = (q: ReviewQ): Filter =>
  q.selected.length === 0 && q.numericSelected === '' ? 'skipped'
    : q.isCorrect === true
      || (q.correct.length > 0 && q.selected.length === q.correct.length
        && q.selected.every((s) => q.correct.includes(s)))
      ? 'correct' : 'wrong';

export function ResultPage({ attemptId }: { attemptId: string }) {
  const { t, locale, navigate } = useApp();
  const [toasts, push] = useToasts();
  const [result, setResult] = useState<Result | null>(null);
  const [error, setError] = useState<unknown>(null);
  const [filter, setFilter] = useState<Filter>('all');
  const [retrying, setRetrying] = useState(false);
  const subjects = useSoftFetch('/catalog/subjects?per_page=50');
  const chapters = useSoftFetch('/catalog/chapters?per_page=50');
  const subjectName = useMemo(() => {
    const map = new Map<string, string>();
    (subjects.data ? unwrapList(subjects.data).items : [])
      .forEach((s) => map.set(str(s.id), localized(s, 'name', locale)));
    return map;
  }, [subjects.data, locale]);
  const chapterName = useMemo(() => {
    const map = new Map<string, string>();
    (chapters.data ? unwrapList(chapters.data).items : [])
      .forEach((c) => map.set(str(c.id), localized(c, 'name', locale)));
    return map;
  }, [chapters.data, locale]);

  const load = () => {
    setError(null);
    if (attemptId === 'demo') { setResult(demoResult()); return; }
    api<Rec>(`/exams/attempts/${attemptId}`)
      .then((d) => setResult(parseResult(unwrapRecord(d, 'attempt', 'data'), locale)))
      .catch(setError);
  };
  useEffect(load, [attemptId, locale]); // eslint-disable-line react-hooks/exhaustive-deps
  const shownScore = useCountUp(result?.score ?? 0);

  if (error) return <ErrorState error={error} onRetry={load} />;
  if (!result) return <Skeleton rows={5} variant="cards" />;
  if (result.status !== 'graded') {
    return (
      <EmptyState icon="timer" titleKey="result.notGradedTitle" bodyKey="result.notGradedBody"
        action={result.status === 'in_progress' ? (
          <Button icon="play" onClick={() => navigate(`/exam/${result.id}`)}>
            {t('result.resumeExam')}
          </Button>
        ) : (
          <Button icon="play" onClick={() => navigate('/exam/setup')}>{t('result.newExam')}</Button>
        )} />
    );
  }

  const pct = result.total ? Math.round((result.score / result.total) * 100) : 0;
  const accuracy = result.correct + result.wrong > 0
    ? Math.round((result.correct / (result.correct + result.wrong)) * 100) : 0;
  const seconds = result.startedAt && result.submittedAt
    ? Math.max(0, Math.round(
      (Date.parse(result.submittedAt) - Date.parse(result.startedAt)) / 1000)) : null;
  const avgSeconds = seconds !== null && result.review.length
    ? Math.round(seconds / result.review.length) : null;
  const celebrate = pct >= 85 ? 'result.celebrateGreat'
    : pct >= 65 ? 'result.celebrateGood'
    : pct >= 40 ? 'result.celebrateOkay' : 'result.celebrateLow';
  const timeLabel = seconds === null ? '—'
    : seconds >= 60
      ? t('result.minutesSeconds', {
        minutes: fmt(locale, Math.floor(seconds / 60)),
        seconds: fmt(locale, seconds % 60),
      })
      : t('result.seconds', { count: fmt(locale, seconds) });

  const breakdown = (key: 'subjectId' | 'chapterId', names: Map<string, string>) => {
    const groups = new Map<string, { answered: number; correct: number }>();
    for (const q of result.review) {
      const id = q[key];
      if (!id) continue;
      const g = groups.get(id) ?? { answered: 0, correct: 0 };
      if (outcome(q) !== 'skipped') g.answered += 1;
      if (outcome(q) === 'correct') g.correct += 1;
      groups.set(id, g);
    }
    return [...groups.entries()]
      .filter(([, g]) => g.answered > 0)
      .map(([id, g]) => ({
        label: names.get(id) || id,
        value: Math.round((g.correct / g.answered) * 100),
        hint: t('analytics.answeredCount', { count: fmt(locale, g.answered) }),
      }))
      .sort((a, b) => a.value - b.value);
  };
  const bySubject = breakdown('subjectId', subjectName);
  const byChapter = breakdown('chapterId', chapterName);
  const filtered = result.review.filter((q) => filter === 'all' || outcome(q) === filter);
  const summaryText = t('result.shareText', {
    score: fmt(locale, result.score, 1), total: fmt(locale, result.total, 1),
    pct: fmt(locale, pct), correct: fmt(locale, result.correct),
    wrong: fmt(locale, result.wrong), skipped: fmt(locale, result.skipped),
  });

  return (
    <div className="page result-reveal" style={{ maxWidth: 860, margin: '0 auto' }}>
      <ToastStack items={toasts} />
      <PageHeader titleKey="result.title" />
      <section className="card" style={{ textAlign: 'center' }}>
        <div className="stagger" aria-hidden="true"
          style={{ display: 'flex', justifyContent: 'center', gap: 10, color: 'var(--warning)' }}>
          <Icon name="sparkles" size={22} />
          <Icon name={pct >= 65 ? 'trophy' : 'target'} size={30} />
          <Icon name="sparkles" size={22} />
        </div>
        <div style={{ display: 'flex', justifyContent: 'center', margin: '12px 0' }}>
          <ProgressRing value={pct} size={168} stroke={14}
            label={`${fmt(locale, Math.round(shownScore * 10) / 10, 1)} / ${fmt(locale, result.total, 1)}`}
            sublabel={`${fmt(locale, pct)}%`}
            ariaLabel={t('result.ringLabel', {
              score: fmt(locale, result.score, 1), total: fmt(locale, result.total, 1),
              pct: fmt(locale, pct),
            })}
            tone={pct >= 70 ? 'success' : pct >= 40 ? 'warning' : 'danger'} />
        </div>
        <p style={{ fontWeight: 700, fontSize: '1.1rem' }}>{t(celebrate)}</p>
        <p style={{ display: 'flex', gap: 8, justifyContent: 'center', flexWrap: 'wrap' }}>
          <Badge tone="success" icon="checkCircle">
            {t('result.correct')}: {fmt(locale, result.correct)}
          </Badge>
          <Badge tone="danger" icon="x">{t('result.wrong')}: {fmt(locale, result.wrong)}</Badge>
          <Badge icon="eyeOff">{t('result.skipped')}: {fmt(locale, result.skipped)}</Badge>
        </p>
        <div className="exam-actions" style={{ justifyContent: 'center' }}>
          {result.wrong > 0 && attemptId !== 'demo' && (
            <Button icon="rotateCcw" loading={retrying} onClick={async () => {
              setRetrying(true);
              try {
                const res = await api<Rec>(
                  `/exams/attempts/${attemptId}/retry-incorrect`,
                  { method: 'POST', body: {} });
                navigate(`/exam/${str(unwrapRecord(res, 'attempt').id)}`);
              } catch (e) { push(errText(t, e), 'danger'); setRetrying(false); }
            }}>{t('result.retryWrong')}</Button>
          )}
          {result.wrong > 0 && (
            <Button variant="secondary" icon="zap"
              onClick={() => navigate('/wrong-questions')}>
              {t('result.wrongDrill')}
            </Button>
          )}
          <Button variant="secondary" icon="play" onClick={() => navigate('/exam/setup')}>
            {t('result.newExam')}
          </Button>
          <Button variant="ghost" icon="dashboard" onClick={() => navigate('/dashboard')}>
            {t('result.dashboard')}
          </Button>
        </div>
        <div className="exam-actions" style={{ justifyContent: 'center' }}>
          <Button variant="ghost" size="sm" icon="send" onClick={async () => {
            const nav = navigator as Navigator & {
              share?: (d: { text: string }) => Promise<void>;
            };
            if (nav.share) {
              try { await nav.share({ text: summaryText }); return; } catch { /* fall through */ }
            }
            push(await copyText(summaryText) ? t('result.copied') : t('stu.copyFailed'));
          }}>{t('result.share')}</Button>
          <Button variant="ghost" size="sm" icon="download"
            onClick={() => window.print()}>{t('result.print')}</Button>
          <Button variant="ghost" size="sm" icon="copy" onClick={async () => {
            push(await copyText(summaryText) ? t('result.copied') : t('stu.copyFailed'));
          }}>{t('result.copySummary')}</Button>
        </div>
      </section>

      <div className="grid cols-3" style={{ marginTop: 20 }}>
        <StatCard icon="target" labelKey="result.accuracy"
          value={`${fmt(locale, accuracy)}%`} tone="success" />
        <StatCard icon="timer" labelKey="result.timeTaken" value={timeLabel} tone="info" />
        <StatCard icon="clock" labelKey="result.avgPerQ"
          value={avgSeconds === null ? '—' : t('result.seconds', { count: fmt(locale, avgSeconds) })} />
      </div>

      {(bySubject.length > 0 || byChapter.length > 0) && (
        <div className="grid cols-2" style={{ marginTop: 20 }}>
          {bySubject.length > 0 && (
            <section className="card">
              <h2 style={{ marginTop: 0 }}>{t('result.breakdownSubject')}</h2>
              <p className="muted">{t('result.breakdownHint')}</p>
              <BarChart ariaLabel={t('result.breakdownSubject')} rows={bySubject} />
            </section>
          )}
          {byChapter.length > 0 && (
            <section className="card">
              <h2 style={{ marginTop: 0 }}>{t('result.breakdownChapter')}</h2>
              <p className="muted">{t('result.breakdownHint')}</p>
              <BarChart ariaLabel={t('result.breakdownChapter')} rows={byChapter} />
            </section>
          )}
        </div>
      )}

      <section className="card" style={{ marginTop: 20 }}>
        <div style={{
          display: 'flex', justifyContent: 'space-between', gap: 12,
          flexWrap: 'wrap', alignItems: 'center',
        }}>
          <h2 style={{ marginTop: 0 }}>{t('result.review')}</h2>
          <SegmentedControl ariaLabel={t('result.review')} value={filter}
            onChange={(v) => setFilter(v as Filter)}
            options={[
              { value: 'all', label: `${t('result.filterAll')} (${fmt(locale, result.review.length)})` },
              { value: 'wrong', label: `${t('result.filterWrong')} (${fmt(locale, result.wrong)})`, icon: 'x' },
              { value: 'correct', label: `${t('result.filterCorrect')} (${fmt(locale, result.correct)})`, icon: 'check' },
              { value: 'skipped', label: `${t('result.filterSkipped')} (${fmt(locale, result.skipped)})`, icon: 'eyeOff' },
            ]} />
        </div>
        {filtered.length === 0
          ? <p className="muted" role="status">{t('result.filterEmpty')}</p>
          : filtered.map((q) => {
            const oc = outcome(q);
            const originalIndex = result.review.indexOf(q);
            return (
              <article className="review-item" key={q.id}>
                <p style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
                  <strong>{fmt(locale, originalIndex + 1)}.</strong>
                  <Badge tone={oc === 'correct' ? 'success' : oc === 'wrong' ? 'danger' : 'neutral'}
                    icon={oc === 'correct' ? 'checkCircle' : oc === 'wrong' ? 'x' : 'eyeOff'}>
                    {t(oc === 'correct' ? 'result.correct'
                      : oc === 'wrong' ? 'result.wrong' : 'result.skipped')}
                  </Badge>
                  {q.difficulty && <StatusBadge value={q.difficulty} />}
                  {q.awarded !== null && (
                    <Badge>{t('result.marksAwarded', { count: fmt(locale, q.awarded, 2) })}</Badge>
                  )}
                  {subjectName.get(q.subjectId) && <Badge>{subjectName.get(q.subjectId)}</Badge>}
                  {chapterName.get(q.chapterId) && <Badge>{chapterName.get(q.chapterId)}</Badge>}
                </p>
                <p className="question-text"><MathText text={q.text} /></p>
                {q.imageUrl && <SafeImage src={q.imageUrl} alt={t('exam.imageAlt')} />}
                {q.type === 'numeric' ? (
                  <>
                    <p className={oc === 'correct' ? 'right' : 'wrong'}>
                      {q.numericSelected
                        ? t('result.yourNumeric', { value: q.numericSelected })
                        : t('result.noAnswer')}
                    </p>
                    {q.numericCorrect && oc !== 'correct' && (
                      <p className="right">
                        {t('result.correctNumeric', { value: q.numericCorrect })}
                      </p>
                    )}
                  </>
                ) : (
                  <ol style={{ display: 'grid', gap: 8, paddingInlineStart: 22 }}>
                    {q.options.map((o) => {
                      const isCorrect = q.correct.includes(o.id);
                      const isSelected = q.selected.includes(o.id);
                      return (
                        <li key={o.id} style={{
                          ...(isCorrect ? { color: 'var(--success)', fontWeight: 700 } : {}),
                          ...(isSelected && !isCorrect
                            ? { color: 'var(--danger)', fontWeight: 700 } : {}),
                        }}>
                          <MathText text={o.text} />
                          {isCorrect && <> <Icon name="checkCircle" size={16} /></>}
                          {isSelected && !isCorrect && <> <Icon name="x" size={16} /></>}
                          {isSelected && (
                            <span className="muted"> ({t('result.yourAnswer')})</span>
                          )}
                          {isCorrect && !isSelected && (
                            <span className="muted"> ({t('result.correctAnswer')})</span>
                          )}
                        </li>
                      );
                    })}
                  </ol>
                )}
                {oc === 'skipped' && q.type !== 'numeric' && (
                  <p className="muted">{t('result.noAnswer')}</p>
                )}
                {q.explanation && (
                  <p className="muted">
                    <strong>{t('result.explanation')}:</strong>{' '}
                    <MathText text={q.explanation} />
                  </p>
                )}
                {attemptId !== 'demo' && (
                  <div className="exam-actions">
                    <FavouriteButton questionId={q.id} />
                    <ReportButton questionId={q.id} />
                  </div>
                )}
              </article>
            );
          })}
      </section>
    </div>
  );
}
