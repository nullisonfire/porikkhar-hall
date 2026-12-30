// Slice B shared student helpers/components (split from StudentPages for
// route-level chunks, perf P0-1). Exam/support pages import from here so
// they no longer pull every student page.
// Defensive by design: slice-D endpoints (/dashboard, /wrong-questions,
// /security/overview, /policies/status, targeted /announcements) are used
// when present and degrade to honest composed/pending states when not —
// never fake data. All UI text via i18n keys (bn + en).
import { useCallback, useEffect, useRef, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { useApp } from '../context/AppContext';
import {
  Avatar, Badge, Button, EmptyState, Field, MathText, Modal,
  ProgressBar, SafeImage, Skeleton, StatusBadge,
} from '../components/ui';
import { Icon } from '../components/icons';
import type { IconName } from '../components/icons';
import { api, ApiError } from '../lib/api';
import {
  formatDate, localized, num, statusKey, str,
  unwrapList, unwrapRecord,
} from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import type { MessageKey } from '../i18n/messages';
import { remainingLabel } from '../components/active-attempt';
import { OptionTiles } from '../components/option-tiles';
import {
  childrenOf, groupQuestions, groupTotalMarks, isPassage,
  normalizeQuestionType, passageIntro, passageOf, passageText, passageTitle,
} from '../lib/passage';
import type { PassageInfo } from '../lib/passage';

// --- shared helpers ----------------------------------------------------------

export const fmt = (locale: 'bn' | 'en', n: number, digits = 0): string =>
  new Intl.NumberFormat(locale === 'bn' ? 'bn-BD' : 'en-GB',
    { maximumFractionDigits: digits }).format(n);

/** "1 mark" vs "2 marks" (bn form is invariant). */
export const marksLabel = (
  t: (k: MessageKey, p?: Record<string, string | number>) => string,
  locale: 'bn' | 'en', marks: number,
): string => t(marks === 1 ? 'exam.markOne' : 'exam.marks',
  { count: fmt(locale, marks, 1) });

export function errText(t: (k: MessageKey) => string, e: unknown): string {
  return e instanceof ApiError ? t(e.messageKey) : t('common.error.body');
}

/** Fetch that never hard-fails the page: optional/newer endpoints. */
export function useSoftFetch(path: string | null) {
  const [data, setData] = useState<unknown>(null);
  const [failed, setFailed] = useState(false);
  const [loading, setLoading] = useState(!!path);
  const [tick, setTick] = useState(0);
  const reload = useCallback(() => setTick((v) => v + 1), []);
  useEffect(() => {
    if (!path) { setLoading(false); return; }
    let live = true;
    setLoading(true);
    api<unknown>(path)
      .then((d) => { if (live) { setData(d); setFailed(false); } })
      .catch(() => { if (live) setFailed(true); })
      .finally(() => { if (live) setLoading(false); });
    return () => { live = false; };
  }, [path, tick]);
  return { data, failed, loading, reload };
}

export interface UploadedFile { id: number; name: string; type: string; url?: string | null; localUrl?: string }


/** Mic click -> browser permission prompt first. Permissions-Policy
 *  microphone=(self) is set server-side; a policy/iframe block or a
 *  remembered denial surfaces as NotAllowedError with no prompt, so
 *  map that to the blocked-site guidance instead of generic denied. */
export async function getMicStream(): Promise<MediaStream> {
  if (!window.isSecureContext) {
    throw Object.assign(new Error('insecure'), { name: 'SecurityError' });
  }
  if (typeof MediaRecorder === 'undefined' || !navigator.mediaDevices?.getUserMedia) {
    throw Object.assign(new Error('unsupported'), { name: 'NotSupportedError' });
  }
  let permState = '';
  try {
    permState = (await navigator.permissions?.query(
      { name: 'microphone' as PermissionName }))?.state ?? '';
  } catch { /* Safari: query unsupported, getUserMedia still prompts */ }
  try {
    return await navigator.mediaDevices.getUserMedia({ audio: true });
  } catch (err) {
    if (err instanceof DOMException && err.name === 'NotAllowedError'
      && permState === 'denied') {
      throw Object.assign(new Error('blocked'), { name: 'MicBlockedError' });
    }
    throw err;
  }
}
export function voiceErrorKey(err: unknown): MessageKey {
  const name = err instanceof Error ? err.name : '';
  return name === 'NotFoundError' || name === 'OverconstrainedError'
    ? 'support.voiceNoDevice'
    : name === 'NotReadableError' || name === 'AbortError' ? 'support.voiceBusy'
      : name === 'SecurityError' ? 'support.voiceInsecure'
        : name === 'NotSupportedError' ? 'support.voiceUnsupported'
          : name === 'MicBlockedError' ? 'support.voiceBlocked'
            : 'support.voiceDenied';
}

/** Map a direct-to-R2 PUT failure: fetch() throwing TypeError means the
 *  browser blocked it (CORS/network — admin must check bucket CORS),
 *  an HTTP status means R2 answered and rejected (signature/expiry). */
export function uploadPutError(e: unknown): ApiError {
  if (e instanceof TypeError) return new ApiError('upload_cors', 'stu.uploadCors', 0);
  return new ApiError('upload_failed', 'stu.uploadFailed', 0);
}

/** R2 presign flow: presign -> direct PUT -> verify. Throws ApiError with
 *  code storage_not_configured (501) when R2 is not configured yet. */
export async function uploadFile(file: File, purpose: string): Promise<UploadedFile> {
  const presign = await api<Rec>('/uploads/presign', {
    method: 'POST',
    body: {
      purpose, content_type: file.type || 'application/octet-stream',
      size_bytes: file.size, original_name: file.name,
    },
  });
  const attachment = unwrapRecord(presign, 'attachment');
  const upload = unwrapRecord(presign, 'upload');
  const url = str(upload.url ?? presign.upload_url);
  if (!url || !attachment.id) throw new ApiError('upload_failed', 'stu.uploadFailed', 0);
  const rawHeaders = (upload.headers ?? {}) as Record<string, string>;
  // Content-Length is a forbidden header in browsers — fetch sets it from
  // the body itself, and the signed value matches file.size by construction.
  const headers = Object.fromEntries(
    Object.entries(rawHeaders).filter(([k]) => k.toLowerCase() !== 'content-length'));
  let put: Response;
  try {
    put = await fetch(url, {
      method: 'PUT', body: file,
      headers: { 'Content-Type': file.type || 'application/octet-stream', ...headers },
    });
  } catch (e) { throw uploadPutError(e); }
  if (!put.ok) throw new ApiError('upload_http', 'stu.uploadHttp', put.status);
  const verified = await api<Rec>(`/uploads/${str(attachment.id)}/verify`, { method: 'POST', body: {} });
  const att = unwrapRecord(verified, 'attachment');
  return { id: num(attachment.id), name: file.name, type: file.type,
    url: typeof att.url === 'string' ? att.url : null };
}

export function LoginGate({ children }: { children: ReactNode }) {
  const { t, me, authLoading, navigate } = useApp();
  if (authLoading) return <Skeleton rows={5} variant="table" />;
  if (!me) {
    return (
      <EmptyState icon="lock" titleKey="common.loginRequired" bodyKey="stu.loginBody"
        action={<Button icon="login" onClick={() => navigate('/login')}>{t('nav.login')}</Button>} />
    );
  }
  return <>{children}</>;
}

export function greetingKey(): MessageKey {
  const h = new Date().getHours();
  return h < 12 ? 'dash.greetingMorning' : h < 17 ? 'dash.greetingAfternoon' : 'dash.greetingEvening';
}

const MODE_ICON: Record<string, IconName> = {
  practice: 'bookOpen', adhoc: 'clipboard', scheduled: 'calendar', model_test: 'trophy',
};

export function AttemptRow({ attempt, onEnd }: {
  attempt: Rec;
  /** History: open the Resume/End modal for the running attempt. */
  onEnd?: (attempt: Rec) => void;
}) {
  const { t, locale, navigate } = useApp();
  const status = str(attempt.status);
  const pct = num(attempt.max_score) > 0
    ? Math.round((num(attempt.score) / num(attempt.max_score)) * 100) : null;
  const modeKey = statusKey(attempt.mode);
  const title = localized(attempt, 'title', locale);
  const running = status === 'in_progress';
  return (
    <article className="ds-list-row u-row">
      <span className="icon-tile" aria-hidden="true">
        <Icon name={MODE_ICON[str(attempt.mode)] ?? 'clipboard'} size={20} />
      </span>
      <div className="row-main">
        <p className="u-row">
          <strong>{title || (modeKey ? t(modeKey) : str(attempt.mode))}</strong>
          <StatusBadge value={status} />
        </p>
        <p className="u-meta">
          {formatDate(locale, attempt.submitted_at ?? attempt.started_at ?? attempt.created_at)}
          {pct !== null && status === 'graded'
            ? ` · ${t('hist.scorePct', { value: fmt(locale, pct) })} (${fmt(locale, num(attempt.score), 1)}/${fmt(locale, num(attempt.max_score), 1)})`
            : ''}
          {running && attempt.answered_count !== undefined && attempt.question_count !== undefined
            ? ` · ${t('setup.conflictAnswered', {
              answered: fmt(locale, num(attempt.answered_count)),
              total: fmt(locale, num(attempt.question_count)),
            })}`
            : ''}
          {running && attempt.remaining_seconds !== null
            && attempt.remaining_seconds !== undefined
            ? ` · ${t('exam.timeLeft', {
              time: remainingLabel(locale, num(attempt.remaining_seconds)),
            })}`
            : ''}
        </p>
        {status === 'graded' && pct !== null && (
          <div className="u-mt-2"><ProgressBar value={pct} ariaLabel={t('hist.scorePct', { value: fmt(locale, pct) })}
            tone={pct >= 70 ? 'success' : pct >= 40 ? 'warning' : 'danger'} /></div>
        )}
      </div>
      {status === 'in_progress' ? (
        <span className="u-row">
          <Button size="sm" icon="play" onClick={() => navigate(`/exam/${str(attempt.id)}`)}>
            {t('history.resume')}
          </Button>
          {onEnd && (
            <Button size="sm" variant="danger" icon="x" onClick={() => onEnd(attempt)}>
              {t('setup.endShort')}
            </Button>
          )}
        </span>
      ) : status === 'graded' ? (
        <Button size="sm" variant="secondary" icon="eye"
          onClick={() => navigate(`/results/${str(attempt.id)}`)}>
          {t('history.viewResult')}
        </Button>
      ) : null}
    </article>
  );
}

export function LeaderboardTable({ rows }: { rows: Rec[] }) {
  const { t, locale } = useApp();
  if (!rows.length) return <p className="muted u-small">{t('leaderboard.empty')}</p>;
  return (
    <div className="table-wrap" tabIndex={0} role="region" aria-label={t('common.tableRegion')}>
      <table className="table">
        <thead><tr>
          <th scope="col">{t('leaderboard.rank')}</th>
          <th scope="col">{t('leaderboard.student')}</th>
          <th scope="col" className="ds-num">{t('leaderboard.score')}</th>
          <th scope="col" className="ds-num col-time">{t('leaderboard.time')}</th>
        </tr></thead>
        <tbody>
          {rows.map((r, i) => (
            <tr key={`${str(r.rank)}-${i}`}
              style={r.is_me ? { background: 'var(--accent-soft)' } : undefined}>
              <td data-label={t('leaderboard.rank')}>{num(r.rank) <= 3 && num(r.rank) > 0
                ? <Icon name="trophy" size={17} /> : null} {fmt(locale, num(r.rank) || i + 1)}</td>
              <td data-label={t('leaderboard.student')} className="u-min-w-0">
                <span className="u-row u-min-w-0">
                  <Avatar name={str(r.display_name ?? r.name)} size={28} />
                  <span className="cell-ellipsis u-min-w-0">{str(r.display_name ?? r.name)}</span>
                  {r.is_me ? <Badge tone="accent">{t('leaderboard.you')}</Badge> : null}
                </span>
                <span className="u-meta">
                  {t('leaderboard.correctWrong', {
                    correct: fmt(locale, num(r.correct_count)),
                    wrong: fmt(locale, num(r.wrong_count)),
                  })}
                </span>
              </td>
              <td data-label={t('leaderboard.score')} className="ds-num">{fmt(locale, num(r.score), 1)}{num(r.max_score) ? ` / ${fmt(locale, num(r.max_score), 1)}` : ''}</td>
              <td data-label={t('leaderboard.time')} className="ds-num col-time">{r.time_seconds !== undefined || r.duration_seconds !== undefined
                ? t('leaderboard.seconds', { count: fmt(locale, num(r.time_seconds ?? r.duration_seconds)) })
                : '—'}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

/** Report-a-question modal (shared: runner, results, wrong, favourites). */
export function ReportButton({ questionId }: { questionId: string }) {
  const { t } = useApp();
  const [open, setOpen] = useState(false);
  const [reason, setReason] = useState<MessageKey>('exam.reportReasonWrong');
  const [details, setDetails] = useState('');
  const [busy, setBusy] = useState(false);
  const [done, setDone] = useState(false);
  const [error, setError] = useState('');
  const reasons: MessageKey[] = [
    'exam.reportReasonWrong', 'exam.reportReasonTypo',
    'exam.reportReasonUnclear', 'exam.reportReasonOther',
  ];
  return (
    <>
      <Button variant="ghost" size="sm" icon="flag" onClick={() => setOpen(true)}>
        {t('exam.report')}
      </Button>
      <Modal open={open} onClose={() => setOpen(false)} titleKey="exam.reportTitle">
        {done ? (
          <>
            <p role="status">{t('exam.reportDone')}</p>
            <Button onClick={() => { setOpen(false); setDone(false); }}>{t('common.close')}</Button>
          </>
        ) : (
          <form onSubmit={async (e: FormEvent) => {
            e.preventDefault(); setBusy(true); setError('');
            try {
              await api(`/questions/${questionId}/report`, {
                method: 'POST',
                body: { reason: t(reason), details: details || undefined },
              });
              setDone(true);
            } catch (err) { setError(errText(t, err)); } finally { setBusy(false); }
          }}>
            <Field labelKey="exam.reportReason">
              <select value={reason} onChange={(e) => setReason(e.target.value as MessageKey)}>
                {reasons.map((r) => <option key={r} value={r}>{t(r)}</option>)}
              </select>
            </Field>
            <Field labelKey="exam.reportDetails">
              <textarea value={details} maxLength={2000}
                onChange={(e) => setDetails(e.target.value)} />
            </Field>
            {error && <p className="field-error" role="alert">{error}</p>}
            <div className="exam-actions">
              <Button type="submit" loading={busy} icon="send">{t('exam.reportSend')}</Button>
              <Button variant="secondary" onClick={() => setOpen(false)}>{t('common.cancel')}</Button>
            </div>
          </form>
        )}
      </Modal>
    </>
  );
}

// Single source of truth for favourite state across exam / result /
// favourites / wrong-questions (QA: result page always showed
// not-favourited, exam list capped at 50). Pages seed the store from
// their fetch; toggles are optimistic with rollback and broadcast to
// every mounted button for the same question.
const favouriteStore = new Set<string>();
const favouriteSeeded = new Set<string>();
const favouriteListeners = new Set<() => void>();
export function seedFavourites(ids: Iterable<string>, replace = false): void {
  if (replace) { favouriteStore.clear(); favouriteSeeded.clear(); }
  for (const id of ids) { favouriteStore.add(String(id)); favouriteSeeded.add(String(id)); }
  favouriteListeners.forEach((fn) => fn());
}
export function markFavouriteKnown(id: string, fav: boolean): void {
  favouriteSeeded.add(String(id));
  if (fav) favouriteStore.add(String(id)); else favouriteStore.delete(String(id));
  favouriteListeners.forEach((fn) => fn());
}

export function FavouriteButton({ questionId, initial = false, onChange }: {
  questionId: string; initial?: boolean; onChange?: (fav: boolean) => void;
}) {
  const { t } = useApp();
  const [, force] = useState(0);
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    const fn = () => force((n) => n + 1);
    favouriteListeners.add(fn);
    return () => { favouriteListeners.delete(fn); };
  }, []);
  useEffect(() => {
    if (!favouriteSeeded.has(questionId) && initial) markFavouriteKnown(questionId, true);
  }, [questionId, initial]);
  const fav = favouriteSeeded.has(questionId)
    ? favouriteStore.has(questionId) : initial;
  return (
    <Button variant={fav ? 'secondary' : 'ghost'} size="sm" icon="heart" loading={busy}
      aria-pressed={fav}
      onClick={async () => {
        const next = !fav;
        markFavouriteKnown(questionId, next); // optimistic, synced everywhere
        onChange?.(next);
        setBusy(true);
        try {
          if (fav) await api(`/favourites/${questionId}`, { method: 'DELETE' });
          else await api('/favourites', { method: 'POST', body: { question_id: num(questionId) } });
        } catch {
          markFavouriteKnown(questionId, fav); // rollback
          onChange?.(fav);
        } finally { setBusy(false); }
      }}>
      {fav ? t('exam.favourited') : t('exam.favourite')}
    </Button>
  );
}


/** Global + per-question answer reveal. Answers are fetched on demand
 *  from POST /question-bank/reveal (entitled only) so list payloads
 *  never carry them; `local` pages (wrong-questions) already carry
 *  answers legitimately and skip the fetch. Per-question toggle
 *  overrides the global state for that question only. A passage parent
 *  id expands server-side to its children: answers land per child,
 *  `withAnswer` merges them into the nested children, and a group
 *  toggle (toggleOne with childIds) shows/hides every sub-question
 *  while each child keeps its own toggle. */
/** Ids among `ids` whose answer still needs fetching: revealed (global
 *  on, or per-question override on) and not already cached, blocked, or
 *  satisfied by a cached passage child. Pure — unit-tested for the
 *  pagination case (page-2 ids must be fetched while show-all stays on). */
export function revealFetchIds(
  ids: string[],
  state: {
    revealAll: boolean;
    overrides: Map<string, boolean>;
    answers: Record<string, Rec>;
    unavailable: Set<string>;
  },
): string[] {
  const { revealAll, overrides, answers, unavailable } = state;
  const parentSatisfied = new Set(
    Object.values(answers)
      .filter((a) => a.parent_id !== null && a.parent_id !== undefined)
      .map((a) => str(a.parent_id)));
  return [...new Set(ids)].filter((id) => {
    const shown = overrides.has(id) ? !!overrides.get(id) : revealAll;
    return shown && !(id in answers) && !unavailable.has(id)
      && !parentSatisfied.has(id);
  });
}

export function useAnswerReveal(local = false) {
  const [revealAll, setRevealAll] = useState(false);
  const [overrides, setOverrides] = useState<Map<string, boolean>>(new Map());
  const [answers, setAnswers] = useState<Record<string, Rec>>({});
  const [unavailable, setUnavailable] = useState<Set<string>>(new Set());
  const [busy, setBusy] = useState(false);
  // Refs mirror state so concurrent/overlapping fetches (toggle-all then
  // pagination sync) dedupe against the latest cache, never a stale
  // closure, and busy only clears when the last fetch settles.
  const answersRef = useRef(answers);
  const unavailableRef = useRef(unavailable);
  const inflightRef = useRef<Set<string>>(new Set());
  const busyCountRef = useRef(0);
  const isRevealed = useCallback((id: string) =>
    overrides.has(id) ? !!overrides.get(id) : revealAll, [overrides, revealAll]);
  const fetchAnswers = useCallback(async (ids: string[]): Promise<boolean> => {
    if (local) return true;
    const cached = answersRef.current;
    const missing = [...new Set(ids)].filter((id) =>
      !(id in cached) && !unavailableRef.current.has(id)
      && !inflightRef.current.has(id)
      && !Object.values(cached).some((a) => str(a.parent_id) === id));
    if (missing.length === 0) {
      return ids.some((id) => id in cached
        || Object.values(cached).some((a) => str(a.parent_id) === id)
        || inflightRef.current.has(id));
    }
    missing.forEach((id) => inflightRef.current.add(id));
    busyCountRef.current += 1;
    setBusy(true);
    try {
      const res = await api<unknown>('/question-bank/reveal', {
        method: 'POST', body: { ids: missing.map(num) },
      });
      const got = unwrapList(res).items;
      // Answers are keyed by their own id; withAnswer only merges the
      // matching id, so a late response can never paint a wrong card.
      const nextAnswers = { ...answersRef.current };
      for (const r of got) nextAnswers[str(r.id)] = r;
      answersRef.current = nextAnswers;
      setAnswers(nextAnswers);
      // A requested passage parent is satisfied by any returned child
      // carrying its parent_id; only truly unanswered ids are blocked.
      const satisfied = new Set<string>();
      for (const r of got) {
        satisfied.add(str(r.id));
        if (r.parent_id !== null && r.parent_id !== undefined) {
          satisfied.add(str(r.parent_id));
        }
      }
      const miss = missing.filter((id) => !satisfied.has(id));
      if (miss.length) {
        const nextUnavailable = new Set([...unavailableRef.current, ...miss]);
        unavailableRef.current = nextUnavailable;
        setUnavailable(nextUnavailable);
      }
      return got.length > 0;
    } catch { return false; } finally {
      missing.forEach((id) => inflightRef.current.delete(id));
      busyCountRef.current -= 1;
      if (busyCountRef.current <= 0) { busyCountRef.current = 0; setBusy(false); }
    }
  }, [local]);
  const toggleAll = useCallback(async (ids: string[]) => {
    if (revealAll) { setRevealAll(false); setOverrides(new Map()); return true; }
    const ok = await fetchAnswers(ids);
    setRevealAll(true); setOverrides(new Map());
    return ok;
  }, [revealAll, fetchAnswers]);
  /** Call whenever the visible id set changes (pagination, filter,
   *  search, page-size). While show-all is on, answers for newly
   *  visible questions are fetched automatically — no off/on toggle
   *  needed per page. Per-question overrides are preserved: a question
   *  individually hidden stays hidden and is not fetched. */
  const syncVisible = useCallback(async (ids: string[]): Promise<void> => {
    if (local || !revealAll) return;
    const needed = revealFetchIds(ids, {
      revealAll, overrides,
      answers: answersRef.current, unavailable: unavailableRef.current,
    });
    if (needed.length) await fetchAnswers(needed);
  }, [local, revealAll, overrides, fetchAnswers]);
  const toggleOne = useCallback(async (id: string, childIds?: string[]) => {
    const ids = childIds && childIds.length ? childIds : [id];
    const allShown = ids.every((cid) => isRevealed(cid));
    if (allShown) {
      setOverrides((cur) => {
        const next = new Map(cur);
        next.set(id, false);
        ids.forEach((cid) => next.set(cid, false));
        return next;
      });
      return true;
    }
    // Parent id expands to children on the reveal endpoint; a plain
    // question/child id reveals just itself.
    const ok = await fetchAnswers([id]);
    setOverrides((cur) => {
      const next = new Map(cur);
      next.set(id, true);
      ids.forEach((cid) => next.set(cid, true));
      return next;
    });
    return ok;
  }, [isRevealed, fetchAnswers]);
  const withAnswer = useCallback((q: Rec): Rec => {
    const merge = (row: Rec): Rec =>
      answers[str(row.id)] ? { ...row, ...answers[str(row.id)] } : row;
    if (isPassage(q)) {
      const kids = childrenOf(q).map(merge);
      return { ...q, questions: kids, children: kids };
    }
    return merge(q);
  }, [answers]);
  return {
    revealAll, busy, isRevealed, toggleAll, toggleOne, syncVisible,
    withAnswer, unavailable,
  };
}

export type AnswerReveal = ReturnType<typeof useAnswerReveal>;

/** Passage stimulus block: label, title, text (line breaks kept) and
 *  intro line. `collapsible` adds the mobile show/hide toggle (the
 *  exam runner keeps it always visible on desktop via CSS). */
export function PassagePanel({ passage, collapsible = false, meta }: {
  passage: PassageInfo; collapsible?: boolean; meta?: ReactNode;
}) {
  const { t, locale } = useApp();
  const [open, setOpen] = useState(true);
  const title = passageTitle(passage, locale);
  const text = passageText(passage, locale);
  const intro = passageIntro(passage, locale);
  return (
    <section className={`passage-panel${open ? '' : ' passage-collapsed'}`}
      aria-label={t('passage.label')}>
      <div className="passage-panel-head">
        <p className="u-row">
          <Badge tone="accent" icon="bookOpen">{t('passage.label')}</Badge>
          {meta}
        </p>
        {collapsible && (
          <Button variant="ghost" size="sm" icon={open ? 'chevronUp' : 'chevronDown'}
            aria-expanded={open} onClick={() => setOpen((v) => !v)}>
            {open ? t('exam.passageCollapse') : t('exam.passageExpand')}
          </Button>
        )}
      </div>
      <div className="passage-panel-body">
        {title && <h3 className="passage-title"><MathText text={title} /></h3>}
        {text && (
          <p className="passage-text"><MathText text={text} /></p>
        )}
        {intro && <p className="passage-intro"><MathText text={intro} /></p>}
      </div>
    </section>
  );
}

function AnswerableBody({ q, reveal }: { q: Rec; reveal?: boolean }) {
  const { t, locale } = useApp();
  const options = Array.isArray(q.options) ? q.options as Rec[] : [];
  const correctIds = new Set(
    (Array.isArray(q.correct_option_ids) ? q.correct_option_ids : []).map(String));
  const selectedIds = new Set(
    (Array.isArray(q.selected_option_ids) ? q.selected_option_ids : []).map(String));
  const explanation = localized(q, 'explanation', locale);
  const numericUnit = str(q.numeric_unit);
  return (
    <>
      <p className="question-text">
        <MathText text={localized(q, 'body', locale)} />
      </p>
      {str(q.image_url) && (
        <SafeImage src={str(q.image_url)} alt={t('exam.imageAlt')} />
      )}
      {options.length > 0 && (
        <OptionTiles reveal={!!reveal}
          options={options.map((o) => ({
            id: str(o.id), text: localized(o, 'body', locale),
            imageUrl: str(o.image_url),
          }))}
          selectedIds={selectedIds}
          correctIds={options
            .filter((o) => o.is_correct === true || o.is_correct === 1
              || correctIds.has(str(o.id)))
            .map((o) => str(o.id))} />
      )}
      {normalizeQuestionType(q.type) === 'numeric' && (
        reveal ? (
          <p className="u-small u-mt-3">
            {q.selected_numeric_answer !== null && q.selected_numeric_answer !== undefined
              ? t('result.yourNumeric', { value: str(q.selected_numeric_answer) })
              : q.correct_numeric_answer === null
                || q.correct_numeric_answer === undefined
                ? t('result.noAnswer') : null}
            {q.correct_numeric_answer !== null && q.correct_numeric_answer !== undefined && (
              <>{q.selected_numeric_answer !== null
                && q.selected_numeric_answer !== undefined ? ' · ' : ''}
                {t('passage.numericAnswer', {
                  value: `${str(q.correct_numeric_answer)}${numericUnit ? ` ${numericUnit}` : ''}`,
                })}
                {q.numeric_tolerance !== null && q.numeric_tolerance !== undefined
                  && num(q.numeric_tolerance) > 0 && (
                  <> · {t('passage.numericTolerance', { value: str(q.numeric_tolerance) })}</>
                )}
              </>
            )}
          </p>
        ) : numericUnit ? (
          <p className="u-small u-text-2 u-mt-3">
            {t('passage.numericUnit', { unit: numericUnit })}
          </p>
        ) : null
      )}
      {reveal && explanation && (
        <>
          <hr className="ds-divider" />
          <p className="muted u-small">
            <span className="ds-panel-title">{t('result.explanation')}</span>{' '}
            <MathText text={explanation} />
          </p>
        </>
      )}
    </>
  );
}

function QuestionBadges({ q }: { q: Rec }) {
  const { t, locale } = useApp();
  const type = normalizeQuestionType(q.type);
  return (
    <p className="u-row u-mb-4">
      <StatusBadge value={type} />
      {str(q.difficulty) && <StatusBadge value={q.difficulty} />}
      {q.marks !== undefined && q.marks !== null && !isPassage(q) && (
        <Badge tone="neutral" icon="target">
          {marksLabel(t, locale, num(q.marks))}
        </Badge>
      )}
      {num(q.negative_marks) > 0 && (
        <Badge tone="warning">
          {t('exam.negativeMarks', { count: fmt(locale, num(q.negative_marks), 2) })}
        </Badge>
      )}
      {str(q.source) && (
        <Badge><span className="u-break-anywhere">{t('exam.source', { source: str(q.source) })}</span></Badge>
      )}
    </p>
  );
}

function RevealToggle({ revealControl, id, childIds, group = false, onUnavailable }: {
  revealControl: AnswerReveal; id: string; childIds?: string[];
  group?: boolean; onUnavailable?: () => void;
}) {
  const { t } = useApp();
  const shown = childIds && childIds.length
    ? childIds.every((cid) => revealControl.isRevealed(cid))
    : revealControl.isRevealed(id);
  return (
    <Button variant="secondary" size="sm" icon={shown ? 'eyeOff' : 'eye'}
      aria-pressed={shown} loading={revealControl.busy}
      onClick={async () => {
        const ok = await revealControl.toggleOne(id, childIds);
        if (!ok && !shown) onUnavailable?.();
      }}>
      {group
        ? t(shown ? 'passage.hideAllAnswers' : 'passage.showAllAnswers')
        : t(shown ? 'qbank.hideAnswer' : 'qbank.showAnswer')}
    </Button>
  );
}

/** Question card; correct highlighting only when the payload legitimately
 *  carries it (wrong-questions review / graded review) or the reveal
 *  hook fetched it. A passage parent renders the stimulus once with
 *  nested sub-questions (each with its own show-answer when a
 *  revealControl is passed, plus a group toggle in the footer area);
 *  a flat passage child shows its stimulus above itself unless the
 *  caller already grouped it (`hidePassage`). */
export function QuestionCard({ q, reveal, footer, revealControl, onUnavailable,
  hidePassage = false, itemLabels, childFooter }: {
  q: Rec; reveal?: boolean; footer?: ReactNode;
  revealControl?: AnswerReveal; onUnavailable?: () => void;
  hidePassage?: boolean;
  /** Per-child numbering labels (scheduled/result grouping). */
  itemLabels?: string[];
  childFooter?: (child: Rec, index: number) => ReactNode;
}) {
  const { t, locale } = useApp();
  if (isPassage(q)) {
    const kids = childrenOf(q);
    const passage = passageOf(q);
    const childIds = kids.map((c) => str(c.id));
    const totalMarks = q.total_marks !== undefined
      ? num(q.total_marks)
      : kids.reduce((sum, c) => sum + num(c.marks), 0);
    return (
      <article className="ds-panel passage-card">
        <QuestionBadges q={q} />
        {passage && (
          <PassagePanel passage={passage} meta={(
            <>
              <Badge tone="neutral">
                {t('passage.subQuestions', {
                  count: fmt(locale, num(q.child_count) || kids.length),
                })}
              </Badge>
              <Badge tone="neutral" icon="target">
                {t('passage.totalMarks', { count: fmt(locale, totalMarks, 1) })}
              </Badge>
            </>
          )} />
        )}
        <div className="passage-children">
          {kids.map((child, i) => {
            const childReveal = revealControl
              ? revealControl.isRevealed(str(child.id)) : reveal;
            return (
              <section key={str(child.id) || i} className="passage-child">
                <p className="u-row u-mb-2">
                  <strong className="num">
                    {itemLabels?.[i]
                      ?? t('passage.subQuestion', { n: fmt(locale, i + 1) })}
                  </strong>
                  <StatusBadge value={normalizeQuestionType(child.type)} />
                  {child.marks !== undefined && child.marks !== null && (
                    <Badge tone="neutral" icon="target">
                      {marksLabel(t, locale, num(child.marks))}
                    </Badge>
                  )}
                  {num(child.negative_marks) > 0 && (
                    <Badge tone="warning">
                      {t('exam.negativeMarks', {
                        count: fmt(locale, num(child.negative_marks), 2),
                      })}
                    </Badge>
                  )}
                </p>
                <AnswerableBody q={child} reveal={childReveal} />
                {(revealControl || childFooter) && (
                  <div className="exam-actions">
                    {revealControl && (
                      <RevealToggle revealControl={revealControl}
                        id={str(child.id)} onUnavailable={onUnavailable} />
                    )}
                    {childFooter?.(child, i)}
                  </div>
                )}
              </section>
            );
          })}
        </div>
        {revealControl && kids.length > 0 && (
          <div className="exam-actions">
            <RevealToggle revealControl={revealControl} id={str(q.id)}
              childIds={childIds} group onUnavailable={onUnavailable} />
          </div>
        )}
        {footer}
      </article>
    );
  }
  const passage = hidePassage ? null : passageOf(q);
  const shown = revealControl ? revealControl.isRevealed(str(q.id)) : reveal;
  return (
    <article className="ds-panel">
      <QuestionBadges q={q} />
      {passage && <PassagePanel passage={passage} />}
      <AnswerableBody q={q} reveal={shown} />
      {revealControl && (
        <div className="exam-actions">
          <RevealToggle revealControl={revealControl} id={str(q.id)}
            onUnavailable={onUnavailable} />
        </div>
      )}
      {footer}
    </article>
  );
}

/** Grouped list rendering for flat payloads (wrong / scheduled review):
 *  passage children share one stimulus card, standalone questions keep
 *  their own card. `renderFooter`/`renderChildFooter` keep per-page
 *  actions (favourite/report) without duplicating grouping logic. */
export function GroupedQuestionCards({ items, reveal, revealControl,
  onUnavailable, numbered = false, renderFooter, renderChildFooter }: {
  items: Rec[]; reveal?: boolean; revealControl?: AnswerReveal;
  onUnavailable?: () => void; numbered?: boolean;
  renderFooter?: (q: Rec) => ReactNode;
  renderChildFooter?: (q: Rec) => ReactNode;
}) {
  const { locale } = useApp();
  const groups = groupQuestions(items);
  return (
    <>
      {groups.map((group) => {
        if (!group.passage) {
          const q = group.items[0];
          return (
            <div key={group.key}>
              {numbered && (
                <p className="u-meta u-mb-2 num">{fmt(locale, group.indexes[0] + 1)}.</p>
              )}
              <QuestionCard q={q} reveal={reveal} revealControl={revealControl}
                onUnavailable={onUnavailable} footer={renderFooter?.(q)} />
            </div>
          );
        }
        // Rebuild a parent-shaped row so one card renders the stimulus
        // plus nested children (flat groups have no parent row).
        const parent: Rec = group.parent ?? {
          id: group.passage.parentId, type: 'passage',
          difficulty: group.items[0]?.difficulty,
          body_en: group.passage.introEn, body_bn: group.passage.introBn,
          passage_title_en: group.passage.titleEn,
          passage_title_bn: group.passage.titleBn,
          passage_en: group.passage.textEn, passage_bn: group.passage.textBn,
          child_count: group.items.length,
          total_marks: groupTotalMarks(group),
          questions: group.items, children: group.items,
        };
        const withKids: Rec = group.parent
          ? { ...parent, questions: group.items, children: group.items }
          : parent;
        return (
          <div key={group.key}>
            {numbered && (
              <p className="u-meta u-mb-2 num">
                {group.indexes.map((i) => fmt(locale, i + 1)).join('–')}.
              </p>
            )}
            <QuestionCard q={withKids} reveal={reveal}
              revealControl={revealControl} onUnavailable={onUnavailable}
              itemLabels={numbered
                ? group.indexes.map((i) => `${fmt(locale, i + 1)}.`) : undefined}
              childFooter={renderChildFooter
                ? (child) => renderChildFooter(child) : undefined}
              footer={renderFooter?.(withKids)} />
          </div>
        );
      })}
    </>
  );
}

const dismissedKey = 'ph-dismissed-announcements';
export function readDismissed(): Set<string> {
  try { return new Set(JSON.parse(localStorage.getItem(dismissedKey) ?? '[]') as string[]); }
  catch { return new Set(); }
}
export function dismissAnnouncement(id: string) {
  const set = readDismissed(); set.add(id);
  try { localStorage.setItem(dismissedKey, JSON.stringify([...set].slice(-100))); } catch { /* ignore */ }
  // Server-side dismissal when slice D provides it; local state is the fallback.
  void api(`/announcements/${id}/dismiss`, { method: 'POST', body: {} }).catch(() => undefined);
}

export async function copyText(text: string): Promise<boolean> {
  try { await navigator.clipboard.writeText(text); return true; } catch { return false; }
}

// --- Dashboard ----------------------------------------------------------------
