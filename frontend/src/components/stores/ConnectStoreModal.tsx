'use client';

import React, { useEffect, useState } from 'react';
import { Info, ArrowRight, ShieldCheck } from 'lucide-react';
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
}

/**
 * Self-serve store connection for a tenant. Where the platform allows it the merchant
 * approves Hubby on the platform and comes back connected, with nothing to copy. Otherwise
 * (or as a fallback) they paste credentials they control.
 */
export default function ConnectStoreModal({ platformId, oauthEnabled = false, onClose, onConnected }: ConnectStoreModalProps) {
  const platform = platformId ? getPlatform(platformId) : null;
  const { locale } = useI18n();
  const ar = locale === 'ar';
  const l = (en: string, arText: string) => (ar ? arText : en);
  // Arabic for the fields of platforms that have it; the rest keep the platform's own labels.
  const odooAr = ar && platform?.id === 'odoo';
  const showOAuth = platform?.auth === 'oauth' && oauthEnabled;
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

  // Reset the form whenever a different platform is opened.
  useEffect(() => {
    setName('');
    setDomain('');
    setToken('');
    setSecret('');
    setMarket('');
    setRefreshToken('');
    setUseKeys(false);
    setError('');
  }, [platformId]);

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
      await api.post('/stores/connect', {
        name: name.trim(),
        platform: platformId,
        domain: domain.trim(),
        // Amazon needs three secrets, sent by name.
        ...(platformId === 'amazon'
          ? { credentials: { client_id: token.trim(), client_secret: secret.trim(), refresh_token: refreshToken.trim() } }
          : { access_token: token.trim(), api_secret: platform.secretLabel && secret.trim() ? secret.trim() : undefined }),
        market: NEEDS_MARKET.has(platformId) ? market : undefined,
      });
      onConnected();
      onClose();
    } catch (err: any) {
      const resp = err.response?.data;
      const firstFieldError = (Object.values(resp?.errors ?? {})[0] as string[] | undefined)?.[0];
      setError(resp?.message || firstFieldError || l('Could not connect the store.', 'تعذر ربط المتجر.'));
    } finally {
      setIsSubmitting(false);
    }
  };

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
    <Modal isOpen={!!platformId} onClose={onClose} title={l(`Connect ${platform.name}`, `ربط ${platform.name}`)} size="lg">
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
          <div className="rounded-xl border border-destructive/30 bg-destructive/10 p-3 text-sm text-destructive">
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
                    required
                    onChange={async (e) => setToken((await e.target.files?.[0]?.text()) ?? '')}
                    className="block w-full rounded-xl border border-border bg-background p-2.5 text-sm file:me-3 file:rounded-lg file:border-0 file:bg-accent file:px-3 file:py-1.5 file:text-sm file:font-bold file:text-foreground"
                  />
                </label>
              ) : (
                <Input
                  label={odooAr ? 'مفتاح API' : platform.tokenLabel}
                  placeholder="••••••••••••••••"
                  value={token}
                  onChange={(e) => setToken(e.target.value)}
                  required
                />
              )}

              {platform.secretLabel && (
                <Input
                  label={odooAr ? 'بريد الدخول' : platform.secretLabel}
                  // Odoo's second field is the login email, not a secret.
                  type={platform.id === 'odoo' ? 'email' : undefined}
                  placeholder={platform.id === 'odoo' ? 'you@company.com' : '••••••••••••••••'}
                  value={secret}
                  onChange={(e) => setSecret(e.target.value)}
                  required={!platform.secretOptional}
                />
              )}

              {platform.id === 'amazon' && (
                <Input
                  label="Refresh token"
                  placeholder="Atzr|••••••••"
                  value={refreshToken}
                  onChange={(e) => setRefreshToken(e.target.value)}
                  required
                />
              )}
            </>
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
                {l(platform.id === 'odoo' ? 'Connect Odoo' : 'Connect store', platform.id === 'odoo' ? 'اربط أودو' : 'اربط المتجر')}
              </Button>
            )}
          </div>
        </form>
      </div>
    </Modal>
  );
}
