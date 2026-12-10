import 'dart:async';

import 'package:citisense/api_client.dart';
import 'package:citisense/app_settings.dart';
import 'package:citisense/app_theme.dart';
import 'package:citisense/auth_session.dart';
import 'package:citisense/session_manager.dart';
import 'package:citisense/ui_components.dart';
import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/material.dart';

import 'firebase_options.dart';
import 'push_notification_service.dart';

// Handles FCM data messages received in the background.
// Android shows notification messages automatically when
// the app is in the background.
@pragma('vm:entry-point')
Future<void> firebaseMessagingBackgroundHandler(RemoteMessage message) async {
  await Firebase.initializeApp(options: DefaultFirebaseOptions.currentPlatform);

  debugPrint('Background FCM message: ${message.messageId}');
}

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();

  await Firebase.initializeApp(options: DefaultFirebaseOptions.currentPlatform);

  FirebaseMessaging.onBackgroundMessage(firebaseMessagingBackgroundHandler);

  // A session the server no longer accepts logs the user out.
  ApiClient.onSessionExpired = SessionManager.sessionExpired;
  // A resident banned by the barangay is stopped at once (see
  // SessionManager.accountBanned).
  ApiClient.onAccountBanned = SessionManager.accountBanned;

  // Show the app (and its loading screen) right away.
  runApp(const MyApp());

  // Then set up push notifications. This asks for notification permission
  // and gets the push token over the network, which can take seconds, so
  // it must not hold up the first screen (that was a blank white screen).
  // A notification that opened the app still waits until Home is open
  // (see NotificationRouter).
  unawaited(
    PushNotificationService.initialize().catchError((Object error) {
      debugPrint('CitiSense push notification setup failed: $error');
    }),
  );
}

class MyApp extends StatelessWidget {
  const MyApp({super.key});

  @override
  Widget build(BuildContext context) {
    return ValueListenableBuilder<double>(
      valueListenable: appFontScale,
      builder: (context, scale, child) {
        return MaterialApp(
          debugShowCheckedModeBanner: false,
          title: 'CitiSense',
          theme: AppTheme.light,
          navigatorKey: appNavigatorKey,
          home: const StartupPage(),
          builder: (context, child) {
            final mediaQuery = MediaQuery.of(context);

            // The chosen Font Size applies to the whole app at once.
            return MediaQuery(
              data: mediaQuery.copyWith(textScaler: TextScaler.linear(scale)),
              child: child!,
            );
          },
        );
      },
    );
  }
}

// ============================================================
// STARTUP
// ------------------------------------------------------------
// Opens Home straight away when the phone has a saved session,
// otherwise the Landing page. Logging in is only needed again
// after Log Out or when the server says the session expired.
// ============================================================

class StartupPage extends StatefulWidget {
  const StartupPage({super.key});

  @override
  State<StartupPage> createState() => _StartupPageState();
}

class _StartupPageState extends State<StartupPage> {
  @override
  void initState() {
    super.initState();
    _decide();
  }

  Future<void> _decide() async {
    final result = await SessionManager.restore();
    if (!mounted) return;

    if (result == RestoreResult.banned) {
      // The notice (with the admin's reason); OK opens the landing page.
      await SessionManager.showBanNotice(SessionManager.lastBanReason);
      return;
    }

    final user = AuthSession.user;
    final Widget next = result == RestoreResult.loggedIn && user != null
        ? SessionManager.homeFor(user)
        : SessionManager.loggedOutHome;

    Navigator.of(context).pushReplacement(
      PageRouteBuilder<void>(
        pageBuilder: (_, _, _) => next,
        transitionDuration: Duration.zero,
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: AppColors.surface,
      // Shown only while the saved login is being restored.
      body: const Center(child: CitiSenseLoadingView()),
    );
  }
}
