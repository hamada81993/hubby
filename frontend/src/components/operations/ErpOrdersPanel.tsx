"use client";

import { useEffect, useState } from "react";
import { AlertTriangle, RotateCw } from "lucide-react";
import api from "@/lib/api";
import { useI18n } from "@/i18n";

interface ErpOrder {
  id: number;
  store: { id: number; name: string; platform: string } | null;
  external_id: string;
  placed_at: string | null;
  erp_status: "pending" | "writing" | "failed";
  attempts: number;
  kind: string | null;
  reason: string | null;
  detail: string | null;
}

const kindLabel: Record<string, [string, string]> = {
  product: ["Product not linked", "منتج مش مربوط"],
  permission: ["Permission", "صلاحية"],
  tax: ["Tax", "ضريبة"],
  warehouse: ["Warehouse", "مخزن"],
  connection: ["Connection", "اتصال"],
  other: ["Refused", "مرفوض"],
};

/**
 * Channel orders that have not reached the ERP yet. Their stock stays held until they do;
 * after fixing the cause the merchant sends them again from here.
 */
export default function ErpOrdersPanel({ org }: { org: number | string | null }) {
  const { locale } = useI18n();
  const l = (en: string, ar: string) => (locale === "ar" ? ar : en);
  const [orders, setOrders] = useState<ErpOrder[]>([]);
  const [busy, setBusy] = useState<number | null>(null);
  const [message, setMessage] = useState("");

  const load = (signal?: AbortSignal) =>
    api.get<ErpOrder[]>("/operations/erp-orders", { signal }).then((res) => setOrders(Array.isArray(res?.data) ? res.data : [])).catch(() => {});

  useEffect(() => {
    if (!org) return;
    const controller = new AbortController();
    load(controller.signal);
    const timer = setInterval(() => load(controller.signal), 60_000);
    return () => { controller.abort(); clearInterval(timer); };
  }, [org]);

  const resend = async (id: number) => {
    setBusy(id);
    setMessage("");
    try {
      await api.post(`/operations/erp-orders/${id}/resend`);
      setMessage(l("Sent again. The list updates in a minute.", "اتبعت تاني. القايمة هتتحدث خلال دقيقة."));
      setTimeout(() => load(), 5_000);
    } catch (err: any) {
      setMessage(err.response?.status === 403
        ? l("Only the owner or an admin can resend.", "إعادة الإرسال للمالك أو المدير فقط.")
        : l("Could not resend.", "تعذرت إعادة الإرسال."));
    } finally {
      setBusy(null);
    }
  };

  // Quiet while everything goes through: orders still being written are not news.
  const stuck = orders.filter((o) => o.erp_status === "failed");
  if (stuck.length === 0) return null;

  return (
    <section id="hub-erp-orders" className="scroll-mt-24 rounded-[28px] border border-negative/40 bg-card p-5 md:p-7">
      <div className="mb-1 flex items-center gap-2">
        <AlertTriangle size={19} className="text-negative" />
        <h2 className="text-lg font-semibold">
          {l(`Orders not in the ERP yet (${stuck.length})`, `أوردرات ما وصلتش للـ ERP (${stuck.length})`)}
        </h2>
      </div>
      <p className="mb-4 text-sm text-muted-foreground">
        {l("Hubby keeps trying, and their stock stays held so nothing is sold twice. Fix the reason, then resend.",
          "Hubby بيفضل يحاول، والكمية بتفضل محجوزة علشان ما يتباعش حاجة مرتين. صلّح السبب وبعدين ابعت تاني.")}
      </p>
      {message && <p className="mb-3 text-sm text-muted-foreground">{message}</p>}
      <ul className="divide-y divide-border">
        {stuck.map((o) => (
          <li key={o.id} className="flex flex-wrap items-start gap-3 py-3">
            <div className="min-w-0 flex-1">
              <p className="text-sm font-bold">
                {o.store?.name ?? "—"} · {o.external_id}
                {o.kind && (
                  <span className="ms-2 whitespace-nowrap rounded-full bg-negative/10 px-2 py-0.5 text-xs font-medium text-negative">
                    {l(...(kindLabel[o.kind] ?? kindLabel.other))}
                  </span>
                )}
              </p>
              <p className="mt-1 text-sm">{o.reason}</p>
              {o.detail && <p className="mt-1 break-words text-xs text-muted-foreground" dir="ltr">{o.detail}</p>}
              <p className="mt-1 text-xs text-muted-foreground">{l(`Tried ${o.attempts} times`, `اتجرّب ${o.attempts} مرة`)}</p>
            </div>
            <button
              type="button"
              onClick={() => resend(o.id)}
              disabled={busy === o.id}
              className="inline-flex h-10 items-center gap-2 rounded-xl border border-border px-4 text-sm font-bold disabled:opacity-50"
            >
              <RotateCw size={15} className={busy === o.id ? "animate-spin" : ""} />
              {l("Fixed it, resend", "صلّحته، ابعت تاني")}
            </button>
          </li>
        ))}
      </ul>
    </section>
  );
}
