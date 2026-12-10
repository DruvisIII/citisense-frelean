import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'package:citisense/api_client.dart';
import 'package:citisense/app_theme.dart';
import 'package:citisense/auth_session.dart';
import 'package:citisense/home.dart';
import 'package:citisense/landing.dart';
import 'package:citisense/live_updates.dart';
import 'package:citisense/login.dart';
import 'package:citisense/main.dart';
import 'package:citisense/session_manager.dart';

const _user = {
  'userID': 'USR001',
  'firstName': 'Ana',
  'lastName': 'Reyes',
  'email': 'ana@x.ph',
  'contactNo': '09171234567',
  'profilePic': null,
  'barangayID': 'B1',
};

const _banMessage =
    'Your CitiSense account has been banned by the barangay. '
    'Please contact your barangay office.';

http.Response json(Object body, [int status = 200]) => http.Response(
  jsonEncode(body),
  status,
  headers: {'content-type': 'application/json; charset=utf-8'},
);

http.Response banned(String? reason) => json({
  'success': false,
  'code': 'ACCOUNT_BANNED',
  'message': _banMessage,
  'banReason': reason,
}, 403);

void main() {
  setUp(() {
    SharedPreferences.setMockInitialValues({});
    FlutterSecureStorage.setMockInitialValues({
      'citisense_session_token': 'b' * 64,
      'citisense_session_user': jsonEncode(_user),
    });
    AuthSession.start(null);
    ApiClient.onSessionExpired = SessionManager.sessionExpired;
    ApiClient.onAccountBanned = SessionManager.accountBanned;
  });

  Future<void> phone(WidgetTester tester) async {
    tester.view.physicalSize = const Size(390 * 3, 1100 * 3);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);
  }

  Future<void> frames(WidgetTester tester, [int n = 8]) async {
    for (var i = 0; i < n; i++) {
      await tester.pump(const Duration(milliseconds: 200));
    }
  }

  Widget app() => MaterialApp(
    theme: AppTheme.light,
    navigatorKey: appNavigatorKey,
    home: const StartupPage(),
  );

  Future<void> tidy(WidgetTester tester) async {
    await tester.pumpWidget(const SizedBox());
    LiveUpdates.instance.stop();
    await tester.pump(const Duration(seconds: 1));
  }

  testWidgets('Banned while using the app: session ends, the reason is '
      'shown, OK opens the landing page, Back cannot return', (tester) async {
    await phone(tester);
    var isBanned = false;
    await http.runWithClient(
      () async {
        await tester.pumpWidget(app());
        await frames(tester, 3);
        expect(find.byType(HomePage), findsOneWidget);

        // The admin bans the account; the next refresh finds out.
        isBanned = true;
        LiveUpdates.instance.notifyChanged();
        await frames(tester);

        expect(find.text('Account Banned'), findsOneWidget);
        expect(find.text(_banMessage), findsOneWidget);
        // A restriction notice: block icon, heading, reason in its own box.
        expect(find.byIcon(Icons.block_rounded), findsOneWidget);
        expect(find.text('REASON FROM YOUR BARANGAY'), findsOneWidget);
        expect(
          find.text('Posting fake reports with unrelated photos.'),
          findsOneWidget,
        );
        // OK is centred in the notice.
        final dialog = tester.getRect(find.byType(AlertDialog));
        final ok = tester.getRect(find.widgetWithText(ElevatedButton, 'OK'));
        expect((ok.center.dx - dialog.center.dx).abs(), lessThan(1));
        expect(tester.takeException(), isNull);
        // Already logged out on this phone.
        expect(AuthSession.isLoggedIn, isFalse);

        // Back does not close the notice.
        await appNavigatorKey.currentState!.maybePop();
        await frames(tester, 2);
        expect(find.text('Account Banned'), findsOneWidget);

        await tester.tap(find.text('OK'));
        await frames(tester);
        expect(find.byType(LandingPage), findsOneWidget);
        expect(find.byType(HomePage), findsNothing);
        expect(appNavigatorKey.currentState!.canPop(), isFalse);
      },
      () => MockClient((request) async {
        final path = request.url.path;
        if (isBanned && !path.endsWith('get_barangays.php')) {
          return banned('Posting fake reports with unrelated photos.');
        }
        if (path.endsWith('session.php')) {
          return json({'success': true, 'user': _user});
        }
        if (path.endsWith('get_profile.php')) {
          return json({'success': true, 'data': _user});
        }
        return json({'success': true, 'data': []});
      }),
    );
    await tidy(tester);
  });

  testWidgets('Reopening the app after a ban: the notice, then the landing '
      'page (general message when no reason was given)', (tester) async {
    await phone(tester);
    await http.runWithClient(
      () async {
        await tester.pumpWidget(app());
        await frames(tester, 3);
        expect(find.text('Account Banned'), findsOneWidget);
        expect(find.text(_banMessage), findsOneWidget);
        expect(find.text('REASON FROM YOUR BARANGAY'), findsNothing);
        expect(find.byType(HomePage), findsNothing);
        expect(AuthSession.isLoggedIn, isFalse);

        await tester.tap(find.text('OK'));
        await frames(tester);
        expect(find.byType(LandingPage), findsOneWidget);
      },
      () => MockClient((request) async {
        if (request.url.path.endsWith('session.php')) return banned(null);
        return json({'success': true, 'data': []});
      }),
    );
    await tidy(tester);
  });

  testWidgets('Logging in to a banned account shows the reason', (
    tester,
  ) async {
    await phone(tester);
    FlutterSecureStorage.setMockInitialValues({});
    await http.runWithClient(
      () async {
        await tester.pumpWidget(
          MaterialApp(
            theme: AppTheme.light,
            navigatorKey: appNavigatorKey,
            home: const LoginPage(),
          ),
        );
        await tester.enterText(find.byType(TextField).at(0), 'ana@x.ph');
        await tester.enterText(find.byType(TextField).at(1), 'brandnew7');
        await tester.tap(find.widgetWithText(ElevatedButton, 'Log In'));
        await frames(tester);

        expect(find.text('Account Banned'), findsOneWidget);
        expect(find.text('Spam comments.'), findsOneWidget);
        await tester.tap(find.text('OK'));
        await frames(tester);
        expect(find.byType(LandingPage), findsOneWidget);
        expect(find.byType(HomePage), findsNothing);
      },
      () => MockClient((request) async {
        if (request.url.path.endsWith('login.php')) {
          return banned('Spam comments.');
        }
        return json({'success': true, 'data': []});
      }),
    );
    await tidy(tester);
  });
}
