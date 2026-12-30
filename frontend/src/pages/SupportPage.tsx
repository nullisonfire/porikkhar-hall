// Slice B live support. MySQL via API is the store; Cloudflare Durable
// Objects relay carries message/typing/presence frames, polling is the
// fallback. Attachments + voice notes go through the R2 presign flow
// (purpose=support); when storage is off the UI says so honestly and text
// still works. Staff (manage_support) get the inbox + canned quick replies.
// Design slice E: hairline panels/list rows, quiet bubbles, FAQ + contact
// below the chat. Realtime/polling/send logic unchanged.
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { useApp } from '../context/AppContext';
import {
  Avatar, Badge, Button, EmptyState, Field, PageHeader, SafeImage,
  Skeleton, StatusBadge, StatusIndicator, ToastStack, useToasts,
} from '../components/ui';
import { Icon } from '../components/icons';
import { api, ApiError } from '../lib/api';
import { formatDate, num, str, unwrapList, unwrapRecord } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import { backoffMs } from '../lib/logic';
import type { MessageKey } from '../i18n/messages';
import { errText, fmt, getMicStream, uploadFile, voiceErrorKey } from './student-shared';
import type { UploadedFile } from './student-shared';

interface Msg {
  id: string; senderId: string; body: string; createdAt: string;
  attachmentId: string; attachment: Rec | null; readAt: string;
}
const parseMsg = (m: Rec): Msg => ({
  id: str(m.id), senderId: str(m.sender_id ?? m.senderId), body: str(m.body),
  // WS frames use camelCase, REST snake_case — accept both or live
  // messages render with no date/attachment.
  createdAt: str(m.created_at ?? m.createdAt),
  attachmentId: str(m.attachment_id ?? m.attachmentId),
  attachment: (m.attachment && typeof m.attachment === 'object')
    ? m.attachment as Rec
    : ((m.attachment_url ?? m.attachmentUrl)
      ? { download_url: m.attachment_url ?? m.attachmentUrl,
          content_type: m.attachment_type ?? m.attachmentType ?? '',
          original_name: m.attachment_name ?? m.attachmentName ?? '' }
      : null),
  readAt: str(m.read_at ?? m.readAt),
});

const CANNED: MessageKey[] = [
  'support.canned1', 'support.canned2', 'support.canned3', 'support.canned4',
];
const ATTACH_TYPES = 'image/jpeg,image/png,image/webp,image/gif,application/pdf,audio/mpeg,audio/mp4,audio/ogg,audio/wav,audio/webm,video/mp4,video/webm,video/quicktime';

/** Help / FAQ / contact — same real FAQ copy as the landing page. */
function FaqSection() {
  const { t, navigate } = useApp();
  const faqs: [MessageKey, MessageKey][] = [
    ['landing.faq.q1', 'landing.faq.a1'], ['landing.faq.q2', 'landing.faq.a2'],
    ['landing.faq.q3', 'landing.faq.a3'], ['landing.faq.q4', 'landing.faq.a4'],
  ];
  return (
    <section className="u-mt-8" aria-label={t('landing.faq.title')}>
      <p className="eyebrow">{t('landing.faq.eyebrow')}</p>
      <h2 className="u-mt-0">{t('landing.faq.title')}</h2>
      <div className="faq u-mt-4">
        {faqs.map(([q, a]) => (
          <details key={q}>
            <summary>{t(q)}<Icon name="chevronDown" size={18} /></summary>
            <p>{t(a)}</p>
          </details>
        ))}
      </div>
      <div className="u-row u-mt-6">
        <Button variant="secondary" icon="mail" onClick={() => navigate('/contact')}>
          {t('support.goContact')}
        </Button>
        <Button variant="ghost" icon="card" onClick={() => navigate('/plans')}>
          {t('nav.plans')}
        </Button>
      </div>
    </section>
  );
}

export function SupportPage() {
  const { t, locale, me, navigate, online } = useApp();
  const [toasts, push] = useToasts();
  const canManageSupport = !!me && (me.user.role === 'root'
    || me.permissions.includes('manage_support') || me.permissions.includes('*'));
  const isStaff = canManageSupport;
  const [conversations, setConversations] = useState<Rec[] | null>(null);
  const [activeId, setActiveId] = useState('');
  const [messages, setMessages] = useState<Msg[]>([]);
  const [threadLoading, setThreadLoading] = useState(false);
  const [live, setLive] = useState(false);
  const [staffOnline, setStaffOnline] = useState<boolean | null>(null);
  const [typing, setTyping] = useState(false);
  const [draft, setDraft] = useState('');
  const [busy, setBusy] = useState(false);
  const [newSubject, setNewSubject] = useState('');
  const [showNew, setShowNew] = useState(false);
  const [pendingFile, setPendingFile] = useState<UploadedFile | null>(null);
  const [fileBusy, setFileBusy] = useState(false);
  const [recording, setRecording] = useState(false);
  const [recordSecs, setRecordSecs] = useState(0);
  const lastId = useRef(0);
  const logRef = useRef<HTMLDivElement>(null);
  const wsRef = useRef<WebSocket | null>(null);
  const typingTimer = useRef<number | undefined>(undefined);
  const typingSentAt = useRef(0);
  const recorderRef = useRef<MediaRecorder | null>(null);
  const recordTimer = useRef<number | undefined>(undefined);
  const myId = str(me?.user.id);

  const active = conversations?.find((c) => str(c.id) === activeId);
  const closed = str(active?.status) === 'closed';

  const merge = useCallback((incoming: Msg[]) => {
    setMessages((cur) => {
      const byId = new Map(cur.map((m) => [m.id, m]));
      for (const m of incoming) {
        const prev = byId.get(m.id);
        // Enrich, never drop: a WS frame without attachment metadata
        // must not shadow the REST copy (preview only after refresh),
        // and a local object-URL preview survives until signed URL.
        byId.set(m.id, prev ? {
          ...prev, ...m,
          body: m.body || prev.body,
          attachmentId: m.attachmentId || prev.attachmentId,
          attachment: (m.attachment && str(m.attachment.download_url))
            ? m.attachment : (prev.attachment ?? m.attachment),
          readAt: m.readAt || prev.readAt,
        } : m);
      }
      const merged = [...byId.values()]
        .sort((a, b) => num(a.id) - num(b.id));
      if (merged.length) lastId.current = num(merged[merged.length - 1].id);
      return merged;
    });
  }, []);

  const loadConversations = useCallback(async (selectFirst = false) => {
    // My conversations = mine only, even for staff (privacy). Staff
    // inbox lives in the admin console / explicit scope=all.
    const data = await api<unknown>('/support/conversations?scope=mine&per_page=50');
    const list = unwrapList(data).items;
    setConversations(list);
    if (selectFirst && list.length) {
      const open = list.find((c) => str(c.status) !== 'closed') ?? list[0];
      setActiveId((cur) => cur || str(open.id));
    }
    return list;
  }, []);

  useEffect(() => {
    if (!me) return;
    loadConversations(true).catch(() => setConversations([]));
    // Thread list + unread badges stay live without reload.
    const id = window.setInterval(() => {
      if (!document.hidden) void loadConversations().catch(() => undefined);
    }, 10000);
    return () => window.clearInterval(id);
  }, [me, loadConversations]);

  // Thread load + realtime/polling per active conversation.
  useEffect(() => {
    if (!activeId || !me) return;
    let cancelled = false;
    let ws: WebSocket | null = null;
    let pollTimer: number | undefined;
    let failures = 0;
    let isLive = false;
    setMessages([]);
    setThreadLoading(true);
    lastId.current = 0;
    setTyping(false);
    setStaffOnline(null);

    const poll = async () => {
      if (cancelled) return;
      try {
        const data = await api<unknown>(
          `/support/conversations/${activeId}/messages?since_id=${lastId.current}`);
        merge(unwrapList(data).items.map(parseMsg));
        failures = 0;
      } catch { failures += 1; }
      if (!cancelled) {
        // Polling fallback runs ALWAYS, not only when the socket is
        // down: a connected-but-silent relay (broadcast misconfigured)
        // previously hid the other side's replies until reload.
        // Live socket = slower safety poll; no socket = fast poll.
        const base = isLive ? 8000 : 3000;
        pollTimer = window.setTimeout(poll, Math.max(base, backoffMs(failures, base, 30000)));
      }
    };

    (async () => {
      try {
        const detail = await api<Rec>(`/support/conversations/${activeId}`);
        if (cancelled) return;
        const msgs = Array.isArray(detail.messages) ? detail.messages as Rec[] : [];
        merge(msgs.map(parseMsg));
      } catch { if (!cancelled) setMessages([]); }
      if (!cancelled) setThreadLoading(false);
      try {
        const grant = await api<Rec>('/support/chat-token',
          { method: 'POST', body: { conversation_id: num(activeId) } });
        const url = str(grant.websocket_url);
        if (!url) throw new Error('relay not configured');
        ws = new WebSocket(url, ['ph-chat', str(grant.token)]);
        wsRef.current = ws;
        ws.onopen = () => { if (!cancelled) { isLive = true; setLive(true); } };
        ws.onmessage = (ev) => {
          try {
            const frame = JSON.parse(String(ev.data)) as Rec;
            const type = str(frame.type);
            if (type === 'typing') {
              if (str(frame.userId) !== myId) {
                setTyping(frame.isTyping === true);
                window.clearTimeout(typingTimer.current);
                if (frame.isTyping === true) {
                  typingTimer.current = window.setTimeout(() => setTyping(false), 4000);
                }
              }
            } else if (type === 'presence.snapshot') {
              const users = Array.isArray(frame.online) ? frame.online as Rec[] : [];
              setStaffOnline(users.some((u) => str(u.role) === 'staff' && str(u.userId) !== myId)
                || (isStaff && users.length > 1));
            } else if (type === 'presence.join') {
              if (str(frame.role) === 'staff' && str(frame.userId) !== myId) setStaffOnline(true);
            } else if (type === 'presence.leave') {
              if (str(frame.role) === 'staff') setStaffOnline(false);
            } else {
              const raw = (frame.message && typeof frame.message === 'object')
                ? frame.message as Rec
                : (frame.id !== undefined && frame.body !== undefined ? frame : null);
              if (raw) {
                const parsed = parseMsg(raw);
                merge([parsed]); setTyping(false);
                void loadConversations().catch(() => undefined);
                // WS frames may lack signed attachment metadata; enrich
                // from REST now instead of waiting for a page refresh.
                if (parsed.attachmentId
                  && !(parsed.attachment && str(parsed.attachment.download_url))) {
                  void api<unknown>(`/support/conversations/${activeId}/messages?since_id=${Math.max(0, num(parsed.id) - 1)}`)
                    .then((d) => merge(unwrapList(d).items.map(parseMsg)))
                    .catch(() => undefined);
                }
              }
            }
          } catch { /* ignore malformed frames */ }
        };
        ws.onclose = () => {
          if (!cancelled) { isLive = false; setLive(false); }
        };
        ws.onerror = () => ws?.close();
      } catch { /* polling below covers it */ }
      if (!cancelled) void poll();
    })();

    return () => {
      cancelled = true;
      ws?.close();
      if (wsRef.current === ws) wsRef.current = null;
      window.clearTimeout(pollTimer);
      setLive(false);
    };
  }, [activeId, me, merge, myId, isStaff]);

  useEffect(() => {
    logRef.current?.scrollTo({ top: logRef.current.scrollHeight, behavior: 'smooth' });
  }, [messages, typing]);

  const sendTyping = useCallback(() => {
    const now = Date.now();
    if (now - typingSentAt.current < 2500) return;
    typingSentAt.current = now;
    try {
      wsRef.current?.send(JSON.stringify({ type: 'typing', isTyping: true }));
    } catch { /* relay optional */ }
  }, []);

  async function sendMessage(body: string, attachmentId?: number,
    local?: { url: string; type: string; name: string }) {
    const res = await api<Rec>(`/support/conversations/${activeId}/messages`, {
      method: 'POST',
      body: { body: body || undefined, attachment_id: attachmentId },
    });
    const msg = parseMsg(unwrapRecord(res, 'message', 'data'));
    if (local && !(msg.attachment && str(msg.attachment.download_url))) {
      msg.attachment = { download_url: local.url, content_type: local.type,
        original_name: local.name };
    }
    merge([msg]);
    void loadConversations().catch(() => undefined);
  }

  async function send(e: FormEvent) {
    e.preventDefault();
    const body = draft.trim();
    if ((!body && !pendingFile) || !activeId || fileBusy) return;
    setBusy(true);
    try {
      await sendMessage(body, pendingFile?.id, pendingFile?.localUrl
        ? { url: pendingFile.localUrl, type: pendingFile.type, name: pendingFile.name }
        : undefined);
      setDraft(''); setPendingFile(null);
    } catch (err) {
      push(err instanceof ApiError && err.code === 'conversation_closed'
        ? t('support.closedNote') : t('support.sendFailed'), 'danger');
    } finally { setBusy(false); }
  }

  async function attach(file: File) {
    if (file.size > 10 * 1024 * 1024) {
      push(t('stu.fileTooBig', { mb: fmt(locale, 10) }), 'danger'); return;
    }
    setPendingFile(null); // never send the previous file while this uploads
    setFileBusy(true);
    const localUrl = URL.createObjectURL(file);
    try {
      const up = await uploadFile(file, 'support');
      setPendingFile({ ...up, localUrl });
      push(t('stu.uploadedOk'));
    } catch (err) {
      push(err instanceof ApiError && err.code === 'storage_not_configured'
        ? t('stu.storageOff')
        : err instanceof ApiError && err.status === 422
          ? t('stu.fileTypeBad') : t('stu.uploadFailed'), 'danger');
    } finally { setFileBusy(false); }
  }

  async function toggleVoice() {
    if (recording) { recorderRef.current?.stop(); return; }
    try {
      const stream = await getMicStream();
      const mime = ['audio/webm', 'audio/ogg', 'audio/mp4']
        .find((m) => MediaRecorder.isTypeSupported(m)) ?? '';
      const recorder = new MediaRecorder(stream, mime ? { mimeType: mime } : undefined);
      const chunks: Blob[] = [];
      recorder.ondataavailable = (ev) => { if (ev.data.size) chunks.push(ev.data); };
      recorder.onstop = async () => {
        stream.getTracks().forEach((track) => track.stop());
        window.clearInterval(recordTimer.current);
        setRecording(false); setRecordSecs(0);
        const type = recorder.mimeType || 'audio/webm';
        const ext = type.includes('ogg') ? 'ogg' : type.includes('mp4') ? 'm4a' : 'webm';
        const file = new File(chunks, `voice-note.${ext}`, { type });
        setFileBusy(true);
        try {
          const up = await uploadFile(file, 'support');
          await sendMessage('', up.id,
            { url: URL.createObjectURL(file), type, name: file.name });
        } catch (err) {
          push(err instanceof ApiError && err.code === 'storage_not_configured'
            ? t('stu.storageOff') : errText(t, err), 'danger');
        } finally { setFileBusy(false); }
      };
      recorderRef.current = recorder;
      recorder.start();
      setRecording(true); setRecordSecs(0);
      recordTimer.current = window.setInterval(
        () => setRecordSecs((s) => s + 1), 1000);
    } catch (err) {
      push(t(voiceErrorKey(err)), 'danger');
    }
  }

  async function createConversation(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    try {
      const res = await api<Rec>('/support/conversations', {
        method: 'POST', body: { subject: newSubject.trim() },
      });
      const conv = unwrapRecord(res, 'conversation', 'data');
      setNewSubject(''); setShowNew(false);
      await loadConversations();
      setActiveId(str(conv.id));
    } catch (err) { push(errText(t, err), 'danger'); } finally { setBusy(false); }
  }

  const sortedConversations = useMemo(() => [...(conversations ?? [])]
    .sort((a, b) => Date.parse(str(b.last_message_at ?? b.created_at))
      - Date.parse(str(a.last_message_at ?? a.created_at))), [conversations]);

  if (!me) {
    return (
      <div className="page form-card">
        <PageHeader titleKey="support.title" bodyKey="support.body" />
        <section className="ds-panel ds-empty">
          <EmptyState icon="headset" titleKey="support.guestTitle" bodyKey="support.guestBody"
            action={(
              <div className="u-row u-justify-center">
                <Button icon="login" onClick={() => navigate('/login')}>{t('nav.login')}</Button>
                <Button variant="secondary" icon="mail" onClick={() => navigate('/contact')}>
                  {t('support.goContact')}
                </Button>
              </div>
            )} />
        </section>
        <FaqSection />
      </div>
    );
  }

  return (
    <div className="page">
      <ToastStack items={toasts} />
      <PageHeader titleKey="support.title" bodyKey="support.body"
        actions={(
          <Button icon="plus" aria-expanded={showNew} onClick={() => setShowNew(!showNew)}>
            {t('support.newChat')}
          </Button>
        )} />
      {canManageSupport && (
        <div className="alert info" role="status">
          <Icon name="users" size={18} /><span className="u-grow">{t('support.inboxNote')}</span>
          <Button size="sm" variant="secondary"
            onClick={() => navigate(me?.user.role === 'root' ? '/root/support' : '/admin/support')}>
            {t('support.openInbox')}
          </Button>
        </div>
      )}
      {showNew && (
        <form className="ds-panel u-mb-6" onSubmit={createConversation}>
          <Field labelKey="support.subject">
            <input value={newSubject} required minLength={3} maxLength={255}
              placeholder={t('support.subjectPlaceholder')}
              onChange={(e) => setNewSubject(e.target.value)} />
          </Field>
          <div className="exam-actions u-mt-0">
            <Button type="submit" loading={busy} icon="send">{t('support.startChat')}</Button>
            <Button variant="secondary" onClick={() => setShowNew(false)}>
              {t('common.cancel')}
            </Button>
          </div>
        </form>
      )}
      <div className="grid cols-2 support-grid">
        <section className="ds-panel support-list" aria-label={t('support.conversations')}>
          <div className="ds-panel-head">
            <h2 className="ds-panel-title u-mt-0">{t('support.conversations')}</h2>
            {conversations !== null && (
              <span className="u-meta num">{fmt(locale, sortedConversations.length)}</span>
            )}
          </div>
          {conversations === null ? <Skeleton rows={4} />
            : sortedConversations.length === 0 ? (
              <EmptyState icon="message" titleKey="support.conversations" bodyKey="support.empty"
                action={(
                  <Button icon="plus" onClick={() => setShowNew(true)}>
                    {t('support.newChat')}
                  </Button>
                )} />
            ) : (
              <div className="ds-list">
                {sortedConversations.map((c) => {
                  const owner = (c.user ?? {}) as Rec;
                  const unread = num(c.unread_count);
                  const isActive = str(c.id) === activeId;
                  return (
                    <button key={str(c.id)} type="button"
                      className="ds-menu-item touch-target"
                      aria-current={isActive ? 'true' : undefined}
                      aria-pressed={isActive}
                      onClick={() => setActiveId(str(c.id))}>
                      {isStaff && str(owner.name) && <Avatar name={str(owner.name)} size={28} />}
                      <span className="u-grow">
                        <strong className="u-break-anywhere">{str(c.subject)}</strong>
                        <br />
                        <span className="u-meta">
                          {isStaff && str(owner.name) ? `${str(owner.name)} · ` : ''}
                          {formatDate(locale, c.last_message_at ?? c.created_at)}
                        </span>
                      </span>
                      {isActive && <Icon name="check" size={16} />}
                      <StatusBadge value={c.status} />
                      {unread > 0 && (
                        <Badge tone="danger"><span className="num">{fmt(locale, unread)}</span></Badge>
                      )}
                    </button>
                  );
                })}
              </div>
            )}
        </section>
        <section className="ds-panel support-thread" aria-label={t('support.title')}>
          <div className="u-row">
            <Badge tone={live ? 'success' : 'warning'} icon={live ? 'zap' : 'clock'}>
              {live ? t('support.connected') : t('support.polling')}
            </Badge>
            {staffOnline !== null && !isStaff && (
              <StatusIndicator tone={staffOnline ? 'success' : 'warning'}>
                {staffOnline ? t('support.presenceOnline') : t('support.presenceOffline')}
              </StatusIndicator>
            )}
            {!online && <Badge tone="danger">{t('common.offline')}</Badge>}
            {active && <StatusBadge value={active.status} />}
          </div>
          {active && <h2 className="ds-section-title u-mt-4 u-break-anywhere">{str(active.subject)}</h2>}
          <hr className="ds-divider" />
          <div className="chat-log" ref={logRef} aria-live="polite" aria-label={t('support.title')}>
            {!activeId && !threadLoading && <p className="muted u-center">{t('support.empty')}</p>}
            {threadLoading && messages.length === 0 && <Skeleton rows={3} />}
            {activeId && !threadLoading && messages.length === 0 && <p className="muted u-center">{t('support.empty')}</p>}
            {messages.map((m) => {
              const mine = m.senderId === myId;
              const att = m.attachment;
              const attUrl = att ? str(att.download_url ?? att.signed_url ?? att.url) : '';
              const attType = att ? str(att.content_type) : '';
              const attName = att ? str(att.original_name) : '';
              return (
                <div key={m.id} className={`bubble${mine ? ' mine' : ''}`}>
                  <small>
                    {mine ? t('support.you') : t('support.staff')}
                    {' · '}{formatDate(locale, m.createdAt)}
                    {mine && (m.readAt
                      ? ` · ${t('support.read')}` : ` · ${t('support.sent')}`)}
                  </small>
                  {m.body && <span className="u-break-anywhere">{m.body}</span>}
                  {(m.attachmentId || att) && (
                    <span className="u-stack-2 u-mt-2">
                      {attUrl && attType.startsWith('image/') && (
                        <SafeImage src={attUrl} alt={attName || t('support.attachment')} />
                      )}
                      {attUrl && attType.startsWith('video/') && (
                        <video controls src={attUrl} preload="metadata" className="u-full"
                          aria-label={attName || t('support.attachment')} />
                      )}
                      {attUrl && attType.startsWith('audio/') && (
                        <audio controls src={attUrl} preload="metadata" className="u-full" />
                      )}
                      {attUrl
                        ? (
                          <a href={attUrl} target="_blank" rel="noreferrer" download
                            className="btn secondary small">
                            <Icon name="download" size={15} />
                            {t('support.download')}{attName ? ` · ${attName}` : ''}
                          </a>
                        )
                        : (
                          <Badge icon="paperclip">
                            {attName || t('support.attachment')}
                          </Badge>
                        )}
                    </span>
                  )}
                </div>
              );
            })}
            {typing && (
              <div className="bubble u-row" role="status">
                <span className="spinner" aria-hidden="true" />
                <small>{isStaff ? t('support.typingStudent') : t('support.typingStaff')}</small>
              </div>
            )}
          </div>
          {closed ? (
            <div className="alert warn u-mt-4" role="status">
              <Icon name="lock" size={18} />
              <span className="u-grow">{t('support.closedNote')}</span>
              <Button size="sm" icon="plus" onClick={() => setShowNew(true)}>
                {t('support.newChat')}
              </Button>
            </div>
          ) : (
            <>
              {canManageSupport && activeId && active
                && str(active.user_id) !== myId && (
                <div className="u-mt-4">
                  <p className="u-meta u-mt-0 u-mb-4">{t('support.quickReplies')}</p>
                  <div className="u-row">
                    {CANNED.map((key) => (
                      <button key={key} type="button" className="badge touch-target"
                        onClick={() => setDraft(t(key))}>
                        {t(key)}
                      </button>
                    ))}
                  </div>
                </div>
              )}
              {pendingFile && (
                <div className="u-stack-2 u-mt-4">
                  {pendingFile.localUrl && pendingFile.type.startsWith('image/') && (
                    <SafeImage src={pendingFile.localUrl} alt={pendingFile.name} />
                  )}
                  {pendingFile.localUrl && pendingFile.type.startsWith('video/') && (
                    <video controls src={pendingFile.localUrl} preload="metadata"
                      className="u-full" aria-label={pendingFile.name} />
                  )}
                  <p className="u-row">
                  <Badge tone="success" icon="paperclip">{pendingFile.name}</Badge>
                  <Button variant="ghost" size="sm" onClick={() => setPendingFile(null)}>
                    {t('stu.removeFile')}
                  </Button>
                  </p>
                </div>
              )}
              {fileBusy && (
                <p role="status" className="u-row u-mt-4">
                  <span className="spinner" aria-hidden="true" />{t('stu.uploading')}
                </p>
              )}
              {recording && (
                <p role="status" className="alert error u-mt-4">
                  <Icon name="mic" size={17} />
                  <span className="num">
                    {t('support.voiceRecording', { seconds: fmt(locale, recordSecs) })}
                  </span>
                </p>
              )}
              <form className="chat-form chat-composer" onSubmit={send} aria-busy={busy || undefined}>
                <label className="icon-btn touch-target" aria-label={t('support.attach')}
                  aria-disabled={fileBusy || !activeId || undefined}
                  title={`${t('support.attach')} — ${t('support.attachHint')}`}>
                  <Icon name="paperclip" size={20} />
                  <input type="file" accept={ATTACH_TYPES} disabled={fileBusy || !activeId}
                    className="visually-hidden" aria-label={t('support.attach')}
                    onChange={(e) => {
                      const file = e.target.files?.[0];
                      if (file) void attach(file);
                      e.target.value = '';
                    }} />
                </label>
                <button type="button" className="icon-btn touch-target"
                  aria-label={recording ? t('support.voiceStop') : t('support.voiceStart')}
                  aria-pressed={recording} disabled={!activeId || fileBusy}
                  onClick={() => void toggleVoice()}>
                  <Icon name={recording ? 'x' : 'mic'} size={20} />
                </button>
                <label className="visually-hidden" htmlFor="support-input">
                  {t('support.placeholder')}
                </label>
                <input id="support-input" value={draft} maxLength={5000} enterKeyHint="send"
                  onChange={(e) => { setDraft(e.target.value); sendTyping(); }}
                  placeholder={t('support.placeholder')} disabled={!activeId} />
                <Button type="submit" icon="send" loading={busy} className="chat-send"
                  aria-label={t('support.send')}
                  disabled={!activeId || fileBusy || (!draft.trim() && !pendingFile)}>
                  <span className="chat-send-label">{t('support.send')}</span>
                </Button>
              </form>
              <p className="u-row u-mt-2">
                <span className="u-meta u-ms-auto num">
                  {t('support.charCount', { count: fmt(locale, draft.length) })}
                  {' · '}{t('support.attachHint')}
                </span>
              </p>
            </>
          )}
        </section>
      </div>
      <FaqSection />
    </div>
  );
}
