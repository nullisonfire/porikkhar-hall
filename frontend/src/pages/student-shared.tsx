// Slice B shared student helpers/components (split from StudentPages for
// route-level chunks, perf P0-1). Exam/support pages import from here so
// they no longer pull every student page.
// Defensive by design: slice-D endpoints (/dashboard, /wrong-questions,
// /security/overview, /policies/status, targeted /announcements) are used
// when present and degrade to honest composed/pending states when not —
// never fake data. All UI text via i18n keys (bn + en).
import { useCallback, useEffect, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { useApp } from '../context/AppContext';
import {
  Avatar, Badge, Button, EmptyState, Field, MathText, Modal,
  ProgressBar, SafeImage, Skeleton, StatusBadge, ToastStack, useToasts,
} from '../components/ui';
import { Icon } from '../components/icons';
import type { IconName } from '../components/icons';
import { api, ApiError } from '../lib/api';
import {
  formatDate, localized, num, statusKey, str, unwrapList,
  unwrapRecord,
} from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import type { MessageKey } from '../i18n/messages';

// --- shared helpers ----------------------------------------------------------

export const fmt = (locale: 'bn' | 'en', n: number, digits = 0): string =>
  new Intl.NumberFormat(locale === 'bn' ? 'bn-BD' : 'en-GB',
    { maximumFractionDigits: digits }).format(n);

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

export interface UploadedFile { id: number; name: string; type: string }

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
  if (!url || !attachment.id) throw new ApiError('upload_failed', 'error.unknown', 0);
  const headers = (upload.headers ?? {}) as Record<string, string>;
  const put = await fetch(url, {
    method: 'PUT', body: file,
    headers: { 'Content-Type': file.type || 'application/octet-stream', ...headers },
  });
  if (!put.ok) throw new ApiError('upload_failed', 'error.network', put.status);
  await api(`/uploads/${str(attachment.id)}/verify`, { method: 'POST', body: {} });
  return { id: num(attachment.id), name: file.name, type: file.type };
}

export function LoginGate({ children }: { children: ReactNode }) {
  const { t, me, authLoading, navigate } = useApp();
  if (authLoading) return <Skeleton rows={4} variant="cards" />;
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

export function AttemptRow({ attempt }: { attempt: Rec }) {
  const { t, locale, navigate } = useApp();
  const status = str(attempt.status);
  const pct = num(attempt.max_score) > 0
    ? Math.round((num(attempt.score) / num(attempt.max_score)) * 100) : null;
  const modeKey = statusKey(attempt.mode);
  return (
    <article className="card" style={{ display: 'flex', gap: 14, alignItems: 'center', flexWrap: 'wrap' }}>
      <span className="icon-tile" aria-hidden="true">
        <Icon name={MODE_ICON[str(attempt.mode)] ?? 'clipboard'} size={22} />
      </span>
      <div style={{ flex: '1 1 180px', minWidth: 0 }}>
        <p style={{ margin: 0, fontWeight: 700 }}>
          {modeKey ? t(modeKey) : str(attempt.mode)}{' · '}<StatusBadge value={status} />
        </p>
        <p className="muted" style={{ margin: '2px 0 0' }}>
          {formatDate(locale, attempt.submitted_at ?? attempt.started_at ?? attempt.created_at)}
          {pct !== null && status === 'graded'
            ? ` · ${t('hist.scorePct', { value: fmt(locale, pct) })} (${fmt(locale, num(attempt.score), 1)}/${fmt(locale, num(attempt.max_score), 1)})`
            : ''}
        </p>
        {status === 'graded' && pct !== null && (
          <ProgressBar value={pct} ariaLabel={t('hist.scorePct', { value: fmt(locale, pct) })}
            tone={pct >= 70 ? 'success' : pct >= 40 ? 'warning' : 'danger'} />
        )}
      </div>
      {status === 'in_progress' ? (
        <Button size="sm" icon="play" onClick={() => navigate(`/exam/${str(attempt.id)}`)}>
          {t('history.resume')}
        </Button>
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
  if (!rows.length) return <p className="muted">{t('leaderboard.empty')}</p>;
  return (
    <div className="table-wrap">
      <table className="table">
        <thead><tr>
          <th scope="col">{t('leaderboard.rank')}</th>
          <th scope="col">{t('leaderboard.student')}</th>
          <th scope="col">{t('leaderboard.score')}</th>
          <th scope="col">{t('leaderboard.time')}</th>
        </tr></thead>
        <tbody>
          {rows.map((r, i) => (
            <tr key={`${str(r.rank)}-${i}`}
              style={r.is_me ? { background: 'var(--accent-soft)', fontWeight: 700 } : undefined}>
              <td>{num(r.rank) <= 3 && num(r.rank) > 0
                ? <Icon name="trophy" size={17} /> : null} {fmt(locale, num(r.rank) || i + 1)}</td>
              <td>
                <span style={{ display: 'inline-flex', gap: 8, alignItems: 'center' }}>
                  <Avatar name={str(r.display_name ?? r.name)} size={28} />
                  {str(r.display_name ?? r.name)}
                  {r.is_me ? <Badge tone="accent">{t('leaderboard.you')}</Badge> : null}
                </span>
                <span className="muted" style={{ display: 'block', fontSize: '.85rem' }}>
                  {t('leaderboard.correctWrong', {
                    correct: fmt(locale, num(r.correct_count)),
                    wrong: fmt(locale, num(r.wrong_count)),
                  })}
                </span>
              </td>
              <td>{fmt(locale, num(r.score), 1)}{num(r.max_score) ? ` / ${fmt(locale, num(r.max_score), 1)}` : ''}</td>
              <td>{r.time_seconds !== undefined || r.duration_seconds !== undefined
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

export function FavouriteButton({ questionId, initial = false, onChange }: {
  questionId: string; initial?: boolean; onChange?: (fav: boolean) => void;
}) {
  const { t } = useApp();
  const [fav, setFav] = useState(initial);
  const [busy, setBusy] = useState(false);
  useEffect(() => setFav(initial), [initial]);
  return (
    <Button variant={fav ? 'secondary' : 'ghost'} size="sm" icon="heart" loading={busy}
      aria-pressed={fav}
      onClick={async () => {
        setBusy(true);
        try {
          if (fav) await api(`/favourites/${questionId}`, { method: 'DELETE' });
          else await api('/favourites', { method: 'POST', body: { question_id: num(questionId) } });
          setFav(!fav); onChange?.(!fav);
        } catch { /* state unchanged on failure — honest, no fake toggle */ }
        finally { setBusy(false); }
      }}>
      {fav ? t('exam.favourited') : t('exam.favourite')}
    </Button>
  );
}

/** Question card; correct highlighting only when the payload legitimately
 *  carries it (wrong-questions review / graded review). */
export function QuestionCard({ q, reveal, footer }: {
  q: Rec; reveal?: boolean; footer?: ReactNode;
}) {
  const { t, locale } = useApp();
  const options = Array.isArray(q.options) ? q.options as Rec[] : [];
  const correctIds = new Set(
    (Array.isArray(q.correct_option_ids) ? q.correct_option_ids : []).map(String));
  const explanation = localized(q, 'explanation', locale);
  return (
    <article className="card">
      <p style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginTop: 0 }}>
        {str(q.difficulty) && <StatusBadge value={q.difficulty} />}
        {q.marks !== undefined && q.marks !== null && (
          <Badge tone="neutral" icon="target">
            {t('exam.marks', { count: fmt(locale, num(q.marks), 1) })}
          </Badge>
        )}
        {num(q.negative_marks) > 0 && (
          <Badge tone="warning">
            {t('exam.negativeMarks', { count: fmt(locale, num(q.negative_marks), 2) })}
          </Badge>
        )}
        {str(q.source) && <Badge>{t('exam.source', { source: str(q.source) })}</Badge>}
      </p>
      <p className="question-text" style={{ marginTop: 0 }}>
        <MathText text={localized(q, 'body', locale)} />
      </p>
      {str(q.image_url) && (
        <SafeImage src={str(q.image_url)} alt={t('exam.imageAlt')} />
      )}
      {options.length > 0 && (
        <ol style={{ display: 'grid', gap: 8, paddingInlineStart: 22, margin: '10px 0' }}>
          {options.map((o) => {
            const isCorrect = !!reveal && (o.is_correct === true || correctIds.has(str(o.id)));
            return (
              <li key={str(o.id)}
                style={isCorrect ? { color: 'var(--success)', fontWeight: 700 } : undefined}>
                <MathText text={localized(o, 'body', locale)} />
                {isCorrect && <> <Icon name="checkCircle" size={16} /></>}
              </li>
            );
          })}
        </ol>
      )}
      {reveal && explanation && (
        <p className="muted">
          <strong>{t('result.explanation')}:</strong> <MathText text={explanation} />
        </p>
      )}
      {footer}
    </article>
  );
}

/** Policy acceptance prompt — only when the backend says acceptance is due. */
export function PolicyPrompt() {
  const { t, locale, navigate } = useApp();
  const [toasts, push] = useToasts();
  const [dismissed, setDismissed] = useState(false);
  const status = useSoftFetch('/policies/status');
  const rows = status.data ? unwrapList(status.data).items : [];
  const due = rows.filter((r) => r.requires_acceptance === true && r.accepted !== true);
  if (dismissed || status.failed || due.length === 0) return null;
  return (
    <section className="card" role="alertdialog" aria-label={t('policy.promptTitle')}
      style={{ borderColor: 'var(--warning)', marginBottom: 20 }}>
      <ToastStack items={toasts} />
      <h2 style={{ marginTop: 0, display: 'flex', gap: 8, alignItems: 'center' }}>
        <Icon name="shieldAlert" size={22} />{t('policy.promptTitle')}
      </h2>
      <p className="muted">{t('policy.promptBody')}</p>
      <ul>
        {due.map((r) => (
          <li key={str(r.kind)}>
            {localized(r, 'title', locale) || str(r.kind)}{' '}
            <button type="button" className="btn ghost small"
              onClick={() => navigate(str(r.kind) === 'privacy' ? '/privacy' : '/terms')}>
              {t('profile.policyView')}
            </button>
          </li>
        ))}
      </ul>
      <div className="exam-actions">
        <Button icon="check" onClick={async () => {
          try {
            for (const r of due) {
              await api('/policies/accept', { method: 'POST', body: { kind: str(r.kind) } });
            }
            push(t('policy.acceptedOk')); status.reload();
          } catch (e) { push(errText(t, e), 'danger'); }
        }}>{t('policy.acceptAll')}</Button>
        <Button variant="secondary" onClick={() => setDismissed(true)}>{t('policy.later')}</Button>
      </div>
    </section>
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
