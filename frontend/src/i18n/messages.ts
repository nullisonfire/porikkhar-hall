// Keyed message catalogues (audit §11.11 + perf P0-1). Bangla is the default
// and the source of truth for keys; English must satisfy the same shape, so a
// missing translation is a compile error, never silent English in Bangla mode.
//
// Bundle split: only the Bangla CORE catalogue (base + extra: shell, landing,
// auth, catalog) ships in the initial chunk, so a Bangla guest downloads no
// English and no admin/student/exam strings. Everything else is lazy:
//   - locale=en      -> en-core (+ slice-*-en for the active audience)
//   - student routes -> slice-student (+ slice-exam: student pages use exam keys)
//   - exam routes    -> slice-exam (+ slice-student: runner imports student helpers)
//   - admin/root     -> slice-admin
// App.tsx route loaders await loadCatalogues() alongside the page chunk, and
// the Shell re-renders on catalogue registration (subscribeCatalogues), so a
// locale toggle swaps strings as soon as the chunk lands; until then t()
// falls back to Bangla core, then to the key (never a crash, never blank).
// MessageKey is a type-only union over every catalogue, so call sites keep
// full compile-time key checking without importing the strings.
import { bnExtra } from './extra';
import type { ExtraKey } from './extra';
import type { bnStudent } from './slice-student';
import type { bnAdmin } from './slice-admin';
import type { bnExam } from './slice-exam';

const bnBase = {
  'app.name': 'পরীক্ষার হল',
  'app.tagline': 'স্কুল থেকে ICAB, ICMAB ও বিশ্ববিদ্যালয় ভর্তি — এক হলে সব পরীক্ষা',
  'nav.home': 'হোম', 'nav.catalog': 'কোর্সসমূহ', 'nav.exam': 'পরীক্ষা দিন',
  'nav.support': 'সাহায্য', 'nav.admin': 'অ্যাডমিন', 'nav.login': 'লগইন',
  'nav.register': 'রেজিস্ট্রেশন', 'nav.logout': 'লগআউট', 'nav.menu': 'মেনু',
  'nav.skip': 'মূল অংশে যান', 'nav.theme': 'থিম বদলান', 'nav.language': 'ভাষা বদলান',
  'common.loading': 'লোড হচ্ছে…', 'common.tableRegion': 'টেবিল (স্ক্রল করা যায়)', 'common.retry': 'আবার চেষ্টা করুন',
  'common.empty.title': 'এখানে এখনো কিছু নেই',
  'common.empty.body': 'তথ্য যোগ হলে এখানে দেখা যাবে।',
  'common.error.title': 'কিছু একটা সমস্যা হয়েছে',
  'common.error.body': 'দয়া করে আবার চেষ্টা করুন। সমস্যা থাকলে সাহায্যে যোগাযোগ করুন।',
  'common.requestId': 'রেফারেন্স নম্বর: {id}',
  'common.offline': 'আপনি অফলাইনে আছেন — সংযোগ ফিরলে সব সিঙ্ক হবে।',
  'common.online': 'সংযোগ ফিরে এসেছে।',
  'common.back': 'ফিরে যান', 'common.next': 'পরেরটি', 'common.previous': 'আগেরটি',
  'common.submit': 'জমা দিন', 'common.cancel': 'বাতিল', 'common.save': 'সংরক্ষণ',
  'common.search': 'খুঁজুন', 'common.free': 'ফ্রি', 'common.questions': '{count}টি প্রশ্ন',
  'common.minutes': '{count} মিনিট', 'common.of': '{a} / {b}',
  'landing.hero.title': 'পরীক্ষার হলে স্বাগতম',
  'landing.hero.body': 'সময় ধরে MCQ অনুশীলন, তাৎক্ষণিক ফলাফল আর ভুল থেকে শেখা — ধীর নেটওয়ার্ক আর সাধারণ ফোনেও দ্রুত।',
  'landing.cta.start': 'ফ্রি পরীক্ষা শুরু করুন', 'landing.cta.catalog': 'কোর্স দেখুন',
  'landing.features.title': 'কেন পরীক্ষার হল?',
  'landing.f1.title': 'সার্ভার-নির্ভর ন্যায্য পরীক্ষা',
  'landing.f1.body': 'উত্তর কখনো ব্রাউজারে আসে না; সময় ও নম্বর সার্ভারেই হিসাব হয়।',
  'landing.f2.title': 'সব স্তরের জন্য',
  'landing.f2.body': 'স্কুলের ক্লাস, SSC/HSC, ICAB, ICMAB ও বিশ্ববিদ্যালয় ভর্তি — সব ট্র্যাক এক জায়গায়।',
  'landing.f3.title': 'বাংলা-প্রথম, হালকা ও দ্রুত',
  'landing.f3.body': 'বাংলা ইন্টারফেস, অফলাইনে উত্তর সংরক্ষণ, সংযোগ ফিরলেই সিঙ্ক।',
  'auth.login.title': 'লগইন করুন', 'auth.register.title': 'অ্যাকাউন্ট তৈরি করুন',
  'auth.name': 'পুরো নাম', 'auth.email': 'ইমেইল', 'auth.password': 'পাসওয়ার্ড',
  'auth.passwordHint': 'কমপক্ষে ৮ অক্ষর ব্যবহার করুন।',
  'auth.google': 'Google দিয়ে চালিয়ে যান', 'auth.or': 'অথবা',
  'auth.noAccount': 'অ্যাকাউন্ট নেই?', 'auth.haveAccount': 'ইতিমধ্যে অ্যাকাউন্ট আছে?',
  'auth.welcome': 'স্বাগতম, {name}',
  'auth.deviceLimit.title': 'সর্বোচ্চ ডিভাইস সীমায় পৌঁছেছে',
  'auth.deviceLimit.body': 'এই অ্যাকাউন্টে সর্বোচ্চ {max}টি ডিভাইসে লগ ইন থাকা যাবে। চালিয়ে যেতে নিচের একটি ডিভাইস লগ আউট করুন।',
  'auth.deviceLimit.current': 'এই ডিভাইস',
  'auth.deviceLimit.lastActive': 'সর্বশেষ সক্রিয়: {time}',
  'auth.deviceLimit.logoutDevice': 'লগ আউট করুন',
  'auth.deviceLimit.continue': 'চালিয়ে যান',
  'auth.deviceLimit.seatFree': 'একটি আসন খালি হয়েছে — এখন চালিয়ে যেতে পারবেন।',
  'auth.deviceLimit.expired': 'এই লগ ইন প্রচেষ্টার মেয়াদ শেষ হয়ে গেছে। আবার লগ ইন করুন।',
  'catalog.title': 'কোর্স ও ট্র্যাক', 'catalog.body': 'আপনার স্তর বেছে নিয়ে অনুশীলন শুরু করুন।',
  'catalog.levels': '{count}টি স্তর', 'catalog.start': 'শুরু করুন',
  'setup.title': 'পরীক্ষা সাজান', 'setup.track': 'ট্র্যাক', 'setup.level': 'স্তর',
  'setup.subject': 'বিষয়', 'setup.allSubjects': 'সব বিষয়',
  'setup.mode': 'ধরন', 'setup.mode.practice': 'অনুশীলন (সাথে সাথে ব্যাখ্যা)',
  'setup.mode.exam': 'পরীক্ষা (শেষে ফলাফল)',
  'setup.count': 'প্রশ্নের সংখ্যা', 'setup.duration': 'সময় (মিনিট)',
  'setup.difficulty': 'কঠিনতা', 'setup.difficulty.any': 'যেকোনো',
  'setup.difficulty.easy': 'সহজ', 'setup.difficulty.medium': 'মাঝারি',
  'setup.difficulty.hard': 'কঠিন', 'setup.start': 'পরীক্ষা শুরু করুন',
  'setup.selectTrack': 'ট্র্যাক বেছে নিন', 'setup.selectLevel': 'স্তর বেছে নিন',
  'exam.title': 'পরীক্ষা', 'exam.question': 'প্রশ্ন {n}', 'exam.flag': 'পরে দেখার জন্য চিহ্নিত করুন',
  'exam.flagged': 'চিহ্নিত করা হয়েছে', 'exam.palette': 'প্রশ্নের তালিকা',
  'exam.answered': 'উত্তর দেওয়া', 'exam.unanswered': 'উত্তর বাকি',
  'exam.legend.current': 'বর্তমান', 'exam.timeLeft': 'বাকি সময় {time}',
  'exam.timeWarning5': 'আর ৫ মিনিট বাকি', 'exam.timeWarning1': 'আর ১ মিনিট বাকি',
  'exam.saved': 'সংরক্ষিত ✓', 'exam.saving': 'সংরক্ষণ হচ্ছে…',
  'exam.offlineSave': 'অফলাইন — সংযোগ ফিরলে সিঙ্ক হবে',
  'exam.focus': 'মনোযোগ মোড', 'exam.fontSize': 'লেখার আকার বদলান',
  'exam.submitConfirm': 'আপনি {answered}টি প্রশ্নের উত্তর দিয়েছেন, {flagged}টি চিহ্নিত। জমা দেবেন?',
  'exam.leaveConfirm': 'পরীক্ষা ছেড়ে গেলে অসংরক্ষিত উত্তর হারাতে পারেন। যাবেন?',
  'exam.demo': 'ডেমো পরীক্ষা — কোনো তথ্য সার্ভারে যাচ্ছে না।',
  'exam.shortcuts': 'কীবোর্ড: ১–৪ উত্তর, ←/→ প্রশ্ন, M চিহ্নিত',
  'result.title': 'আপনার ফলাফল', 'result.score': 'নম্বর',
  'result.correct': 'সঠিক', 'result.wrong': 'ভুল', 'result.skipped': 'বাদ',
  'result.review': 'উত্তর পর্যালোচনা', 'result.yourAnswer': 'আপনার উত্তর',
  'result.correctAnswer': 'সঠিক উত্তর', 'result.explanation': 'ব্যাখ্যা',
  'result.retryWrong': 'ভুলগুলো আবার অনুশীলন করুন',
  'result.newExam': 'নতুন পরীক্ষা',
  'support.title': 'লাইভ সাহায্য', 'support.body': 'প্রশ্ন লিখুন, আমাদের দল উত্তর দেবে।',
  'support.placeholder': 'আপনার বার্তা লিখুন…', 'support.send': 'পাঠান',
  'support.connected': 'লাইভ সংযুক্ত', 'support.polling': 'সংযোগ ধীর — বার্তা আসতে কিছুটা সময় লাগতে পারে',
  'support.empty': 'এখনো কোনো বার্তা নেই। প্রথম বার্তাটি পাঠান।',
  'support.you': 'আপনি', 'support.staff': 'সাহায্য দল',
  'admin.title': 'অ্যাডমিন কনসোল', 'admin.denied': 'এই অংশের অনুমতি আপনার নেই।',
  'admin.questions': 'প্রশ্ন ব্যবস্থাপনা', 'admin.payments': 'পেমেন্ট যাচাই',
  'admin.users': 'ব্যবহারকারী', 'admin.support': 'সাহায্য ইনবক্স',
  'admin.catalog': 'ট্র্যাক ও বিষয়', 'admin.reports': 'রিপোর্ট',
  'error.network': 'নেটওয়ার্কে সমস্যা হচ্ছে। সংযোগ দেখে আবার চেষ্টা করুন।',
  'error.timeout': 'সময় শেষ হয়ে গেছে। আবার চেষ্টা করুন।',
  'error.unauthorized': 'আবার লগইন করুন।',
  'error.forbidden': 'এই কাজের অনুমতি আপনার নেই।',
  'error.validation': 'তথ্যগুলো ঠিক করে আবার চেষ্টা করুন।',
  'error.notFound': 'যা খুঁজছেন তা পাওয়া যায়নি।',
  'error.rateLimited': 'অনেকবার চেষ্টা হয়েছে। একটু পরে আবার চেষ্টা করুন।',
  'error.server': 'সার্ভারে সমস্যা হয়েছে। একটু পরে আবার চেষ্টা করুন।',
  'error.unknown': 'অপ্রত্যাশিত সমস্যা হয়েছে। আবার চেষ্টা করুন।',
  'footer.note': 'পরীক্ষার হল — সবার জন্য ন্যায্য, দ্রুত ও বাংলা-প্রথম পরীক্ষা।',
} as const;

export type BaseKey = keyof typeof bnBase;
export type MessageKey =
  | BaseKey | ExtraKey
  | keyof typeof bnStudent | keyof typeof bnAdmin | keyof typeof bnExam;
export type Locale = 'bn' | 'en';
export type Audience = 'core' | 'student' | 'admin' | 'exam';

/** Bangla core catalogue, eager in the initial chunk (default locale). */
export const bnCore = { ...bnBase, ...bnExtra };

// Live registries: start with Bangla core; lazy catalogues merge in as they
// load. `bn`/`en` are these registry objects (tests assert parity after
// loading; production code should use translate()).
export const bn: Partial<Record<MessageKey, string>> = { ...bnCore };
export const en: Partial<Record<MessageKey, string>> = {};
export const catalogues: Record<Locale, Partial<Record<MessageKey, string>>> = { bn, en };

const loaded = new Set<string>(['core:bn']);
const pending = new Map<string, Promise<void>>();
const listeners = new Set<() => void>();

/** Notify (Shell re-render) whenever a lazy catalogue registers. */
export function subscribeCatalogues(cb: () => void): () => void {
  listeners.add(cb);
  return () => { listeners.delete(cb); };
}
export function isCatalogueLoaded(audience: Audience, locale: Locale): boolean {
  return loaded.has(`${audience}:${locale}`);
}
/** Merge a catalogue into the registry and notify subscribers. Idempotent. */
export function registerCatalogue(
  audience: Audience, locale: Locale, dict: Record<string, string>,
): void {
  Object.assign(catalogues[locale], dict);
  const id = `${audience}:${locale}`;
  if (!loaded.has(id)) {
    loaded.add(id);
    for (const cb of [...listeners]) cb();
  }
}

type Loader = () => Promise<Record<string, string>>;
const LOADERS: Record<string, Loader> = {
  'core:en': () => import('./en-core').then((m) => m.enCore),
  'student:bn': () => import('./slice-student').then((m) => m.bnStudent),
  'student:en': () => import('./slice-student-en').then((m) => m.enStudent),
  'admin:bn': () => import('./slice-admin').then((m) => m.bnAdmin),
  'admin:en': () => import('./slice-admin-en').then((m) => m.enAdmin),
  'exam:bn': () => import('./slice-exam').then((m) => m.bnExam),
  'exam:en': () => import('./slice-exam-en').then((m) => m.enExam),
};

/**
 * Load the catalogues a route audience needs for `locale` (plus English core
 * whenever locale=en, since shell/landing keys live there). Safe to call
 * repeatedly / concurrently; failures resolve (fallback strings stay) so a
 * catalogue chunk error can never block a route — the next navigation or
 * locale toggle retries because the id is not marked loaded.
 */
export function loadCatalogues(
  audiences: readonly Audience[], locale: Locale,
): Promise<void> {
  const want = new Set<string>();
  if (locale === 'en') want.add('core:en');
  for (const a of audiences) if (a !== 'core') want.add(`${a}:${locale}`);
  const jobs: Promise<void>[] = [];
  for (const id of want) {
    if (loaded.has(id)) continue;
    let job = pending.get(id);
    if (!job) {
      const [audience, loc] = id.split(':') as [Audience, Locale];
      job = LOADERS[id]()
        .then((dict) => { registerCatalogue(audience, loc, dict); })
        .catch(() => { /* keep fallback; retry on next call */ })
        .finally(() => { pending.delete(id); });
      pending.set(id, job);
    }
    jobs.push(job);
  }
  return Promise.all(jobs).then(() => undefined);
}

/** Audiences whose strings a pathname can render (for locale-toggle loads). */
export function audiencesForPath(pathname: string): Audience[] {
  if (pathname === '/admin' || pathname.startsWith('/admin/')
    || pathname === '/root' || pathname.startsWith('/root/')) return ['admin'];
  if (pathname === '/support' || pathname === '/exam/setup') return ['student', 'exam'];
  if (/^\/exam\/[^/]+$/.test(pathname) || pathname.startsWith('/results/')) {
    return ['exam', 'student'];
  }
  const student = ['/dashboard', '/wrong-questions', '/security', '/redeem-voucher',
    '/subscriptions', '/plans', '/my-orders', '/scheduled', '/history',
    '/favourites', '/analytics', '/question-bank', '/notifications',
    '/announcements', '/profile'];
  if (student.includes(pathname)) return ['student', 'exam'];
  return [];
}

/** Translate with {param} interpolation. Falls back to Bangla, then the key. */
export function translate(
  locale: Locale,
  key: MessageKey,
  params: Record<string, string | number> = {},
): string {
  let template = catalogues[locale][key] ?? bn[key] ?? key;
  // Plural forms: "one|other" segments chosen by the count param
  // (formatted bn/en digits both parse). E.g. en '{count} mark|marks'
  // -> "1 mark" / "2 marks"; bn templates need no separator.
  if (template.includes('|') && 'count' in params) {
    const digits = String(params.count)
      .replace(/[০-৯]/g, (d) => String('০১২৩৪৫৬৭৮৯'.indexOf(d)))
      .replace(/[^0-9.]/g, '');
    const n = Number(digits);
    const parts = template.split('|');
    template = Number.isFinite(n) && n === 1 ? parts[0] : (parts[1] ?? parts[0]);
  }
  return template.replace(/\{(\w+)\}/g, (_, name: string) =>
    name in params ? String(params[name]) : `{${name}}`,
  );
}

export function formatNumber(locale: Locale, value: number): string {
  return new Intl.NumberFormat(locale === 'bn' ? 'bn-BD' : 'en-GB').format(value);
}

/** Year without thousands grouping (2026, never 2,026; bn digits kept). */
export function formatYear(locale: Locale, year: number): string {
  return new Intl.NumberFormat(locale === 'bn' ? 'bn-BD' : 'en-GB',
    { useGrouping: false }).format(year);
}
