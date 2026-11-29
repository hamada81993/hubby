'use client';

import React, { useState } from 'react';
import Card from '@/components/ui/Card';
import Button from '@/components/ui/Button';
import Input from '@/components/ui/Input';
import api from '@/lib/api';
import { useAuthStore } from '@/store/auth';
import { useI18n } from '@/i18n';

/**
 * Deleting your own account. It asks for the password and says plainly what goes with the
 * account, because it cannot be undone.
 */
export default function DeleteAccount() {
  const { locale } = useI18n();
  const l = (en: string, ar: string) => (locale === 'ar' ? ar : en);
  const logout = useAuthStore((s) => s.logout);
  const [open, setOpen] = useState(false);
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const remove = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError('');
    try {
      await api.delete('/account', { data: { password } });
      logout();
      window.location.href = '/';
    } catch (err: any) {
      setError(err.response?.data?.errors?.password?.[0]
        ? l('The password is incorrect.', 'كلمة المرور غير صحيحة.')
        : l('Could not delete the account. Try again.', 'تعذر حذف الحساب. حاول مجدداً.'));
      setBusy(false);
    }
  };

  return (
    <Card className="p-6 rounded-[28px] space-y-4">
      <div>
        <h3 className="text-lg font-bold">{l('Delete account', 'حذف الحساب')}</h3>
        <p className="mt-1 max-w-[70ch] text-sm text-muted-foreground">
          {l(
            'This removes your account for good. An organisation only you use is deleted with it, including its stores, orders and products. An organisation you share with others stays with them.',
            'يحذف حسابك نهائياً. المنشأة التي تستخدمها وحدك تُحذف معه بمتاجرها وطلباتها ومنتجاتها. المنشأة التي يشاركك فيها آخرون تبقى لهم.',
          )}
        </p>
      </div>
      {!open ? (
        <button className="text-sm font-bold text-negative hover:underline" onClick={() => setOpen(true)}>
          {l('Delete my account', 'احذف حسابي')}
        </button>
      ) : (
        <form onSubmit={remove} className="max-w-sm space-y-4">
          {error && <p className="text-sm text-negative">{error}</p>}
          <Input label={l('Your password', 'كلمة المرور')} type="password" value={password} onChange={(e) => setPassword(e.target.value)} required />
          <div className="flex gap-3">
            <Button type="button" variant="outline" onClick={() => { setOpen(false); setPassword(''); setError(''); }}>
              {l('Keep my account', 'أبقِ حسابي')}
            </Button>
            <Button type="submit" variant="destructive" isLoading={busy}>{l('Delete for good', 'احذف نهائياً')}</Button>
          </div>
        </form>
      )}
    </Card>
  );
}
