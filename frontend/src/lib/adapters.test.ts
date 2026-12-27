import { describe, expect, it } from 'vitest';
import {
  can, localized, statusKey, unwrapList, unwrapRecord,
} from './adapters';

describe('adapters', () => {
  it('unwraps paginated, wrapped and bare lists', () => {
    const page = unwrapList({ data: [{ id: 1 }], meta: { total: 41, per_page: 20, current_page: 2, last_page: 3 } });
    expect(page).toEqual({ items: [{ id: 1 }], page: 2, pages: 3, total: 41 });
    expect(unwrapList([{ id: 2 }]).items).toEqual([{ id: 2 }]);
    expect(unwrapList({ items: [{ id: 3 }] }).items).toEqual([{ id: 3 }]);
    expect(unwrapList(null).items).toEqual([]);
    expect(unwrapList(undefined).total).toBe(0);
  });

  it('unwraps records by wrapper key with fallback', () => {
    expect(unwrapRecord({ voucher: { code: 'X' } }, 'voucher')).toEqual({ code: 'X' });
    expect(unwrapRecord({ id: 1 }, 'voucher')).toEqual({ id: 1 });
  });

  it('localizes bilingual fields with cross-language fallback', () => {
    const rec = { name_bn: 'বাংলা নাম', name_en: 'English name' };
    expect(localized(rec, 'name', 'bn')).toBe('বাংলা নাম');
    expect(localized(rec, 'name', 'en')).toBe('English name');
    expect(localized({ name_en: 'Only EN' }, 'name', 'bn')).toBe('Only EN');
    expect(localized({ name_bn: 'শুধু বাংলা' }, 'name', 'en')).toBe('শুধু বাংলা');
  });

  it('maps known statuses to i18n keys, unknown to null', () => {
    expect(statusKey('payment_submitted')).toBe('status.payment_submitted');
    expect(statusKey('model_test')).toBe('status.model_test');
    expect(statusKey('something_new')).toBeNull();
    expect(statusKey(null)).toBeNull();
  });

  it('permission check: root and * pass, grants are exact', () => {
    expect(can([], 'root', 'manage_plans')).toBe(true);
    expect(can(['*'], 'admin', 'manage_plans')).toBe(true);
    expect(can(['manage_plans'], 'admin', 'manage_plans', 'view_orders')).toBe(true);
    expect(can(['view_orders'], 'admin', 'manage_plans')).toBe(false);
    expect(can(undefined, 'student', 'manage_plans')).toBe(false);
  });
});
