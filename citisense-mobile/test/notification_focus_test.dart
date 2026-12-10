import 'dart:async';
import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'package:citisense/app_theme.dart';
import 'package:citisense/auth_session.dart';
import 'package:citisense/barangay_messages_page.dart';
import 'package:citisense/notification_router.dart';
import 'package:citisense/session_manager.dart';

/// 40 messages, an hour apart; every 4th is from the barangay.
final DateTime start = DateTime.utc(2026, 12, 1, 0, 0);
List<Map<String, dynamic>> conversation() => [
  for (var i = 0; i < 40; i++)
    {
      'key': i % 4 == 0 ? 'r$i' : 'd$i',
      'fromBarangay': i % 4 == 0,
      'name': i % 4 == 0 ? 'Maria Santos' : 'You',
      'message': 'Message number $i',
      'reportID': i % 4 == 0 && i < 20 ? 'REP001' : '',
      'createdAt': start.add(Duration(hours: i)).toIso8601String(),
      'canDelete': i % 4 != 0,
    },
];

void main() {
  setUp(() {
    SharedPreferences.setMockInitialValues({});
    AuthSession.start('a' * 64);
  });

  Future<void> phone(WidgetTester tester) async {
    tester.view.physicalSize = const Size(390 * 3, 780 * 3);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);
  }

  /// The reply is on screen (fully inside the visible list).
  void expectVisible(WidgetTester tester, String text) {
    final finder = find.text(text);
    expect(finder, findsOneWidget, reason: '$text is built');
    final rect = tester.getRect(finder);
    final list = tester.getRect(find.byType(ListView).last);
    expect(rect.top, greaterThanOrEqualTo(list.top), reason: '$text top');
    expect(rect.bottom, lessThanOrEqualTo(list.bottom), reason: '$text bottom');
  }

  Future<void> run(WidgetTester tester, int frames) async {
    for (var i = 0; i < frames; i++) {
      await tester.pump(const Duration(milliseconds: 100));
    }
  }

  http.Response list() => http.Response(
    jsonEncode({
      'success': true,
      'message': 'ok',
      'data': conversation(),
      'reports': [
        {'reportID': 'REP001', 'categoryName': 'Road Potholes'},
      ],
      'barangayName': 'Lahug',
    }),
    200,
    headers: {'content-type': 'application/json; charset=utf-8'},
  );

  testWidgets(
    'Push tapped while the app was closed: opens the conversation at the '
    'exact reply, after a slow load',
    (tester) async {
      await phone(tester);
      final slow = Completer<void>();
      await http.runWithClient(
        () async {
          await tester.pumpWidget(
            MaterialApp(
              theme: AppTheme.light,
              navigatorKey: appNavigatorKey,
              home: const Scaffold(body: Text('Home')),
            ),
          );
          // App closed: the push is kept until Home is ready.
          NotificationRouter.detach();
          NotificationRouter.openPushData({
            'type': 'report_message',
            'reportID': 'REP001',
            'messageKey': 'r8',
          });
          await tester.pump();
          expect(find.byType(BarangayMessagesPage), findsNothing);

          NotificationRouter.attach(userID: 'USR001', barangayID: 'B1');
          await run(tester, 5);
          expect(find.byType(BarangayMessagesPage), findsOneWidget);

          // Still loading for 2 s.
          await run(tester, 20);
          slow.complete();
          await run(tester, 15);

          expectVisible(tester, 'Message number 8');
          expect(tester.takeException(), isNull);
          await run(tester, 40); // highlight fades
        },
        () => MockClient((request) async {
          await slow.future;
          return list();
        }),
      );
      NotificationRouter.detach();
    },
  );

  testWidgets('App open or in the background: tapping the push goes '
      'straight to the reply', (tester) async {
    await phone(tester);
    await http.runWithClient(() async {
      await tester.pumpWidget(
        MaterialApp(
          theme: AppTheme.light,
          navigatorKey: appNavigatorKey,
          home: const Scaffold(body: Text('Home')),
        ),
      );
      NotificationRouter.attach(userID: 'USR001', barangayID: 'B1');
      // The same call the foreground banner and onMessageOpenedApp make.
      NotificationRouter.openPayload(
        jsonEncode({'type': 'message', 'messageKey': 'r32'}),
      );
      await run(tester, 25);
      expectVisible(tester, 'Message number 32');
      await run(tester, 40);
    }, () => MockClient((_) async => list()));
    NotificationRouter.detach();
  });

  testWidgets('No message key: the barangay reply nearest the notification '
      'time, in that report', (tester) async {
    await phone(tester);
    await http.runWithClient(() async {
      await tester.pumpWidget(
        MaterialApp(
          theme: AppTheme.light,
          home: BarangayMessagesPage(
            userID: 'USR001',
            initialReportID: 'REP001',
            focusBarangayReply: true,
            // Sent 10 minutes after message 12 (a barangay reply in REP001).
            focusTime: start.add(const Duration(hours: 12, minutes: 10)),
          ),
        ),
      );
      await run(tester, 20);
      expectVisible(tester, 'Message number 12');
      await run(tester, 40);
    }, () => MockClient((_) async => list()));
  });

  testWidgets('Opened normally: still shows the newest messages', (
    tester,
  ) async {
    await phone(tester);
    await http.runWithClient(() async {
      await tester.pumpWidget(
        MaterialApp(
          theme: AppTheme.light,
          home: const BarangayMessagesPage(userID: 'USR001'),
        ),
      );
      await run(tester, 20);
      expectVisible(tester, 'Message number 39');
    }, () => MockClient((_) async => list()));
  });

  test('Push data and list items carry the reply details', () {
    final push = NotificationTarget.fromPushData({
      'type': 'report_message',
      'reportID': 'REP001',
      'messageKey': 'r8',
      'sentAt': '2026-12-01T08:00:00+00:00',
    })!;
    expect(push.type, NotificationTargetType.reportMessage);
    expect(push.messageKey, 'r8');
    expect(push.at!.isAtSameMomentAs(DateTime.utc(2026, 12, 1, 8)), isTrue);

    final item = NotificationTarget.fromNotificationItem({
      'type': 'report',
      'kind': 'report_message',
      'reportID': 'REP001',
      'timestamp': '2026-12-01T08:00:00+00:00',
    })!;
    expect(item.at!.isAtSameMomentAs(DateTime.utc(2026, 12, 1, 8)), isTrue);
  });
}
