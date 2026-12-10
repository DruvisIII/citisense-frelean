import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'package:citisense/announcement_details_page.dart';
import 'package:citisense/app_theme.dart';
import 'package:citisense/auth_session.dart';

Map<String, dynamic> comment(int id, int parent, String name, String text) => {
  'id': id,
  'parentID': parent,
  'fromBarangay': name == 'Barangay',
  'isMine': false,
  'name': name,
  'message': text,
  'hidden': false,
  'createdAt': DateTime.now().toUtc().toIso8601String(),
};

final comments = [
  comment(1, 0, 'Ana', 'C1 top'),
  comment(2, 1, 'Ben', 'C2 reply to C1'),
  comment(3, 2, 'Barangay', 'C3 reply to C2'),
  comment(4, 1, 'Cris', 'C4 reply to C1'),
  comment(5, 3, 'Ana', 'C5 reply to C3'),
  comment(6, 5, 'Ben', 'C6 reply to C5'),
];

void main() {
  setUp(() {
    SharedPreferences.setMockInitialValues({});
    AuthSession.start('a' * 64);
  });

  testWidgets('A reply hangs under the comment it answers', (tester) async {
    tester.view.physicalSize = const Size(320 * 3, 2200 * 3);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);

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
                'content': 'Saturday.',
                'barangayName': 'Lahug',
                'datePosted': '2026-11-23T10:00:00+00:00',
                'images': <String>[],
              },
            ),
          ),
        );
        await tester.pump(const Duration(milliseconds: 300));

        double left(String text) => tester.getTopLeft(find.text(text)).dx;
        final c1 = left('C1 top'), c2 = left('C2 reply to C1');
        final c3 = left('C3 reply to C2'), c4 = left('C4 reply to C1');
        final c5 = left('C5 reply to C3'), c6 = left('C6 reply to C5');

        // One indent step = the parent's picture width.
        expect(c2, greaterThan(c1));
        expect(c3, greaterThan(c2), reason: 'reply to a reply is nested');
        expect(c4, c2, reason: 'second reply to C1 is at C2 level');
        expect(c5, greaterThan(c3));
        expect(c6, c5, reason: 'deeper than 3 levels stays at level 3');
        // C3 sits below C2 and above C4 (it belongs to C2's branch).
        expect(
          tester.getTopLeft(find.text('C3 reply to C2')).dy,
          lessThan(tester.getTopLeft(find.text('C4 reply to C1')).dy),
        );
        expect(tester.takeException(), isNull);
      },
      () => MockClient(
        (_) async => http.Response(
          jsonEncode({'success': true, 'message': 'ok', 'data': comments}),
          200,
          headers: {'content-type': 'application/json; charset=utf-8'},
        ),
      ),
    );
  });
}
