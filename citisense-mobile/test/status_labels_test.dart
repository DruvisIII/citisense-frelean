import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'package:citisense/app_theme.dart';
import 'package:citisense/auth_session.dart';
import 'package:citisense/my_reports.dart';

import 'support/app_fonts.dart';

Map<String, dynamic> report(String id, String statusID, String name) => {
  'reportID': id,
  'categoryName': 'Road Potholes',
  'statusID': statusID,
  'statusName': name,
  'displayStatus': name == 'Resolved' ? 'Resolved' : name,
  'dateReported': DateTime.now().toUtc().toIso8601String(),
  'address': 'Lahug, Cebu City',
};

void main() {
  setUpAll(loadAppFonts);
  setUp(() {
    SharedPreferences.setMockInitialValues({});
    AuthSession.start('a' * 64);
  });

  testWidgets('Admin status names on My Reports, filters unchanged '
      '(320 px phone)', (tester) async {
    tester.view.physicalSize = const Size(320 * 3, 900 * 3);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);

    await http.runWithClient(
      () async {
        await tester.pumpWidget(
          MaterialApp(
            theme: AppTheme.light,
            home: const Scaffold(
              body: MyReportsPage(
                userID: 'USR001',
                firstName: 'Ana',
                barangayID: 'B1',
                barangayName: 'Lahug',
              ),
            ),
          ),
        );
        await tester.pump(const Duration(milliseconds: 600));

        // Filter tabs: admin names, no "Ongoing"/"Completed".
        expect(find.text('In Progress'), findsWidgets);
        expect(find.text('Ongoing'), findsNothing);
        expect(find.text('Completed'), findsNothing);
        expect(tester.takeException(), isNull);

        // Default tab "In Progress": only In Progress reports.
        expect(find.text('REP002'), findsOneWidget); // In Progress
        expect(find.text('REP001'), findsNothing); // Pending
        expect(find.text('REP003'), findsNothing); // Resolved

        // "Resolved" tab: only resolved reports, labelled Resolved.
        await tester.tap(find.text('Resolved').first);
        await tester.pump(const Duration(milliseconds: 600));
        expect(find.text('REP003'), findsOneWidget);
        expect(find.text('REP001'), findsNothing);
        expect(find.text('Resolved'), findsNWidgets(2)); // tab + chip

        // All Reports: each card shows its admin status name.
        await tester.tap(find.text('All Reports'));
        await tester.pump(const Duration(milliseconds: 600));
        for (final id in ['REP001', 'REP002', 'REP003']) {
          expect(find.text(id), findsOneWidget);
        }
        expect(find.text('In Progress'), findsNWidgets(2)); // tab + chip
        expect(tester.takeException(), isNull);

        // Tapping a card still opens its details.
        await tester.ensureVisible(find.text('REP002'));
        await tester.pump(const Duration(milliseconds: 300));
        await tester.tap(find.text('REP002'));
        for (var i = 0; i < 10; i++) {
          await tester.pump(const Duration(milliseconds: 100));
        }
        expect(find.byType(ReportDetailsPage), findsOneWidget);

        // Report Details uses the same names.
        await tester.pumpWidget(
          MaterialApp(
            theme: AppTheme.light,
            home: ReportDetailsPage(
              report: report('REP002', 'STAT002', 'In Progress'),
              userID: 'USR001',
            ),
          ),
        );
        await tester.pump(const Duration(milliseconds: 600));
        expect(find.text('In Progress'), findsWidgets);
        expect(find.text('Ongoing'), findsNothing);
      },
      () => MockClient((request) async {
        if (request.url.path.endsWith('get_my_reports.php')) {
          return http.Response(
            jsonEncode({
              'success': true,
              'data': [
                report('REP001', 'STAT001', 'Pending'),
                report('REP002', 'STAT002', 'In Progress'),
                report('REP003', 'STAT003', 'Resolved'),
              ],
            }),
            200,
            headers: {'content-type': 'application/json; charset=utf-8'},
          );
        }
        return http.Response(jsonEncode({'success': true, 'data': []}), 200);
      }),
    );
  });
}
