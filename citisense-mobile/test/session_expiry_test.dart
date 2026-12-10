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

http.Response json(Object body, [int status = 200]) => http.Response(
  jsonEncode(body),
  status,
  headers: {'content-type': 'application/json; charset=utf-8'},
);

void main() {
  setUp(() {
    SharedPreferences.setMockInitialValues({});
    FlutterSecureStorage.setMockInitialValues({
      'citisense_session_token': 'b' * 64,
      'citisense_session_user': jsonEncode(_user),
    });
    AuthSession.start(null);
    ApiClient.onSessionExpired = SessionManager.sessionExpired;
  });

  testWidgets('Password changed on another phone: this phone is logged out '
      'with a message at its next refresh', (tester) async {
    tester.view.physicalSize = const Size(390 * 3, 1100 * 3);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);

    var revoked = false;
    final tokensSeen = <String?>{};
    await http.runWithClient(
      () async {
        await tester.pumpWidget(
          MaterialApp(
            theme: AppTheme.light,
            navigatorKey: appNavigatorKey,
            home: const StartupPage(),
          ),
        );
        await tester.pump(const Duration(milliseconds: 300));
        await tester.pump(const Duration(milliseconds: 300));
        expect(find.byType(HomePage), findsOneWidget);

        // Phone A changes the password: this phone's token stops working.
        revoked = true;
        LiveUpdates.instance.notifyChanged(); // the 20-second refresh
        for (var i = 0; i < 8; i++) {
          await tester.pump(const Duration(milliseconds: 200));
        }

        expect(find.byType(LoginPage), findsOneWidget);
        expect(find.byType(HomePage), findsNothing);
        expect(
          find.text(
            'Your session has expired. Please log in again. If your '
            'password was changed on another phone, use the new one.',
          ),
          findsOneWidget,
        );
        expect(AuthSession.isLoggedIn, isFalse);
        // Back cannot reopen the app's pages.
        expect(appNavigatorKey.currentState!.canPop(), isFalse);
        // Protected calls carried the token.
        expect(tokensSeen, contains('b' * 64));
      },
      () => MockClient((request) async {
        tokensSeen.add(request.headers['X-Auth-Token']);
        final path = request.url.path;
        if (revoked && !path.endsWith('get_barangays.php')) {
          return json({
            'success': false,
            'code': 'SESSION_EXPIRED',
            'message': 'Your session has expired. Please log in again.',
          }, 401);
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
    await tester.pumpWidget(const SizedBox());
    LiveUpdates.instance.stop();
    await tester.pump(const Duration(seconds: 1));
  });
}
