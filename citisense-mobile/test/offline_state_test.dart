import 'dart:convert';
import 'dart:io';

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

const _offlineTitle = 'No internet connection';
const _offlineBody =
    "You're offline. Check your Wi-Fi or mobile data, then tap Try Again.";

void main() {
  setUpAll(loadAppFonts);

  setUp(() {
    SharedPreferences.setMockInitialValues({});
    AuthSession.start('a' * 64);
  });

  for (final width in [320.0, 412.0]) {
    testWidgets('Offline: Home, My Reports and Notifications show the same '
        'message; Try Again loads once back online (${width.toInt()}px)', (
      tester,
    ) async {
      tester.view.physicalSize = Size(width * 3, 900 * 3);
      tester.view.devicePixelRatio = 3;
      addTearDown(tester.view.reset);
      var online = false;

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
          await tester.pump(const Duration(milliseconds: 500));

          // Every tab: the same component, words and button.
          for (final tab in ['Home', 'My Reports', 'Notifications']) {
            await tester.tap(find.text(tab).last);
            await tester.pump(const Duration(milliseconds: 400));
            // Finders only see the tab on screen.
            final shown = find.byType(CitiErrorState);
            expect(shown, findsOneWidget, reason: tab);
            await tester.ensureVisible(shown);
            await tester.pump(const Duration(milliseconds: 400));
            expect(shown.hitTestable(), findsOneWidget, reason: tab);
            expect(find.text(_offlineTitle).hitTestable(), findsOneWidget);
            expect(find.text(_offlineBody).hitTestable(), findsOneWidget);
            expect(find.text('Try Again').hitTestable(), findsOneWidget);
            expect(tester.takeException(), isNull, reason: tab);
          }

          // Back online: Try Again on each tab loads its content.
          online = true;
          for (final tab in ['Notifications', 'My Reports', 'Home']) {
            await tester.tap(find.text(tab).last);
            await tester.pump(const Duration(milliseconds: 400));
            // Some tabs reload by themselves when opened; otherwise Try Again.
            if (find.text('Try Again').evaluate().isNotEmpty) {
              await tester.ensureVisible(find.text('Try Again'));
              await tester.pump(const Duration(milliseconds: 400));
              await tester.tap(find.text('Try Again'));
              await tester.pump(const Duration(milliseconds: 500));
            }
            expect(
              find.text(_offlineTitle).hitTestable(),
              findsNothing,
              reason: tab,
            );
            if (tab == 'My Reports') {
              expect(find.text('Road Potholes'), findsWidgets);
            }
          }
          expect(find.text('Clean-up drive'), findsOneWidget);
          expect(tester.takeException(), isNull);
        },
        () => MockClient((request) async {
          if (!online) {
            throw const SocketException('Failed host lookup');
          }
          final path = request.url.path;
          if (path.endsWith('get_announcements.php')) {
            return json({
              'success': true,
              'data': [
                {
                  'announceID': 1,
                  'title': 'Clean-up drive',
                  'content': 'Saturday.',
                  'datePosted': DateTime.now().toUtc().toIso8601String(),
                  'commentCount': 0,
                  'images': <String>[],
                },
              ],
            });
          }
          if (path.endsWith('get_my_reports.php')) {
            return json({
              'success': true,
              'data': [
                {
                  'reportID': 'REP001',
                  'categoryName': 'Road Potholes',
                  'statusID': 'STAT002',
                  'statusName': 'In Progress',
                  'dateReported': DateTime.now().toUtc().toIso8601String(),
                  'address': 'Manila',
                },
              ],
            });
          }
          if (path.endsWith('get_notifications.php')) {
            return json({'success': true, 'data': []});
          }
          return json({'success': true, 'data': {}});
        }),
      );
      await tester.pumpWidget(const SizedBox());
      LiveUpdates.instance.stop();
      await tester.pump(const Duration(seconds: 1));
    });
  }
}
