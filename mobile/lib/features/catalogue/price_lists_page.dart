import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import '../../core/network/api_client.dart';
import '../../core/theme/app_palette.dart';
import '../../shared/widgets/app_widgets.dart';

/// Price lists. A store set to sell from a list uses its prices; a store with none sells at
/// the product's own price. Lists that come from Odoo are read-only here.
class PriceListsPage extends StatefulWidget {
  const PriceListsPage({super.key});
  @override
  State<PriceListsPage> createState() => _PriceListsPageState();
}

class _PriceListsPageState extends State<PriceListsPage> {
  List<dynamic> _lists = [];
  bool _loading = true;
  String? _error;

  bool get _ar => Localizations.localeOf(context).languageCode == 'ar';
  String _l(String en, String ar) => _ar ? ar : en;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final r = await context.read<ApiClient>().dio.get('/price-lists');
      if (mounted)
        setState(() {
          _lists = r.data as List;
          _loading = false;
          _error = null;
        });
    } catch (e) {
      if (mounted)
        setState(() {
          _loading = false;
          _error = ApiClient.messageFrom(e);
        });
    }
  }

  Future<void> _create() async {
    final name = TextEditingController();
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(_l('New price list', 'قائمة أسعار جديدة')),
        content: TextField(
          controller: name,
          autofocus: true,
          decoration: InputDecoration(labelText: _l('Name', 'الاسم')),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text(_l('Cancel', 'إلغاء'))),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text(_l('Create', 'إنشاء'))),
        ],
      ),
    );
    if (ok != true || name.text.trim().isEmpty || !mounted) return;
    try {
      await context.read<ApiClient>().dio.post('/price-lists', data: {'name': name.text.trim()});
      _load();
    } catch (e) {
      if (mounted) showToast(context, ApiClient.messageFrom(e), ToastKind.error);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(_l('Price lists', 'قوائم الأسعار'))),
      floatingActionButton: FloatingActionButton(onPressed: _create, tooltip: _l('New price list', 'قائمة أسعار جديدة'), child: const Icon(LucideIcons.plus)),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            Text(
              _l(
                'One price, or a price for every store. Make a list, then choose it for a store under Stores → Set up. Price lists in Odoo arrive here on their own.',
                'سعر واحد، أو سعر لكل متجر. أنشئ قائمة ثم اخترها للمتجر من المتاجر ← إعداد. قوائم الأسعار في أودو تصل هنا تلقائياً.',
              ),
              style: TextStyle(color: AppPalette.mutedForeground, fontSize: 13),
            ),
            const SizedBox(height: 12),
            if (_error != null) Text(_error!, style: TextStyle(color: AppPalette.destructive)),
            if (_loading)
              const Padding(
                padding: EdgeInsets.all(32),
                child: Center(child: CircularProgressIndicator()),
              ),
            if (!_loading && _error == null && _lists.isEmpty)
              Padding(
                padding: const EdgeInsets.all(24),
                child: Center(
                  child: Text(
                    _l('No price lists yet. Every store sells at the product’s own price.', 'لا توجد قوائم بعد. كل متجر يبيع بسعر المنتج نفسه.'),
                    textAlign: TextAlign.center,
                    style: TextStyle(color: AppPalette.mutedForeground),
                  ),
                ),
              ),
            for (final list in _lists) ...[
              AppCard(
                onTap: () async {
                  await Navigator.of(context).push(MaterialPageRoute(builder: (_) => _PriceListPage(list: list)));
                  _load();
                },
                child: Row(
                  children: [
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text('${list['name']}', style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 16)),
                          const SizedBox(height: 2),
                          Text(
                            [
                              _l('${list['items_count']} prices', '${list['items_count']} سعر'),
                              if (list['currency'] != null) '${list['currency']}',
                              ...((list['stores'] as List?) ?? []).map((s) => '$s'),
                            ].join(' · '),
                            style: TextStyle(color: AppPalette.mutedForeground, fontSize: 12.5),
                          ),
                        ],
                      ),
                    ),
                    if (list['from_odoo'] == true)
                      Container(
                        padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                        decoration: BoxDecoration(color: AppPalette.surfaceAlt, borderRadius: BorderRadius.circular(999)),
                        child: Text(
                          'Odoo',
                          style: TextStyle(color: AppPalette.mutedForeground, fontSize: 11, fontWeight: FontWeight.w700),
                        ),
                      ),
                    const SizedBox(width: 6),
                    Icon(LucideIcons.chevronRight, size: 18, color: AppPalette.mutedForeground),
                  ],
                ),
              ),
              const SizedBox(height: 10),
            ],
            const SizedBox(height: 72),
          ],
        ),
      ),
    );
  }
}

/// The prices of one list: each product's own price beside the price this list gives it.
class _PriceListPage extends StatefulWidget {
  const _PriceListPage({required this.list});
  final dynamic list;
  @override
  State<_PriceListPage> createState() => _PriceListPageState();
}

class _PriceListPageState extends State<_PriceListPage> {
  final _search = TextEditingController();
  Timer? _debounce;
  List<dynamic> _items = [];
  int _page = 1;
  int _lastPage = 1;
  bool _loading = true;

  bool get _ar => Localizations.localeOf(context).languageCode == 'ar';
  String _l(String en, String ar) => _ar ? ar : en;
  bool get _fromOdoo => widget.list['from_odoo'] == true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _search.dispose();
    super.dispose();
  }

  Future<void> _load({bool more = false}) async {
    try {
      final r = await context.read<ApiClient>().dio.get(
        '/price-lists/${widget.list['id']}/items',
        queryParameters: {'search': _search.text.trim(), 'page': more ? _page + 1 : 1},
      );
      if (!mounted) return;
      setState(() {
        _items = more ? [..._items, ...(r.data['data'] as List)] : (r.data['data'] as List);
        _page = (r.data['page'] as num).toInt();
        _lastPage = (r.data['last_page'] as num).toInt();
        _loading = false;
      });
    } catch (e) {
      if (mounted) {
        setState(() => _loading = false);
        showToast(context, ApiClient.messageFrom(e), ToastKind.error);
      }
    }
  }

  Future<void> _edit(dynamic item) async {
    final field = TextEditingController(text: item['price'] == null ? '' : '${item['price']}');
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text('${item['name'] ?? item['sku']}'),
        content: TextField(
          controller: field,
          autofocus: true,
          keyboardType: const TextInputType.numberWithOptions(decimal: true),
          decoration: InputDecoration(
            labelText: _l('Price in this list', 'السعر في هذه القائمة'),
            hintText: '${item['base_price']}',
            helperText: _l('Empty: the product’s own price.', 'فارغ: سعر المنتج نفسه.'),
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text(_l('Cancel', 'إلغاء'))),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text(_l('Save', 'حفظ'))),
        ],
      ),
    );
    if (ok != true || !mounted) return;
    final text = field.text.trim();
    final price = text.isEmpty ? null : double.tryParse(text);
    if (text.isNotEmpty && (price == null || price < 0)) {
      showToast(context, _l('Type a price as a number.', 'اكتب السعر كرقم.'), ToastKind.error);
      return;
    }
    try {
      await context.read<ApiClient>().dio.put('/price-lists/${widget.list['id']}/items', data: {'variant_id': item['id'], 'price': price});
      if (mounted) setState(() => item['price'] = price);
    } catch (e) {
      if (mounted) showToast(context, ApiClient.messageFrom(e), ToastKind.error);
    }
  }

  Future<void> _delete() async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(_l('Delete this list?', 'حذف هذه القائمة؟')),
        content: Text(_l('Stores using it go back to the product’s own price.', 'المتاجر التي تستخدمها ترجع لسعر المنتج.')),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text(_l('Cancel', 'إلغاء'))),
          FilledButton(
            style: FilledButton.styleFrom(backgroundColor: AppPalette.destructive, foregroundColor: Colors.white),
            onPressed: () => Navigator.pop(ctx, true),
            child: Text(_l('Delete', 'حذف')),
          ),
        ],
      ),
    );
    if (ok != true || !mounted) return;
    try {
      await context.read<ApiClient>().dio.delete('/price-lists/${widget.list['id']}');
      if (mounted) Navigator.of(context).pop();
    } catch (e) {
      if (mounted) showToast(context, ApiClient.messageFrom(e), ToastKind.error);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text('${widget.list['name']}'),
        actions: [if (!_fromOdoo) IconButton(icon: const Icon(LucideIcons.trash2, size: 19), tooltip: _l('Delete list', 'حذف القائمة'), onPressed: _delete)],
      ),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          if (_fromOdoo)
            Padding(
              padding: const EdgeInsets.only(bottom: 12),
              child: Text(
                _l('From Odoo: change it there and it updates here.', 'من أودو: عدّلها هناك وتتحدث هنا.'),
                style: TextStyle(color: AppPalette.mutedForeground, fontSize: 13),
              ),
            ),
          TextField(
            controller: _search,
            decoration: InputDecoration(hintText: _l('Search by name or SKU', 'ابحث بالاسم أو الـ SKU'), prefixIcon: const Icon(LucideIcons.search, size: 18)),
            onChanged: (_) {
              _debounce?.cancel();
              _debounce = Timer(const Duration(milliseconds: 300), _load);
            },
          ),
          const SizedBox(height: 12),
          if (_loading)
            const Padding(
              padding: EdgeInsets.all(32),
              child: Center(child: CircularProgressIndicator()),
            ),
          if (!_loading && _items.isEmpty)
            Padding(
              padding: const EdgeInsets.all(24),
              child: Center(
                child: Text(_l('No products match.', 'لا توجد منتجات مطابقة.'), style: TextStyle(color: AppPalette.mutedForeground)),
              ),
            ),
          if (!_loading && _items.isNotEmpty)
            AppCard(
              padding: EdgeInsets.zero,
              // ListTiles paint their ink on the nearest Material, which the card's fill would hide.
              child: Material(
                type: MaterialType.transparency,
                child: Column(
                  children: [
                    for (final item in _items)
                      ListTile(
                        title: Text(
                          '${item['name'] ?? item['sku']}',
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: const TextStyle(fontWeight: FontWeight.w700),
                        ),
                        subtitle: Text(
                          '${item['sku']} · ${_l('own price', 'سعر المنتج')} ${(item['base_price'] as num).toStringAsFixed(2)}',
                          style: TextStyle(color: AppPalette.mutedForeground, fontSize: 12),
                        ),
                        trailing: Text(
                          item['price'] == null ? '—' : (item['price'] as num).toStringAsFixed(2),
                          style: TextStyle(
                            fontWeight: FontWeight.w800,
                            fontSize: 15,
                            color: item['price'] == null ? AppPalette.mutedForeground : AppPalette.foreground,
                          ),
                        ),
                        onTap: _fromOdoo ? null : () => _edit(item),
                      ),
                  ],
                ),
              ),
            ),
          if (!_loading && _page < _lastPage)
            Padding(
              padding: const EdgeInsets.only(top: 12),
              child: OutlinedButton(onPressed: () => _load(more: true), child: Text(_l('Show more', 'عرض المزيد'))),
            ),
        ],
      ),
    );
  }
}
