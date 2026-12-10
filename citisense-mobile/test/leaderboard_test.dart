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
  Map<String, dynamic>? rewards,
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
      if (rewards != null) 'rewards': rewards,
    },
  }),
  200,
);

Map<String, dynamic> _reward(int id, String name, int pts, int qty,
        String status, {int short = 0}) =>
    {
      'rewardID': id,
      'name': name,
      'description': 'A $name for active residents.',
      'imagePath': '',
      'pointsRequired': pts,
      'quantity': qty,
      'status': status,
      'pointsShort': short,
    };

/// Ben has 6 points and used none.
Map<String, dynamic> _rewards({List<Map<String, dynamic>>? claims}) => {
  'balance': {'earned': 6, 'spent': 0, 'available': 6},
  'rewards': [
    _reward(1, 'Eco Bag', 5, 3, 'redeemable'),
    _reward(2, 'Umbrella', 10, 2, 'need_points', short: 4),
    _reward(3, 'Water Bottle', 4, 0, 'out_of_stock'),
    _reward(4, 'Cap', 2, 5, 'claimed'),
  ],
  'claims': claims ??
      [
        {
          'redemptionID': 12,
          'rewardName': 'Cap',
          'pointsSpent': 2,
          'date': _ago(const Duration(hours: 2)),
        },
      ],
};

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
      'Now the main report',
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

  Future<void> showRewards(WidgetTester tester) async {
    await tester.tap(find.text('Rewards').first);
    for (var i = 0; i < 5; i++) {
      await tester.pump(const Duration(milliseconds: 100));
    }
  }

  ButtonStyleButton redeemButton(WidgetTester tester, String label) =>
      tester.widget<ButtonStyleButton>(
        find.ancestor(
          of: find.text(label),
          matching: find.bySubtype<ButtonStyleButton>(),
        ),
      );

  testWidgets('Rewards: cards with stock and the right button for each', (
    tester,
  ) async {
    await http.runWithClient(() async {
      await _open(tester);
      // The ready banner on the Your points card.
      expect(find.text('You have enough points for a reward!'), findsOneWidget);
      await showRewards(tester);
      expect(find.text('Points you can use'), findsOneWidget);
      expect(find.text('Eco Bag'), findsWidgets);
      expect(find.text('3 left'), findsOneWidget);
      expect(find.text('2 left'), findsOneWidget);
      expect(find.text('Out of stock'), findsWidgets);
      // Enabled only with enough points and stock.
      expect(redeemButton(tester, 'Redeem').onPressed, isNotNull);
      expect(redeemButton(tester, 'Need 4 points more').onPressed, isNull);
      expect(redeemButton(tester, 'Claimed').onPressed, isNull);
      expect(
        tester
            .widgetList<ButtonStyleButton>(
              find.ancestor(
                of: find.text('Out of stock'),
                matching: find.bySubtype<ButtonStyleButton>(),
              ),
            )
            .single
            .onPressed,
        isNull,
      );
      expect(find.text('Your claimed rewards'), findsOneWidget);
      expect(find.textContaining('#00012'), findsOneWidget);
      expect(tester.takeException(), isNull);
    }, () => MockClient((_) async => _board(rewards: _rewards())));
  });

  testWidgets('Rewards: the ready banner opens the Rewards tab', (
    tester,
  ) async {
    await http.runWithClient(() async {
      await _open(tester);
      await tester.tap(find.text('You have enough points for a reward!'));
      for (var i = 0; i < 5; i++) {
        await tester.pump(const Duration(milliseconds: 100));
      }
      expect(find.text('Points you can use'), findsOneWidget);
    }, () => MockClient((_) async => _board(rewards: _rewards())));
  });

  testWidgets('Rewards: no rewards means no banner and an empty message', (
    tester,
  ) async {
    await http.runWithClient(() async {
      await _open(tester);
      expect(find.textContaining('enough points for'), findsNothing);
      await showRewards(tester);
      expect(find.text('Redeem'), findsNothing);
      expect(tester.takeException(), isNull);
    }, () => MockClient((_) async => _board()));
  });

  testWidgets('Rewards: redeeming asks, then shows the claim number', (
    tester,
  ) async {
    var redeemed = false;
    final posts = <String>[];
    await http.runWithClient(() async {
      await _open(tester);
      await showRewards(tester);
      await tester.tap(find.text('Redeem'));
      await tester.pumpAndSettle();
      expect(find.text('Redeem Eco Bag?'), findsOneWidget);
      await tester.tap(find.widgetWithText(TextButton, 'Redeem'));
      await tester.pumpAndSettle();
      expect(posts.single, contains('rewardID=1'));
      expect(find.text('Reward claimed!'), findsOneWidget);
      expect(find.textContaining('#00013'), findsOneWidget);
      await tester.tap(find.text('OK'));
      await tester.pumpAndSettle();
      // Reloaded: the Eco Bag is claimed now.
      expect(redeemButton(tester, 'Claimed').onPressed, isNull);
      expect(find.text('Redeem'), findsNothing);
    }, () => MockClient((request) async {
      if (request.url.path.endsWith('redeem_reward.php')) {
        posts.add(request.body);
        redeemed = true;
        return http.Response(
          jsonEncode({
            'success': true,
            'message': 'Reward claimed.',
            'data': {'redemptionID': 13, 'rewardName': 'Eco Bag'},
          }),
          200,
        );
      }
      final r = _rewards();
      if (redeemed) {
        (r['rewards'] as List)[0]['status'] = 'claimed';
        (r['rewards'] as List)[3]['status'] = 'need_points';
        (r['rewards'] as List)[3]['pointsShort'] = 1;
        r['balance'] = {'earned': 6, 'spent': 5, 'available': 1};
      }
      return _board(rewards: r);
    }));
  });

  testWidgets('Rewards: a refused redeem shows why and spends nothing', (
    tester,
  ) async {
    await http.runWithClient(() async {
      await _open(tester);
      await showRewards(tester);
      await tester.tap(find.text('Redeem'));
      await tester.pumpAndSettle();
      await tester.tap(find.widgetWithText(TextButton, 'Redeem'));
      await tester.pumpAndSettle();
      expect(find.text('Reward claimed!'), findsNothing);
      expect(find.text('Sorry, this reward is out of stock.'), findsOneWidget);
    }, () => MockClient((request) async {
      if (request.url.path.endsWith('redeem_reward.php')) {
        return http.Response(
          jsonEncode({
            'success': false,
            'code': 'out_of_stock',
            'message': 'Sorry, this reward is out of stock.',
          }),
          409,
        );
      }
      return _board(rewards: _rewards());
    }));
  });
}
