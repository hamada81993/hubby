import 'dart:convert';
import 'dart:typed_data';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'package:hubby_global/core/network/api_client.dart';
import 'package:hubby_global/core/storage/session_store.dart';
import 'package:hubby_global/core/theme/app_theme.dart';
import 'package:hubby_global/features/catalogue/price_lists_page.dart';
import 'package:hubby_global/features/catalogue/product_codes_page.dart';
import 'package:hubby_global/features/stores/store_setup_sheet.dart';

/// Canned answers for the per-store setup endpoints, so the real screens render offline.
class _FakeAdapter implements HttpClientAdapter {
  @override
  Future<ResponseBody> fetch(RequestOptions options, Stream<Uint8List>? requestStream, Future<void>? cancelFuture) async {
    final path = options.uri.path;
    final Object body;
    if (path.endsWith('/sku-links')) {
      body = {
        'stores': [
          {'id': 2, 'name': 'noon KSA', 'platform': 'noon'},
          {'id': 3, 'name': 'Amazon', 'platform': 'amazon'},
        ],
        'data': [
          {
            'id': 1,
            'sku': 'OUD-50',
            'name': 'Royal Oud 50ml',
            'codes': {'3': 'AMZ-OUD-001'},
          },
          {'id': 2, 'sku': 'DATES-1', 'name': 'Ajwa Dates 1kg', 'codes': []},
        ],
        'total': 2,
        'page': 1,
        'last_page': 1,
      };
    } else if (path.endsWith('/price-lists')) {
      body = [
        {
          'id': 1,
          'name': 'Marketplaces',
          'currency': 'SAR',
          'items_count': 12,
          'from_odoo': false,
          'stores': ['noon KSA'],
        },
        {'id': 2, 'name': 'Wholesale', 'currency': null, 'items_count': 40, 'from_odoo': true, 'stores': []},
      ];
    } else if (path.endsWith('/setup')) {
      body = {
        'market': 'ae',
        'channel_warehouse': 'WH-DXB',
        'warehouse_ids': [5],
        'price_list_id': 1,
        'options': {
          'channel_warehouses': [
            {'code': 'WH-RUH', 'name': 'Riyadh'},
          ],
          'channel_warehouses_error': null,
          'warehouses': [
            {'id': 5, 'name': 'Jeddah', 'code': 'JED'},
            {'id': 6, 'name': 'Riyadh', 'code': 'RUH'},
          ],
          'price_lists': [
            {'id': 1, 'name': 'Marketplaces', 'currency': 'SAR'},
          ],
        },
      };
    } else {
      body = {};
    }
    return ResponseBody.fromString(
      jsonEncode(body),
      200,
      headers: {
        Headers.contentTypeHeader: [Headers.jsonContentType],
      },
    );
  }

  @override
  void close({bool force = false}) {}
}

Future<void> _show(WidgetTester tester, Widget home, {String locale = 'en'}) async {
  SharedPreferences.setMockInitialValues({});
  final api = ApiClient(SessionStore());
  api.dio.httpClientAdapter = _FakeAdapter();
  await tester.pumpWidget(
    RepositoryProvider.value(
      value: api,
      child: MaterialApp(theme: AppTheme.build(locale), home: home),
    ),
  );
  await tester.pump(const Duration(milliseconds: 600));
  await tester.pump(const Duration(milliseconds: 600));
}

void main() {
  testWidgets('Product codes lists products and how many store codes each has', (tester) async {
    await _show(tester, const ProductCodesPage());

    expect(tester.takeException(), isNull);
    expect(find.text('Royal Oud 50ml'), findsOneWidget);
    expect(find.text('OUD-50 · 1 store codes'), findsOneWidget);
    expect(find.text('DATES-1 · same code everywhere'), findsOneWidget);

    // Opening a product shows one field per store, with the saved code filled in.
    await tester.tap(find.text('Royal Oud 50ml'));
    await tester.pump(const Duration(milliseconds: 600));
    expect(tester.takeException(), isNull);
    expect(find.text('AMZ-OUD-001'), findsOneWidget);
    expect(find.text('noon KSA'), findsOneWidget);
  });

  testWidgets('Price lists shows typed lists and the ones from Odoo', (tester) async {
    await _show(tester, const PriceListsPage());

    expect(tester.takeException(), isNull);
    expect(find.text('Marketplaces'), findsOneWidget);
    expect(find.text('12 prices · SAR · noon KSA'), findsOneWidget);
    expect(find.text('Odoo'), findsOneWidget);
  });

  testWidgets('Store setup opens for a noon store with its saved choices', (tester) async {
    await _show(
      tester,
      Builder(
        builder: (context) => Scaffold(
          body: Center(
            child: TextButton(onPressed: () => openStoreSetupSheet(context, {'id': 2, 'name': 'noon KSA', 'platform': 'noon'}), child: const Text('open')),
          ),
        ),
      ),
    );
    await tester.tap(find.text('open'));
    await tester.pump(const Duration(milliseconds: 600));
    await tester.pump(const Duration(milliseconds: 600));

    expect(tester.takeException(), isNull);
    expect(find.text('Set up noon KSA'), findsOneWidget);
    expect(find.text('United Arab Emirates'), findsOneWidget);
    // A warehouse code saved earlier that noon no longer lists is still shown.
    expect(find.text('WH-DXB'), findsOneWidget);
    expect(find.text('Jeddah'), findsOneWidget);
  });
}
