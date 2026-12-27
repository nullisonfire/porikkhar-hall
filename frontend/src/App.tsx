import { lazy, Suspense } from 'react';
import { AppProvider, useApp } from './context/AppContext';
import { BoundaryFallback, ErrorBoundary, Skeleton } from './components/ui';
import { api } from './lib/api';
import { useEffect, useState } from 'react';
import { unwrapList } from './lib/adapters';

// Route-level code splitting: guests never download exam/admin code.
const LandingPage = lazy(() => import('./pages/PublicPages').then((m) => ({ default: m.LandingPage })));
const CatalogPage = lazy(() => import('./pages/PublicPages').then((m) => ({ default: m.CatalogPage })));
const AuthPage = lazy(() => import('./pages/AuthPages').then((m) => ({ default: m.AuthPage })));
const ExamSetupPage = lazy(() => import('./pages/ExamSetupPage').then((m) => ({ default: m.ExamSetupPage })));
const ExamPage = lazy(() => import('./pages/ExamPage').then((m) => ({ default: m.ExamPage })));
const ResultPage = lazy(() => import('./pages/ResultPage').then((m) => ({ default: m.ResultPage })));
const SupportPage = lazy(() => import('./pages/SupportPage').then((m) => ({ default: m.SupportPage })));
const AdminPage = lazy(() => import('./pages/AdminPages').then((m) => ({ default: m.AdminConsolePage })));
const PlansPage = lazy(() => import('./pages/StudentPages').then((m) => ({ default: m.PlansPage })));
const MyOrdersPage = lazy(() => import('./pages/StudentPages').then((m) => ({ default: m.MyOrdersPage })));
const ScheduledPage = lazy(() => import('./pages/StudentPages').then((m) => ({ default: m.ScheduledPage })));
const HistoryPage = lazy(() => import('./pages/StudentPages').then((m) => ({ default: m.HistoryPage })));
const FavouritesPage = lazy(() => import('./pages/StudentPages').then((m) => ({ default: m.FavouritesPage })));
const AnalyticsPage = lazy(() => import('./pages/StudentPages').then((m) => ({ default: m.AnalyticsPage })));
const NotificationsPage = lazy(() => import('./pages/StudentPages').then((m) => ({ default: m.NotificationsPage })));
const AnnouncementsPage = lazy(() => import('./pages/StudentPages').then((m) => ({ default: m.AnnouncementsPage })));
const ProfilePage = lazy(() => import('./pages/StudentPages').then((m) => ({ default: m.ProfilePage })));

function Shell() {
  const { t, locale, setLocale, theme, toggleTheme, me, navigate, path, online, refreshMe } = useApp();
  const pathname = path.split('?')[0];
  const isExam = /^\/exam\/[^/]+$/.test(pathname) && pathname !== '/exam/setup';
  const [unread, setUnread] = useState(0);
  useEffect(() => {
    if (!me) { setUnread(0); return; }
    let live = true;
    api<unknown>('/notifications?per_page=50')
      .then((d) => { if (live) setUnread(unwrapList(d).items.filter((n) => !n.read_at).length); })
      .catch(() => { if (live) setUnread(0); });
    return () => { live = false; };
  }, [me, pathname]);
  const links = [
    ['/', t('nav.home')], ['/catalog', t('nav.catalog')],
    ['/exam/setup', t('nav.exam')], ['/scheduled', t('nav.scheduled')],
    ['/plans', t('nav.plans')], ['/support', t('nav.support')],
    ...(me ? [
      ['/history', t('nav.history')], ['/favourites', t('nav.favourites')],
      ['/analytics', t('nav.analytics')], ['/my-orders', t('nav.myOrders')],
      ['/announcements', t('nav.announcements')], ['/profile', t('nav.profile')],
    ] as const : []),
  ] as const;
  const hasAdmin = !!me && (me.permissions.length > 0 || me.user.role === 'root' || me.user.role === 'admin');

  let page: React.ReactNode;
  if (pathname === '/') page = <LandingPage />;
  else if (pathname === '/catalog') page = <CatalogPage />;
  else if (pathname === '/login') page = <AuthPage mode="login" />;
  else if (pathname === '/register') page = <AuthPage mode="register" />;
  else if (pathname === '/exam/setup') page = <ExamSetupPage />;
  else if (pathname.startsWith('/exam/')) page = <ExamPage attemptId={decodeURIComponent(pathname.slice(6))} />;
  else if (pathname.startsWith('/results/')) page = <ResultPage attemptId={decodeURIComponent(pathname.slice(9))} />;
  else if (pathname === '/support') page = <SupportPage />;
  else if (pathname === '/plans') page = <PlansPage />;
  else if (pathname === '/my-orders') page = <MyOrdersPage />;
  else if (pathname === '/scheduled') page = <ScheduledPage />;
  else if (pathname === '/history') page = <HistoryPage />;
  else if (pathname === '/favourites') page = <FavouritesPage />;
  else if (pathname === '/analytics') page = <AnalyticsPage />;
  else if (pathname === '/notifications') page = <NotificationsPage />;
  else if (pathname === '/announcements') page = <AnnouncementsPage />;
  else if (pathname === '/profile') page = <ProfilePage />;
  else if (pathname === '/admin') page = <AdminPage />;
  else page = (
    <div className="state card" role="alert">
      <h1>{t('error.notFound')}</h1>
      <button className="btn" onClick={() => navigate('/')}>{t('nav.home')}</button>
    </div>
  );

  return (
    <>
      <a className="skip-link" href="#main">{t('nav.skip')}</a>
      {!online && <div className="offline-banner" role="status">{t('common.offline')}</div>}
      {!isExam && (
        <header className="header">
          <div className="wrap header-in">
            <a className="brand" href="/" onClick={(e) => { e.preventDefault(); navigate('/'); }}>
              {t('app.name')} <span aria-hidden="true">·</span>
            </a>
            <nav className="nav" aria-label={t('nav.menu')}>
              {links.map(([href, label]) => (
                <a key={href} href={href} aria-current={pathname === href ? 'page' : undefined}
                  onClick={(e) => { e.preventDefault(); navigate(href); }}>{label}</a>
              ))}
              {hasAdmin && (
                <a href="/admin" aria-current={pathname === '/admin' ? 'page' : undefined}
                  onClick={(e) => { e.preventDefault(); navigate('/admin'); }}>{t('nav.admin')}</a>
              )}
              {me && (
                <a href="/notifications" aria-current={pathname === '/notifications' ? 'page' : undefined}
                  aria-label={unread > 0 ? t('notifications.unread', { count: unread }) : t('nav.notifications')}
                  onClick={(e) => { e.preventDefault(); navigate('/notifications'); }}>
                  {t('nav.notifications')}
                  {unread > 0 && <span className="nav-badge" aria-hidden="true">{unread}</span>}
                </a>
              )}
              <button type="button" aria-label={t('nav.language')}
                onClick={() => setLocale(locale === 'bn' ? 'en' : 'bn')}>
                {locale === 'bn' ? 'EN' : 'বাংলা'}
              </button>
              <button type="button" aria-label={t('nav.theme')} aria-pressed={theme === 'dark'}
                onClick={toggleTheme}>{theme === 'dark' ? '☀' : '☾'}</button>
              {me ? (
                <button type="button" onClick={async () => {
                  await api('/auth/logout', { method: 'POST', body: {} }).catch(() => undefined);
                  await refreshMe(); navigate('/');
                }}>{t('nav.logout')}</button>
              ) : (
                <a href="/login" onClick={(e) => { e.preventDefault(); navigate('/login'); }}>
                  {t('nav.login')}
                </a>
              )}
            </nav>
          </div>
        </header>
      )}
      <main id="main" className="wrap" tabIndex={-1}>
        <ErrorBoundary fallback={<BoundaryFallback />}>
          <Suspense fallback={<Skeleton rows={4} />}>{page}</Suspense>
        </ErrorBoundary>
      </main>
      {!isExam && (
        <footer className="footer"><div className="wrap">{t('footer.note')}</div></footer>
      )}
    </>
  );
}

export default function App() {
  return <AppProvider><Shell /></AppProvider>;
}
