import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import 'package:citisense/app_theme.dart';
import 'package:citisense/leaderboard_page.dart';
import 'package:citisense/mascot.dart';
import 'package:citisense/my_reports.dart';
import 'package:citisense/ui_components.dart';

import 'support/app_fonts.dart';

Map<String, dynamic> _leader(int rank, String id, String first, int pts,
        {bool me = false}) =>
    {
      'rank': rank,
      'userID': id,
      'firstName': first,
      'lastName': 'Test',
      'profilePic': '',
      'points': pts,
      'reports': 1,
      'isMe': me,
    };

/// A time [age] before now, as the API sends it.
String _ago(Duration age) => DateTime.now().toUtc().subtract(age).toIso8601String();

http.Response _board({
  List<Map<String, dynamic>>? history,
  bool meFirst = false,
}) => http.Response(
  jsonEncode({
    'success': true,
    'data': {
      'barangayName': 'San Isidro',
      'pointValues': {'original': 10, 'duplicate': 3},
      'me': meFirst
          ? {'rank': 1, 'points': 20, 'reports': 2}
          : {'rank': 4, 'points': 6, 'reports': 2},
      'leaders': [
        _leader(1, 'USR001', 'Ana', 20, me: meFirst),
        _leader(2, 'USR002', 'Carla', 13),
        _leader(3, 'USR003', 'Dino', 10),
        _leader(4, 'USR004', 'Ben', 6, me: !meFirst),
        _leader(5, 'USR005', 'Eva', 3),
      ],
      'myHistory':
          history ??
          [
            {
              'reportID': 'REP005',
              'categoryName': 'Noise Disturbance',
              'change': 3,
              'pointsAfter': 3,
              'label': 'Duplicate report',
              'reason': 'Duplicate of report REP003 accepted',
              'date': _ago(Duration.zero),
            },
            {
              'reportID': 'REP002',
              'categoryName': 'Flooding',
              'change': -7,
              'pointsAfter': 3,
              'label': 'Duplicate report',
              'reason': 'Marked as a duplicate of report REP001',
              'date': _ago(const Duration(days: 1)),
            },
          ],
    },
  }),
  200,
);

// Tall enough that the whole page is built (the list is lazy).
Future<void> _open(WidgetTester tester, {Size size = const Size(390, 1800)}) async {
  tester.view.physicalSize = size * 3;
  tester.view.devicePixelRatio = 3;
  addTearDown(tester.view.reset);
  await tester.pumpWidget(
    MaterialApp(
      theme: AppTheme.light,
      home: const LeaderboardPage(userID: 'USR004'),
    ),
  );
  for (var i = 0; i < 10; i++) {
    await tester.pump(const Duration(milliseconds: 100));
  }
}

void main() {
  setUpAll(loadAppFonts);

  testWidgets('All Leaderboard: top 3 podium, then the rest ranked', (
    tester,
  ) async {
    await http.runWithClient(() async {
      await _open(tester);
      expect(find.text('All Leaderboard'), findsOneWidget);
      expect(find.text('My Points'), findsOneWidget);
      // Same header as the main pages, plus the "Your points" card.
      expect(find.text('Leaderboard'), findsOneWidget);
      expect(find.text('Rank #4 · 6 points'), findsOneWidget);
      expect(find.textContaining('Barangay San Isidro'), findsOneWidget);
      expect(find.text('Your points'), findsOneWidget);
      expect(find.text('4 points more to reach #3.'), findsOneWidget);
      expect(find.text('+10 Main report'), findsOneWidget);
      expect(find.text('+3 Duplicate report'), findsOneWidget);
      // Podium: the first three of the same ranking, with their points.
      expect(find.text('Ana Test'), findsOneWidget);
      expect(find.text('Carla Test'), findsOneWidget);
      expect(find.text('Dino Test'), findsOneWidget);
      expect(find.text('20 pts'), findsOneWidget);
      // The rest, with the current user highlighted.
      expect(find.text('Ben Test'), findsOneWidget);
      expect(find.text('You'), findsOneWidget);
      expect(find.text('Eva Test'), findsOneWidget);
      // Private history is not on the public tab.
      expect(find.text('Points history'), findsNothing);
      expect(tester.takeException(), isNull);
    }, () => MockClient((_) async => _board()));
  });

  Future<void> showMyPoints(WidgetTester tester) async {
    await tester.tap(find.text('My Points'));
    for (var i = 0; i < 5; i++) {
      await tester.pump(const Duration(milliseconds: 100));
    }
  }

  testWidgets('My Points: own total, rank and history only', (tester) async {
    await http.runWithClient(() async {
      await _open(tester);
      await showMyPoints(tester);
      expect(find.text('#4'), findsOneWidget);
      expect(find.text('Points history'), findsOneWidget);
      expect(find.text('Tap a row to see the report.'), findsOneWidget);
      // Grouped by day, newest first.
      expect(find.text('Today'), findsOneWidget);
      expect(find.text('Yesterday'), findsOneWidget);
      expect(
        tester.getTopLeft(find.text('Today')).dy,
        lessThan(tester.getTopLeft(find.text('Yesterday')).dy),
      );
      // Plain words, then which report it was.
      expect(find.text('Duplicate report accepted'), findsOneWidget);
      expect(find.text('Noise Disturbance · '), findsOneWidget);
      expect(find.text('REP005'), findsOneWidget);
      expect(find.text('+3'), findsOneWidget);
      expect(find.text('Someone reported it first'), findsOneWidget);
      expect(find.text('Flooding · '), findsOneWidget);
      expect(find.text('REP002'), findsOneWidget);
      expect(find.text('−7'), findsOneWidget);
      // Other residents are not listed here.
      expect(find.text('Ana Test'), findsNothing);
      expect(tester.takeException(), isNull);
    }, () => MockClient((_) async => _board()));
  });

  test('Points history titles in plain words', () {
    String title(String label, String reason) => PointsHistoryEntry(
      reportID: 'REP001',
      categoryName: '',
      change: 0,
      label: label,
      reason: reason,
      date: null,
    ).title;
    expect(title('Main report', 'Main report accepted'), 'Report accepted');
    expect(
      title('Main report', 'No longer a duplicate: counted as a main report'),
      'Now the first report',
    );
    expect(
      title('Duplicate report', 'Duplicate of report REP003 accepted'),
      'Duplicate report accepted',
    );
    expect(
      title('Duplicate report', 'Marked as a duplicate of report REP001'),
      'Someone reported it first',
    );
    expect(title('Waiting for review', 'Report back to Pending'),
        'Being checked again');
    expect(title('Not accepted', 'Report not accepted'), 'Report not accepted');
    expect(title('Not counted', 'Report removed'), 'Report removed');
    expect(title('', ''), 'Points updated');
  });

  testWidgets('My Points: tapping a row opens that report', (tester) async {
    await http.runWithClient(() async {
      await _open(tester);
      await showMyPoints(tester);
      await tester.tap(find.text('REP002'));
      for (var i = 0; i < 10; i++) {
        await tester.pump(const Duration(milliseconds: 100));
      }
      final details = find.byType(ReportDetailsPage);
      expect(details, findsOneWidget);
      expect(
        tester.widget<ReportDetailsPage>(details).report['reportID'],
        'REP002',
      );
      expect(tester.takeException(), isNull);
    }, () => MockClient((request) async {
      if (request.url.path.endsWith('get_my_reports.php')) {
        return http.Response(
          jsonEncode({
            'success': true,
            'data': [
              for (final id in ['REP005', 'REP002'])
                {
                  'reportID': id,
                  'categoryName': 'Flooding',
                  'statusID': 'STAT003',
                  'statusName': 'Resolved',
                  'displayStatus': 'Resolved',
                  'dateReported': _ago(const Duration(days: 2)),
                  'address': 'Lahug, Cebu City',
                },
            ],
          }),
          200,
        );
      }
      return _board();
    }));
  });

  testWidgets('My Points: friendly message when the report is gone', (
    tester,
  ) async {
    await http.runWithClient(() async {
      await _open(tester);
      await showMyPoints(tester);
      await tester.tap(find.text('REP002'));
      for (var i = 0; i < 5; i++) {
        await tester.pump(const Duration(milliseconds: 100));
      }
      expect(find.byType(ReportDetailsPage), findsNothing);
      expect(find.text('Report REP002 is no longer available.'), findsOneWidget);
    }, () => MockClient((request) async {
      if (request.url.path.endsWith('get_my_reports.php')) {
        return http.Response(jsonEncode({'success': true, 'data': []}), 200);
      }
      return _board();
    }));
  });

  testWidgets('My Points: friendly message with no history yet', (
    tester,
  ) async {
    await http.runWithClient(() async {
      await _open(tester);
      await tester.tap(find.text('My Points'));
      for (var i = 0; i < 5; i++) {
        await tester.pump(const Duration(milliseconds: 100));
      }
      expect(find.textContaining('the points you earn are listed here'),
          findsOneWidget);
    }, () => MockClient((_) async => _board(history: const [])));
  });

  testWidgets('Your points card: first place shows the lead', (tester) async {
    await http.runWithClient(() async {
      await _open(tester);
      expect(find.text("You're on top! You're 7 points ahead of #2."),
          findsOneWidget);
      // "You" badge on the podium for the first-place resident.
      expect(find.text('You'), findsOneWidget);
      expect(tester.takeException(), isNull);
    }, () => MockClient((_) async => _board(meFirst: true)));
  });

  testWidgets('Opened from another page: round back button goes back', (
    tester,
  ) async {
    await http.runWithClient(() async {
      tester.view.physicalSize = const Size(390 * 3, 1800 * 3);
      tester.view.devicePixelRatio = 3;
      addTearDown(tester.view.reset);
      await tester.pumpWidget(
        MaterialApp(
          theme: AppTheme.light,
          home: Builder(
            builder: (context) => TextButton(
              onPressed: () => Navigator.of(context).push(
                MaterialPageRoute<void>(
                  builder: (_) => const LeaderboardPage(userID: 'USR004'),
                ),
              ),
              child: const Text('open'),
            ),
          ),
        ),
      );
      await tester.tap(find.text('open'));
      for (var i = 0; i < 10; i++) {
        await tester.pump(const Duration(milliseconds: 100));
      }
      expect(find.byTooltip('Back'), findsOneWidget);
      expect(find.byTooltip('Refresh'), findsOneWidget);
      await tester.tap(find.byTooltip('Back'));
      for (var i = 0; i < 10; i++) {
        await tester.pump(const Duration(milliseconds: 100));
      }
      expect(find.byType(LeaderboardPage), findsNothing);
    }, () => MockClient((_) async => _board()));
  });

  testWidgets('Mascot cheers once on open; header keeps the usual height', (
    tester,
  ) async {
    await http.runWithClient(() async {
      await _open(tester);
      final mascot = tester.widget<CitiMascot>(find.byType(CitiMascot));
      expect(mascot.pose, MascotPose.cheer);
      // Same height as the header of My Reports, Notifications, Settings.
      expect(
        tester.getSize(find.byType(CitiPageHeader)).height,
        CitiPageHeader.bandHeight + CitiPageHeader.heroHeight,
      );
      // Plays once (jumps, stomps, thumbs-up), then stops: settles.
      await tester.pump(const Duration(seconds: 4));
      await tester.pumpAndSettle();
      expect(tester.hasRunningAnimations, isFalse);
      expect(tester.takeException(), isNull);
    }, () => MockClient((_) async => _board()));
  });

  testWidgets('Podium fits a small phone with large text', (tester) async {
    await http.runWithClient(() async {
      tester.view.physicalSize = const Size(320 * 3, 640 * 3);
      tester.view.devicePixelRatio = 3;
      addTearDown(tester.view.reset);
      await tester.pumpWidget(
        MaterialApp(
          theme: AppTheme.light,
          builder: (context, child) => MediaQuery(
            data: MediaQuery.of(context)
                .copyWith(textScaler: const TextScaler.linear(1.3)),
            child: child!,
          ),
          home: const LeaderboardPage(userID: 'USR004'),
        ),
      );
      for (var i = 0; i < 10; i++) {
        await tester.pump(const Duration(milliseconds: 100));
      }
      expect(tester.takeException(), isNull);
    }, () => MockClient((_) async => _board()));
  });

  testWidgets('Leaderboard: friendly message when it cannot load', (
    tester,
  ) async {
    await http.runWithClient(() async {
      await _open(tester);
      expect(find.text('Try Again'), findsOneWidget);
    }, () => MockClient((_) async => http.Response('oops', 500)));
  });
}
