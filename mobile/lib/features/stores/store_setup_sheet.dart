import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import '../../core/markets.dart';
import '../../core/network/api_client.dart';
import '../../core/theme/app_palette.dart';
import '../../shared/widgets/app_widgets.dart';

/// How one store is wired: the country it sells in, the channel warehouse it stocks, the
/// warehouses whose stock it sells and the price list it sells from. All optional: left
/// alone, a store sells the whole stock at the product's own price.
void openStoreSetupSheet(BuildContext context, dynamic store) {
  showModalBottomSheet(
    context: context,
    isScrollControlled: true,
    backgroundColor: AppPalette.card,
    shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(24))),
    builder: (_) => _StoreSetupSheet(store: store, parent: context),
  );
}

class _StoreSetupSheet extends StatefulWidget {
  const _StoreSetupSheet({required this.store, required this.parent});
  final dynamic store;
  final BuildContext parent;
  @override
  State<_StoreSetupSheet> createState() => _StoreSetupSheetState();
}

class _StoreSetupSheetState extends State<_StoreSetupSheet> {
  Map<String, dynamic>? _setup;
  String? _error;
  bool _saving = false;

  String? _market;
  String? _channelWarehouse;
  Set<int> _warehouses = {};
  int? _priceList;

  bool get _ar => Localizations.localeOf(context).languageCode == 'ar';
  String _l(String en, String ar) => _ar ? ar : en;
  String get _platform => '${widget.store['platform']}';

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final r = await widget.parent.read<ApiClient>().dio.get('/stores/${widget.store['id']}/setup');
      if (!mounted) return;
      setState(() {
        _setup = Map<String, dynamic>.from(r.data as Map);
        _market = r.data['market'] as String?;
        _channelWarehouse = r.data['channel_warehouse'] as String?;
        _warehouses = {for (final id in (r.data['warehouse_ids'] as List? ?? [])) (id as num).toInt()};
        _priceList = (r.data['price_list_id'] as num?)?.toInt();
      });
    } catch (e) {
      if (mounted) setState(() => _error = ApiClient.messageFrom(e));
    }
  }

  Future<void> _save() async {
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      await widget.parent.read<ApiClient>().dio.put(
        '/stores/${widget.store['id']}/setup',
        data: {'market': _market, 'channel_warehouse': _channelWarehouse, 'warehouse_ids': _warehouses.toList(), 'price_list_id': _priceList},
      );
      if (!mounted) return;
      Navigator.of(context).pop();
      showToast(widget.parent, _l('Saved.', 'تم الحفظ.'), ToastKind.success);
    } catch (e) {
      if (mounted)
        setState(() {
          _saving = false;
          _error = ApiClient.messageFrom(e);
        });
    }
  }

  @override
  Widget build(BuildContext context) {
    final options = (_setup?['options'] as Map?) ?? const {};
    final channelWarehouses = (options['channel_warehouses'] as List?) ?? const [];
    final warehouses = (options['warehouses'] as List?) ?? const [];
    final priceLists = (options['price_lists'] as List?) ?? const [];
    // A code saved earlier that noon no longer lists still has to be selectable.
    final knownChannelWarehouse = channelWarehouses.any((w) => w['code'] == _channelWarehouse);

    return Padding(
      padding: EdgeInsets.fromLTRB(20, 20, 20, 20 + MediaQuery.of(context).viewInsets.bottom),
      child: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(_l('Set up ${widget.store['name']}', 'إعداد ${widget.store['name']}'), style: const TextStyle(fontSize: 18, fontWeight: FontWeight.bold)),
            const SizedBox(height: 14),
            if (_error != null)
              Padding(
                padding: const EdgeInsets.only(bottom: 10),
                child: Text(_error!, style: TextStyle(color: AppPalette.destructive)),
              ),
            if (_setup == null && _error == null)
              const Padding(
                padding: EdgeInsets.symmetric(vertical: 32),
                child: Center(child: CircularProgressIndicator()),
              ),
            if (_setup != null) ...[
              if (kNeedsMarket.contains(_platform)) ...[
                DropdownButtonFormField<String?>(
                  initialValue: _market,
                  isExpanded: true,
                  decoration: InputDecoration(labelText: _l('Country this store sells in', 'الدولة التي يبيع فيها المتجر')),
                  items: [
                    DropdownMenuItem<String?>(value: null, child: Text(_l('Choose a country', 'اختر الدولة'))),
                    for (final m in kMarkets) DropdownMenuItem<String?>(value: m.$1, child: Text(_ar ? m.$3 : m.$2)),
                  ],
                  onChanged: (v) => setState(() => _market = v),
                ),
                const SizedBox(height: 14),
              ],
              if (_platform == 'noon') ...[
                DropdownButtonFormField<String?>(
                  initialValue: _channelWarehouse,
                  isExpanded: true,
                  decoration: InputDecoration(labelText: _l('noon warehouse this store stocks', 'مخزن noon الذي يُرسل إليه المخزون')),
                  items: [
                    DropdownMenuItem<String?>(value: null, child: Text(_l('First active warehouse', 'أول مخزن نشط'))),
                    if (_channelWarehouse != null && !knownChannelWarehouse)
                      DropdownMenuItem<String?>(value: _channelWarehouse, child: Text(_channelWarehouse!)),
                    for (final w in channelWarehouses)
                      DropdownMenuItem<String?>(
                        value: '${w['code']}',
                        child: Text('${w['name']} · ${w['code']}', overflow: TextOverflow.ellipsis),
                      ),
                  ],
                  onChanged: (v) => setState(() => _channelWarehouse = v),
                ),
                if (options['channel_warehouses_error'] != null)
                  Padding(
                    padding: const EdgeInsets.only(top: 6),
                    child: Text(
                      '${_l('noon did not return your warehouses: ', 'لم يُرجع noon مخازنك: ')}${options['channel_warehouses_error']}',
                      style: TextStyle(color: AppPalette.destructive, fontSize: 12),
                    ),
                  ),
                const SizedBox(height: 14),
              ],
              Text(_l('Warehouses this store sells from', 'المخازن التي يبيع منها المتجر'), style: const TextStyle(fontWeight: FontWeight.w700)),
              const SizedBox(height: 2),
              Text(
                _l(
                  'Tick none and the store sells your whole stock. Tick some and it is offered only what is in them.',
                  'بدون اختيار يبيع المتجر كل مخزونك. عند الاختيار يُعرض عليه ما في هذه المخازن فقط.',
                ),
                style: TextStyle(color: AppPalette.mutedForeground, fontSize: 12),
              ),
              if (warehouses.isEmpty)
                Padding(
                  padding: const EdgeInsets.only(top: 8),
                  child: Text(
                    _l('No warehouses yet. They arrive from Odoo with the next sync.', 'لا توجد مخازن بعد. تصل من أودو مع المزامنة القادمة.'),
                    style: TextStyle(color: AppPalette.mutedForeground, fontSize: 12.5),
                  ),
                ),
              for (final w in warehouses)
                CheckboxListTile(
                  dense: true,
                  contentPadding: EdgeInsets.zero,
                  controlAffinity: ListTileControlAffinity.leading,
                  value: _warehouses.contains((w['id'] as num).toInt()),
                  title: Text('${w['name']}', style: const TextStyle(fontWeight: FontWeight.w600)),
                  secondary: Text('${w['code']}', style: TextStyle(color: AppPalette.mutedForeground, fontSize: 12)),
                  onChanged: (on) => setState(() {
                    final id = (w['id'] as num).toInt();
                    on == true ? _warehouses.add(id) : _warehouses.remove(id);
                  }),
                ),
              const SizedBox(height: 14),
              DropdownButtonFormField<int?>(
                initialValue: _priceList,
                isExpanded: true,
                decoration: InputDecoration(
                  labelText: _l('Price list', 'قائمة الأسعار'),
                  helperText: _l('Products the list does not mention keep their own price.', 'المنتجات غير المذكورة في القائمة تبقى بسعرها.'),
                  helperMaxLines: 2,
                ),
                items: [
                  DropdownMenuItem<int?>(value: null, child: Text(_l('One price: the product’s own', 'سعر واحد: سعر المنتج نفسه'))),
                  for (final p in priceLists)
                    DropdownMenuItem<int?>(value: (p['id'] as num).toInt(), child: Text('${p['name']}${p['currency'] != null ? ' · ${p['currency']}' : ''}')),
                ],
                onChanged: (v) => setState(() => _priceList = v),
              ),
              const SizedBox(height: 18),
              FilledButton(
                onPressed: _saving ? null : _save,
                child: _saving
                    ? SizedBox(height: 20, width: 20, child: CircularProgressIndicator(strokeWidth: 2, color: AppPalette.primary))
                    : Text(_l('Save', 'حفظ')),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
