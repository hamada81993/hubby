'use client';

import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { AlertTriangle, Calculator, Plus, Trash2 } from 'lucide-react';
import api from '@/lib/api';
import { cn } from '@/lib/utils';
import { Money } from '@/components/ui/Money';
import { PlatformLogo } from '@/components/ui/PlatformLogo';
import { useStores } from '@/components/providers/StoresProvider';
import ConnectPrompt from '@/components/ui/ConnectPrompt';
import { useI18n } from '@/i18n';

type Status = 'loss' | 'thin' | 'ok' | 'no_cost';
type Quote = {
  price: number; vat: number; net_price: number; fees_total: number; cost: number | null;
  profit: number | null; margin: number | null; break_even_price: number | null; suggested_price: number | null; status: Status;
  fees: { rule_id: number; type: string; amount: number }[];
};
type Row = Quote & { variant_id: number; sku: string; name: string | null };
type Rule = {
  id: number; platform: string; store_id: number | null; category_id: number | null; sku: string | null;
  type: string; basis: string; rate: string; min_amount: string | null; max_amount: string | null;
};
type Report = { has_fee_rules: boolean; counts: Record<Status, number>; rows: Row[] };

const ERP = new Set(['odoo']);

export default function PricingPage() {
  const { locale } = useI18n();
  const l = (en: string, ar: string) => (locale === 'ar' ? ar : en);
  const { stores } = useStores();
  const channels = useMemo(() => stores.filter((s: any) => !ERP.has(s.platform)), [stores]);
  const [picked, setPicked] = useState<number | null>(null);
  const storeId: number | null = picked ?? channels[0]?.id ?? null;
  const store = channels.find((s: any) => s.id === storeId);
  const [report, setReport] = useState<Report | null>(null);
  const [rules, setRules] = useState<Rule[]>([]);
  const [categories, setCategories] = useState<{ id: number; name: string }[]>([]);
  const [filter, setFilter] = useState<Status | ''>('');
  const [target, setTarget] = useState(20);
  const [error, setError] = useState('');
  const [open, setOpen] = useState<number | null>(null);

  const load = useCallback(async () => {
    if (!storeId) return;
    setError('');
    try {
      const [r, f] = await Promise.all([
        api.get(`/pricing/stores/${storeId}`, { params: { target_margin: target / 100 } }),
        api.get('/pricing/fee-rules'),
      ]);
      setReport(r.data);
      setRules(f.data.rules);
      setCategories(f.data.categories);
    } catch (e: any) {
      setError(e?.response?.status === 403
        ? l('Only people who can see costs can open pricing.', 'التسعير متاح لمن يملك صلاحية رؤية التكاليف فقط.')
        : l('Could not load pricing. Try again.', 'تعذر تحميل التسعير. حاول مرة أخرى.'));
    }
  }, [storeId, target]); // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => { load(); }, [load]);

  if (!channels.length) return <ConnectPrompt />;

  const storeRules = rules.filter((r) => r.platform === store?.platform && (r.store_id === null || r.store_id === storeId));
  const rows = (report?.rows ?? []).filter((r) => !filter || r.status === filter);

  return (
    <div className="space-y-6">
      <header>
        <h1 className="text-2xl font-bold">{l('Channel pricing', 'تسعير القنوات')}</h1>
        <p className="mt-1 max-w-3xl text-sm text-muted-foreground">
          {l('What each product leaves you on each channel after VAT, the channel’s fees, shipping and your cost. Products selling at a loss come first.',
            'كم يتبقى لك من كل منتج على كل قناة بعد الضريبة وعمولة المنصة والشحن وتكلفتك. المنتجات التي تُباع بخسارة تظهر أولاً.')}
        </p>
      </header>

      <div className="flex flex-wrap gap-2">
        {channels.map((s: any) => (
          <button key={s.id} onClick={() => { setPicked(s.id); setOpen(null); }}
            className={cn('inline-flex items-center gap-2 rounded-xl border px-3 py-2 text-sm font-bold', s.id === storeId ? 'border-primary bg-primary/10' : 'border-border hover:bg-accent')}>
            <PlatformLogo platform={s.platform} size={18} />{s.name}
          </button>
        ))}
      </div>

      {error && <p className="rounded-xl bg-negative/10 p-3 text-sm text-negative">{error}</p>}

      {store && (
        <FeeRules platform={store.platform} storeId={store.id} rules={storeRules} categories={categories} onChange={load} l={l} />
      )}

      {report && (
        <section className="space-y-4">
          {!report.has_fee_rules && (
            <p className="flex items-start gap-2 rounded-xl bg-amber-500/10 p-3 text-sm">
              <AlertTriangle size={16} className="mt-0.5 shrink-0 text-amber-500" />
              {l('Add the commission and shipping you pay on this channel above. Until then the numbers below leave the channel’s fees out.',
                'أضف العمولة والشحن اللذين تدفعهما على هذه القناة في الأعلى. حتى ذلك الحين لا تشمل الأرقام أدناه رسوم القناة.')}
            </p>
          )}
          <div className="flex flex-wrap items-center gap-2">
            {([['', l('All', 'الكل')], ['loss', l('Losing money', 'تخسر')], ['thin', l('Under 5% margin', 'هامش أقل من 5%')], ['ok', l('Profitable', 'مربحة')], ['no_cost', l('No cost yet', 'بدون تكلفة')]] as [Status | '', string][]).map(([key, label]) => (
              <button key={key} onClick={() => setFilter(key)}
                className={cn('rounded-full border px-3 py-1 text-xs font-bold', filter === key ? 'border-primary bg-primary/10' : 'border-border',
                  key === 'loss' && report.counts.loss > 0 && 'text-negative')}>
                {label}{key ? ` · ${report.counts[key]}` : ''}
              </button>
            ))}
            <label className="ms-auto flex items-center gap-2 text-xs text-muted-foreground">
              {l('Target margin', 'الهامش المستهدف')}
              <input type="number" min={0} max={90} value={target} onChange={(e) => setTarget(Math.max(0, Math.min(90, Number(e.target.value) || 0)))}
                className="w-16 rounded-lg border border-border bg-card px-2 py-1 text-sm" />%
            </label>
          </div>

          <div className="overflow-x-auto rounded-2xl border border-border">
            <table className="w-full min-w-[860px] text-sm">
              <thead className="bg-muted/40 text-xs text-muted-foreground">
                <tr>
                  {[l('Product', 'المنتج'), l('Price', 'السعر'), l('After VAT', 'بعد الضريبة'), l('Channel fees', 'رسوم القناة'), l('Cost', 'التكلفة'),
                    l('You keep', 'الصافي'), l('Break-even', 'سعر التعادل'), l(`Price for ${target}%`, `سعر لهامش ${target}%`), ''].map((h, i) => (
                    <th key={i} className="px-3 py-2 text-start font-semibold">{h}</th>
                  ))}
                </tr>
              </thead>
              <tbody>
                {rows.map((r) => (
                  <React.Fragment key={r.variant_id}>
                    <tr className={cn('border-t border-border', r.status === 'loss' && 'bg-negative/5')}>
                      <td className="px-3 py-2">
                        <p className="max-w-[260px] truncate font-semibold">{r.name ?? r.sku}</p>
                        <p className="text-xs text-muted-foreground">{r.sku}</p>
                      </td>
                      <td className="px-3 py-2"><Money amount={r.price} /></td>
                      <td className="px-3 py-2"><Money amount={r.net_price} /></td>
                      <td className="px-3 py-2"><Money amount={r.fees_total} /></td>
                      <td className="px-3 py-2">{r.cost === null ? <span className="text-xs text-muted-foreground">{l('Missing', 'غير محددة')}</span> : <Money amount={r.cost} />}</td>
                      <td className={cn('px-3 py-2 font-bold', r.status === 'loss' ? 'text-negative' : r.status === 'thin' ? 'text-amber-500' : 'text-positive')}>
                        {r.profit === null ? '—' : <><Money amount={r.profit} />{r.margin !== null && <span className="ms-1 text-xs font-normal">({Math.round(r.margin * 100)}%)</span>}</>}
                      </td>
                      <td className="px-3 py-2">{r.break_even_price === null ? '—' : <Money amount={r.break_even_price} />}</td>
                      <td className="px-3 py-2">{r.suggested_price === null ? '—' : <Money amount={r.suggested_price} />}</td>
                      <td className="px-3 py-2">
                        <button onClick={() => setOpen(open === r.variant_id ? null : r.variant_id)} title={l('Try a price', 'جرّب سعراً')}
                          className="rounded-lg p-1.5 hover:bg-accent"><Calculator size={16} /></button>
                      </td>
                    </tr>
                    {open === r.variant_id && storeId && (
                      <tr className="border-t border-border bg-muted/20"><td colSpan={9} className="px-3 py-3">
                        <TryPrice storeId={storeId} variantId={r.variant_id} start={r.price} target={target} l={l} />
                      </td></tr>
                    )}
                  </React.Fragment>
                ))}
                {!rows.length && (
                  <tr><td colSpan={9} className="px-3 py-8 text-center text-muted-foreground">
                    {l('No products here. Products appear once they are listed on this channel.', 'لا توجد منتجات هنا. تظهر المنتجات بعد ربطها بهذه القناة.')}
                  </td></tr>
                )}
              </tbody>
            </table>
          </div>
          <p className="text-xs text-muted-foreground">
            {l('Fees are the rules you entered, not what the channel charged. VAT on the channel’s fees is not counted.',
              'الرسوم محسوبة من القواعد التي أدخلتها، وليست ما خصمته المنصة فعلاً. ضريبة القيمة المضافة على رسوم المنصة غير محسوبة.')}
          </p>
        </section>
      )}
    </div>
  );
}

function TryPrice({ storeId, variantId, start, target, l }: { storeId: number; variantId: number; start: number; target: number; l: (en: string, ar: string) => string }) {
  const [price, setPrice] = useState(String(start));
  const [quote, setQuote] = useState<Quote | null>(null);

  useEffect(() => {
    const value = Number(price);
    if (!Number.isFinite(value) || value < 0) return;
    const timer = setTimeout(() => {
      api.post('/pricing/quote', { store_id: storeId, variant_id: variantId, price: value, target_margin: target / 100 })
        .then((r) => setQuote(r.data)).catch(() => setQuote(null));
    }, 300);
    return () => clearTimeout(timer);
  }, [price, storeId, variantId, target]);

  return (
    <div className="flex flex-wrap items-center gap-4 text-sm">
      <label className="flex items-center gap-2 font-semibold">
        {l('If I sell at', 'لو بعت بسعر')}
        <input type="number" min={0} step="0.01" value={price} onChange={(e) => setPrice(e.target.value)}
          className="w-28 rounded-lg border border-border bg-card px-2 py-1" />
      </label>
      {quote && (
        <>
          <span>{l('VAT', 'الضريبة')}: <Money amount={quote.vat} /></span>
          {quote.fees.map((f) => <span key={f.rule_id}>{f.type}: <Money amount={f.amount} /></span>)}
          {quote.cost !== null && <span>{l('Cost', 'التكلفة')}: <Money amount={quote.cost} /></span>}
          <span className={cn('font-bold', quote.status === 'loss' ? 'text-negative' : quote.status === 'thin' ? 'text-amber-500' : 'text-positive')}>
            {quote.profit === null ? l('Add a cost to see the profit', 'أضف التكلفة لرؤية الربح')
              : <>{quote.profit < 0 ? l('You lose', 'تخسر') : l('You keep', 'يتبقى لك')} <Money amount={Math.abs(quote.profit)} /></>}
          </span>
        </>
      )}
    </div>
  );
}

const TYPE_LABELS: Record<string, [string, string]> = {
  commission: ['Commission', 'عمولة'], shipping: ['Shipping', 'شحن'], payment: ['Payment fee', 'رسوم دفع'],
  fulfilment: ['Fulfilment', 'تجهيز وتوصيل'], storage: ['Storage', 'تخزين'], advertising: ['Advertising', 'إعلانات'], other: ['Other', 'أخرى'],
};
const BASIS_LABELS: Record<string, [string, string]> = {
  percent_of_item: ['% of the price', '% من السعر'], percent_of_order: ['% of the order', '% من الطلب'],
  flat_per_order: ['SAR per order', 'ريال لكل طلب'], flat_per_unit: ['SAR per unit', 'ريال لكل قطعة'],
};

function FeeRules({ platform, storeId, rules, categories, onChange, l }: {
  platform: string; storeId: number; rules: Rule[]; categories: { id: number; name: string }[]; onChange: () => void; l: (en: string, ar: string) => string;
}) {
  const blank = { type: 'commission', basis: 'percent_of_item', rate: '', category_id: '', min_amount: '', max_amount: '' };
  const [form, setForm] = useState(blank);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState('');
  const label = (map: Record<string, [string, string]>, key: string) => (map[key] ? l(map[key][0], map[key][1]) : key);

  const add = async () => {
    setBusy(true);
    setMessage('');
    try {
      await api.post('/pricing/fee-rules', {
        platform, store_id: storeId, type: form.type, basis: form.basis, rate: Number(form.rate),
        category_id: form.category_id ? Number(form.category_id) : null,
        min_amount: form.min_amount === '' ? null : Number(form.min_amount),
        max_amount: form.max_amount === '' ? null : Number(form.max_amount),
      });
      setForm(blank);
      onChange();
    } catch (e: any) {
      setMessage(e?.response?.status === 403 ? l('Only owners and admins can change fees.', 'تعديل الرسوم للمالك والمدير فقط.')
        : e?.response?.data?.message || l('Could not save the fee.', 'تعذر حفظ الرسوم.'));
    } finally {
      setBusy(false);
    }
  };

  const remove = async (id: number) => {
    await api.delete(`/pricing/fee-rules/${id}`).catch(() => setMessage(l('Could not delete the fee.', 'تعذر حذف الرسوم.')));
    onChange();
  };

  const input = 'rounded-lg border border-border bg-card px-2 py-1.5 text-sm';

  return (
    <section className="rounded-2xl border border-border bg-card p-4">
      <h2 className="font-bold">{l('Fees you pay on this channel', 'الرسوم التي تدفعها على هذه القناة')}</h2>
      <p className="mt-1 text-xs text-muted-foreground">
        {l('Enter them from your contract with the channel. A category fee overrides the general one for that category.',
          'أدخلها من عقدك مع المنصة. عمولة الفئة تتقدم على العامة لمنتجات تلك الفئة.')}
      </p>
      <ul className="mt-3 space-y-1.5">
        {rules.map((r) => (
          <li key={r.id} className="flex items-center gap-3 text-sm">
            <span className="font-semibold">{label(TYPE_LABELS, r.type)}</span>
            <span>{Number(r.rate)} {label(BASIS_LABELS, r.basis)}</span>
            {r.category_id && <span className="rounded-full bg-muted px-2 text-xs">{categories.find((c) => c.id === r.category_id)?.name}</span>}
            {r.store_id === null && <span className="rounded-full bg-muted px-2 text-xs">{l('All stores on this platform', 'كل متاجر المنصة')}</span>}
            {(r.min_amount || r.max_amount) && <span className="text-xs text-muted-foreground">{r.min_amount && `${l('min', 'حد أدنى')} ${Number(r.min_amount)}`} {r.max_amount && `${l('max', 'حد أقصى')} ${Number(r.max_amount)}`}</span>}
            <button onClick={() => remove(r.id)} className="ms-auto rounded-lg p-1 text-muted-foreground hover:text-negative" title={l('Delete', 'حذف')}><Trash2 size={15} /></button>
          </li>
        ))}
        {!rules.length && <li className="text-sm text-muted-foreground">{l('No fees yet.', 'لا توجد رسوم بعد.')}</li>}
      </ul>
      <div className="mt-4 flex flex-wrap items-end gap-2">
        <select value={form.type} onChange={(e) => setForm({ ...form, type: e.target.value })} className={input}>
          {Object.keys(TYPE_LABELS).map((k) => <option key={k} value={k}>{label(TYPE_LABELS, k)}</option>)}
        </select>
        <input type="number" min={0} step="0.01" placeholder={l('Amount', 'القيمة')} value={form.rate} onChange={(e) => setForm({ ...form, rate: e.target.value })} className={cn(input, 'w-24')} />
        <select value={form.basis} onChange={(e) => setForm({ ...form, basis: e.target.value })} className={input}>
          {Object.keys(BASIS_LABELS).map((k) => <option key={k} value={k}>{label(BASIS_LABELS, k)}</option>)}
        </select>
        <select value={form.category_id} onChange={(e) => setForm({ ...form, category_id: e.target.value })} className={input}>
          <option value="">{l('All categories', 'كل الفئات')}</option>
          {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
        </select>
        {form.basis.startsWith('percent') && (
          <>
            <input type="number" min={0} placeholder={l('Min SAR', 'حد أدنى')} value={form.min_amount} onChange={(e) => setForm({ ...form, min_amount: e.target.value })} className={cn(input, 'w-24')} />
            <input type="number" min={0} placeholder={l('Max SAR', 'حد أقصى')} value={form.max_amount} onChange={(e) => setForm({ ...form, max_amount: e.target.value })} className={cn(input, 'w-24')} />
          </>
        )}
        <button onClick={add} disabled={busy || form.rate === ''} className="inline-flex items-center gap-1.5 rounded-lg bg-primary px-3 py-1.5 text-sm font-bold text-primary-foreground disabled:opacity-40">
          <Plus size={15} />{l('Add fee', 'أضف رسوماً')}
        </button>
      </div>
      {message && <p className="mt-2 text-sm text-negative">{message}</p>}
    </section>
  );
}
