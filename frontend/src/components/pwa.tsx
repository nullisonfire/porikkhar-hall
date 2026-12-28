// PWA install + service-worker update prompts (bn/en via t()).
// The worker (public/sw.js) never activates itself: an update waits until
// the student taps Update, and prompts stay hidden during a live exam so
// nothing reloads mid-attempt (autosave/drafts are unaffected either way).
import { useEffect, useRef, useState } from 'react';
import { useApp } from '../context/AppContext';
import { Button } from './ui';
import { Icon } from './icons';

interface InstallEvent extends Event {
  prompt: () => Promise<void>;
  userChoice: Promise<{ outcome: string }>;
}

const DISMISS_KEY = 'ph-pwa-install-dismissed';
const DISMISS_MS = 7 * 24 * 60 * 60 * 1000;

export function PwaPrompts() {
  const { t, path } = useApp();
  const [installEvent, setInstallEvent] = useState<InstallEvent | null>(null);
  const [waiting, setWaiting] = useState<ServiceWorker | null>(null);
  const reloading = useRef(false);
  const inExam = /^\/exam\/[^/]+$/.test(path.split('?')[0])
    && path.split('?')[0] !== '/exam/setup';

  useEffect(() => {
    const onInstall = (e: Event) => {
      e.preventDefault();
      let dismissedAt = 0;
      try { dismissedAt = Number(localStorage.getItem(DISMISS_KEY)) || 0; } catch { /* ignore */ }
      if (Date.now() - dismissedAt < DISMISS_MS) return;
      setInstallEvent(e as InstallEvent);
    };
    window.addEventListener('beforeinstallprompt', onInstall);
    return () => window.removeEventListener('beforeinstallprompt', onInstall);
  }, []);

  useEffect(() => {
    if (!('serviceWorker' in navigator) || !import.meta.env.PROD) return;
    let reg: ServiceWorkerRegistration | undefined;
    navigator.serviceWorker.register('/sw.js').then((r) => {
      reg = r;
      if (r.waiting && navigator.serviceWorker.controller) setWaiting(r.waiting);
      r.addEventListener('updatefound', () => {
        const worker = r.installing;
        if (!worker) return;
        worker.addEventListener('statechange', () => {
          if (worker.state === 'installed' && navigator.serviceWorker.controller) {
            setWaiting(worker);
          }
        });
      });
    }).catch(() => undefined);
    const onController = () => {
      if (reloading.current) return;
      reloading.current = true;
      window.location.reload();
    };
    navigator.serviceWorker.addEventListener('controllerchange', onController);
    return () => {
      navigator.serviceWorker.removeEventListener('controllerchange', onController);
      void reg;
    };
  }, []);

  if (inExam) return null;
  if (waiting) {
    return (
      <div className="offline-banner" role="status" style={{ justifyContent: 'center', gap: 12 }}>
        <Icon name="refresh" size={17} />
        <span><strong>{t('pwa.updateTitle')}</strong> {t('pwa.updateBody')}</span>
        <Button size="sm" onClick={() => waiting.postMessage({ type: 'SKIP_WAITING' })}>
          {t('pwa.update')}
        </Button>
        <Button size="sm" variant="ghost" onClick={() => setWaiting(null)}>{t('pwa.later')}</Button>
      </div>
    );
  }
  if (installEvent) {
    return (
      <div className="offline-banner" role="status" style={{ justifyContent: 'center', gap: 12 }}>
        <Icon name="download" size={17} />
        <span><strong>{t('pwa.installTitle')}</strong> {t('pwa.installBody')}</span>
        <Button size="sm" onClick={async () => {
          await installEvent.prompt();
          await installEvent.userChoice.catch(() => undefined);
          setInstallEvent(null);
        }}>{t('pwa.install')}</Button>
        <Button size="sm" variant="ghost" onClick={() => {
          try { localStorage.setItem(DISMISS_KEY, String(Date.now())); } catch { /* ignore */ }
          setInstallEvent(null);
        }}>{t('pwa.later')}</Button>
      </div>
    );
  }
  return null;
}
