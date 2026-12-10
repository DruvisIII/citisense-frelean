import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import 'package:citisense/app_theme.dart';
import 'package:citisense/forgot_password_page.dart';

const _neutral =
    'If an account uses this email, we sent a 6-digit code to it. '
    'Check your inbox and spam folder.';

void main() {
  testWidgets('Code screen shows the email typed, with neutral wording', (
    tester,
  ) async {
    tester.view.physicalSize = const Size(360 * 3, 800 * 3);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);

    await http.runWithClient(
      () async {
        await tester.pumpWidget(
          MaterialApp(theme: AppTheme.light, home: const ForgotPasswordPage()),
        );
        await tester.enterText(find.byType(TextField).first, 'juan@gmial.com');
        await tester.tap(find.text('Send Verification Code'));
        await tester.pump(const Duration(milliseconds: 300));

        expect(find.text('Step 2 of 3'), findsOneWidget);
        // The typo is visible right where the resident waits.
        expect(
          find.text(
            'If an account uses juan@gmial.com, we sent a 6-digit code to it. '
            'Check your inbox and spam folder.',
          ),
          findsOneWidget,
        );
        expect(find.text('Change email address'), findsOneWidget);
        expect(tester.takeException(), isNull);
      },
      () => MockClient(
        (_) async => http.Response(
          jsonEncode({'success': true, 'message': _neutral}),
          200,
          headers: {'content-type': 'application/json; charset=utf-8'},
        ),
      ),
    );
  });
}
