'use client';

import React, { useEffect, useState } from 'react';
import Link from 'next/link';
import { Crown, AlertTriangle } from 'lucide-react';
import api from '@/lib/api';
import { cn } from '@/lib/utils';
import { useI18n } from '@/i18n';

interface DataSourceState {
  data_source: 'erp' | 'hubby' | 'store' | null;
  erp_linked_to_channels: boolean;
  master: { id: number; name: string; platform: string } | null;
}

/**
 * Says where products, stock and prices come from, so a merchant never connects a store
 * and waits for products that nothing is going to bring in.
 */
export default function DataSourceBanner({ stores }: { stores: unknown[] }) {
  const { locale } = useI18n();
  const l = (en: string, ar: string) => (locale === 'ar' ? ar : en);
  const [state, setState] = useState<DataSourceState | null>(null);

  useEffect(() => {
    api.get('/organization/data-source')
      .then((res) => setState(res.data))
      .catch(() => setState(null));
  }, [stores]);

  if (!state) return null;

  let message: string;
  let action: { href: string; label: string } = { href: '/onboarding', label: l('Change', 'تغيير') };
  let warn = false;

  if (state.master) {
    message = l(
      `${state.master.name} is your data source: products, stock and prices come from it.`,
      `${state.master.name} هو مصدر البيانات: المنتجات والمخزون والأسعار تأتي منه.`,
    );
  } else if (state.data_source === 'hubby') {
    message = l(
      'You keep products, stock and prices in Hubby. Your stores get what you enter here.',
      'منتجاتك ومخزونك وأسعارك في Hubby. متاجرك تأخذ ما تدخله هنا.',
    );
  } else if (state.data_source === 'erp') {
    warn = true;
    message = l(
      'Connect your ERP to bring in products, stock and prices.',
      'اربط نظامك المحاسبي لتصل المنتجات والمخزون والأسعار.',
    );
    action = { href: '/integrations', label: l('Connect Odoo', 'ربط أودو') };
  } else {
    warn = true;
    message = l(
      'Choose where your products, stock and prices come from. Until then nothing brings them in.',
      'اختر مصدر منتجاتك ومخزونك وأسعارك. قبل ذلك لن يجلبها شيء.',
    );
    action = { href: '/onboarding', label: l('Choose', 'اختيار') };
  }

  return (
    <div
      role="status"
      className={cn(
        'flex flex-col gap-2 rounded-xl border p-3 text-sm sm:flex-row sm:items-center',
        warn ? 'border-warning/40 bg-warning/10' : 'border-border bg-card',
      )}
    >
      {warn
        ? <AlertTriangle size={16} className="shrink-0 text-warning" aria-hidden="true" />
        : <Crown size={16} className="shrink-0 text-primary" aria-hidden="true" />}
      <p className="min-w-0 flex-1">
        {message}
        {state.erp_linked_to_channels && (
          <span className="text-muted-foreground">
            {' '}{l('Your ERP updates your channels itself, so Hubby only reads them.', 'نظامك المحاسبي يحدّث القنوات بنفسه، لذلك Hubby يقرأ منها فقط.')}
          </span>
        )}
      </p>
      <Link href={action.href} className="shrink-0 font-bold text-primary hover:underline">{action.label}</Link>
    </div>
  );
}
