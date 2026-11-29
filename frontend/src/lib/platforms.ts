import { ShoppingBag, Globe, Zap, Store, Package, Sun, Tag, Boxes, type LucideIcon } from 'lucide-react';

/**
 * Single source of truth for the e-commerce platforms Hubby connects to.
 * Add a platform here and it appears everywhere (onboarding, stores, badges).
 */
export type PlatformId =
  | 'shopify'
  | 'salla'
  | 'woocommerce'
  | 'zid'
  | 'amazon'
  | 'noon'
  | 'trendyol'
  | 'odoo';

export interface PlatformMeta {
  id: PlatformId;
  name: string;
  icon: LucideIcon;
  /** Tailwind text-color class for the brand mark. */
  color: string;
  /**
   * How a merchant connects this store from the dashboard.
   * - `oauth`: redirect to the provider to authorise (also supports a token fallback).
   * - `manual`: the merchant pastes their own API credentials.
   */
  auth: 'oauth' | 'manual';
  /** Label + placeholder for the store-identifier field (domain / URL / seller id). */
  domainLabel: string;
  domainPlaceholder: string;
  /** Label for the primary credential field. */
  tokenLabel: string;
  /** Optional second credential (e.g. WooCommerce consumer secret). */
  secretLabel?: string;
  /** The second credential may be left empty (it is only needed for one way of connecting). */
  secretOptional?: boolean;
  /** One-line hint on where the merchant finds these credentials. */
  help: string;
  /** Numbered steps to get the credentials, [English, Arabic] each. Shown in place of `help`. */
  steps?: [string, string][];
  /** With one-click connect, what the merchant is told happens, [English, Arabic]. */
  oneClick?: [string, string];
}

export const PLATFORMS: PlatformMeta[] = [
  {
    id: 'shopify',
    name: 'Shopify',
    icon: ShoppingBag,
    color: 'text-green-500',
    auth: 'oauth',
    domainLabel: 'Store domain',
    domainPlaceholder: 'your-store.myshopify.com',
    tokenLabel: 'Admin API access token, or app Client ID',
    secretLabel: 'App client secret (only with a Client ID)',
    secretOptional: true,
    help: 'If your store already has a custom app (Settings → Apps and sales channels → Develop apps), paste its Admin API access token (shpat_…) and leave the secret empty. Shopify no longer makes new apps there: create one in the Dev Dashboard (dev.shopify.com), give it read and write access to orders, products and inventory plus read locations, install it on your store, then paste its Client ID and client secret here.',
  },
  {
    id: 'salla',
    name: 'Salla',
    icon: Globe,
    color: 'text-primary',
    auth: 'oauth',
    domainLabel: 'Store URL',
    domainPlaceholder: 'your-store.salla.sa',
    tokenLabel: 'Access token',
    help: 'Salla Partners portal → your app → Tokens.',
    oneClick: ['You will sign in to Salla and approve Hubby. Nothing to copy.', 'ستسجل دخولك في سلة وتوافق على هَبّي. لا شيء تنسخه.'],
  },
  {
    id: 'amazon',
    name: 'Amazon',
    icon: Package,
    color: 'text-amber-500',
    auth: 'manual',
    domainLabel: 'Seller ID',
    domainPlaceholder: 'A1B2C3D4E5',
    tokenLabel: 'App client ID',
    secretLabel: 'App client secret',
    help: 'Seller ID: Seller Central → Settings → Account Info → Merchant Token. The app keys and the refresh token come from your own private app: Apps & Services → Develop Apps → your app → LWA credentials, then Authorize to get the refresh token.',
  },
  {
    id: 'noon',
    name: 'Noon',
    icon: Sun,
    color: 'text-yellow-500',
    auth: 'manual',
    domainLabel: 'Project code',
    domainPlaceholder: 'PRJ200075',
    tokenLabel: 'Key file',
    help: 'In noon partners: Access → API Users → Add Service Account. noon downloads a .json key file; upload it here. The project code is the PRJ number beside your company name.',
    steps: [
      ['Sign in to noon partners and open Access (access.noon.partners).', 'ادخل noon partners وافتح Access (access.noon.partners).'],
      ['Go to API Users → Add Service Account. Give it a name and a role that can manage stock, prices and orders.', 'اذهب إلى API Users ← Add Service Account. اكتب اسماً واختر صلاحية تدير المخزون والأسعار والطلبات.'],
      ['noon downloads a .json key file. Keep it safe: it is the key to your account.', 'سينزّل noon ملف مفتاح ‎.json‎. احتفظ به: هو مفتاح حسابك.'],
      ['Your project code is the PRJ number beside your company name at the top.', 'كود المشروع هو رقم PRJ بجانب اسم شركتك في الأعلى.'],
      ['Choose your country, type the project code and upload the file here.', 'اختر دولتك واكتب كود المشروع وارفع الملف هنا.'],
    ],
  },
  {
    id: 'woocommerce',
    name: 'WooCommerce',
    icon: Zap,
    color: 'text-purple-600',
    auth: 'oauth',
    domainLabel: 'Store URL',
    domainPlaceholder: 'yourstore.com',
    tokenLabel: 'Consumer key',
    secretLabel: 'Consumer secret',
    help: 'WooCommerce → Settings → Advanced → REST API → Add key (Read/Write).',
    oneClick: ['Type your store address. Your own WordPress admin will ask you to approve Hubby, then bring you back.', 'اكتب عنوان متجرك. ستطلب منك لوحة ووردبريس الموافقة على هَبّي ثم تعيدك إلى هنا.'],
  },
  {
    id: 'zid',
    name: 'Zid',
    icon: Store,
    color: 'text-orange-500',
    auth: 'oauth',
    domainLabel: 'Store ID',
    domainPlaceholder: '123456',
    tokenLabel: 'Authorization token',
    secretLabel: 'Manager token (access_token)',
    help: 'Zid gives two tokens together when your app is authorised on the store: "authorization" and "access_token". Paste the first as the authorization token and the second as the manager token. The store ID is the number of your store in Zid.',
    oneClick: ['You will sign in to Zid and approve Hubby. Nothing to copy.', 'ستسجل دخولك في زد وتوافق على هَبّي. لا شيء تنسخه.'],
  },
  {
    id: 'trendyol',
    name: 'Trendyol',
    icon: Tag,
    color: 'text-[#F27A1A]',
    auth: 'manual',
    domainLabel: 'Supplier ID',
    domainPlaceholder: '1234567',
    tokenLabel: 'API Key',
    secretLabel: 'API Secret',
    help: 'Trendyol Seller Center → Account Info → Integration Information (API Key & Secret).',
    steps: [
      ['Sign in to the Trendyol seller panel.', 'ادخل لوحة البائع في ترينديول.'],
      ['Open your account name (top corner) → Account Information → Integration Information.', 'افتح اسم حسابك (في الأعلى) ← معلومات الحساب ← معلومات التكامل.'],
      ['Copy the three values on that page: Seller ID, API Key and API Secret.', 'انسخ القيم الثلاث من تلك الصفحة: رقم البائع و API Key و API Secret.'],
      ['Choose your country below and paste them here.', 'اختر دولتك بالأسفل والصقها هنا.'],
    ],
  },
  {
    // Not a sales channel: Odoo is connected as the source of products, prices and stock.
    id: 'odoo',
    name: 'Odoo',
    icon: Boxes,
    color: 'text-[#A24689]',
    auth: 'manual',
    domainLabel: 'Odoo address',
    domainPlaceholder: 'your-company.odoo.com',
    tokenLabel: 'API key',
    secretLabel: 'Login email',
    help: 'In Odoo: your name (top right) → Preferences → Account Security → New API Key. Use the email you sign in to Odoo with. If you host Odoo yourself, add the database to the address: erp.example.com?db=your_database. Hubby only reads products, prices and stock; it never changes anything in Odoo.',
  },
];

/** Lookup by id, with a sensible fallback for unknown platforms. */
export const platformMap: Record<string, PlatformMeta> = PLATFORMS.reduce(
  (acc, p) => ({ ...acc, [p.id]: p }),
  {} as Record<string, PlatformMeta>,
);

export const FALLBACK_PLATFORM: PlatformMeta = {
  id: 'shopify',
  name: 'Other',
  icon: Store,
  color: 'text-muted-foreground',
  auth: 'manual',
  domainLabel: 'Store URL',
  domainPlaceholder: 'your-store.example.com',
  tokenLabel: 'Access token',
  help: 'Use the API credentials from your store’s developer settings.',
};

export const getPlatform = (id: string): PlatformMeta => platformMap[id] ?? FALLBACK_PLATFORM;

/** Platform ids that ship a real brand logo at /platforms/{id}.svg. */
export const PLATFORM_LOGO_IDS = new Set<string>([
  'shopify', 'salla', 'amazon', 'noon', 'woocommerce', 'zid', 'trendyol',
]);

/** Systems connected beside the stores (a product source, not a place orders come from). */
export const INTEGRATION_IDS = new Set<string>(['odoo']);

/** The platforms a merchant sells on: everything except integrations. */
export const SALES_CHANNELS: PlatformMeta[] = PLATFORMS.filter((p) => !INTEGRATION_IDS.has(p.id));
