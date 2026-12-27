import { useCallback, useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';
import type { SupportMessage } from '../lib/types';
import { mapSupportMessage, parseRelayFrame } from '../lib/contract';
import type { RawSupportMessage } from '../lib/contract';
import { backoffMs } from '../lib/logic';
import { Skeleton } from '../components/ui';

// Support text chat (audit §11.10): MySQL via API is the store. Transport is
// a Cloudflare Durable Objects WebSocket relay when available; any failure
// transparently falls back to since_id polling with backoff. React is only
// the client — cPanel cannot hold sockets.
export function SupportPage() {
  const { t, me } = useApp();
  const [messages, setMessages] = useState<SupportMessage[] | null>(null);
  const [conversationId, setConversationId] = useState<number | null>(null);
  const [live, setLive] = useState(false);
  const [draft, setDraft] = useState('');
  const [busy, setBusy] = useState(false);
  const lastId = useRef<number>(0);
  const logRef = useRef<HTMLDivElement>(null);
  const myId = me?.user.id;

  const merge = useCallback((incoming: SupportMessage[]) => {
    setMessages((cur) => {
      const seen = new Set((cur ?? []).map((m) => String(m.id)));
      const merged = [...(cur ?? []), ...incoming.filter((m) => !seen.has(String(m.id)))];
      if (merged.length) lastId.current = Number(merged[merged.length - 1].id);
      return merged;
    });
  }, []);

  useEffect(() => {
    let cancelled = false;
    let ws: WebSocket | null = null;
    let pollTimer: number | undefined;
    let failures = 0;
    let convId: number | null = null;
    let isLive = false;

    const poll = async () => {
      if (cancelled || convId === null) return;
      try {
        const data = await api<{ data: RawSupportMessage[] }>(
          `/support/conversations/${convId}/messages?since_id=${lastId.current}`);
        merge(data.data.map((m) => mapSupportMessage(m, myId)));
        failures = 0;
      } catch { failures += 1; }
      if (!cancelled && !isLive) {
        pollTimer = window.setTimeout(poll, Math.max(3000, backoffMs(failures, 3000, 30000)));
      }
    };

    (async () => {
      try {
        // Reuse the newest open conversation; create one if none exists.
        const list = await api<{ data: { id: number; status: string }[] }>(
          '/support/conversations?per_page=20');
        let conv = list.data.find((c) => c.status !== 'closed');
        if (!conv) {
          const created = await api<{ conversation: { id: number; status: string } }>(
            '/support/conversations',
            { method: 'POST', body: { subject: 'Support / সহায়তা' } });
          conv = created.conversation;
        }
        if (cancelled) return;
        convId = conv.id;
        setConversationId(conv.id);
        const detail = await api<{ messages: RawSupportMessage[] }>(
          `/support/conversations/${conv.id}`);
        if (cancelled) return;
        merge(detail.messages.map((m) => mapSupportMessage(m, myId)));
        // Try the realtime relay; failure just means polling.
        try {
          const grant = await api<{ websocket_url: string | null; token: string }>(
            '/support/chat-token', { method: 'POST', body: { conversation_id: conv.id } });
          if (!grant.websocket_url) throw new Error('relay not configured');
          ws = new WebSocket(`${grant.websocket_url}?token=${encodeURIComponent(grant.token)}`);
          ws.onopen = () => { if (!cancelled) { isLive = true; setLive(true); } };
          ws.onmessage = (ev) => {
            try {
              const msg = parseRelayFrame(JSON.parse(String(ev.data)), myId);
              if (msg) merge([msg]);
            } catch { /* ignore malformed frames */ }
          };
          ws.onclose = () => {
            if (!cancelled) { isLive = false; setLive(false); void poll(); }
          };
          ws.onerror = () => ws?.close();
        } catch { void poll(); }
      } catch {
        if (!cancelled) setMessages([]);
      }
    })();

    return () => { cancelled = true; ws?.close(); window.clearTimeout(pollTimer); };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [merge, myId]);

  useEffect(() => {
    logRef.current?.scrollTo({ top: logRef.current.scrollHeight });
  }, [messages]);

  async function send(e: FormEvent) {
    e.preventDefault();
    const body = draft.trim();
    if (!body || !conversationId) return;
    setBusy(true);
    try {
      const { message } = await api<{ message: RawSupportMessage }>(
        `/support/conversations/${conversationId}/messages`,
        { method: 'POST', body: { body } });
      merge([mapSupportMessage(message, myId)]);
      setDraft('');
    } catch {
      // Keep the draft; offline banner explains. Nothing is silently lost.
    } finally { setBusy(false); }
  }

  return (
    <div className="page" style={{ maxWidth: 680, margin: '0 auto' }}>
      <h1>{t('support.title')}</h1>
      <p className="muted">{t('support.body')}</p>
      <p><span className="badge">{live ? `● ${t('support.connected')}` : t('support.polling')}</span></p>
      {!me && <div className="alert" role="status">{t('error.unauthorized')}</div>}
      {messages === null ? <Skeleton rows={3} /> : (
        <section className="card">
          <div className="chat-log" ref={logRef} aria-live="polite" aria-label={t('support.title')}>
            {messages.length === 0 && <p className="muted">{t('support.empty')}</p>}
            {messages.map((m) => (
              <div key={m.id} className={`bubble${m.sender === 'user' ? ' mine' : ''}`}>
                <small>{m.sender === 'user' ? t('support.you') : t('support.staff')}</small>
                {m.body}
              </div>
            ))}
          </div>
          <form className="chat-form" onSubmit={send}>
            <label className="visually-hidden" htmlFor="support-input">{t('support.placeholder')}</label>
            <input id="support-input" value={draft} maxLength={2000}
              onChange={(e) => setDraft(e.target.value)}
              placeholder={t('support.placeholder')} disabled={!conversationId} />
            <button className="btn" type="submit" disabled={busy || !draft.trim()}>
              {t('support.send')}
            </button>
          </form>
        </section>
      )}
    </div>
  );
}
