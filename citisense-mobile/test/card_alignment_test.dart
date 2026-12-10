import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'package:citisense/app_theme.dart';
import 'package:citisense/auth_session.dart';
import 'package:citisense/home.dart';
import 'package:citisense/live_updates.dart';
import 'package:citisense/ui_components.dart';

import 'support/app_fonts.dart';

http.Response json(Object body) => http.Response(
  jsonEncode(body),
  200,
  headers: {'content-type': 'application/json; charset=utf-8'},
);

void main() {
  setUpAll(loadAppFonts);
  testWidgets(
    'My Reports, Notifications and Settings: the first card starts at the same height',
    (tester) async {
      SharedPreferences.setMockInitialValues({});
      AuthSession.start('a' * 64);
      tester.view.physicalSize = const Size(390 * 3, 844 * 3);
      tester.view.devicePixelRatio = 3;
      addTearDown(tester.view.reset);
      await http.runWithClient(
        () async {
          await tester.pumpWidget(
            MaterialApp(
              theme: AppTheme.light,
              home: const HomePage(
                userID: 'USR001',
                firstName: 'Ana',
                lastName: 'Reyes',
                email: 'ana@x.ph',
                contactNo: '09171234567',
                barangayID: 'B1',
              ),
            ),
          );
          await tester.pump(const Duration(milliseconds: 600));
          final tops = <String, double>{};
          for (final tab in ['My Reports', 'Notifications', 'Settings']) {
            await tester.tap(find.text(tab).last);
            await tester.pump(const Duration(milliseconds: 600));
            final header = tester.getRect(find.byType(CitiPageHeader));
            // The first card or control under the header on each page.
            final first = tab == 'Settings'
                ? find
                      .ancestor(
                        of: find.text('Ana Reyes').first,
                        matching: find.byType(InkWell),
                      )
                      .first
                : find.byType(SlidingToggle);
            tops[tab] = tester.getRect(first).top;
            expect(
              tops[tab]! - header.bottom,
              CitiPageHeader.contentGap,
              reason: tab,
            );
          }
          expect(tops['Notifications'], tops['My Reports']);
          expect(tops['Settings'], tops['My Reports']);
        },
        () => MockClient((r) async {
          final p = r.url.path;
          if (p.endsWith('get_my_reports.php')) {
            return json({
              'success': true,
              'data': [
                {
                  'reportID': 'REP001',
                  'categoryName': 'Road Potholes',
                  'statusID': 'STAT001',
                  'statusName': 'Pending',
                  'dateReported': DateTime.now().toUtc().toIso8601String(),
                  'address': 'Manila',
                },
              ],
            });
          }
          if (p.endsWith('get_notifications.php')) {
            return json({
              'success': true,
              'data': [
                {
                  'id': 'N1',
                  'type': 'report',
                  'kind': 'status',
                  'reportID': 'REP001',
                  'title': 'Report Update',
                  'status': 'In Progress',
                  'message': 'Notification one',
                  'timestamp': DateTime.now().toUtc().toIso8601String(),
                  'isRead': true,
                },
              ],
            });
          }
          if (p.endsWith('get_profile.php')) {
            return json({
              'success': true,
              'data': {
                'userID': 'USR001',
                'firstName': 'Ana',
                'lastName': 'Reyes',
                'email': 'ana@x.ph',
                'contactNo': '09171234567',
                'barangayID': 'B1',
                'barangayName': 'Lahug',
              },
            });
          }
          return json({'success': true, 'data': []});
        }),
      );
      await tester.pumpWidget(const SizedBox());
      LiveUpdates.instance.stop();
      await tester.pump(const Duration(seconds: 1));
    },
  );
}
