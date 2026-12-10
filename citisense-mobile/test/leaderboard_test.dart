import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import 'package:citisense/app_theme.dart';
import 'package:citisense/leaderboard_page.dart';

void main() {
  http.Response board() => http.Response(
    jsonEncode({
      'success': true,
      'data': {
        'barangayName': 'San Isidro',
        'pointValues': {'original': 10, 'duplicate': 3},
        'me': {'rank': 2, 'points': 3, 'reports': 1},
        'leaders': [
          {
            'rank': 1,
            'userID': 'USR001',
            'firstName': 'Ana',
            'lastName': 'Cruz',
            'profilePic': '',
            'points': 10,
            'reports': 1,
            'isMe': false,
          },
          {
            'rank': 2,
            'userID': 'USR002',
            'firstName': 'Ben',
            'lastName': 'Reyes',
            'profilePic': '',
            'points': 3,
            'reports': 1,
            'isMe': true,
          },
        ],
      },
    }),
    200,
  );

  testWidgets('Leaderboard: ranks, points and the current user highlighted', (
    tester,
  ) async {
    await http.runWithClient(() async {
      await tester.pumpWidget(
        MaterialApp(
          theme: AppTheme.light,
          home: const LeaderboardPage(userID: 'USR002'),
        ),
      );
      for (var i = 0; i < 10; i++) {
        await tester.pump(const Duration(milliseconds: 100));
      }

      expect(find.text('Barangay San Isidro'), findsOneWidget);
      expect(find.text('Rank #2'), findsOneWidget);
      expect(find.text('Ana Cruz'), findsOneWidget);
      expect(find.text('Ben Reyes (You)'), findsOneWidget);
      expect(find.text('10 pts'), findsOneWidget);
      expect(find.text('3 pts'), findsOneWidget);
      expect(tester.takeException(), isNull);
    }, () => MockClient((_) async => board()));
  });

  testWidgets('Leaderboard: friendly message when it cannot load', (
    tester,
  ) async {
    await http.runWithClient(() async {
      await tester.pumpWidget(
        MaterialApp(
          theme: AppTheme.light,
          home: const LeaderboardPage(userID: 'USR002'),
        ),
      );
      for (var i = 0; i < 10; i++) {
        await tester.pump(const Duration(milliseconds: 100));
      }
      expect(find.text('Try Again'), findsOneWidget);
    }, () => MockClient((_) async => http.Response('oops', 500)));
  });
}
