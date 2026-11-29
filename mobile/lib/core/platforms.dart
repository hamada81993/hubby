import 'package:flutter/material.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'theme/app_palette.dart';

/// How a merchant connects each platform, mirrored from the web app.
class PlatformMeta {
  const PlatformMeta({
    required this.id,
    required this.name,
    required this.icon,
    required this.color,
    required this.auth,
    required this.domainLabel,
    required this.domainHint,
    required this.tokenLabel,
    this.secretLabel,
    required this.help,
  });

  final String id;
  final String name;
  final IconData icon;
  final Color color;
  final String auth; // 'oauth' | 'manual'
  final String domainLabel;
  final String domainHint;
  final String tokenLabel;
  final String? secretLabel;
  final String help;
}

const List<PlatformMeta> kPlatforms = [
  PlatformMeta(
    id: 'shopify', name: 'Shopify', icon: LucideIcons.shoppingBag,
    color: Color(0xFF22C55E), auth: 'oauth',
    domainLabel: 'Store domain', domainHint: 'your-store.myshopify.com',
    tokenLabel: 'Admin API access token (shpat_…)',
    help: 'Paste the Admin API access token of your store\'s custom app. Apps made in Shopify\'s Dev Dashboard connect from the web, with their Client ID and secret.',
  ),
  PlatformMeta(
    id: 'salla', name: 'Salla', icon: LucideIcons.globe,
    color: Color(0xFF00C7B1), auth: 'oauth',
    domainLabel: 'Store URL', domainHint: 'your-store.salla.sa',
    tokenLabel: 'Access token', help: 'Salla Partners portal → your app → Tokens.',
  ),
  PlatformMeta(
    id: 'amazon', name: 'Amazon', icon: LucideIcons.package,
    color: Color(0xFFF59E0B), auth: 'manual',
    domainLabel: 'Seller ID', domainHint: 'A1B2C3D4E5',
    tokenLabel: 'SP-API refresh token',
    help: 'Amazon needs the country, your app\'s two keys and its refresh token. Connect it from the web.',
  ),
  PlatformMeta(
    id: 'noon', name: 'Noon', icon: LucideIcons.sun,
    color: Color(0xFFEAB308), auth: 'manual',
    domainLabel: 'Project code', domainHint: 'PRJ200075',
    tokenLabel: 'Key file contents',
    help: 'In noon partners: Access → API Users → Add Service Account. noon downloads a .json key file. Open it, copy all of its text and paste it here (or connect from the web, where the file can be uploaded). The project code is the PRJ number beside your company name.',
  ),
  PlatformMeta(
    id: 'woocommerce', name: 'WooCommerce', icon: LucideIcons.zap,
    color: Color(0xFF9333EA), auth: 'manual',
    domainLabel: 'Store URL', domainHint: 'https://yourstore.com',
    tokenLabel: 'Consumer key', secretLabel: 'Consumer secret',
    help: 'WooCommerce → Settings → Advanced → REST API → Add key.',
  ),
  PlatformMeta(
    id: 'zid', name: 'Zid', icon: LucideIcons.store,
    color: Color(0xFFF97316), auth: 'manual',
    domainLabel: 'Store ID', domainHint: '123456',
    tokenLabel: 'Authorization token', secretLabel: 'Manager token (access_token)',
    help: 'Zid gives two tokens when your app is authorised on the store: "authorization" and "access_token". Paste the first as the authorization token and the second as the manager token.',
  ),
  PlatformMeta(
    id: 'trendyol', name: 'Trendyol', icon: LucideIcons.tag,
    color: Color(0xFFF27A1A), auth: 'manual',
    domainLabel: 'Supplier ID', domainHint: '1234567',
    tokenLabel: 'API Key', secretLabel: 'API Secret',
    help: 'Trendyol Seller Center → Account Info → Integration Information.',
  ),
  // Not a sales channel: Odoo is connected as the source of products, prices and stock.
  PlatformMeta(
    id: 'odoo', name: 'Odoo', icon: LucideIcons.boxes,
    color: Color(0xFFA24689), auth: 'manual',
    domainLabel: 'Odoo address', domainHint: 'your-company.odoo.com',
    tokenLabel: 'API key', secretLabel: 'Login email',
    help: 'Odoo → Preferences → Account Security → New API Key. Hubby only reads products, prices and stock.',
  ),
];

/// Platform ids that ship a real brand logo under assets/platforms/{id}.svg.
/// Anything else falls back to the Lucide icon in [PlatformMeta.icon].
const Set<String> kPlatformLogoIds = {
  'shopify', 'salla', 'amazon', 'noon', 'woocommerce', 'zid', 'trendyol',
};

final Map<String, PlatformMeta> _byId = {for (final p in kPlatforms) p.id: p};

PlatformMeta platformFor(String? id) =>
    _byId[id] ??
    PlatformMeta(
      id: 'other', name: 'Other', icon: LucideIcons.store,
      color: AppPalette.mutedForeground, auth: 'manual',
      domainLabel: 'Store URL', domainHint: 'your-store.example.com',
      tokenLabel: 'Access token', help: 'Use your store API credentials.',
    );
