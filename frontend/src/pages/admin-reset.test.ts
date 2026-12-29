// Platform reset contract: the Danger Zone must send exactly what
// OpsController::platformReset validates — {confirmation:"RESET",
// scopes:[...]} (+ current_password on step-up retry). The old UI sent
// {confirm_text, reseed}, which always failed validation.
import { describe, expect, it } from 'vitest';
import { RESET_SCOPES, buildResetPayload } from './AdminOps';
import { bnAdmin } from '../i18n/slice-admin';
import { enAdmin } from '../i18n/slice-admin-en';

describe('buildResetPayload matches the backend reset contract', () => {
  it('sends confirmation + scopes, never confirm_text/reseed', () => {
    const body = buildResetPayload('RESET', ['attempts', 'cache']);
    expect(body).toEqual({ confirmation: 'RESET', scopes: ['attempts', 'cache'] });
    expect(body).not.toHaveProperty('confirm_text');
    expect(body).not.toHaveProperty('reseed');
  });

  it('adds current_password only on the step-up retry', () => {
    expect(buildResetPayload('RESET', ['attempts'])).not.toHaveProperty('current_password');
    expect(buildResetPayload('RESET', ['attempts'], 'secret'))
      .toEqual({ confirmation: 'RESET', scopes: ['attempts'], current_password: 'secret' });
  });

  it('dedupes scopes and drops anything the backend would reject', () => {
    expect(buildResetPayload('RESET', ['attempts', 'attempts', 'users', 'questions']).scopes)
      .toEqual(['attempts']);
  });

  it('every scope has a Bangla and English label', () => {
    for (const scope of RESET_SCOPES) {
      const key = `adm.danger.scope.${scope}` as keyof typeof enAdmin;
      expect(enAdmin[key], `en ${key}`).toBeTruthy();
      expect(bnAdmin[key as keyof typeof bnAdmin], `bn ${key}`).toBeTruthy();
    }
  });
});
