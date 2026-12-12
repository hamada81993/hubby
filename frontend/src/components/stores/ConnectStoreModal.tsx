'use client';

import React, { useEffect, useState } from 'react';
import { Info, ArrowRight, ShieldCheck, PlugZap } from 'lucide-react';
import Modal from '@/components/ui/Modal';
import Input from '@/components/ui/Input';
import Button from '@/components/ui/Button';
import api from '@/lib/api';
import { getPlatform, type PlatformId } from '@/lib/platforms';
import { AMAZON_MARKETS, MARKETS, NEEDS_MARKET } from '@/lib/markets';
import { useI18n } from '@/i18n';
import { PlatformLogo } from '@/components/ui/PlatformLogo';

interface ConnectStoreModalProps {
  platformId: PlatformId | null;
  /** Whether one-click connect is switched on for this platform on this server. */
  oauthEnabled?: boolean;
  onClose: () => void;
  onConnected: () => void;
  /** Edit this saved connection instead of making a new one: the form opens filled in. */
  editStoreId?: number | null;
}

/**
 * Self-serve store connection for a tenant. Where the platform allows it the merchant
 * approves Hubby on the platform and comes back connected, with nothing to copy. Otherwise
 * (or as a fallback) they paste credentials they control.
 */
export default function ConnectStoreModal({ platformId, oauthEnabled = false, onClose, onConnected, editStoreId = null }: ConnectStoreModalProps) {
  const platform = platformId ? getPlatform(platformId) : null;
  const { locale } = useI18n();
  const ar = locale === 'ar';
  const l = (en: string, arText: string) => (ar ? arText : en);
  // Arabic for the fields of platforms that have it; the rest keep the platform's own labels.
  const odooAr = ar && platform?.id === 'odoo';
  const editing = editStoreId !== null;
  const showOAuth = !editing && platform?.auth === 'oauth' && oauthEnabled;
  // WooCommerce's approval page lives on the merchant's own store, so its address comes first.
  const oauthNeedsAddress = platform?.id === 'woocommerce' || platform?.id === 'shopify';

  const [name, setName] = useState('');
  const [domain, setDomain] = useState('');
  const [token, setToken] = useState('');
  const [secret, setSecret] = useState('');
  const [market, setMarket] = useState('');
  const [refreshToken, setRefreshToken] = useState('');
  // With one-click connect on offer, the key fields stay folded away until asked for.
  const [useKeys, setUseKeys] = useState(false);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [oauthBusy, setOauthBusy] = useState(false);
  const [error, setError] = useState('');
  // Which secrets the saved connection already has: left blank, they stay as they are.
  const [saved, setSaved] = useState<{ key: boolean; secret: boolean } | null>(null);
  const [testing, setTesting] = useState(false);
  const [testResult, setTestResult] = useState<{ ok: boolean | null; message: string } | null>(null);

  // Reset the form whenever a different platform or connection is opened; an edit starts filled in.
  useEffect(() => {
    setName('');
    setDomain('');
    setToken('');
    setSecret('');
    setMarket('');
    setRefreshToken('');
    setUseKeys(false);
    setError('');
    setSaved(null);
    setTestResult(null);
    if (editStoreId === null) return;
    api.get(`/stores/${editStoreId}/connection`)
      .then((res) => {
        setName(res.data.name ?? '');
        setDomain(res.data.domain ?? '');
        setMarket(res.data.market ?? '');
        setSecret(res.data.login ?? '');
        setSaved({ key: !!res.data.has_key, secret: !!res.data.has_secret });
      })
      .catch(() => setError(l('Could not load this connection.', 'تعذر تحميل بيانات الربط.')));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [platformId, editStoreId]);

  if (!platform || !platformId) return null;

  const startOAuth = async () => {
    setError('');
    if (oauthNeedsAddress && !domain.trim()) {
      setError(l('Type your store address first.', 'اكتب عنوان متجرك أولاً.'));
      return;
    }
    if (NEEDS_MARKET.has(platformId) && !market) {
      setError(l('Choose the country this store sells in first.', 'اختر الدولة التي يبيع فيها المتجر أولاً.'));
      return;
    }
    setOauthBusy(true);
    try {
      const res = await api.get(`/oauth/${platformId}/redirect`, {
        params: { shop: domain.trim() || undefined, name: name.trim() || undefined, market: market || undefined },
      });
      if (res.data?.url) {
        window.location.href = res.data.url;
        return;
      }
      setError(l('Could not start the connection. Connect with keys below.', 'تعذر بدء الربط. اربط بالمفاتيح بالأسفل.'));
    } catch (err: any) {
      setError(err.response?.data?.message || l('Could not start the connection. Connect with keys below.', 'تعذر بدء الربط. اربط بالمفاتيح بالأسفل.'));
      setUseKeys(true);
    } finally {
      setOauthBusy(false);
    }
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    setIsSubmitting(true);
    try {
      if (editing) {
        await api.put(`/stores/${editStoreId}/connection`, payload());
      } else {
        await api.post('/stores/connect', payload());
      }
      onConnected();
      onClose();
    } catch (err: any) {
      // The form keeps everything typed, so only the mistake needs fixing.
      setError(reason(err) || (editing ? l('Could not save the connection.', 'تعذر حفظ بيانات الربط.') : l('Could not connect the store.', 'تعذر ربط المتجر.')));
    } finally {
      setIsSubmitting(false);
    }
  };

  /** What the form sends. Blank secrets are left out, so an edit keeps the saved ones. */
  const payload = () => ({
    name: name.trim(),
    platform: platformId,
    domain: domain.trim(),
    // Amazon needs three secrets, sent by name.
    ...(platformId === 'amazon'
      ? { credentials: { client_id: token.trim() || undefined, client_secret: secret.trim() || undefined, refresh_token: refreshToken.trim() || undefined } }
      : { access_token: token.trim() || undefined, api_secret: platform.secretLabel && secret.trim() ? secret.trim() : undefined }),
    market: NEEDS_MARKET.has(platformId) ? market : undefined,
  });

  const reason = (err: any): string | undefined => {
    const resp = err.response?.data;
    const firstFieldError = (Object.values(resp?.errors ?? {})[0] as string[] | undefined)?.[0];
    return resp?.message || firstFieldError;
  };

  const testConnection = async () => {
    setTesting(true);
    setTestResult(null);
    try {
      const res = await api.post('/stores/test-connection', { ...payload(), store_id: editStoreId ?? undefined });
      setTestResult({ ok: res.data.ok, message: res.data.ok === null
        ? l('This platform is checked when you save: the first sync shows whether it works.', 'هذه المنصة تُفحص عند الحفظ: أول مزامنة تُظهر إن كان الربط يعمل.')
        : res.data.ok ? l('Connected. Hubby can read this store.', 'الربط يعمل. Hubby يستطيع القراءة من هذا المتجر.') : res.data.message });
    } catch (err: any) {
      setTestResult({ ok: false, message: reason(err) || l('Could not test the connection.', 'تعذر فحص الربط.') });
    } finally {
      setTesting(false);
    }
  };

  const keptHint = l('Saved. Leave blank to keep it.', 'محفوظ. اتركه فارغاً للإبقاء عليه.');

  const keysOpen = !showOAuth || useKeys;
  const noonHelpAr = 'في noon partners: Access ← API Users ← Add Service Account. سينزّل noon ملف مفتاح ‎.json‎؛ ارفعه هنا. كود المشروع هو رقم PRJ بجانب اسم شركتك.';
  const odooHelpAr = 'في أودو: اسمك (أعلى اليمين) ← Preferences ← Account Security ← New API Key. استخدم البريد الذي تدخل به أودو. إذا كنت تستضيف أودو بنفسك أضف قاعدة البيانات إلى العنوان: erp.example.com?db=your_database. هَبّي يقرأ المنتجات والأسعار والمخزون فقط ولا يغيّر شيئاً في أودو.';

  const nameField = (
    <Input
      label={l(platform.id === 'odoo' ? 'Name' : 'Store name', 'الاسم')}
      placeholder={platform.id === 'odoo' ? 'Odoo' : l(`My ${platform.name} store`, `متجري على ${platform.name}`)}
      value={name}
      onChange={(e) => setName(e.target.value)}
      required={keysOpen}
    />
  );

  const domainField = (
    <Input
      label={odooAr ? 'عنوان أودو' : ar && platform.id === 'noon' ? 'كود المشروع' : platform.domainLabel}
      placeholder={platform.domainPlaceholder}
      value={domain}
      onChange={(e) => setDomain(e.target.value)}
      required={keysOpen}
    />
  );

  const marketField = NEEDS_MARKET.has(platform.id) && (
    // One account on these platforms can sell in several countries.
    <label className="block">
      <span className="mb-1.5 block text-sm font-medium">{l('Country this store sells in', 'الدولة التي يبيع فيها المتجر')}</span>
      <select
        required
        value={market}
        onChange={(e) => setMarket(e.target.value)}
        className="h-11 w-full rounded-xl border border-border bg-background px-3 text-sm"
      >
        <option value="">{l('Choose a country', 'اختر الدولة')}</option>
        {MARKETS.filter((m) => platform.id !== 'amazon' || AMAZON_MARKETS.has(m.code)).map((m) => (
          <option key={m.code} value={m.code}>{l(m.en, m.ar)}</option>
        ))}
      </select>
    </label>
  );

  return (
    <Modal isOpen={!!platformId} onClose={onClose} title={editing ? l(`Edit ${platform.name} connection`, `تعديل ربط ${platform.name}`) : l(`Connect ${platform.name}`, `ربط ${platform.name}`)} size="lg">
      <div className="space-y-6">
        <div className="flex items-center gap-3">
          <div className="p-3 rounded-2xl bg-background border border-border shadow-inner flex items-center justify-center">
            <PlatformLogo platform={platform.id} size={26} />
          </div>
          <div>
            <p className="font-bold">{platform.name}</p>
            <p className="text-xs text-muted-foreground">{platform.id === 'odoo' ? l('Bring your products, prices and stock from Odoo.', 'اجلب منتجاتك وأسعارك ومخزونك من أودو.') : l(`Connect your ${platform.name} store to start syncing.`, `اربط متجرك على ${platform.name} لبدء المزامنة.`)}</p>
          </div>
        </div>

        {error && (
          <div role="alert" className="rounded-xl border border-destructive/30 bg-destructive/10 p-3 text-sm text-destructive">
            {error}
          </div>
        )}

        <form onSubmit={handleSubmit} className="space-y-4">
          {/* One-click connect: approve on the platform, nothing to copy. */}
          {showOAuth && (
            <div className="space-y-4">
              {platform.oneClick && <p className="text-sm text-muted-foreground">{platform.oneClick[ar ? 1 : 0]}</p>}
              {nameField}
              {oauthNeedsAddress && domainField}
              {marketField}
              <Button type="button" variant="primary" className="w-full group" isLoading={oauthBusy} onClick={startOAuth}>
                {l(`Continue to ${platform.name}`, `المتابعة إلى ${platform.name}`)}
                <ArrowRight size={16} className="ms-2 transition-transform group-hover:translate-x-1 rtl:rotate-180" />
              </Button>
              {!useKeys && (
                <button type="button" className="block w-full text-center text-xs font-bold text-muted-foreground hover:text-foreground" onClick={() => setUseKeys(true)}>
                  {l('Connect with keys instead', 'اربط بالمفاتيح بدلاً من ذلك')}
                </button>
              )}
            </div>
          )}

          {keysOpen && (
            <>
              {showOAuth && (
                <div className="flex items-center gap-3 py-1">
                  <span className="h-px flex-1 bg-border" />
                  <span className="text-[10px] uppercase tracking-widest text-muted-foreground">{l('or with keys', 'أو بالمفاتيح')}</span>
                  <span className="h-px flex-1 bg-border" />
                </div>
              )}

              {/* Where to find the credentials. */}
              <div className="flex items-start gap-2 rounded-xl bg-primary/5 border border-primary/15 p-3 text-xs text-muted-foreground">
                <Info size={15} className="text-primary mt-0.5 shrink-0" />
                {platform.steps ? (
                  <ol className="list-decimal space-y-1 ps-4">
                    {platform.steps.map((step) => <li key={step[0]}>{step[ar ? 1 : 0]}</li>)}
                  </ol>
                ) : (
                  <span>{ar && platform.id === 'noon' ? noonHelpAr : odooAr ? odooHelpAr : platform.help}</span>
                )}
              </div>

              {!showOAuth && nameField}
              {!(showOAuth && oauthNeedsAddress) && domainField}
              {!showOAuth && marketField}

              {platform.id === 'noon' ? (
                // noon's credential is the service-account key file, read here and sent as text.
                <label className="block">
                  <span className="mb-1.5 block text-sm font-medium">{l('Key file (.json)', 'ملف المفتاح (.json)')}</span>
                  <input
                    type="file"
                    accept=".json,application/json"
                    required={!saved?.key}
                    onChange={async (e) => setToken((await e.target.files?.[0]?.text()) ?? '')}
                    className="block w-full rounded-xl border border-border bg-background p-2.5 text-sm file:me-3 file:rounded-lg file:border-0 file:bg-accent file:px-3 file:py-1.5 file:text-sm file:font-bold file:text-foreground"
                  />
                </label>
              ) : (
                <Input
                  label={odooAr ? 'مفتاح API' : platform.tokenLabel}
                  placeholder={saved?.key ? `•••• ${keptHint}` : '••••••••••••••••'}
                  value={token}
                  onChange={(e) => setToken(e.target.value)}
                  required={!saved?.key}
                  autoComplete="off"
                />
              )}

              {platform.secretLabel && (
                <Input
                  label={odooAr ? 'بريد الدخول' : platform.secretLabel}
                  // Odoo's second field is the login email, not a secret.
                  type={platform.id === 'odoo' ? 'email' : undefined}
                  placeholder={platform.id === 'odoo' ? 'you@company.com' : saved?.secret ? `•••• ${keptHint}` : '••••••••••••••••'}
                  value={secret}
                  onChange={(e) => setSecret(e.target.value)}
                  required={!platform.secretOptional && !(saved?.secret && platform.id !== 'odoo')}
                  autoComplete="off"
                />
              )}

              {platform.id === 'amazon' && (
                <Input
                  label="Refresh token"
                  placeholder={saved?.secret ? `Atzr|•••• ${keptHint}` : 'Atzr|••••••••'}
                  value={refreshToken}
                  onChange={(e) => setRefreshToken(e.target.value)}
                  required={!saved?.secret}
                  autoComplete="off"
                />
              )}
            </>
          )}

          {keysOpen && (
            <div className="space-y-2">
              <Button type="button" variant="outline" className="w-full" isLoading={testing} onClick={testConnection}>
                <PlugZap size={16} className="me-2" />
                {l('Test connection', 'جرّب الاتصال')}
              </Button>
              {testResult && (
                <p
                  role="status"
                  className={testResult.ok ? 'rounded-xl bg-positive/15 p-3 text-sm text-positive' : testResult.ok === null ? 'rounded-xl bg-muted p-3 text-sm text-muted-foreground' : 'rounded-xl border border-destructive/30 bg-destructive/10 p-3 text-sm text-destructive'}
                >
                  {testResult.message}
                </p>
              )}
            </div>
          )}

          <div className="flex items-center gap-2 text-[10px] text-muted-foreground">
            <ShieldCheck size={13} className="text-secondary" />
            {l('Credentials are stored encrypted and used only to sync your store.', 'تُحفظ بيانات الربط مشفرة وتُستخدم للمزامنة فقط.')}
          </div>

          <div className="flex gap-3 pt-2">
            <Button type="button" variant="outline" className="flex-1" onClick={onClose}>
              {l('Cancel', 'إلغاء')}
            </Button>
            {keysOpen && (
              <Button type="submit" variant="primary" className="flex-1" isLoading={isSubmitting}>
                {editing ? l('Save', 'حفظ') : l(platform.id === 'odoo' ? 'Connect Odoo' : 'Connect store', platform.id === 'odoo' ? 'اربط أودو' : 'اربط المتجر')}
              </Button>
            )}
          </div>
        </form>
      </div>
    </Modal>
  );
}
