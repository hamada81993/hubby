'use client';

import React, { useEffect, useState } from 'react';
import Modal from '@/components/ui/Modal';
import Button from '@/components/ui/Button';
import api from '@/lib/api';
import { MARKETS, NEEDS_MARKET } from '@/lib/markets';
import { useI18n } from '@/i18n';

interface Setup {
  market: string | null;
  channel_warehouse: string | null;
  warehouse_ids: number[];
  price_list_id: number | null;
  is_master: boolean;
  push_scope: 'all' | 'selected';
  push_category_ids: number[];
  prices_include_vat: boolean | null;
  erp_warehouse_id: number | null;
  sale_reduces_all_channels: boolean;
  new_products: 'off' | 'review' | 'auto';
  products_compare: 'daily' | 'manual';
  has_erp_master: boolean;
  organization_prices_include_vat: boolean;
  push: { variants: number; matched: number; unmatched: number };
  all_variants: number;
  options: {
    channel_warehouses: { code: string; name: string }[];
    channel_warehouses_error: string | null;
    warehouses: { id: number; name: string; code: string }[];
    price_lists: { id: number; name: string; currency: string | null }[];
    categories: { id: number; name: string; parent_id: number | null; products_count: number }[];
  };
}

const field = 'h-11 w-full rounded-xl border border-border bg-background px-3 text-sm';

/**
 * How one store is wired: the country it sells in, the channel warehouse it stocks, the
 * warehouses whose stock it sells and the price list it sells from. Everything is optional:
 * left alone, a store sells the whole stock at the product's own price.
 */
export default function StoreSetupModal({ store, onClose }: { store: { id: number; name: string; platform: string } | null; onClose: () => void }) {
  const { locale } = useI18n();
  const l = (en: string, ar: string) => (locale === 'ar' ? ar : en);
  const [setup, setSetup] = useState<Setup | null>(null);
  const [savedScope, setSavedScope] = useState<'all' | 'selected' | null>(null);
  const [savedCategories, setSavedCategories] = useState<number[]>([]);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    setSetup(null);
    setError('');
    if (!store) return;
    api.get(`/stores/${store.id}/setup`)
      .then((res) => { setSetup(res.data); setSavedScope(res.data.push_scope); setSavedCategories(res.data.push_category_ids); })
      .catch(() => setError(l('Could not load this store’s setup.', 'تعذر تحميل إعداد هذا المتجر.')));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [store?.id]);

  if (!store) return null;

  const save = async () => {
    if (!setup) return;
    if (!setup.is_master && setup.push_scope === 'all' && savedScope !== 'all' && !window.confirm(l(
      `Hubby will send the stock of all ${setup.all_variants} products to ${store.name}. Continue?`,
      `سيرسل Hubby مخزون كل المنتجات (${setup.all_variants}) إلى ${store.name}. متابعة؟`,
    ))) return;
    const added = setup.push_scope === 'selected' ? setup.options.categories.filter((c) => setup.push_category_ids.includes(c.id) && !savedCategories.includes(c.id)) : [];
    if (!setup.is_master && added.length > 0 && !window.confirm(l(
      `Hubby will send the stock of the products in ${added.map((c) => c.name).join(', ')} (${added.reduce((n, c) => n + c.products_count, 0)} directly in them, plus any in categories under them) to ${store.name}. Continue?`,
      `سيرسل Hubby مخزون منتجات ${added.map((c) => c.name).join('، ')} (${added.reduce((n, c) => n + c.products_count, 0)} منتج فيها مباشرة، ومعها ما تحتها) إلى ${store.name}. متابعة؟`,
    ))) return;
    setSaving(true);
    setError('');
    try {
      await api.put(`/stores/${store.id}/setup`, {
        market: setup.market,
        channel_warehouse: setup.channel_warehouse,
        warehouse_ids: setup.warehouse_ids,
        price_list_id: setup.price_list_id,
        ...(setup.is_master ? {} : {
          push_scope: setup.push_scope,
          push_category_ids: setup.push_category_ids,
          prices_include_vat: setup.prices_include_vat,
          erp_warehouse_id: setup.erp_warehouse_id,
          sale_reduces_all_channels: setup.sale_reduces_all_channels,
          new_products: setup.new_products,
          products_compare: setup.products_compare,
        }),
      });
      onClose();
    } catch (err: any) {
      setError(err.response?.status === 403
        ? l('Only the owner or an admin can change this.', 'هذا الإعداد للمالك أو المدير فقط.')
        : err.response?.data?.message || l('Could not save.', 'تعذر الحفظ.'));
    } finally {
      setSaving(false);
    }
  };

  const toggleCategory = (id: number) => setSetup((s) => s && ({
    ...s,
    push_category_ids: s.push_category_ids.includes(id) ? s.push_category_ids.filter((c) => c !== id) : [...s.push_category_ids, id],
  }));

  const toggleWarehouse = (id: number) => setSetup((s) => s && ({
    ...s,
    warehouse_ids: s.warehouse_ids.includes(id) ? s.warehouse_ids.filter((w) => w !== id) : [...s.warehouse_ids, id],
  }));

  return (
    <Modal isOpen onClose={onClose} title={l(`Set up ${store.name}`, `إعداد ${store.name}`)} size="lg">
      {error && <div className="mb-4 rounded-xl border border-destructive/30 bg-destructive/10 p-3 text-sm text-destructive">{error}</div>}
      {!setup ? (
        !error && <p className="py-8 text-center text-sm text-muted-foreground">{l('Loading…', 'جارٍ التحميل…')}</p>
      ) : (
        <div className="space-y-6">
          {NEEDS_MARKET.has(store.platform) && (
            <label className="block">
              <span className="mb-1.5 block text-sm font-bold">{l('Country this store sells in', 'الدولة التي يبيع فيها المتجر')}</span>
              <select className={field} value={setup.market ?? ''} onChange={(e) => setSetup({ ...setup, market: e.target.value || null })}>
                <option value="">{l('Choose a country', 'اختر الدولة')}</option>
                {MARKETS.map((m) => <option key={m.code} value={m.code}>{l(m.en, m.ar)}</option>)}
              </select>
            </label>
          )}

          {store.platform === 'noon' && (
            <label className="block">
              <span className="mb-1.5 block text-sm font-bold">{l('noon warehouse this store stocks', 'مخزن noon الذي يُرسل إليه المخزون')}</span>
              <select className={field} value={setup.channel_warehouse ?? ''} onChange={(e) => setSetup({ ...setup, channel_warehouse: e.target.value || null })}>
                <option value="">{l('First active warehouse', 'أول مخزن نشط')}</option>
                {setup.channel_warehouse && !setup.options.channel_warehouses.some((w) => w.code === setup.channel_warehouse) && (
                  <option value={setup.channel_warehouse}>{setup.channel_warehouse}</option>
                )}
                {setup.options.channel_warehouses.map((w) => <option key={w.code} value={w.code}>{w.name} · {w.code}</option>)}
              </select>
              {setup.options.channel_warehouses_error && (
                <span className="mt-1.5 block text-xs text-negative">{l('noon did not return your warehouses: ', 'لم يُرجع noon مخازنك: ')}{setup.options.channel_warehouses_error}</span>
              )}
            </label>
          )}

          <div>
            <p className="text-sm font-bold">{l('Warehouses this store sells from', 'المخازن التي يبيع منها المتجر')}</p>
            <p className="mt-1 text-xs text-muted-foreground">
              {l('Tick none and the store sells your whole stock. Tick some and it is offered only what is in them.', 'بدون اختيار يبيع المتجر كل مخزونك. عند الاختيار يُعرض عليه ما في هذه المخازن فقط.')}
            </p>
            {setup.options.warehouses.length === 0 ? (
              <p className="mt-3 rounded-xl bg-muted p-3 text-xs text-muted-foreground">
                {l('No warehouses yet. They arrive from Odoo with the next sync, or add them under Warehouse.', 'لا توجد مخازن بعد. تصل من أودو مع المزامنة القادمة، أو أضفها من صفحة المخازن.')}
              </p>
            ) : (
              <div className="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2">
                {setup.options.warehouses.map((w) => (
                  <label key={w.id} className="flex cursor-pointer items-center gap-3 rounded-xl border border-border p-3 text-sm">
                    <input type="checkbox" className="h-4 w-4 accent-[var(--action)]" checked={setup.warehouse_ids.includes(w.id)} onChange={() => toggleWarehouse(w.id)} />
                    <span className="min-w-0 flex-1 truncate font-bold">{w.name}</span>
                    <span className="text-xs text-muted-foreground">{w.code}</span>
                  </label>
                ))}
              </div>
            )}
          </div>

          {!setup.is_master && (
            <div className="space-y-5">
              <div>
                <p className="text-sm font-bold">{l('Are prices on this store with VAT or without it?', 'هل الأسعار على هذا المتجر شاملة الضريبة أم بدونها؟')}</p>
                <p className="mt-1 text-xs text-muted-foreground">
                  {setup.organization_prices_include_vat
                    ? l('Hubby and your ERP keep prices with VAT. A store that shows them without VAT gets them converted both ways: on its orders and on the prices Hubby sends it.', 'Hubby والـ ERP يحفظان الأسعار شاملة الضريبة. لو المتجر يعرضها بدون ضريبة، تُحوَّل في الاتجاهين: في أوردراته وفي الأسعار التي يرسلها Hubby له.')
                    : l('Hubby and your ERP keep prices without VAT. A store that shows them with VAT gets them converted both ways: on its orders and on the prices Hubby sends it.', 'Hubby والـ ERP يحفظان الأسعار بدون ضريبة. لو المتجر يعرضها شاملة الضريبة، تُحوَّل في الاتجاهين: في أوردراته وفي الأسعار التي يرسلها Hubby له.')}
                </p>
                <div className="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2">
                  {([[false, l('Without VAT', 'بدون ضريبة')], [true, l('With VAT', 'شاملة الضريبة')]] as const).map(([value, label]) => (
                    <label key={String(value)} className="flex cursor-pointer items-center gap-3 rounded-xl border border-border p-3 text-sm">
                      <input type="radio" name="prices_include_vat" className="h-4 w-4 accent-[var(--action)]" checked={setup.prices_include_vat === value} onChange={() => setSetup({ ...setup, prices_include_vat: value })} />
                      <span className="font-bold">{label}</span>
                    </label>
                  ))}
                </div>
                {setup.prices_include_vat === null && (
                  <p className="mt-2 rounded-xl bg-warning/10 p-3 text-xs text-warning">
                    {l('Not answered yet. Until you answer, prices are taken to be stated the same way as in Hubby, and a wrong guess changes every sale order total.', 'لم تُجب بعد. لحد ما تجاوب، الأسعار تُعامل كأنها بنفس طريقة Hubby، ولو ده غلط هيتغير إجمالي كل أمر بيع.')}
                  </p>
                )}
              </div>

              {setup.options.warehouses.length > 0 && (
                <label className="block">
                  <span className="text-sm font-bold">{l('ERP warehouse for this store’s orders', 'مخزن الـ ERP لأوردرات هذا المتجر')}</span>
                  <span className="mt-1 block text-xs text-muted-foreground">{l('Its sale orders are written against this warehouse. Left empty: the only warehouse it sells from, or the ERP’s default.', 'أوامر البيع تُكتب على هذا المخزن. لو فاضي: المخزن الوحيد اللي بيبيع منه، أو المخزن الافتراضي في الـ ERP.')}</span>
                  <select className={`${field} mt-2`} value={setup.erp_warehouse_id ?? ''} onChange={(e) => setSetup({ ...setup, erp_warehouse_id: e.target.value ? Number(e.target.value) : null })}>
                    <option value="">{l('Automatic', 'تلقائي')}</option>
                    {setup.options.warehouses.map((w) => <option key={w.id} value={w.id}>{w.name} · {w.code}</option>)}
                  </select>
                </label>
              )}

              <div>
                <p className="text-sm font-bold">{l('Products on this store that Hubby does not have', 'المنتجات اللي على المتجر ده ومش في Hubby')}</p>
                <p className="mt-1 text-xs text-muted-foreground">
                  {setup.has_erp_master
                    ? l('Your ERP keeps names, prices and stock: this store never changes the products you have, whatever you pick.', 'الـ ERP هو اللي بيحدد الأسماء والأسعار والمخزون: المتجر ده عمره ما هيغيّر منتجاتك الموجودة، أياً كان اختيارك.')
                    : l('Your store is the source of products here.', 'المتجر هنا هو مصدر المنتجات.')}
                </p>
                <div className="mt-3 grid grid-cols-1 gap-2">
                  {([
                    ['review', l('List them for me to decide', 'اعرضهم عليّا أقرر'), l('On Products → New from stores: link each to one you have, or create it.', 'في المنتجات ← جديد من المتاجر: تربط كل واحد بمنتج عندك أو تعمله جديد.')],
                    ['auto', l('Link or create them by themselves', 'اربطهم أو اعملهم لوحدك'), l('Same code: linked. New code: created in Hubby and your ERP.', 'نفس الكود: بيتربط. كود جديد: بيتعمل في Hubby والـ ERP.')],
                    ['off', l('Ignore them', 'تجاهلهم'), l('This store only receives what Hubby sends it.', 'المتجر ده بياخد اللي Hubby بيبعته بس.')],
                  ] as const).map(([value, label, hint]) => (
                    <label key={value} className="flex cursor-pointer items-start gap-3 rounded-xl border border-border p-3 text-sm">
                      <input type="radio" name="new_products" className="mt-0.5 h-4 w-4 accent-[var(--action)]" checked={setup.new_products === value} onChange={() => setSetup({ ...setup, new_products: value })} />
                      <span>
                        <span className="block font-bold">{label}</span>
                        <span className="mt-0.5 block text-xs text-muted-foreground">{hint}</span>
                      </span>
                    </label>
                  ))}
                </div>
                {setup.new_products !== 'off' && (
                  <label className="mt-3 block">
                    <span className="text-xs font-bold">{l('When to compare', 'إمتى نقارن')}</span>
                    <select className={`${field} mt-1`} value={setup.products_compare} onChange={(e) => setSetup({ ...setup, products_compare: e.target.value as 'daily' | 'manual' })}>
                      <option value="daily">{l('Every night (3 AM)', 'كل ليلة (3 الفجر)')}</option>
                      <option value="manual">{l('Only when I press Compare now', 'لما أضغط «قارن دلوقتي» بس')}</option>
                    </select>
                  </label>
                )}
              </div>

              <label className="flex cursor-pointer items-start gap-3 rounded-xl border border-border p-3 text-sm">
                <input type="checkbox" className="mt-0.5 h-4 w-4 accent-[var(--action)]" checked={setup.sale_reduces_all_channels} onChange={(e) => setSetup({ ...setup, sale_reduces_all_channels: e.target.checked })} />
                <span>
                  <span className="block font-bold">{l('A sale on any store lowers the stock on all stores', 'البيع في أي متجر ينقّص الكمية على كل المتاجر')}</span>
                  <span className="mt-1 block text-xs text-muted-foreground">{l('Applies to all your stores. Turned off, a sale lowers only the store it came from until the ERP’s stock is read again.', 'الإعداد ده لكل متاجرك. لو اتقفل، البيعة تنقّص المتجر اللي اتباع منه بس لحد ما نقرا مخزون الـ ERP تاني.')}</span>
                </span>
              </label>
            </div>
          )}

          {!setup.is_master && (
            <div>
              <p className="text-sm font-bold">{l('Products Hubby sends to this store', 'المنتجات التي يرسلها Hubby لهذا المتجر')}</p>
              <p className="mt-1 text-xs text-muted-foreground">
                {l('Stock and prices go only to the products chosen here. Choose them on Products: tick them, then Bulk Actions.', 'المخزون والأسعار تُرسل للمنتجات المختارة فقط. اخترها من صفحة المنتجات: علّمها ثم الإجراءات الجماعية.')}
              </p>
              <div className="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2">
                {([
                  ['selected', l('Chosen products only', 'المنتجات المختارة فقط')],
                  ['all', l('All products', 'كل المنتجات')],
                ] as const).map(([value, label]) => (
                  <label key={value} className="flex cursor-pointer items-center gap-3 rounded-xl border border-border p-3 text-sm">
                    <input type="radio" name="push_scope" className="h-4 w-4 accent-[var(--action)]" checked={setup.push_scope === value} onChange={() => setSetup({ ...setup, push_scope: value })} />
                    <span className="font-bold">{label}</span>
                  </label>
                ))}
              </div>
              {setup.push_scope === 'selected' && (
                <div className="mt-3">
                  <p className="text-xs font-bold">{l('Whole categories', 'كاتيجوريز كاملة')}</p>
                  <p className="mt-0.5 text-xs text-muted-foreground">
                    {l('Every product in a ticked category, and in the ones under it, is sent, including products added later. Take one out on Products with Stop sending.', 'كل منتجات الكاتيجوري المختارة وما تحتها تُرسل، ومعها أي منتج يُضاف لاحقاً. لاستثناء منتج: من صفحة المنتجات «إيقاف الإرسال».')}
                  </p>
                  {setup.options.categories.length === 0 ? (
                    <p className="mt-2 rounded-xl bg-muted p-3 text-xs text-muted-foreground">
                      {l('No categories yet. They arrive from Odoo with the next product sync.', 'لا توجد كاتيجوريز بعد. تصل من أودو مع مزامنة المنتجات القادمة.')}
                    </p>
                  ) : (
                    <div className="mt-2 max-h-56 space-y-1 overflow-y-auto rounded-xl border border-border p-2">
                      {setup.options.categories.map((c) => (
                        <label key={c.id} className="flex cursor-pointer items-center gap-3 rounded-lg px-2 py-1.5 text-sm hover:bg-accent/40">
                          <input type="checkbox" className="h-4 w-4 accent-[var(--action)]" checked={setup.push_category_ids.includes(c.id)} onChange={() => toggleCategory(c.id)} />
                          <span className="min-w-0 flex-1 truncate">{c.name}</span>
                          <span className="text-xs text-muted-foreground tabular-nums">{c.products_count}</span>
                        </label>
                      ))}
                    </div>
                  )}
                </div>
              )}
              {setup.push_scope === savedScope && (
                <p className="mt-2 text-xs text-muted-foreground tabular-nums">
                  {setup.push.variants === 0
                    ? l('No products chosen yet: nothing is sent.', 'لم تُختر منتجات بعد: لن يُرسل شيء.')
                    : l(
                      `${setup.push.variants} sent · ${setup.push.matched} matched on ${store.name} · ${setup.push.unmatched} not matched (sent under your SKU; link them on Product codes)`,
                      `${setup.push.variants} يُرسل · ${setup.push.matched} مطابق على ${store.name} · ${setup.push.unmatched} غير مطابق (يُرسل برمز SKU الخاص بك؛ اربطه من رموز المنتجات)`,
                    )}
                </p>
              )}
            </div>
          )}

          <label className="block">
            <span className="mb-1.5 block text-sm font-bold">{l('Price list', 'قائمة الأسعار')}</span>
            <select className={field} value={setup.price_list_id ?? ''} onChange={(e) => setSetup({ ...setup, price_list_id: e.target.value ? Number(e.target.value) : null })}>
              <option value="">{l('One price: the product’s own', 'سعر واحد: سعر المنتج نفسه')}</option>
              {setup.options.price_lists.map((p) => <option key={p.id} value={p.id}>{p.name}{p.currency ? ` · ${p.currency}` : ''}</option>)}
            </select>
            <span className="mt-1.5 block text-xs text-muted-foreground">
              {l('Products the list does not mention keep their own price.', 'المنتجات غير المذكورة في القائمة تبقى بسعرها.')}
            </span>
          </label>

          <div className="flex gap-3 pt-1">
            <Button type="button" variant="outline" className="flex-1" onClick={onClose}>{l('Cancel', 'إلغاء')}</Button>
            <Button type="button" variant="primary" className="flex-1" isLoading={saving} onClick={save}>{l('Save', 'حفظ')}</Button>
          </div>
        </div>
      )}
    </Modal>
  );
}
