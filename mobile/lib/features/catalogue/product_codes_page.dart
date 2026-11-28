import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import '../../core/network/api_client.dart';
import '../../core/theme/app_palette.dart';
import '../../shared/widgets/app_widgets.dart';
import '../../shared/widgets/platform_logo.dart';

/// The code each sales channel knows a product by. Left empty, a channel is sent our SKU;
/// filled in, stock, prices and orders for that channel go by the code typed here.
class ProductCodesPage extends StatefulWidget {
  const ProductCodesPage({super.key});
  @override
  State<ProductCodesPage> createState() => _ProductCodesPageState();
}

class _ProductCodesPageState extends State<ProductCodesPage> {
  final _search = TextEditingController();
  Timer? _debounce;
  List<dynamic> _rows = [];
  List<dynamic> _stores = [];
  int _page = 1;
  int _lastPage = 1;
  bool _loading = true;
  String? _error;

  bool get _ar => Localizations.localeOf(context).languageCode == 'ar';
  String _l(String en, String ar) => _ar ? ar : en;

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
    if (!more)
      setState(() {
        _loading = true;
        _error = null;
      });
    try {
      final r = await context.read<ApiClient>().dio.get('/sku-links', queryParameters: {'search': _search.text.trim(), 'page': more ? _page + 1 : 1});
      if (!mounted) return;
      setState(() {
        _rows = more ? [..._rows, ...(r.data['data'] as List)] : (r.data['data'] as List);
        _stores = (r.data['stores'] as List?) ?? [];
        _page = (r.data['page'] as num).toInt();
        _lastPage = (r.data['last_page'] as num).toInt();
        _loading = false;
      });
    } catch (e) {
      if (mounted)
        setState(() {
          _loading = false;
          _error = ApiClient.messageFrom(e);
        });
    }
  }

  /// The codes of a row as store id → code. The API sends an empty list when there are none.
  Map<String, String> _codes(dynamic row) => row['codes'] is Map ? {for (final e in (row['codes'] as Map).entries) '${e.key}': '${e.value}'} : {};

  void _edit(dynamic row) {
    final codes = _codes(row);
    final fields = {for (final s in _stores) '${s['id']}': TextEditingController(text: codes['${s['id']}'] ?? '')};
    showModalBottomSheet(
      context: context,
      isScrollControlled: true,
      backgroundColor: AppPalette.card,
      shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(24))),
      builder: (sheet) => Padding(
        padding: EdgeInsets.fromLTRB(20, 20, 20, 20 + MediaQuery.of(sheet).viewInsets.bottom),
        child: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text('${row['name'] ?? row['sku']}', style: const TextStyle(fontSize: 17, fontWeight: FontWeight.bold)),
              Text('SKU ${row['sku']}', style: TextStyle(color: AppPalette.mutedForeground, fontSize: 12.5)),
              const SizedBox(height: 6),
              Text(
                _l('Leave a store empty when it uses your SKU.', 'اترك المتجر فارغاً إذا كان يستخدم نفس الـ SKU.'),
                style: TextStyle(color: AppPalette.mutedForeground, fontSize: 12.5),
              ),
              for (final s in _stores) ...[
                const SizedBox(height: 12),
                TextField(
                  controller: fields['${s['id']}'],
                  autocorrect: false,
                  decoration: InputDecoration(
                    labelText: '${s['name']}',
                    hintText: '${row['sku']}',
                    prefixIcon: Padding(
                      padding: const EdgeInsets.all(12),
                      child: PlatformLogo(platformId: '${s['platform']}', size: 18),
                    ),
                  ),
                ),
              ],
              const SizedBox(height: 18),
              FilledButton(
                onPressed: () async {
                  final dio = context.read<ApiClient>().dio;
                  try {
                    for (final s in _stores) {
                      final code = fields['${s['id']}']!.text.trim();
                      if (code == (codes['${s['id']}'] ?? '')) continue;
                      await dio.put('/sku-links', data: {'variant_id': row['id'], 'store_id': s['id'], 'code': code});
                    }
                    if (!sheet.mounted) return;
                    Navigator.of(sheet).pop();
                    if (mounted) {
                      showToast(context, _l('Saved.', 'تم الحفظ.'), ToastKind.success);
                      _load();
                    }
                  } catch (e) {
                    if (mounted) showToast(context, ApiClient.messageFrom(e), ToastKind.error);
                  }
                },
                child: Text(_l('Save', 'حفظ')),
              ),
            ],
          ),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(_l('Product codes', 'أكواد المنتجات'))),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            Text(
              _l(
                'One product, its code on every store. Where a store knows it by another code, type it once; stock, prices and orders follow.',
                'منتج واحد، وكوده في كل متجر. إذا كان المتجر يعرفه بكود آخر فاكتبه مرة واحدة، وبعدها يتبعه المخزون والأسعار والطلبات.',
              ),
              style: TextStyle(color: AppPalette.mutedForeground, fontSize: 13),
            ),
            const SizedBox(height: 12),
            TextField(
              controller: _search,
              decoration: InputDecoration(
                hintText: _l('Search by name, SKU or store code', 'ابحث بالاسم أو الـ SKU أو كود المتجر'),
                prefixIcon: const Icon(LucideIcons.search, size: 18),
              ),
              onChanged: (_) {
                _debounce?.cancel();
                _debounce = Timer(const Duration(milliseconds: 300), _load);
              },
            ),
            const SizedBox(height: 12),
            if (_error != null) Text(_error!, style: TextStyle(color: AppPalette.destructive)),
            if (_loading)
              const Padding(
                padding: EdgeInsets.all(32),
                child: Center(child: CircularProgressIndicator()),
              ),
            if (!_loading && _error == null && _stores.isEmpty)
              Text(_l('Connect a sales channel first.', 'اربط قناة بيع أولاً.'), style: TextStyle(color: AppPalette.mutedForeground)),
            if (!_loading && _stores.isNotEmpty && _rows.isEmpty)
              Padding(
                padding: const EdgeInsets.all(24),
                child: Center(
                  child: Text(_l('No products match.', 'لا توجد منتجات مطابقة.'), style: TextStyle(color: AppPalette.mutedForeground)),
                ),
              ),
            if (!_loading && _stores.isNotEmpty && _rows.isNotEmpty)
              AppCard(
                padding: EdgeInsets.zero,
                // ListTiles paint their ink on the nearest Material, which the card's fill would hide.
                child: Material(
                  type: MaterialType.transparency,
                  child: Column(
                    children: [
                      for (final row in _rows)
                        ListTile(
                          title: Text(
                            '${row['name'] ?? row['sku']}',
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: const TextStyle(fontWeight: FontWeight.w700),
                          ),
                          subtitle: Text(
                            _codes(row).isEmpty
                                ? '${row['sku']} · ${_l('same code everywhere', 'نفس الكود في كل المتاجر')}'
                                : '${row['sku']} · ${_l('${_codes(row).length} store codes', '${_codes(row).length} كود متجر')}',
                            style: TextStyle(color: AppPalette.mutedForeground, fontSize: 12),
                          ),
                          trailing: Icon(LucideIcons.chevronRight, size: 18, color: AppPalette.mutedForeground),
                          onTap: () => _edit(row),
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
      ),
    );
  }
}
