import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'package:citisense/app_theme.dart';
import 'package:citisense/auth_session.dart';
import 'package:citisense/notification_page.dart';

import 'support/app_fonts.dart';

http.Response json(Object body) => http.Response(
  jsonEncode(body),
  200,
  headers: {'content-type': 'application/json; charset=utf-8'},
);

List<Map<String, dynamic>> notifications() => [
  for (var i = 1; i <= 12; i++)
    {
      'id': 'N$i',
      'type': 'report',
      'kind': 'status',
      'reportID': 'REP00$i',
      'title': 'Report Update',
      'status': 'In Progress',
      'message': 'Notification number $i',
      'timestamp': DateTime.now()
          .toUtc()
          .subtract(Duration(minutes: i))
          .toIso8601String(),
      'isRead': i > 3,
    },
];

void main() {
  setUpAll(loadAppFonts);

  setUp(() {
    SharedPreferences.setMockInitialValues({});
    AuthSession.start('a' * 64);
  });

  for (final size in const [
    Size(800, 360), // phone in landscape
    Size(640, 320), // small phone in landscape
    Size(390, 844), // portrait (unchanged)
    Size(320, 568), // small phone, portrait
  ]) {
    testWidgets('Every notification can be reached '
        '(${size.width.toInt()}x${size.height.toInt()})', (tester) async {
      tester.view.physicalSize = size * 3;
      tester.view.devicePixelRatio = 3;
      addTearDown(tester.view.reset);
      await http.runWithClient(
        () async {
          await tester.pumpWidget(
            MaterialApp(
              theme: AppTheme.light,
              home: const NotificationPage(userID: 'USR001', barangayID: 'B1'),
            ),
          );
          await tester.pump(const Duration(milliseconds: 500));
          expect(tester.takeException(), isNull, reason: 'no overflow');

          // Scroll down to the last one, by dragging like a finger.
          final last = find.text('Notification number 12');
          for (
            var i = 0;
            i < 30 && last.hitTestable().evaluate().isEmpty;
            i++
          ) {
            // A finger on the visible part of the list, near the bottom.
            await tester.dragFrom(
              Offset(size.width / 2, size.height - 30),
              const Offset(0, -120),
            );
            await tester.pump(const Duration(milliseconds: 300));
          }
          expect(last.hitTestable(), findsOneWidget);
          final rect = tester.getRect(last);
          expect(rect.bottom, lessThanOrEqualTo(size.height));
          expect(tester.takeException(), isNull);
        },
        () => MockClient(
          (_) async => json({'success': true, 'data': notifications()}),
        ),
      );
    });
  }

  testWidgets('Landscape: pull down at the top still refreshes', (
    tester,
  ) async {
    tester.view.physicalSize = const Size(800, 360) * 3;
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);
    var requests = 0;
    await http.runWithClient(
      () async {
        await tester.pumpWidget(
          MaterialApp(
            theme: AppTheme.light,
            home: const NotificationPage(userID: 'USR001', barangayID: 'B1'),
          ),
        );
        await tester.pump(const Duration(milliseconds: 500));
        final before = requests;
        // Pull down on the list, from near the bottom of the screen.
        await tester.flingFrom(
          const Offset(400, 330),
          const Offset(0, 300),
          1000,
        );
        for (var i = 0; i < 10; i++) {
          await tester.pump(const Duration(milliseconds: 200));
        }
        expect(requests, greaterThan(before));
      },
      () => MockClient((_) async {
        requests++;
        return json({'success': true, 'data': notifications()});
      }),
    );
  });
}
