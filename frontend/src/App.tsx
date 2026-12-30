// Routing + shell selection (Slice A).
// - Public routes: PublicHeader/Footer. Auth: split layout (own chrome).
// - Student routes (logged in): StudentShell sidebar + bottom nav.
// - /admin/* and /root/*: dark console shells; the console page reads the
//   section from the path (deep-linkable). Slice C owns AdminPages content.
// - Optional student exports: if StudentPages exports DashboardPage /
//   WrongQuestionsPage / SecurityPage / RedeemPage / SubscriptionsPage they
//   are used automatically; until then sensible existing pages stand in.
// - Gates: maintenance (GET /site when backend provides it; absent = off),
//   banned/suspended account (except /contact), offline banner.
import { lazy, Suspense, useEffect, useRef, useState } from 'react';
import type { ComponentType, ReactNode } from 'react';
import { AppProvider, useApp } from './context/AppContext';
import { BoundaryFallback, ErrorBoundary, Skeleton } from './components/ui';
import { BannedGate, PublicFooter, PublicHeader } from './components/shells';
import {
  AnnouncementSurfaces, HijackBanner, MaintenanceAdminBanner,
  MaintenanceScreen, PolicyGate,
} from './components/surfaces';
import {
  authLandingPath, isStaffRole, maintenanceDecision, shouldRedirectFromAuth, siteText,
} from './lib/site-config';
import { Icon } from './components/icons';
import { PwaPrompts } from './components/pwa';
import { Snowfall } from './components/snowfall';
import { api } from './lib/api';
import { str, unwrapList } from './lib/adapters';
import type { Rec } from './lib/adapters';
import type { Audience, Locale, MessageKey } from './i18n/messages';
import {
  audiencesForPath, loadCatalogues, subscribeCatalogues,
} from './i18n/messages';

// Route-level code splitting: guests never download exam/admin code, and
// each route chunk loads only its audience catalogue for the active locale
// (perf P0-1). Locale is read from storage here because lazy loaders run
// outside React; Shell's effect covers later locale toggles.
function storedLocale(): Locale {
  try { return localStorage.getItem('ph-lang') === 'en' ? 'en' : 'bn'; } catch { return 'bn'; }
}
// eslint-disable-next-line @typescript-eslint/no-explicit-any
type PageModule = Record<string, ComponentType<any> | undefined>;
function lazyPage(
  load: () => Promise<unknown>, name: string, audiences: Audience[] = [],
) {
  return lazy(async () => {
    const [raw] = await Promise.all([
      load(), loadCatalogues(audiences, storedLocale()),
    ]);
    return { default: (raw as PageModule)[name] as ComponentType<any> };
  });
}
const pub = (name: string) => lazyPage(
  () => import('./pages/PublicPages'), name);
const LandingPage = pub('LandingPage');
const CatalogPage = pub('CatalogPage');
const TermsPage = pub('TermsPage');
const PrivacyPage = pub('PrivacyPage');
const RefundPage = pub('RefundPage');
const ContactPage = pub('ContactPage');
const MaintenancePage = pub('MaintenancePage');
const NotFoundPage = pub('NotFoundPage');
const AuthPage = lazyPage(
  () => import('./pages/AuthPages'), 'AuthPage');
const ForgotPasswordPage = lazyPage(
  () => import('./pages/AuthPages'), 'ForgotPasswordPage');
const ResetPasswordPage = lazyPage(
  () => import('./pages/AuthPages'), 'ResetPasswordPage');
const VerifyEmailPage = lazyPage(
  () => import('./pages/AuthPages'), 'VerifyEmailPage');
// Exam runner/setup/results import student-shared helpers and use a few
// student keys, so both catalogues ride along.
const ExamSetupPage = lazyPage(
  () => import('./pages/ExamSetupPage'), 'ExamSetupPage', ['exam', 'student']);
const ExamPage = lazyPage(
  () => import('./pages/ExamPage'), 'ExamPage', ['exam', 'student']);
const ResultPage = lazyPage(
  () => import('./pages/ResultPage'), 'ResultPage', ['exam', 'student']);
const SupportPage = lazyPage(
  () => import('./pages/SupportPage'), 'SupportPage', ['student', 'exam']);
const AdminPage = lazyPage(
  () => import('./pages/AdminPages'), 'AdminConsolePage', ['admin']);
// Sidebar shell (student/admin/root chrome) is its own lazy chunk.
const AppShell = lazy(() => import('./components/app-shell')
  .then((m) => ({ default: m.AppShell })));
// Student pages split by route group so e.g. /profile skips commerce code.
const learn = (name: string) => lazyPage(
  () => import('./pages/StudentLearn'), name, ['student', 'exam']);
const account = (name: string) => lazyPage(
  () => import('./pages/StudentAccount'), name, ['student', 'exam']);
const commerce = (name: string) => lazyPage(
  () => import('./pages/StudentCommerce'), name, ['student', 'exam']);
const DashboardPage = learn('DashboardPage');
const WrongQuestionsPage = learn('WrongQuestionsPage');
const ScheduledPage = learn('ScheduledPage');
const ScheduledDetailPage = learn('ScheduledDetailPage');
const LeaderboardPage = learn('LeaderboardPage');
const HistoryPage = learn('HistoryPage');
const FavouritesPage = learn('FavouritesPage');
const AnalyticsPage = learn('AnalyticsPage');
const QuestionBankPage = learn('QuestionBankPage');
const SecurityPage = account('SecurityPage');
const NotificationsPage = account('NotificationsPage');
const AnnouncementsPage = account('AnnouncementsPage');
const ProfilePage = account('ProfilePage');
const RedeemPage = commerce('RedeemPage');
const SubscriptionsPage = commerce('SubscriptionsPage');
const PlansPage = commerce('PlansPage');
const MyOrdersPage = commerce('MyOrdersPage');

const STUDENT_ROUTES: Record<string, { page: ComponentType; titleKey: MessageKey }> = {
  '/dashboard': { page: DashboardPage, titleKey: 'nav.dashboard' },
  '/wrong-questions': { page: WrongQuestionsPage, titleKey: 'nav.wrong' },
  '/security': { page: SecurityPage, titleKey: 'nav.security' },
  '/account/security': { page: SecurityPage, titleKey: 'nav.security' },
  '/redeem-voucher': { page: RedeemPage, titleKey: 'nav.redeem' },
  '/subscriptions': { page: SubscriptionsPage, titleKey: 'nav.subscriptions' },
  '/plans': { page: PlansPage, titleKey: 'nav.plans' },
  '/my-orders': { page: MyOrdersPage, titleKey: 'nav.myOrders' },
  '/scheduled': { page: ScheduledPage, titleKey: 'nav.scheduled' },
  '/leaderboard': { page: LeaderboardPage, titleKey: 'nav.leaderboard' },
  '/history': { page: HistoryPage, titleKey: 'nav.history' },
  '/favourites': { page: FavouritesPage, titleKey: 'nav.favourites' },
  '/analytics': { page: AnalyticsPage, titleKey: 'nav.analytics' },
  '/question-bank': { page: QuestionBankPage, titleKey: 'nav.qbank' },
  '/notifications': { page: NotificationsPage, titleKey: 'nav.notifications' },
  '/announcements': { page: AnnouncementsPage, titleKey: 'nav.announcements' },
  '/profile': { page: ProfilePage, titleKey: 'nav.profile' },
  '/support': { page: SupportPage, titleKey: 'nav.support' },
  '/exam/setup': { page: ExamSetupPage, titleKey: 'nav.freeExam' },
  '/catalog': { page: CatalogPage, titleKey: 'nav.classes' },
};

/** Low-end / reduced-motion degradation (original motion.ts parity).
 * Live-listens to the media query (P1-22) so OS toggles apply without reload. */
function useMotionPreference() {
  useEffect(() => {
    const mq = window.matchMedia('(prefers-reduced-motion: reduce)');
    const apply = () => {
      try {
        const nav = navigator as Navigator & {
          deviceMemory?: number; connection?: { saveData?: boolean };
        };
        const reduced = mq.matches
          || nav.connection?.saveData === true
          || (nav.deviceMemory !== undefined && nav.deviceMemory <= 2)
          || (navigator.hardwareConcurrency !== undefined && navigator.hardwareConcurrency <= 2);
        if (reduced) document.documentElement.dataset.motion = 'reduced';
        else delete document.documentElement.dataset.motion;
      } catch { /* keep full motion */ }
    };
    apply();
    mq.addEventListener?.('change', apply);
    return () => mq.removeEventListener?.('change', apply);
  }, []);
}

/** Document title key per route (WCAG 2.4.2); bn/en via t(). */
function routeTitleKey(pathname: string): MessageKey {
  if (pathname === '/') return 'nav.home';
  if (pathname.startsWith('/catalog')) return 'nav.classes';
  if (pathname === '/terms') return 'nav.terms';
  if (pathname === '/privacy') return 'nav.privacy';
  if (pathname === '/refund') return 'nav.refund';
  if (pathname === '/account/security') return 'nav.security';
  if (pathname === '/contact') return 'nav.contact';
  if (pathname === '/maintenance') return 'gate.maintenance.title';
  if (pathname === '/login') return 'auth.login.title';
  if (pathname === '/register') return 'auth.register.title';
  if (pathname === '/forgot-password') return 'auth.forgot.title';
  if (pathname === '/reset-password') return 'auth.reset.title';
  if (pathname === '/verify-email') return 'auth.verify.title';
  if (pathname.startsWith('/results/')) return 'result.title';
  if (/^\/scheduled\/[^/]+$/.test(pathname)) return 'nav.scheduled';
  if (pathname === '/admin' || pathname.startsWith('/admin/')) return 'shell.admin';
  if (pathname === '/root' || pathname.startsWith('/root/')) return 'shell.root';
  if (/^\/exam\/[^/]+$/.test(pathname) && pathname !== '/exam/setup') return 'exam.title';
  return STUDENT_ROUTES[pathname]?.titleKey ?? 'gate.notFound.title';
}

function Shell() {
  const { t, me, authLoading, path, online, locale, site, siteName, navigate } = useApp();
  const pathname = path.split('?')[0].replace(/\/+$/, '') || '/';
  useMotionPreference();
  const [unread, setUnread] = useState(0);
  // Lazy catalogues: re-render when one registers; load what this route +
  // locale needs (covers locale toggles and deep links alike).
  const [, setCatalogueTick] = useState(0);
  useEffect(() => subscribeCatalogues(() => setCatalogueTick((v) => v + 1)), []);
  useEffect(() => {
    void loadCatalogues(audiencesForPath(pathname), locale);
  }, [pathname, locale]);
  // Page title (bn/en) on every route/locale/catalogue change.
  const brandName = siteName || t('app.name');
  const seoTitle = siteText(site.site, 'seo_title', locale);
  const title = pathname === '/' && seoTitle
    ? seoTitle
    : `${t(routeTitleKey(pathname))} · ${brandName}`;
  useEffect(() => { document.title = title; }, [title]);
  // Focus management: move focus to #main on navigation (not first paint,
  // so the skip link stays the first tab stop) + announce via live region.
  const firstPath = useRef(true);
  const [announcement, setAnnouncement] = useState('');
  useEffect(() => {
    if (firstPath.current) { firstPath.current = false; return; }
    setAnnouncement(title);
    const main = document.getElementById('main');
    main?.focus({ preventScroll: true });
    // title intentionally read at navigation time only
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [pathname]);
  // Back-online announcement (offline banner below covers the offline side).
  const wasOnline = useRef(online);
  const [backOnline, setBackOnline] = useState(false);
  useEffect(() => {
    if (online && !wasOnline.current) {
      setBackOnline(true);
      const id = window.setTimeout(() => setBackOnline(false), 4000);
      wasOnline.current = online;
      return () => window.clearTimeout(id);
    }
    wasOnline.current = online;
    return undefined;
  }, [online]);
  useEffect(() => {
    if (!me) { setUnread(0); return; }
    let live = true;
    api<unknown>('/notifications?per_page=50')
      .then((d) => { if (live) setUnread(unwrapList(d).items.filter((n) => !n.read_at).length); })
      .catch(() => { if (live) setUnread(0); });
    return () => { live = false; };
  }, [me, pathname]);

  const isExam = /^\/exam\/[^/]+$/.test(pathname) && pathname !== '/exam/setup';
  const isAuth = ['/login', '/register', '/forgot-password', '/reset-password', '/verify-email'].includes(pathname);
  const isAdmin = pathname === '/admin' || pathname.startsWith('/admin/');
  const isRoot = pathname === '/root' || pathname.startsWith('/root/');
  const isCatalog = pathname === '/catalog' || pathname.startsWith('/catalog/');
  const staff = isStaffRole(me?.user.role);
  const maintenanceActive = site.maintenance.active;
  const status = str((me?.user as Rec | undefined)?.status);
  const restricted = !!me && (status === 'banned' || status === 'suspended');

  let page: ReactNode;
  if (pathname === '/') page = <LandingPage />;
  else if (isCatalog) page = <CatalogPage />;
  else if (pathname === '/terms') page = <TermsPage />;
  else if (pathname === '/privacy') page = <PrivacyPage />;
  else if (pathname === '/refund') page = <RefundPage />;
  else if (pathname === '/contact') page = <ContactPage />;
  else if (pathname === '/maintenance') page = <MaintenancePage />;
  else if (pathname === '/login') page = <AuthPage mode="login" />;
  else if (pathname === '/register') page = <AuthPage mode="register" />;
  else if (pathname === '/forgot-password') page = <ForgotPasswordPage />;
  else if (pathname === '/reset-password') page = <ResetPasswordPage />;
  else if (pathname === '/verify-email') page = <VerifyEmailPage />;
  else if (isExam) page = <ExamPage attemptId={decodeURIComponent(pathname.slice(6))} />;
  else if (pathname.startsWith('/results/')) {
    page = <ResultPage attemptId={decodeURIComponent(pathname.slice(9))} />;
  } else if (/^\/scheduled\/[^/]+$/.test(pathname)) {
    page = <ScheduledDetailPage examId={decodeURIComponent(pathname.slice(11))} />;
  } else if (isAdmin || isRoot) page = <AdminPage />;
  else if (STUDENT_ROUTES[pathname]) {
    const P = STUDENT_ROUTES[pathname].page;
    page = <P />;
  } else page = <NotFoundPage />;

  const wrapped = (
    <div className="page" key={pathname}>
      <ErrorBoundary fallback={<BoundaryFallback />}>
        <Suspense fallback={<Skeleton rows={4} />}>{page}</Suspense>
      </ErrorBoundary>
    </div>
  );
  const offline = (
    <>
      <div className="visually-hidden" role="status" aria-live="polite">{announcement}</div>
      <Snowfall />
      <PwaPrompts />
      {!online && (
        <div className="offline-banner" role="status">
          <Icon name="alert" size={17} />{t('common.offline')}
        </div>
      )}
      <HijackBanner />
      {!maintenanceActive && !isAuth && <PolicyGate />}
      {online && backOnline && (
        <div className="offline-banner online-banner" role="status">
          <Icon name="checkCircle" size={17} />{t('common.online')}
        </div>
      )}
    </>
  );

  // Auth pages: signed-in users go to their landing (safe returnTo/next
  // honoured) instead of seeing the form again. Unauthenticated staff
  // login stays reachable during maintenance (below).
  const shouldAuthRedirect = shouldRedirectFromAuth({
    signedIn: !!me, pathname, maintenanceActive, role: me?.user.role,
  });
  useEffect(() => {
    if (shouldAuthRedirect) {
      navigate(authLandingPath(me?.user.role, path.split('?')[1] ?? ''), true);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [shouldAuthRedirect, pathname, me]);

  // Splash until first /site resolves: no flash of frontend that then
  // swaps to the maintenance screen. refreshSite marks loaded on error.
  if (!site.loaded) {
    return (
      <>
        <a className="skip-link" href="#main">{t('nav.skip')}</a>
        <main id="main" className="wrap" tabIndex={-1}>
          <Skeleton rows={4} />
        </main>
      </>
    );
  }

  // Maintenance: NO frontend routes for non-staff — full-screen screen
  // only. Sole exception: unauthenticated /login (staff sign-in; student
  // login is rejected by the API with maintenance_mode). Logged-in
  // students see the screen + logout on every route incl. /login.
  if (maintenanceDecision({
    active: maintenanceActive, role: me?.user.role, pathname, signedIn: !!me,
  }) === 'screen') {
    return (
      <>
        <a className="skip-link" href="#main">{t('nav.skip')}</a>
        {offline}
        <main id="main" tabIndex={-1}>
          <MaintenanceScreen maintenance={site.maintenance} />
        </main>
      </>
    );
  }
  if (shouldAuthRedirect || (isAuth && authLoading)) {
    return (
      <main id="main" className="wrap" tabIndex={-1}>
        <Skeleton rows={4} />
      </main>
    );
  }
  // Banned/suspended gate: contact (appeal) stays reachable.
  if (restricted && pathname !== '/contact' && !isAuth) {
    return (
      <>
        <a className="skip-link" href="#main">{t('nav.skip')}</a>
        {offline}
        <PublicHeader unread={0} />
        <main id="main" tabIndex={-1}><BannedGate /></main>
        <PublicFooter />
      </>
    );
  }

  if (isExam) {
    return (
      <>
        <a className="skip-link" href="#main">{t('nav.skip')}</a>
        {offline}
        <main id="main" className="wrap" tabIndex={-1} data-console="student">{wrapped}</main>
      </>
    );
  }
  if (isAuth) {
    return (
      <>
        <a className="skip-link" href="#main">{t('nav.skip')}</a>
        {offline}
        <PublicHeader unread={unread} />
        <main id="main" tabIndex={-1}>{wrapped}</main>
      </>
    );
  }
  if (isAdmin || isRoot) {
    return (
      <>
        <a className="skip-link" href="#main">{t('nav.skip')}</a>
        {offline}
        <Suspense fallback={<main id="main" tabIndex={-1}><Skeleton rows={5} /></main>}>
          <AppShell kind={isRoot ? 'root' : 'admin'}
            titleKey={isRoot ? 'shell.root' : 'shell.admin'} unread={unread}>
            {wrapped}
          </AppShell>
        </Suspense>
      </>
    );
  }
  const studentRoute = STUDENT_ROUTES[pathname]
    ?? (/^\/scheduled\/[^/]+$/.test(pathname) ? STUDENT_ROUTES['/scheduled'] : undefined)
    ?? (isCatalog ? STUDENT_ROUTES['/catalog'] : undefined);
  if (me && studentRoute && pathname !== '/') {
    return (
      <>
        <a className="skip-link" href="#main">{t('nav.skip')}</a>
        {offline}
        <Suspense fallback={<main id="main" tabIndex={-1}><Skeleton rows={5} /></main>}>
          <AppShell kind="student" titleKey={studentRoute.titleKey} unread={unread}>
            {wrapped}
          </AppShell>
        </Suspense>
      </>
    );
  }
  const fullBleed = pathname === '/';
  return (
    <>
      <a className="skip-link" href="#main">{t('nav.skip')}</a>
      {offline}
      <PublicHeader unread={unread} />
      {maintenanceActive && staff && <MaintenanceAdminBanner />}
      <main id="main" className={fullBleed ? undefined : 'wrap'} tabIndex={-1}
        data-console="student">
        <div className={fullBleed ? 'wrap announce-wrap' : undefined}>
          <AnnouncementSurfaces />
        </div>
        {wrapped}
      </main>
      <PublicFooter />
    </>
  );
}

export default function App() {
  return (
    <AppProvider>
      <ErrorBoundary fallback={(
        <main id="main" tabIndex={-1} className="wrap"><BoundaryFallback /></main>
      )}>
        <Shell />
      </ErrorBoundary>
    </AppProvider>
  );
}
