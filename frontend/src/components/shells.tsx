// Public shells (Slice A): header/footer + maintenance/banned gates, eager
// in the initial chunk. The student/admin/root sidebar shell lives in
// app-shell.tsx and is lazy-loaded by App.tsx (perf P0-1).
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';
import type { MessageKey } from '../i18n/messages';
import { formatNumber, formatYear } from '../i18n/messages';
import { Icon } from './icons';
import type { IconName } from './icons';
import { Avatar, SlideDrawer } from './ui';
import { linkLabel, parseSiteLinks, siteText } from '../lib/site-config';
import { str } from '../lib/adapters';

export interface NavItem {
  href: string; labelKey: MessageKey; icon: IconName; badge?: number;
  /** Any-of permission gate (admin/root sidebar); empty = any staff. */
  permissions?: string[]; rootOnly?: boolean;
}
export interface NavGroup { titleKey: MessageKey; items: NavItem[] }

export function usePathname(): string {
  const { path } = useApp();
  return path.split('?')[0];
}

export function Brand({ subKey, compact }: { subKey?: MessageKey; compact?: boolean }) {
  const { t, navigate, site, siteName } = useApp();
  const name = siteName || t('app.name');
  const logo = str(site.site.logo_url).trim();
  return (
    <a className="brand" href="/" aria-label={name}
      onClick={(e) => { e.preventDefault(); navigate('/'); }}>
      {logo
        ? <img className="brand-logo" src={logo} alt="" aria-hidden="true" />
        : <span className="brand-tile" aria-hidden="true"><Icon name="graduation" size={17} /></span>}
      {!compact && (
        <span className="brand-text">
          <span className="brand-name">{name}</span>
          {subKey && <span className="brand-sub">{t(subKey)}</span>}
        </span>
      )}
    </a>
  );
}

export function LangThemeToggles() {
  const { t, locale, setLocale, theme, toggleTheme } = useApp();
  return (
    <>
      <button type="button" className="btn ghost small lang-toggle" aria-label={t('nav.language')}
        onClick={() => setLocale(locale === 'bn' ? 'en' : 'bn')}>
        <Icon name="languages" size={16} />
        <span className="lang-toggle-label" aria-hidden="true">{locale === 'bn' ? 'EN' : 'বাংলা'}</span>
      </button>
      <button type="button" className="icon-btn theme-toggle" aria-label={t('nav.theme')}
        aria-pressed={theme === 'dark'} onClick={toggleTheme}>
        <Icon name={theme === 'dark' ? 'sun' : 'moon'} size={20} />
      </button>
    </>
  );
}

export async function logout(navigate: (p: string) => void, refreshMe: () => Promise<void>) {
  await api('/auth/logout', { method: 'POST', body: {} }).catch(() => undefined);
  await refreshMe();
  navigate('/');
}

const PUBLIC_LINKS: NavItem[] = [
  { href: '/', labelKey: 'nav.home', icon: 'home' },
  { href: '/catalog', labelKey: 'nav.catalog', icon: 'bookOpen' },
  { href: '/exam/setup', labelKey: 'nav.exam', icon: 'target' },
  { href: '/scheduled', labelKey: 'nav.scheduled', icon: 'calendar' },
  { href: '/plans', labelKey: 'nav.plans', icon: 'card' },
  { href: '/support', labelKey: 'nav.support', icon: 'headset' },
];

export function PublicHeader({ unread }: { unread: number }) {
  const { t, me, navigate, refreshMe, locale } = useApp();
  const pathname = usePathname();
  const [menu, setMenu] = useState(false);
  const [scrolled, setScrolled] = useState(false);
  useEffect(() => {
    const onScroll = () => setScrolled(window.scrollY > 4);
    onScroll();
    window.addEventListener('scroll', onScroll, { passive: true });
    return () => window.removeEventListener('scroll', onScroll);
  }, []);
  const hasAdmin = !!me && (me.permissions.length > 0 || me.user.role === 'root' || me.user.role === 'admin');
  const isRoot = me?.user.role === 'root';
  const go = (href: string) => (e: React.MouseEvent) => { e.preventDefault(); setMenu(false); navigate(href); };
  const drawerLinks: NavItem[] = [
    ...PUBLIC_LINKS,
    { href: '/contact', labelKey: 'nav.contact', icon: 'mail' },
    ...(me ? [{ href: '/dashboard', labelKey: 'nav.dashboard', icon: 'dashboard' } as NavItem] : []),
    ...(hasAdmin ? [{ href: '/admin', labelKey: 'nav.admin', icon: 'settings' } as NavItem] : []),
    ...(isRoot ? [{ href: '/root', labelKey: 'nav.root', icon: 'crown' } as NavItem] : []),
    { href: '/terms', labelKey: 'nav.terms', icon: 'file' },
    { href: '/privacy', labelKey: 'nav.privacy', icon: 'shield' },
    { href: '/refund', labelKey: 'nav.refund', icon: 'receipt' },
  ];
  return (
    <header className={`header${scrolled ? ' scrolled' : ''}`} data-console="student">
      <div className="wrap header-in">
        <Brand />
        <nav className="nav" aria-label={t('nav.menu')}>
          {PUBLIC_LINKS.map((l) => (
            <a key={l.href} href={l.href}
              aria-current={pathname === l.href
                || (l.href === '/catalog' && pathname.startsWith('/catalog/')) ? 'page' : undefined}
              onClick={go(l.href)}>{t(l.labelKey)}</a>
          ))}
          {hasAdmin && (
            <a className="header-admin-link" href="/admin" onClick={go('/admin')}><Icon name="settings" size={17} />{t('nav.admin')}</a>
          )}
          {isRoot && (
            <a className="header-admin-link header-root-link" href="/root" onClick={go('/root')}><Icon name="crown" size={17} />{t('nav.root')}</a>
          )}
        </nav>
        <div className="header-cta">
          <LangThemeToggles />
          {me ? (
            <>
              <a className="icon-btn u-rel" href="/notifications" aria-label={t('nav.notifications')}
                onClick={go('/notifications')}>
                <Icon name="bell" size={20} />
                {unread > 0 && <span className="nav-badge" aria-hidden="true">{formatNumber(locale, unread)}</span>}
              </a>
              <a className="btn small header-dashboard-btn" href="/dashboard" onClick={go('/dashboard')}>
                <Avatar name={me.user.name} size={22} src={me.user.avatar_url} />
                <span className="header-dashboard-label">{t('nav.dashboard')}</span>
              </a>
              <button type="button" className="btn ghost small header-logout-btn"
                aria-label={t('nav.logout')}
                onClick={() => void logout(navigate, refreshMe)}>
                <Icon name="logout" size={16} />
                <span className="header-logout-label">{t('nav.logout')}</span>
              </button>
            </>
          ) : (
            <>
              <a className="btn ghost small header-login-btn" href="/login" onClick={go('/login')}>{t('nav.login')}</a>
              <a className="btn small header-register-btn" href="/register" onClick={go('/register')}>{t('nav.register')}</a>
            </>
          )}
        </div>
        <button type="button" className="icon-btn mobile-menu-btn" aria-label={t('nav.openMenu')}
          aria-expanded={menu} onClick={() => setMenu(true)}>
          <Icon name="menu" size={24} />
        </button>
      </div>
      <SlideDrawer open={menu} onClose={() => setMenu(false)} labelKey="nav.menu"
        className="public-drawer">
        <div className="drawer-head"><Brand /></div>
        <nav className="drawer-nav" aria-label={t('nav.menu')}>
          {drawerLinks.map((l) => (
            <a key={l.href} href={l.href} aria-current={pathname === l.href ? 'page' : undefined}
              onClick={go(l.href)}><Icon name={l.icon} size={20} />{t(l.labelKey)}</a>
          ))}
          {me ? (
            <button type="button" onClick={() => { setMenu(false); void logout(navigate, refreshMe); }}>
              <Icon name="logout" size={20} />{t('nav.logout')}
            </button>
          ) : (
            <>
              <a href="/login" onClick={go('/login')}><Icon name="login" size={20} />{t('nav.login')}</a>
              <a href="/register" onClick={go('/register')}><Icon name="user" size={20} />{t('nav.register')}</a>
            </>
          )}
        </nav>
        <div className="drawer-foot"><LangThemeToggles /></div>
      </SlideDrawer>
    </header>
  );
}

export function PublicFooter() {
  const { t, navigate, locale, site, siteName } = useApp();
  const go = (href: string) => (e: React.MouseEvent) => { e.preventDefault(); navigate(href); };
  const footerText = siteText(site.site, 'footer_text', locale);
  const tagline = siteText(site.site, 'tagline', locale);
  const supportEmail = str(site.site.support_email).trim();
  const footerLinks = parseSiteLinks(site.site.footer_links);
  const socialLinks = parseSiteLinks(site.site.social_links);
  const cols: { titleKey: MessageKey; links: NavItem[] }[] = [
    { titleKey: 'footer.product', links: [
      { href: '/catalog', labelKey: 'nav.catalog', icon: 'bookOpen' },
      { href: '/exam/setup', labelKey: 'nav.exam', icon: 'target' },
      { href: '/scheduled', labelKey: 'nav.scheduled', icon: 'calendar' },
      { href: '/leaderboard', labelKey: 'nav.leaderboard', icon: 'trophy' },
      { href: '/plans', labelKey: 'nav.plans', icon: 'card' },
    ] },
    { titleKey: 'nav.catalog', links: [
      { href: '/catalog', labelKey: 'catalog.title', icon: 'layers' },
      { href: '/question-bank', labelKey: 'nav.qbank', icon: 'database' },
      { href: '/announcements', labelKey: 'nav.announcements', icon: 'megaphone' },
    ] },
    { titleKey: 'footer.supportCol', links: [
      { href: '/support', labelKey: 'nav.support', icon: 'headset' },
      { href: '/contact', labelKey: 'nav.contact', icon: 'mail' },
    ] },
    { titleKey: 'footer.legal', links: [
      { href: '/terms', labelKey: 'nav.terms', icon: 'file' },
      { href: '/privacy', labelKey: 'nav.privacy', icon: 'shield' },
      { href: '/refund', labelKey: 'nav.refund', icon: 'receipt' },
    ] },
  ];
  const extLink = (url: string, label: string, key: string) => {
    const internal = url.startsWith('/');
    return (
      <li key={key}>
        <a href={url} {...(internal ? { onClick: go(url) }
          : { target: '_blank', rel: 'noopener noreferrer' })}>
          {label}
        </a>
      </li>
    );
  };
  return (
    <footer className="footer" data-console="student">
      <div className="wrap">
        <div className="footer-grid">
          <div>
            <Brand />
            <p className="footer-blurb">{footerText || tagline || t('footer.blurb')}</p>
            {supportEmail && (
              <p className="footer-support">
                <span>{t('footer.email')}:</span>{' '}
                <a href={`mailto:${supportEmail}`}>{supportEmail}</a>
              </p>
            )}
            {socialLinks.length > 0 && (
              <nav aria-label={t('footer.social')}>
                <ul className="footer-social">
                  {socialLinks.map((l, i) => extLink(l.url, linkLabel(l, locale), `social-${i}`))}
                </ul>
              </nav>
            )}
            <div className="footer-lang"><LangThemeToggles /></div>
          </div>
          {cols.map((col) => (
            <nav key={col.titleKey} aria-label={t(col.titleKey)}>
              <h3>{t(col.titleKey)}</h3>
              <ul>
                {col.links.map((l) => (
                  <li key={`${l.href}-${l.labelKey}`}><a href={l.href} onClick={go(l.href)}>{t(l.labelKey)}</a></li>
                ))}
              </ul>
            </nav>
          ))}
          {footerLinks.length > 0 && (
            <nav aria-label={t('footer.links')}>
              <h3>{t('footer.links')}</h3>
              <ul>
                {footerLinks.map((l, i) => extLink(l.url, linkLabel(l, locale), `footer-${i}`))}
              </ul>
            </nav>
          )}
        </div>
        <div className="footer-bottom">
          <span>{siteName
            ? t('footer.rightsReserved', {
              year: formatYear(locale, new Date().getFullYear()), name: siteName,
            })
            : t('footer.rights', { year: formatYear(locale, new Date().getFullYear()) })}</span>
          <span>{tagline || t('footer.note')}</span>
        </div>
      </div>
    </footer>
  );
}

// --- Gates ---------------------------------------------------------------------
export function GateScreen({ icon, titleKey, body, actions }: {
  icon: IconName; titleKey: MessageKey; body: ReactNode; actions: ReactNode;
}) {
  const { t } = useApp();
  return (
    <div className="gate" data-console="student">
      <div className="card gate-card animate-fade-up" role="alert">
        <span className="icon-tile big" aria-hidden="true">
          <Icon name={icon} size={30} />
        </span>
        <h1>{t(titleKey)}</h1>
        <p>{body}</p>
        <div className="gate-actions">{actions}</div>
      </div>
    </div>
  );
}

export function MaintenanceGate({ message, eta }: { message?: string; eta?: string }) {
  const { t, navigate, locale } = useApp();
  const etaText = eta && !Number.isNaN(new Date(eta).getTime())
    ? t('gate.maintenance.eta', {
      time: new Intl.DateTimeFormat(locale === 'bn' ? 'bn-BD' : 'en-GB',
        { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(eta)),
    }) : null;
  return (
    <GateScreen icon="wrench" titleKey="gate.maintenance.title"
      body={<>{message || t('gate.maintenance.body')}{etaText && <><br /><strong>{etaText}</strong></>}</>}
      actions={(
        <>
          <button type="button" className="btn" onClick={() => window.location.reload()}>
            <Icon name="refresh" size={18} />{t('common.retry')}
          </button>
          <a className="btn secondary" href="/contact"
            onClick={(e) => { e.preventDefault(); navigate('/contact'); }}>
            <Icon name="mail" size={18} />{t('nav.contact')}
          </a>
        </>
      )} />
  );
}

export function BannedGate() {
  const { t, navigate, refreshMe } = useApp();
  return (
    <GateScreen icon="ban" titleKey="gate.banned.title" body={t('gate.banned.body')}
      actions={(
        <>
          <a className="btn" href="/contact"
            onClick={(e) => { e.preventDefault(); navigate('/contact'); }}>
            <Icon name="mail" size={18} />{t('nav.contact')}
          </a>
          <button type="button" className="btn secondary"
            onClick={() => void logout(navigate, refreshMe)}>
            <Icon name="logout" size={18} />{t('nav.logout')}
          </button>
        </>
      )} />
  );
}
