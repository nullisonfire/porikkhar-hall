// Slice B live support. MySQL via API is the store; Cloudflare Durable
// Objects relay carries message/typing/presence frames, polling is the
// fallback. Attachments + voice notes go through the R2 presign flow
// (purpose=support); when storage is off the UI says so honestly and text
// still works. Staff (manage_support) get the inbox + canned quick replies.
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { useApp } from '../context/AppContext';
import {
  Avatar, Badge, Button, EmptyState, Field, PageHeader, SafeImage,
  Skeleton, StatusBadge, ToastStack, useToasts,
} from '../components/ui';
import { Icon } from '../components/icons';
import { api, ApiError } from '../lib/api';
import { formatDate, num, str, unwrapList, unwrapRecord } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import { backoffMs } from '../lib/logic';
import type { MessageKey } from '../i18n/messages';
import { errText, fmt, uploadFile } from './student-shared';
import type { UploadedFile } from './student-shared';

interface Msg {
  id: string; senderId: string; body: string; createdAt: string;
  attachmentId: string; attachment: Rec | null; readAt: string;
}
const parseMsg = (m: Rec): Msg => ({
  id: str(m.id), senderId: str(m.sender_id ?? m.senderId), body: str(m.body),
  createdAt: str(m.created_at),
  attachmentId: str(m.attachment_id),
  attachment: (m.attachment && typeof m.attachment === 'object')
    ? m.attachment as Rec : null,
  readAt: str(m.read_at),
});

const CANNED: MessageKey[] = [
  'support.canned1', 'support.canned2', 'support.canned3', 'support.canned4',
];
const ATTACH_TYPES = 'image/jpeg,image/png,image/webp,image/gif,application/pdf,audio/mpeg,audio/mp4,audio/ogg,audio/wav,audio/webm';

export function SupportPage() {
  const { t, locale, me, navigate, online } = useApp();
  const [toasts, push] = useToasts();
  const isStaff = !!me && (me.user.role === 'root' || me.user.role === 'admin'
    || me.permissions.includes('manage_support') || me.permissions.includes('*'));
  const [conversations, setConversations] = useState<Rec[] | null>(null);
  const [activeId, setActiveId] = useState('');
  const [messages, setMessages] = useState<Msg[]>([]);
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
      const seen = new Set(cur.map((m) => m.id));
      const merged = [...cur, ...incoming.filter((m) => !seen.has(m.id))]
        .sort((a, b) => num(a.id) - num(b.id));
      if (merged.length) lastId.current = num(merged[merged.length - 1].id);
      return merged;
    });
  }, []);

  const loadConversations = useCallback(async (selectFirst = false) => {
    const data = await api<unknown>('/support/conversations?per_page=50');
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
      if (!cancelled && !isLive) {
        pollTimer = window.setTimeout(poll, Math.max(3000, backoffMs(failures, 3000, 30000)));
      }
    };

    (async () => {
      try {
        const detail = await api<Rec>(`/support/conversations/${activeId}`);
        if (cancelled) return;
        const msgs = Array.isArray(detail.messages) ? detail.messages as Rec[] : [];
        merge(msgs.map(parseMsg));
      } catch { if (!cancelled) setMessages([]); }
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
              if (raw) { merge([parseMsg(raw)]); setTyping(false); }
            }
          } catch { /* ignore malformed frames */ }
        };
        ws.onclose = () => {
          if (!cancelled) { isLive = false; setLive(false); void poll(); }
        };
        ws.onerror = () => ws?.close();
      } catch { void poll(); }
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

  async function sendMessage(body: string, attachmentId?: number) {
    const res = await api<Rec>(`/support/conversations/${activeId}/messages`, {
      method: 'POST',
      body: { body: body || undefined, attachment_id: attachmentId },
    });
    merge([parseMsg(unwrapRecord(res, 'message', 'data'))]);
    void loadConversations().catch(() => undefined);
  }

  async function send(e: FormEvent) {
    e.preventDefault();
    const body = draft.trim();
    if ((!body && !pendingFile) || !activeId) return;
    setBusy(true);
    try {
      await sendMessage(body, pendingFile?.id);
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
    setFileBusy(true);
    try {
      const up = await uploadFile(file, 'support');
      setPendingFile(up);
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
    if (typeof MediaRecorder === 'undefined' || !navigator.mediaDevices?.getUserMedia) {
      push(t('support.voiceUnsupported'), 'warning'); return;
    }
    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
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
          await sendMessage('', up.id);
        } catch (err) {
          push(err instanceof ApiError && err.code === 'storage_not_configured'
            ? t('stu.storageOff') : t('stu.uploadFailed'), 'danger');
        } finally { setFileBusy(false); }
      };
      recorderRef.current = recorder;
      recorder.start();
      setRecording(true); setRecordSecs(0);
      recordTimer.current = window.setInterval(
        () => setRecordSecs((s) => s + 1), 1000);
    } catch { push(t('support.voiceDenied'), 'danger'); }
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
      <div className="page" style={{ maxWidth: 680, margin: '0 auto' }}>
        <PageHeader titleKey="support.title" bodyKey="support.body" />
        <EmptyState icon="headset" titleKey="support.guestTitle" bodyKey="support.guestBody"
          action={(
            <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap', justifyContent: 'center' }}>
              <Button icon="login" onClick={() => navigate('/login')}>{t('nav.login')}</Button>
              <Button variant="secondary" icon="mail" onClick={() => navigate('/contact')}>
                {t('support.goContact')}
              </Button>
            </div>
          )} />
      </div>
    );
  }

  return (
    <div className="page">
      <ToastStack items={toasts} />
      <PageHeader titleKey="support.title" bodyKey="support.body"
        actions={(
          <Button icon="plus" onClick={() => setShowNew(!showNew)}>
            {t('support.newChat')}
          </Button>
        )} />
      {isStaff && (
        <div className="alert info" role="status">
          <Icon name="users" size={18} /><span>{t('support.inboxNote')}</span>
        </div>
      )}
      {showNew && (
        <form className="card" style={{ marginBottom: 20 }} onSubmit={createConversation}>
          <Field labelKey="support.subject">
            <input value={newSubject} required minLength={3} maxLength={255}
              placeholder={t('support.subjectPlaceholder')}
              onChange={(e) => setNewSubject(e.target.value)} />
          </Field>
          <div className="exam-actions">
            <Button type="submit" loading={busy} icon="send">{t('support.startChat')}</Button>
            <Button variant="secondary" onClick={() => setShowNew(false)}>
              {t('common.cancel')}
            </Button>
          </div>
        </form>
      )}
      <div className="grid cols-2" style={{ alignItems: 'start' }}>
        <section className="card" aria-label={t('support.conversations')}>
          <h2 style={{ marginTop: 0 }}>{t('support.conversations')}</h2>
          {conversations === null ? <Skeleton rows={4} />
            : sortedConversations.length === 0 ? (
              <EmptyState icon="message" titleKey="support.title" bodyKey="support.empty"
                action={(
                  <Button icon="plus" onClick={() => setShowNew(true)}>
                    {t('support.newChat')}
                  </Button>
                )} />
            ) : (
              <div style={{ display: 'grid', gap: 8 }}>
                {sortedConversations.map((c) => {
                  const owner = (c.user ?? {}) as Rec;
                  const unread = num(c.unread_count);
                  return (
                    <button key={str(c.id)} type="button" className="card"
                      aria-current={str(c.id) === activeId ? 'true' : undefined}
                      style={{
                        textAlign: 'start', cursor: 'pointer', font: 'inherit', color: 'inherit',
                        borderColor: str(c.id) === activeId ? 'var(--accent)' : undefined,
                        padding: 14,
                      }}
                      onClick={() => setActiveId(str(c.id))}>
                      <span style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                        {isStaff && str(owner.name) && <Avatar name={str(owner.name)} size={28} />}
                        <strong style={{ flex: 1, minWidth: 0, overflowWrap: 'anywhere' }}>
                          {str(c.subject)}
                        </strong>
                        <StatusBadge value={c.status} />
                        {unread > 0 && (
                          <Badge tone="danger">{fmt(locale, unread)}</Badge>
                        )}
                      </span>
                      <span className="muted" style={{ display: 'block', marginTop: 4 }}>
                        {isStaff && str(owner.name) ? `${str(owner.name)} · ` : ''}
                        {formatDate(locale, c.last_message_at ?? c.created_at)}
                      </span>
                    </button>
                  );
                })}
              </div>
            )}
        </section>
        <section className="card" aria-label={t('support.title')}>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
            <Badge tone={live ? 'success' : 'warning'} icon={live ? 'zap' : 'clock'}>
              {live ? t('support.connected') : t('support.polling')}
            </Badge>
            {staffOnline !== null && !isStaff && (
              <span className={`status-ind ${staffOnline ? 'tone-success' : 'tone-warning'}`}>
                <span className="dot" aria-hidden="true" />
                {staffOnline ? t('support.presenceOnline') : t('support.presenceOffline')}
              </span>
            )}
            {!online && <Badge tone="danger">{t('common.offline')}</Badge>}
            {active && <StatusBadge value={active.status} />}
          </div>
          {active && <h2 style={{ overflowWrap: 'anywhere' }}>{str(active.subject)}</h2>}
          <div className="chat-log" ref={logRef} aria-live="polite" aria-label={t('support.title')}
            style={{ marginTop: 12 }}>
            {!activeId && <p className="muted">{t('support.empty')}</p>}
            {activeId && messages.length === 0 && <p className="muted">{t('support.empty')}</p>}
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
                  {m.body && <span style={{ overflowWrap: 'anywhere' }}>{m.body}</span>}
                  {(m.attachmentId || att) && (
                    <span style={{ display: 'grid', gap: 6, marginTop: 6 }}>
                      {attUrl && attType.startsWith('image/')
                        ? <SafeImage src={attUrl} alt={attName || t('support.attachment')} />
                        : attUrl && attType.startsWith('audio/')
                          ? <audio controls src={attUrl} preload="metadata" />
                          : attUrl
                            ? (
                              <a href={attUrl} target="_blank" rel="noreferrer"
                                className="btn secondary small">
                                <Icon name="download" size={15} />
                                {attName || t('support.attachment')}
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
              <div className="bubble" role="status">
                <small>{isStaff ? t('support.typingStudent') : t('support.typingStaff')}</small>
                <span className="spinner" aria-hidden="true" />
              </div>
            )}
          </div>
          {closed && !isStaff ? (
            <div className="alert warn" role="status" style={{ marginTop: 14 }}>
              <Icon name="lock" size={18} />
              <span style={{ flex: 1 }}>{t('support.closedNote')}</span>
              <Button size="sm" icon="plus" onClick={() => setShowNew(true)}>
                {t('support.newChat')}
              </Button>
            </div>
          ) : (
            <>
              {isStaff && activeId && (
                <div style={{ marginTop: 14 }}>
                  <p className="muted" style={{ margin: '0 0 6px' }}>{t('support.quickReplies')}</p>
                  <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                    {CANNED.map((key) => (
                      <button key={key} type="button" className="badge"
                        style={{ cursor: 'pointer', minHeight: 36, padding: '6px 12px', textAlign: 'start' }}
                        onClick={() => setDraft(t(key))}>
                        {t(key)}
                      </button>
                    ))}
                  </div>
                </div>
              )}
              {pendingFile && (
                <p style={{ marginTop: 12 }}>
                  <Badge tone="success" icon="paperclip">{pendingFile.name}</Badge>{' '}
                  <Button variant="ghost" size="sm" onClick={() => setPendingFile(null)}>
                    {t('stu.removeFile')}
                  </Button>
                </p>
              )}
              {recording && (
                <p role="status" style={{ color: 'var(--danger)', fontWeight: 700 }}>
                  <Icon name="mic" size={17} />{' '}
                  {t('support.voiceRecording', { seconds: fmt(locale, recordSecs) })}
                </p>
              )}
              <form className="chat-form" onSubmit={send}>
                <label className="icon-btn" aria-label={t('support.attach')}
                  title={`${t('support.attach')} — ${t('support.attachHint')}`}
                  style={{ cursor: fileBusy ? 'wait' : 'pointer' }}>
                  <Icon name="paperclip" size={20} />
                  <input type="file" accept={ATTACH_TYPES} disabled={fileBusy || !activeId}
                    className="visually-hidden" aria-label={t('support.attach')}
                    onChange={(e) => {
                      const file = e.target.files?.[0];
                      if (file) void attach(file);
                      e.target.value = '';
                    }} />
                </label>
                <button type="button" className="icon-btn"
                  aria-label={recording ? t('support.voiceStop') : t('support.voiceStart')}
                  aria-pressed={recording} disabled={!activeId || fileBusy}
                  style={recording ? { color: 'var(--danger)' } : undefined}
                  onClick={() => void toggleVoice()}>
                  <Icon name="mic" size={20} />
                </button>
                <label className="visually-hidden" htmlFor="support-input">
                  {t('support.placeholder')}
                </label>
                <input id="support-input" value={draft} maxLength={5000}
                  onChange={(e) => { setDraft(e.target.value); sendTyping(); }}
                  placeholder={t('support.placeholder')} disabled={!activeId} />
                <Button type="submit" icon="send" loading={busy}
                  disabled={!activeId || (!draft.trim() && !pendingFile)}>
                  {t('support.send')}
                </Button>
              </form>
              <p className="muted" style={{ textAlign: 'end', margin: '4px 0 0' }}>
                {t('support.charCount', { count: fmt(locale, draft.length) })}
                {' · '}{t('support.attachHint')}
              </p>
            </>
          )}
        </section>
      </div>
    </div>
  );
}
