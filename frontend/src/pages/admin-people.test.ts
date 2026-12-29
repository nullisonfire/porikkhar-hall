// Permission catalogue + grant/inspector scoping logic (AdminPeople).
import { describe, expect, it } from 'vitest';
import {
  ALL_PERMISSIONS, PERMISSION_GROUPS, PERMISSION_PRESETS,
  inspectorOrdersPath, permissionCount, presetPayload,
} from './AdminPeople';
import { bnExtra } from '../i18n/extra';
import { enExtra } from '../i18n/extra-en';

describe('permission catalogue', () => {
  it('has all 31 backend permissions incl. manage_results, no dupes', () => {
    expect(ALL_PERMISSIONS).toHaveLength(31);
    expect(new Set(ALL_PERMISSIONS).size).toBe(31);
    expect(ALL_PERMISSIONS).toContain('manage_results');
  });

  it('groups cover every permission exactly once', () => {
    const grouped = PERMISSION_GROUPS.flatMap((g) => g.keys);
    expect([...grouped].sort()).toEqual([...ALL_PERMISSIONS].sort());
  });

  it('every permission has bn + en labels', () => {
    for (const key of ALL_PERMISSIONS) {
      const label = `perm.${key}` as keyof typeof bnExtra;
      expect(bnExtra[label], `bn ${label}`).toBeTruthy();
      expect(enExtra[label], `en ${label}`).toBeTruthy();
    }
  });

  it('preset keys align with backend and only grant real permissions', () => {
    expect(PERMISSION_PRESETS.map((p) => p.key)).toEqual([
      'support_agent', 'content_editor', 'exam_manager', 'finance',
      'ops', 'read_only', 'full_admin', 'clear',
    ]);
    for (const preset of PERMISSION_PRESETS) {
      for (const key of preset.keys) {
        expect(ALL_PERMISSIONS as readonly string[]).toContain(key);
      }
    }
    const full = PERMISSION_PRESETS.find((p) => p.key === 'full_admin');
    expect(full?.keys).toHaveLength(31);
    // Default grant preset must never be zero-permission.
    const support = PERMISSION_PRESETS.find((p) => p.key === 'support_agent');
    expect(support?.keys.length).toBeGreaterThan(0);
  });

  it('presetPayload sends backend-known presets by name, others explicit', () => {
    expect(presetPayload('support_agent')).toEqual({ preset: 'support_agent' });
    expect(presetPayload('finance')).toEqual({ preset: 'finance' });
    expect(presetPayload('full_admin')).toEqual({
      permissions: [...ALL_PERMISSIONS],
    });
    expect(presetPayload('read_only')).toEqual({
      permissions: ['view_results', 'view_orders', 'view_analytics', 'view_audit_logs'],
    });
    expect(presetPayload('clear')).toEqual({ permissions: [] });
  });
});

describe('permissionCount', () => {
  it('root counts all, admin counts held, zero stays zero', () => {
    expect(permissionCount({ role: 'root', permissions: ['*'] })).toBe(31);
    expect(permissionCount({ role: 'admin', permissions: [] })).toBe(0);
    expect(permissionCount({ role: 'admin' })).toBe(0);
    expect(permissionCount({
      role: 'admin', permissions: ['manage_support', 'bogus_key'],
    })).toBe(1);
  });
});

describe('inspector scoping', () => {
  it('orders path is scoped by user_id, never email/global', () => {
    expect(inspectorOrdersPath(42)).toBe('/admin/orders?user_id=42&per_page=10');
    expect(inspectorOrdersPath('7')).toContain('user_id=7');
    expect(inspectorOrdersPath(42)).not.toContain('q=');
  });
});
