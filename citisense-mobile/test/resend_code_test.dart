import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import 'package:citisense/app_theme.dart';
import 'package:citisense/emailVerification.dart';
import 'package:citisense/forgot_password_page.dart';

http.Response json(Object body, [int status = 200]) => http.Response(
  jsonEncode(body),
  status,
  headers: {'content-type': 'application/json; charset=utf-8'},
);

void main() {
  Future<void> phone(WidgetTester tester) async {
    tester.view.physicalSize = const Size(390 * 3, 900 * 3);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);
  }

  Future<void> seconds(WidgetTester tester, int n) async {
    for (var i = 0; i < n; i++) {
      await tester.pump(const Duration(seconds: 1));
    }
  }

  testWidgets('New account: countdown, resend, countdown again, and a clear '
      'error when the server refuses', (tester) async {
    await phone(tester);
    final sent = <String>[];
    var refuse = false;
    await http.runWithClient(
      () async {
        await tester.pumpWidget(
          MaterialApp(
            theme: AppTheme.light,
            home: const EmailVerification(
              firstName: 'Juan',
              lastName: 'Cruz',
              email: 'juan@example.com',
              contactNumber: '09171234567',
              password: 'abc123',
            ),
          ),
        );
        // A code was just sent: wait first.
        expect(find.text('Resend code in 60s'), findsOneWidget);
        expect(find.text('Resend Code'), findsNothing);
        await seconds(tester, 30);
        expect(find.text('Resend code in 30s'), findsOneWidget);
        await seconds(tester, 30);
        expect(find.text('Resend Code'), findsOneWidget);

        await tester.tap(find.text('Resend Code'));
        await tester.pump();
        await tester.pump(const Duration(milliseconds: 100));
        expect(sent.single, 'juan@example.com');
        expect(find.text('A new code was sent to your email.'), findsOneWidget);
        expect(find.text('Resend code in 60s'), findsOneWidget);

        // The server says no (too soon / too many): message, no countdown.
        await seconds(tester, 61);
        refuse = true;
        await tester.tap(find.text('Resend Code'));
        await tester.pump();
        await tester.pump(const Duration(milliseconds: 100));
        expect(
          find.text(
            'You have asked for too many codes. Please try again in an hour.',
          ),
          findsOneWidget,
        );
        expect(find.text('Resend Code'), findsOneWidget);
      },
      () => MockClient((request) async {
        if (request.url.path.endsWith('send_registration_otp.php')) {
          if (refuse) {
            return json({
              'success': false,
              'message':
                  'You have asked for too many codes. Please try again in an hour.',
            }, 429);
          }
          sent.add(Uri.splitQueryString(request.body)['email']!);
          return json({
            'success': true,
            'message': 'Verification code sent successfully.',
          });
        }
        return json({'success': false, 'message': 'x'}, 400);
      }),
    );
  });

  testWidgets('Forgot password: resend on the code step after 60 s', (
    tester,
  ) async {
    await phone(tester);
    final requests = <String>[];
    await http.runWithClient(
      () async {
        await tester.pumpWidget(
          MaterialApp(theme: AppTheme.light, home: const ForgotPasswordPage()),
        );
        await tester.enterText(find.byType(TextField).first, 'ana@example.com');
        await tester.tap(find.text('Send Verification Code'));
        await tester.pump(const Duration(milliseconds: 300));
        expect(find.text('Step 2 of 3'), findsOneWidget);
        expect(find.text('Resend code in 60s'), findsOneWidget);

        await seconds(tester, 60);
        await tester.tap(find.text('Resend Code'));
        await tester.pump();
        await tester.pump(const Duration(milliseconds: 100));
        expect(requests, ['ana@example.com', 'ana@example.com']);
        expect(find.text('Resend code in 60s'), findsOneWidget);
        expect(find.text('Step 2 of 3'), findsOneWidget);
        await seconds(tester, 61);
      },
      () => MockClient((request) async {
        requests.add(Uri.splitQueryString(request.body)['email']!);
        return json({
          'success': true,
          'message':
              'If an account uses this email, we sent a 6-digit code to it. '
              'Check your inbox and spam folder.',
        });
      }),
    );
  });
}
