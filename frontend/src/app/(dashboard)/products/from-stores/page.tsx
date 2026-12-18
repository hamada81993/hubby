'use client';

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { ChevronLeft, Link2, PackagePlus, EyeOff, RotateCcw, GitCompareArrows } from 'lucide-react';
import api from '@/lib/api';
import { useI18n } from '@/i18n';
import { Money } from '@/components/ui/Money';
import { PlatformLogo } from '@/components/ui/PlatformLogo';

interface Listing {
  id: number;
  external_id: string;
  sku: string | null;
  name: string;
  price: number;
  stock: number;
  image_url: string | null;
  status: 'new' | 'linked' | 'created' | 'ignored';
  store: { id: number; name: string; platform: string } | null;
  variant_sku: string | null;
  erp_error: string | null;
}

const tabs = ['new', 'created', 'linked', 'ignored'] as const;

/**
 * Products the stores have and Hubby does not. The merchant says, for each, whether it is one
 * we already have (link it) or a new one (make it in Hubby and the ERP), or leaves it out.
 */
export default function FromStoresPage() {
  const { locale } = useI18n();
  const l = (en: string, ar: string) => (locale === 'ar' ? ar : en);
  const [status, setStatus] = useState<(typeof tabs)[number]>('new');
  const [listings, setListings] = useState<Listing[]>([]);
  const [counts, setCounts] = useState<Record<string, number>>({});
  const [search, setSearch] = useState('');
  const [linking, setLinking] = useState<Record<number, string>>({});
  const [busy, setBusy] = useState<number | null>(null);
  const [message, setMessage] = useState('');

  const load = useCallback(() => {
    api.get('/channel-listings', { params: { status, search: search || undefined, per_page: 100 } })
      .then((res) => { setListings(res.data?.data ?? []); setCounts(res.data?.counts ?? {}); })
      .catch(() => setMessage(l('Could not load the list.', 'تعذر تحميل القايمة.')));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [status, search]);

  useEffect(() => { load(); }, [load]);

  const act = async (listing: Listing, action: 'link' | 'create' | 'ignore', body: object = {}) => {
    setBusy(listing.id);
    setMessage('');
    try {
      await api.post(`/channel-listings/${listing.id}/${action}`, body);
      load();
    } catch (err: any) {
      setMessage(err.response?.status === 403
        ? l('Only the owner or an admin can decide this.', 'القرار ده للمالك أو المدير بس.')
        : err.response?.data?.message || l('Could not save.', 'تعذر الحفظ.'));
    } finally {
      setBusy(null);
    }
  };

  const [comparing, setComparing] = useState(false);
  const compareNow = async () => {
    setComparing(true);
    setMessage('');
    try {
      await api.post('/channel-listings/compare');
      setMessage(l('Comparing your stores. New products show here in a minute or two.', 'جاري مقارنة متاجرك. المنتجات الجديدة هتظهر هنا خلال دقيقة أو اتنين.'));
      setTimeout(load, 60_000);
    } catch (err: any) {
      setMessage(err.response?.status === 429
        ? l('Your stores were compared a few minutes ago. Try again in 10 minutes.', 'متاجرك اتقارنت من دقايق. جرّب تاني بعد 10 دقايق.')
        : err.response?.status === 403
          ? l('Only the owner or an admin can do this.', 'ده للمالك أو المدير بس.')
          : l('Could not start the comparison.', 'تعذر بدء المقارنة.'));
    } finally {
      setComparing(false);
    }
  };

  const tabLabel: Record<(typeof tabs)[number], string> = {
    new: l('To decide', 'محتاجة قرار'),
    created: l('Created', 'اتعملت'),
    linked: l('Linked', 'اتربطت'),
    ignored: l('Left out', 'متسابة'),
  };

  return (
    <div className="space-y-6">
      <div>
        <Link href="/products" className="inline-flex items-center gap-1 text-sm text-muted-foreground">
          <ChevronLeft size={16} className="rtl:rotate-180" /> {l('Products', 'المنتجات')}
        </Link>
        <h1 className="mt-2 text-[28px] font-black leading-tight tracking-[-0.025em]">{l('New products from stores', 'منتجات جديدة من المتاجر')}</h1>
        <p className="text-sm text-muted-foreground">
          {l('Products your stores have that Hubby does not. Link each to one you have, or create it: it is added to Hubby and your ERP, which then sets its stock and price.',
            'منتجات موجودة على متاجرك ومش موجودة في Hubby. اربط كل واحد بمنتج عندك، أو اعمله جديد: هيتضاف لـ Hubby وللـ ERP، والـ ERP هو اللي هيحدد مخزونه وسعره بعد كده.')}
        </p>
      </div>

      <div className="flex flex-wrap items-center gap-2">
        {tabs.map((tab) => (
          <button
            key={tab}
            type="button"
            onClick={() => setStatus(tab)}
            className={`h-9 rounded-full border px-4 text-sm font-bold ${status === tab ? 'border-[var(--action)] bg-[var(--action)] text-white' : 'border-border'}`}
          >
            {tabLabel[tab]} ({counts[tab] ?? 0})
          </button>
        ))}
        <button type="button" onClick={compareNow} disabled={comparing}
          className="ms-auto inline-flex h-9 items-center gap-2 rounded-xl border border-border px-3 text-sm font-bold disabled:opacity-50">
          <GitCompareArrows size={15} className={comparing ? 'animate-pulse' : ''} /> {l('Compare now', 'قارن دلوقتي')}
        </button>
        <input
          className="h-9 w-full rounded-xl border border-border bg-background px-3 text-sm sm:w-64"
          placeholder={l('Search name or code', 'دوّر بالاسم أو الكود')}
          value={search}
          onChange={(e) => setSearch(e.target.value)}
        />
      </div>

      {message && <p className="text-sm text-negative">{message}</p>}

      {listings.length === 0 ? (
        <p className="rounded-[20px] bg-muted p-6 text-center text-sm text-muted-foreground">
          {status === 'new' ? l('Nothing to decide. Stores are compared every night, or press Compare now.', 'مفيش حاجة محتاجة قرار. المتاجر بتتقارن كل ليلة، أو اضغط «قارن دلوقتي».') : l('Nothing here.', 'مفيش حاجة هنا.')}
        </p>
      ) : (
        <ul className="divide-y divide-border rounded-[20px] border border-border bg-card">
          {listings.map((listing) => (
            <li key={listing.id} className="flex flex-wrap items-center gap-4 p-4">
              {listing.image_url ? (
                // eslint-disable-next-line @next/next/no-img-element
                <img src={listing.image_url} alt="" className="h-12 w-12 rounded-xl object-cover" />
              ) : (
                <div className="h-12 w-12 rounded-xl bg-muted" />
              )}
              <div className="min-w-0 flex-1">
                <p className="truncate text-sm font-bold">{listing.name}</p>
                <p className="mt-0.5 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                  {listing.store && <PlatformLogo platform={listing.store.platform} size={14} />}
                  <span>{listing.store?.name}</span>
                  <span dir="ltr">{listing.sku ?? listing.external_id}</span>
                  <Money amount={listing.price} />
                  {listing.variant_sku && <span>→ <span dir="ltr">{listing.variant_sku}</span></span>}
                </p>
                {listing.erp_error && (
                  <p className="mt-1 text-xs text-negative">{l('Your ERP did not take it yet: ', 'الـ ERP لسه ما خدهوش: ')}<span dir="ltr">{listing.erp_error}</span></p>
                )}
              </div>

              {listing.status === 'new' && (
                <div className="flex flex-wrap items-center gap-2">
                  <input
                    className="h-10 w-36 rounded-xl border border-border bg-background px-3 text-sm"
                    placeholder={l('Your SKU', 'الكود عندك')}
                    dir="ltr"
                    value={linking[listing.id] ?? ''}
                    onChange={(e) => setLinking({ ...linking, [listing.id]: e.target.value })}
                  />
                  <button type="button" disabled={busy === listing.id || !(linking[listing.id] ?? '').trim()}
                    onClick={() => act(listing, 'link', { sku: linking[listing.id].trim() })}
                    className="inline-flex h-10 items-center gap-2 rounded-xl border border-border px-3 text-sm font-bold disabled:opacity-50">
                    <Link2 size={15} /> {l('Link', 'اربط')}
                  </button>
                  <button type="button" disabled={busy === listing.id}
                    onClick={() => window.confirm(l(`Create “${listing.name}” in Hubby and your ERP?`, `أعمل «${listing.name}» في Hubby والـ ERP؟`)) && act(listing, 'create')}
                    className="inline-flex h-10 items-center gap-2 rounded-xl bg-[var(--action)] px-3 text-sm font-bold text-white disabled:opacity-50">
                    <PackagePlus size={15} /> {l('Create it', 'اعمله جديد')}
                  </button>
                  <button type="button" disabled={busy === listing.id} onClick={() => act(listing, 'ignore')}
                    className="inline-flex h-10 items-center gap-2 rounded-xl px-3 text-sm text-muted-foreground disabled:opacity-50">
                    <EyeOff size={15} /> {l('Leave out', 'سيبه')}
                  </button>
                </div>
              )}
              {listing.status === 'created' && listing.erp_error && (
                <button type="button" disabled={busy === listing.id} onClick={() => act(listing, 'create')}
                  className="inline-flex h-10 items-center gap-2 rounded-xl border border-border px-3 text-sm font-bold disabled:opacity-50">
                  <RotateCcw size={15} /> {l('Send to the ERP again', 'ابعته للـ ERP تاني')}
                </button>
              )}
              {listing.status === 'ignored' && (
                <button type="button" disabled={busy === listing.id} onClick={() => act(listing, 'ignore', { undo: true })}
                  className="inline-flex h-10 items-center gap-2 rounded-xl border border-border px-3 text-sm font-bold disabled:opacity-50">
                  <RotateCcw size={15} /> {l('Decide again', 'رجّعه للقرار')}
                </button>
              )}
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
