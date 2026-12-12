'use client';

import React, { useState } from 'react';
import { useRouter } from 'next/navigation';
import Card from '@/components/ui/Card';
import Button from '@/components/ui/Button';
import { Building2, PenLine, Store, ArrowRight, type LucideIcon } from 'lucide-react';
import { cn } from '@/lib/utils';
import api from '@/lib/api';
import { Logo } from '@/components/ui/Logo';
import { I18nProvider, useI18n } from '@/i18n';

type Source = 'erp' | 'hubby' | 'store';

/** Where each answer takes the merchant next. */
const NEXT: Record<Source, string> = {
  erp: '/integrations',
  hubby: '/products',
  store: '/stores',
};

export default function OnboardingPage() {
  return (
    <I18nProvider>
      <Onboarding />
    </I18nProvider>
  );
}

/**
 * The one question every new merchant answers: where do products, stock and prices come from?
 * Each kind of data then has a single place that writes it.
 */
function Onboarding() {
  const { locale, dir } = useI18n();
  const l = (en: string, ar: string) => (locale === 'ar' ? ar : en);
  const router = useRouter();
  const [source, setSource] = useState<Source | null>(null);
  const [linked, setLinked] = useState<boolean | null>(null);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  const choices: { id: Source; icon: LucideIcon; title: string; body: string }[] = [
    {
      id: 'erp',
      icon: Building2,
      title: l('I have an accounting system (ERP)', 'عندي نظام محاسبي (ERP)'),
      body: l('Products, stock, prices and cost come from it. Odoo today, more on the way.', 'المنتجات والمخزون والأسعار والتكلفة تأتي منه. أودو الآن، والباقي قريباً.'),
    },
    {
      id: 'hubby',
      icon: PenLine,
      title: l('I’ll keep them in Hubby', 'سأدخلها في Hubby'),
      body: l('No other system. You add products and stock here and Hubby sends them to your stores.', 'بدون نظام آخر. تضيف المنتجات والمخزون هنا وHubby يرسلها لمتاجرك.'),
    },
    {
      id: 'store',
      icon: Store,
      title: l('I have a main store', 'عندي متجر رئيسي'),
      body: l('Salla, Zid, Shopify or another store holds them, and the others follow it.', 'سلة أو زد أو شوبيفاي أو غيرها فيه بياناتك، وباقي المتاجر تتبعه.'),
    },
  ];

  const ready = source !== null && (source !== 'erp' || linked !== null);

  const save = async () => {
    if (!source) return;
    setSaving(true);
    setError('');
    try {
      await api.put('/organization/data-source', { data_source: source, erp_linked_to_channels: source === 'erp' && linked === true });
      router.push(NEXT[source]);
    } catch (err: any) {
      setError(err.response?.status === 403
        ? l('Only the owner or an admin can choose this.', 'هذا الاختيار للمالك أو المدير فقط.')
        : err.response?.data?.message || l('Could not save. Try again.', 'تعذر الحفظ. حاول مرة أخرى.'));
      setSaving(false);
    }
  };

  return (
    <div dir={dir} className="min-h-screen flex flex-col items-center p-6 bg-background">
      <Logo variant="dark" className="h-8 w-auto mt-4 mb-10" />
      <div className="w-full max-w-2xl my-auto pb-16 space-y-8">
        <div className="text-center">
          <h1 className="text-4xl font-black tracking-[-0.03em] mb-3">
            {l('Where do your products, stock and prices come from?', 'من أين تأتي منتجاتك ومخزونك وأسعارك؟')}
          </h1>
          <p className="text-muted-foreground text-sm">
            {l('One place writes them and everything else follows. You can change this later in Stores.', 'مكان واحد يكتبها والباقي يتبعه. يمكنك تغيير ذلك لاحقاً من صفحة المتاجر.')}
          </p>
        </div>

        <div role="radiogroup" aria-label={l('Data source', 'مصدر البيانات')} className="grid gap-3">
          {choices.map(({ id, icon: Icon, title, body }) => (
            <button
              key={id}
              type="button"
              role="radio"
              aria-checked={source === id}
              onClick={() => setSource(id)}
              className={cn(
                'flex items-start gap-4 rounded-[22px] border bg-card p-5 text-start transition-colors hover:bg-accent',
                source === id ? 'border-primary ring-2 ring-primary/20' : 'border-border',
              )}
            >
              <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-accent text-primary">
                <Icon size={22} aria-hidden="true" />
              </span>
              <span className="min-w-0">
                <span className="block text-base font-bold">{title}</span>
                <span className="mt-1 block text-sm text-muted-foreground">{body}</span>
              </span>
            </button>
          ))}
        </div>

        {source === 'erp' && (
          <Card className="p-5 space-y-3">
            <p className="text-sm font-bold">
              {l('Is your ERP already connected to your sales channels?', 'هل نظامك المحاسبي مربوط بقنوات البيع مباشرة؟')}
            </p>
            <p className="text-xs text-muted-foreground">
              {l('For example Odoo sending orders, stock and prices to Trendyol by itself. If so, Hubby only reads, so nothing gets written twice.', 'مثلاً أودو يرسل الطلبات والمخزون والأسعار إلى Trendyol بنفسه. في هذه الحالة Hubby يقرأ فقط، حتى لا يُكتب شيء مرتين.')}
            </p>
            <div className="flex gap-3">
              {[
                { value: true, label: l('Yes, it is', 'نعم، مربوط') },
                { value: false, label: l('No', 'لا') },
              ].map((o) => (
                <Button
                  key={String(o.value)}
                  type="button"
                  variant={linked === o.value ? 'primary' : 'outline'}
                  className="flex-1"
                  aria-pressed={linked === o.value}
                  onClick={() => setLinked(o.value)}
                >
                  {o.label}
                </Button>
              ))}
            </div>
          </Card>
        )}

        {error && <div role="alert" className="rounded-xl border border-destructive/30 bg-destructive/10 p-3 text-sm text-destructive">{error}</div>}

        <Button onClick={save} disabled={!ready} isLoading={saving} className="w-full group">
          {l('Continue', 'متابعة')}
          <ArrowRight size={18} className="ms-2 transition-transform group-hover:translate-x-1 rtl:rotate-180" />
        </Button>
      </div>
    </div>
  );
}
