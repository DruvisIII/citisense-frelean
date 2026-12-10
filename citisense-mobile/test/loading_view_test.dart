import 'dart:async';
import 'dart:convert';
import 'dart:ui' as ui;

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'package:citisense/app_theme.dart';
import 'package:citisense/auth_session.dart';
import 'package:citisense/home.dart';
import 'package:citisense/live_updates.dart';
import 'package:citisense/main.dart';
import 'package:citisense/session_manager.dart';
import 'package:citisense/ui_components.dart';

const _user = {
  'userID': 'USR001',
  'firstName': 'Ana',
  'lastName': 'Reyes',
  'email': 'ana@x.ph',
  'contactNo': '09171234567',
  'profilePic': null,
  'barangayID': 'B1',
};

http.Response json(Object body) => http.Response(
  jsonEncode(body),
  200,
  headers: {'content-type': 'application/json; charset=utf-8'},
);

void main() {
  setUp(() {
    SharedPreferences.setMockInitialValues({});
    FlutterSecureStorage.setMockInitialValues({});
    AuthSession.start(null);
  });

  test(
    'The loading animation is the full looping video (62 poses, 5.17 s)',
    () async {
      TestWidgetsFlutterBinding.ensureInitialized();
      final data = await rootBundle.load(CitiSenseLoadingView.asset);
      final codec = await ui.instantiateImageCodec(data.buffer.asUint8List());
      expect(codec.frameCount, 62);
      expect(codec.repetitionCount, -1); // loops forever

      var total = Duration.zero;
      for (var i = 0; i < codec.frameCount; i++) {
        final frame = await codec.getNextFrame();
        total += frame.duration;
        expect(frame.image.width, 321);
        expect(frame.image.height, 360);
      }
      expect(total.inMilliseconds, 5167);
    },
  );

  for (final size in const [Size(320, 568), Size(412, 915), Size(800, 360)]) {
    testWidgets(
      'Startup shows the animation + "Loading..." only while the session '
      'is restored (${size.width.toInt()}x${size.height.toInt()})',
      (tester) async {
        tester.view.physicalSize = size * 3;
        tester.view.devicePixelRatio = 3;
        addTearDown(tester.view.reset);
        FlutterSecureStorage.setMockInitialValues({
          'citisense_session_token': 'c' * 64,
          'citisense_session_user': jsonEncode(_user),
        });

        // The server takes its time answering the session check.
        final serverReply = Completer<http.Response>();

        await http.runWithClient(
          () async {
            await tester.pumpWidget(
              MaterialApp(
                theme: AppTheme.light,
                navigatorKey: appNavigatorKey,
                home: const StartupPage(),
              ),
            );
            await tester.pump(const Duration(milliseconds: 200));

            // Still loading: animation with "Loading..." centred under it.
            expect(find.byType(CitiSenseLoadingView), findsOneWidget);
            expect(find.text('Loading...'), findsOneWidget);
            final image = tester.getRect(find.byType(Image));
            final text = tester.getRect(find.text('Loading...'));
            expect(text.top, greaterThan(image.bottom));
            expect((text.center.dx - image.center.dx).abs(), lessThan(1));
            expect(
              (image.center.dx - size.width / 2).abs(),
              lessThan(1),
              reason: 'centred on screen',
            );
            expect(image.bottom, lessThan(size.height));
            expect(text.bottom, lessThan(size.height));
            expect(tester.takeException(), isNull);

            // A few seconds later it is still there: it follows the real
            // work, not a timer.
            await tester.pump(const Duration(seconds: 3));
            expect(find.byType(CitiSenseLoadingView), findsOneWidget);
            expect(find.byType(HomePage), findsNothing);

            // The server answers: Home opens and the loader is gone.
            serverReply.complete(json({'success': true, 'user': _user}));
            await tester.pump(const Duration(milliseconds: 300));
            await tester.pump(const Duration(milliseconds: 300));
            expect(find.byType(CitiSenseLoadingView), findsNothing);
            expect(find.byType(HomePage), findsOneWidget);
            expect(find.text('Report an Issue'), findsOneWidget);
          },
          () => MockClient((request) {
            if (request.url.path.endsWith('session.php')) {
              return serverReply.future;
            }
            if (request.url.path.endsWith('get_profile.php')) {
              return Future.value(json({'success': true, 'data': _user}));
            }
            return Future.value(json({'success': true, 'data': []}));
          }),
        );
        await tester.pumpWidget(const SizedBox());
        LiveUpdates.instance.stop();
        await tester.pump(const Duration(seconds: 1));
      },
    );
  }

  testWidgets('No saved session: no loader left behind', (tester) async {
    tester.view.physicalSize = const Size(390 * 3, 1100 * 3);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);
    await http.runWithClient(() async {
      await tester.pumpWidget(
        MaterialApp(
          theme: AppTheme.light,
          navigatorKey: appNavigatorKey,
          home: const StartupPage(),
        ),
      );
      await tester.pump(const Duration(milliseconds: 300));
      expect(find.byType(CitiSenseLoadingView), findsNothing);
      expect(SessionManager.loggedOutHome, isNotNull);
    }, () => MockClient((_) async => json({'success': true})));
  });
}
