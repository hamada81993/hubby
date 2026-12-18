'use client';

import React, { useEffect, useState } from 'react';
import Modal from '@/components/ui/Modal';
import Button from '@/components/ui/Button';
import { PlatformLogo } from '@/components/ui/PlatformLogo';
import { useToast } from '@/components/ui/Toast';
import api from '@/lib/api';
import { useI18n } from '@/i18n';

interface Counts { variants: number; matched: number; unmatched: number; store: string }

/**
 * Choose products to send to one sales channel, or stop sending them. Before anything
 * changes it says how many products are involved and how many the channel already knows,
 * and the merchant confirms.
 */
export default function ChannelPushModal({ action, productIds, channels, onClose }: {
  action: 'add' | 'remove';
  productIds: number[];
  channels: { id: number; name: string; platform: string }[];
  onClose: () => void;
}) {
  const { locale } = useI18n();
  const l = (en: string, ar: string) => (locale === 'ar' ? ar : en);
  const { toast } = useToast();
  const [storeId, setStoreId] = useState<number | null>(channels.length === 1 ? channels[0].id : null);
  const [preview, setPreview] = useState<Counts | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const message = (err: any) => err.response?.status === 403
    ? l('Only the owner or an admin can change this.', 'هذا الإعداد للمالك أو المدير فقط.')
    : err.response?.data?.message || l('Something went wrong.', 'حدث خطأ.');

  useEffect(() => {
    setPreview(null);
    setError('');
    if (!storeId) return;
    api.post(`/stores/${storeId}/push-items`, { action, preview: true, product_ids: productIds })
      .then((res) => setPreview(res.data))
      .catch((err) => setError(message(err)));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [storeId]);

  const confirm = async () => {
    if (!storeId) return;
    setBusy(true);
    setError('');
    try {
      const res = await api.post(`/stores/${storeId}/push-items`, { action, product_ids: productIds });
      const total = res.data.push?.variants ?? 0;
      toast(action === 'add'
        ? l(`Sending stock to ${res.data.store}. ${total} products are now sent there.`, `جارٍ إرسال المخزون إلى ${res.data.store}. يُرسل إليه الآن ${total} منتج.`)
        : l(`Stopped. ${total} products are still sent to ${res.data.store}.`, `تم الإيقاف. لا يزال يُرسل ${total} منتج إلى ${res.data.store}.`), 'success');
      onClose();
    } catch (err: any) {
      setError(message(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal
      isOpen
      onClose={onClose}
      title={action === 'add' ? l('Send to a channel', 'إرسال إلى قناة') : l('Stop sending to a channel', 'إيقاف الإرسال لقناة')}
    >
      <div className="space-y-5">
        <div className="grid grid-cols-1 gap-2">
          {channels.map((c) => (
            <label key={c.id} className="flex cursor-pointer items-center gap-3 rounded-xl border border-border p-3 text-sm">
              <input type="radio" name="channel" className="h-4 w-4 accent-[var(--action)]" checked={storeId === c.id} onChange={() => setStoreId(c.id)} />
              <PlatformLogo platform={c.platform} size={18} />
              <span className="font-bold">{c.name}</span>
            </label>
          ))}
        </div>

        {error && <div className="rounded-xl border border-destructive/30 bg-destructive/10 p-3 text-sm text-destructive">{error}</div>}

        {preview && (
          <div className="space-y-2 rounded-xl bg-muted p-4 text-sm">
            <p className="font-bold">
              {action === 'add'
                ? l(`Hubby will send the stock of ${preview.variants} products to ${preview.store}.`, `سيرسل Hubby مخزون ${preview.variants} منتج إلى ${preview.store}.`)
                : l(`Hubby will stop sending ${preview.variants} products to ${preview.store}.`, `سيتوقف Hubby عن إرسال ${preview.variants} منتج إلى ${preview.store}.`)}
            </p>
            {action === 'add' && (
              <p className="text-xs text-muted-foreground tabular-nums">
                {l(`${preview.matched} already matched on ${preview.store}.`, `${preview.matched} مطابق بالفعل على ${preview.store}.`)}
                {preview.unmatched > 0 && (
                  <span className="text-warning">
                    {' '}{l(
                      `${preview.unmatched} not matched: they are sent under your SKU, so ${preview.store} must use the same code (its barcode), or link them on Product codes first.`,
                      `${preview.unmatched} غير مطابق: يُرسل برمز SKU الخاص بك، فيجب أن يكون هو نفس الرمز (الباركود) على ${preview.store}، أو اربطه من رموز المنتجات أولاً.`,
                    )}
                  </span>
                )}
              </p>
            )}
          </div>
        )}

        <div className="flex gap-3">
          <Button type="button" variant="outline" className="flex-1" onClick={onClose}>{l('Cancel', 'إلغاء')}</Button>
          <Button type="button" variant={action === 'add' ? 'primary' : 'destructive'} className="flex-1" disabled={!preview} isLoading={busy} onClick={confirm}>
            {action === 'add' ? l('Confirm and send', 'تأكيد وإرسال') : l('Stop sending', 'إيقاف الإرسال')}
          </Button>
        </div>
      </div>
    </Modal>
  );
}
