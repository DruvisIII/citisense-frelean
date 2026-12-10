import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'package:citisense/announcement_details_page.dart';
import 'package:citisense/app_theme.dart';
import 'package:citisense/auth_session.dart';
import 'package:citisense/home.dart';
import 'package:citisense/live_updates.dart';
import 'package:citisense/unread_notifications.dart';

http.Response json(Object body, [int status = 200]) => http.Response(
  jsonEncode(body),
  status,
  headers: {'content-type': 'application/json; charset=utf-8'},
);

Map<String, dynamic> notif(String id, {required bool read, String? type}) => {
  'id': id,
  'type': type ?? 'report',
  'kind': 'status',
  'reportID': 'REP001',
  'title': 'Report Update',
  'status': 'In Progress',
  'message': 'Your report REP001 is now In Progress ($id).',
  'timestamp': DateTime.now().toUtc().toIso8601String(),
  'isRead': read,
};

void main() {
  setUp(() {
    SharedPreferences.setMockInitialValues({});
    AuthSession.start('a' * 64);
    UnreadNotifications.clear();
  });

  Future<void> phone(WidgetTester tester, double width) async {
    tester.view.physicalSize = Size(width * 3, 780 * 3);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);
  }

  Badge notificationBadge(WidgetTester tester) =>
      tester.widget<Badge>(find.byType(Badge).first);

  for (final width in [320.0, 412.0]) {
    testWidgets('Bottom bar shows the unread count (${width.toInt()}px)', (
      tester,
    ) async {
      await phone(tester, width);
      // The server's list: 2 unread (report + announcement), 1 read.
      var list = [
        notif('N1', read: false),
        notif('N2', read: true),
        notif('7', read: false, type: 'announcement'),
      ];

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

          expect(UnreadNotifications.count.value, 2);
          expect(notificationBadge(tester).isLabelVisible, isTrue);
          expect(
            find.descendant(of: find.byType(Badge), matching: find.text('2')),
            findsWidgets,
          );
          expect(tester.takeException(), isNull);

          // Everything read on the server: the badge disappears.
          list = [
            for (final n in list) {...n, 'isRead': true},
          ];
          LiveUpdates.instance.notifyChanged();
          await tester.pump(const Duration(milliseconds: 500));
          expect(UnreadNotifications.count.value, 0);
          expect(notificationBadge(tester).isLabelVisible, isFalse);

          // More than 99 shows "99+".
          list = [for (var i = 0; i < 120; i++) notif('X$i', read: false)];
          LiveUpdates.instance.notifyChanged();
          await tester.pump(const Duration(milliseconds: 500));
          expect(find.text('99+'), findsWidgets);
          expect(tester.takeException(), isNull);
        },
        () => MockClient((request) async {
          if (request.url.path.endsWith('get_notifications.php')) {
            return json({'success': true, 'data': list});
          }
          return json({'success': true, 'data': {}});
        }),
      );
      await tester.pumpWidget(const SizedBox());
      LiveUpdates.instance.stop();
      await tester.pump(const Duration(seconds: 1));
    });
  }

  testWidgets('Delete shows only on own comments, asks, then removes it', (
    tester,
  ) async {
    await phone(tester, 320);
    final comments = <Map<String, dynamic>>[
      {
        'id': 1,
        'parentID': 0,
        'fromBarangay': false,
        'isMine': false,
        'name': 'Ben Cruz',
        'message': 'Is it this Saturday?',
        'createdAt': DateTime.now().toUtc().toIso8601String(),
      },
      {
        'id': 2,
        'parentID': 1,
        'fromBarangay': true,
        'isMine': false,
        'name': 'Maria Santos',
        'message': 'Yes, 7am.',
        'replyToName': 'Ben Cruz',
        'createdAt': DateTime.now().toUtc().toIso8601String(),
      },
      {
        'id': 3,
        'parentID': 2,
        'fromBarangay': false,
        'isMine': true,
        'name': 'Ana Reyes',
        'message': 'Thank you po!',
        'replyToName': 'Maria Santos',
        'createdAt': DateTime.now()
            .subtract(const Duration(minutes: 45))
            .toUtc()
            .toIso8601String(),
      },
    ];
    final deleteRequests = <Map<String, String>>[];

    await http.runWithClient(
      () async {
        await tester.pumpWidget(
          MaterialApp(
            theme: AppTheme.light,
            home: const AnnouncementDetailsPage(
              userID: 'USR001',
              announcement: {
                'announceID': 7,
                'title': 'Clean-up drive',
                'content': 'Saturday 7am at the plaza.',
                'barangayName': 'Lahug',
                'datePosted': '2026-11-23T10:00:00+00:00',
                'images': <String>[],
              },
            ),
          ),
        );
        await tester.pump(const Duration(milliseconds: 300));
        await tester.scrollUntilVisible(
          find.text('Thank you po!'),
          200,
          scrollable: find.byType(Scrollable).first,
        );

        // Only Ana's own (nested reply, narrow phone) has Delete; no overflow.
        expect(find.text('Delete'), findsOneWidget);
        expect(tester.takeException(), isNull);

        await tester.ensureVisible(find.text('Delete'));
        await tester.pumpAndSettle();
        await tester.tap(find.text('Delete'));
        await tester.pumpAndSettle();
        expect(find.text('Delete comment?'), findsOneWidget);
        await tester.tap(find.text('Cancel'));
        await tester.pumpAndSettle();
        expect(deleteRequests, isEmpty);
        expect(find.text('Thank you po!'), findsOneWidget);

        await tester.ensureVisible(find.text('Delete'));
        await tester.pumpAndSettle();
        await tester.tap(find.text('Delete'));
        await tester.pumpAndSettle();
        await tester.tap(find.widgetWithText(TextButton, 'Delete'));
        await tester.pump(const Duration(milliseconds: 300));

        expect(deleteRequests.single['commentID'], '3');
        expect(deleteRequests.single['announceID'], '7');
        expect(find.text('Thank you po!'), findsNothing);
        expect(find.text('Yes, 7am.'), findsOneWidget);
        expect(find.text('Comment deleted.'), findsOneWidget);
      },
      () => MockClient((request) async {
        expect(request.headers['X-Auth-Token'], 'a' * 64);
        final fields = Uri.splitQueryString(request.body);
        if (fields['action'] == 'delete') {
          deleteRequests.add(fields);
          comments.removeWhere(
            (c) => c['id'].toString() == fields['commentID'],
          );
        }
        return json({'success': true, 'message': 'ok', 'data': comments});
      }),
    );
  });

  testWidgets('Comment box shows a character counter near the 1,000 limit', (
    tester,
  ) async {
    await phone(tester, 320);
    await http.runWithClient(
      () async {
        await tester.pumpWidget(
          MaterialApp(
            theme: AppTheme.light,
            home: const AnnouncementDetailsPage(
              userID: 'USR001',
              announcement: {
                'announceID': 7,
                'title': 'Clean-up drive',
                'content': 'Saturday 7am at the plaza.',
                'barangayName': 'Lahug',
                'datePosted': '2026-11-23T10:00:00+00:00',
                'images': <String>[],
              },
            ),
          ),
        );
        await tester.pump(const Duration(milliseconds: 300));
        final box = find.widgetWithText(TextField, 'Write a comment…');
        await tester.ensureVisible(box);
        await tester.pump();

        // Short comment: no counter.
        await tester.enterText(box, 'a' * 100);
        await tester.pump();
        expect(find.textContaining('/1000'), findsNothing);

        // Near the limit: counter in the muted colour.
        await tester.enterText(box, 'a' * 950);
        await tester.pump();
        expect(find.text('950/1000'), findsOneWidget);
        final muted = tester.widget<TextField>(find.byType(TextField));
        expect(muted.decoration!.counterStyle!.color, AppColors.textMuted);

        // Past the limit: cut at 1,000, counter in red.
        await tester.enterText(box, 'a' * 1200);
        await tester.pump();
        final field = tester.widget<TextField>(find.byType(TextField));
        expect(field.controller!.text.length, 1000);
        expect(find.text('1000/1000'), findsOneWidget);
        expect(field.decoration!.counterStyle!.color, AppColors.danger);
        expect(tester.takeException(), isNull);
      },
      () => MockClient(
        (_) async => json({'success': true, 'message': 'ok', 'data': []}),
      ),
    );
  });
}
